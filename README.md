# Argus 聲紋修正

網站端聲紋驗證的修正檔案，供工程師合併回原本的 Argus 專案。本儲存庫不是完整平台，也不包含下載版執行檔。

## 修正內容

原後端使用簡化聲音特徵，非 WAV 格式甚至從檔案位元組產生向量。重現時兩份純文字檔都被接受，相似度為 1.0。

本次改用 CAM++ 192 維聲紋模型與 Silero VAD，先解碼並檢查有效人聲，再比對說話者。無效音檔、靜音、純音、破音及長度不符的錄音會被拒絕；服務失敗不回退至舊比對方式。

- 門檻暫定 0.75；錄音 3–30 秒，有效人聲至少 2 秒。
- 新模板為 schema=2，含模型識別及 embedding；舊聲紋需重新建檔。
- 模型在本機 Docker 內推論，執行時不下載模型或傳送音檔到外部辨識服務。

## 目錄

| 路徑 | 內容 |
| --- | --- |
| `argus-platform/backend/` | 聲紋服務呼叫、就緒判斷、設定、API 測試頁及 PHP 測試 |
| `argus-platform/voice-service/` | Python 服務、模型、依賴、授權及測試 |
| `argus-platform/docker/compose.yml` | 新增 voice 服務及環境設定 |
| `argus-platform/scripts/update-voice.ps1` | 原部署電腦使用的核對／啟用腳本 |
| `verification/` | 保存的測試結果與真人 API 回應 |
| `FILE_MANIFEST.json` | 本儲存庫上傳檔案的 SHA-256 |

## 合併與部署

1. 備份原專案，逐項合併修改，保留原有其他功能與環境設定。
2. 將 `.env.voice.example` 的必要鍵合併至原 `argus-platform/.env`／後端環境設定。已有的 APP_KEY、封裝簽章金鑰與整合金鑰須沿用，不得任意重設。
3. 本上傳版移除了原程式內的預設金鑰與 Compose 預設資料庫密碼，必須先提供正確環境值再部署。此變更只存在於交付副本，沒有更動目前網站。
4. 在完整且原服務已可執行的 `argus-platform` 目錄建置 voice：

```powershell
docker compose --env-file .env -f docker/compose.yml build voice
docker compose --env-file .env -f docker/compose.yml up -d --no-build --no-deps voice
docker compose --env-file .env -f docker/compose.yml ps
```

voice 健康後載入新環境：

```powershell
docker compose --env-file .env -f docker/compose.yml up -d --no-build --no-deps app queue scheduler
docker compose --env-file .env -f docker/compose.yml exec -T app php artisan config:clear
docker compose --env-file .env -f docker/compose.yml exec -T app php artisan view:clear
```

`update-voice.ps1` 依賴原電腦的 `argus-voice-review:20261211` 測試映像。其他電腦請採上方建置流程，不要直接使用該腳本。

原資料庫、錄音與稽核紀錄應保留。沒有資料表 migration；不要執行資料重置或停用 CSRF。

## 測試結果

- 聲紋服務／HTTP：12 項通過。
- Laravel 真模型進場流程：1 項通過、16 個斷言。
- 完整平台：26 通過、1 失敗、356 個斷言，包含 6 項新增聲紋單元測試。既有失敗為 `admin.logs.index` 畫面檔缺失。
- 真人回報：本人分數 1.0000、通過；另一人 0.4678，低於 0.75，回 `voice_mismatch` 並未解鎖測評網址。

保存結果來自 2026/12/11 自動測試與 2026/12/17 真人回報。發布副本在移除預設金鑰／密碼後，另跑封裝、聲紋、串接及安全相關測試：**17 項通過、201 個斷言**，Compose 設定檢查通過。測試憑證已改為明確的測試專用值，沒有沿用部署金鑰。詳見 `verification/publish-checks.json` 與 `publish-tests.xml`；原先完整平台測試的日誌頁失敗仍另列。

## 待完成

核對本人是否使用獨立新錄音，增加跨人與同人重複測試並校準門檻；下載版、本機 GMM、純 external 驗證、防重播、變聲、合成語音與多說話者混音仍待處理。兩筆真人回應不能推估整體誤接受率或誤拒絕率。

## 測試素材與授權

模型及各上游授權已附於 `voice-service`。原專案程式碼不因本次整理而另授予開源授權。

未附真人或上游範例錄音。測試所需的 `fangjun-sr-2.wav`、`fangjun-test-sr-1.wav`、`leijun-sr-2.wav`、`leijun-test-sr-1.wav` 可由 [sherpa-onnx 公開測試資產](https://github.com/k2-fsa/sherpa-onnx/releases/tag/speaker-recongition-models) 另行準備。

`test_engine.py` 以 `/service/models` 的隔離容器為執行環境；Laravel 整合測試使用 `voice:8091` 與 `/fixtures`。PHP 測試需先合併回完整專案並安裝原本的 vendor 依賴；請使用獨立測試資料庫。
