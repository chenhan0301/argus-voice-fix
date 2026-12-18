@extends('layouts.guest')

@section('title', '外部 API 串接文件與互動影音沙盒 - Argus AI')

@push('styles')
<style>
    .sandbox-hero {
        background: linear-gradient(135deg, #131920 0%, #1e293b 100%);
        color: #fff;
        border-radius: 16px;
    }
    .step-badge {
        width: 30px;
        height: 30px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-weight: 700;
        font-size: 0.9rem;
        background: linear-gradient(135deg, #04a9f5, #5b6be8);
        color: #fff;
        flex-shrink: 0;
    }
    .media-preview-box {
        background: #0f172a;
        border-radius: 10px;
        overflow: hidden;
        position: relative;
        min-height: 190px;
        display: flex;
        align-items: center;
        justify-content: center;
        color: #94a3b8;
    }
    .media-preview-box video,
    .media-preview-box canvas,
    .media-preview-box img {
        max-width: 100%;
        max-height: 220px;
        object-fit: contain;
        border-radius: 8px;
    }
    .json-console {
        background: #0f172a;
        color: #e2e8f0;
        border-radius: 10px;
        padding: 0.85rem 1rem;
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 0.78rem;
        max-height: 240px;
        overflow: auto;
        white-space: pre-wrap;
        word-break: break-word;
    }
    .code-doc-block {
        background: #0f172a;
        color: #f8fafc;
        border-radius: 10px;
        padding: 1rem;
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 0.8rem;
        overflow-x: auto;
    }
    .vu-track {
        height: 10px;
        background: #e2e8f0;
        border-radius: 999px;
        overflow: hidden;
    }
    .vu-fill {
        height: 100%;
        width: 0%;
        background: linear-gradient(90deg, #10b981, #04a9f5, #f59e0b);
        transition: width 0.08s linear;
    }
</style>
@endpush

@section('content')
<div class="container py-2">
    <div class="sandbox-hero p-4 p-md-5 mb-4 shadow-sm">
        <div class="row align-items-center g-4">
            <div class="col-12 col-lg-8">
                <span class="badge bg-info bg-opacity-25 text-info mb-2 px-3 py-2 rounded-pill">
                    External Integration v1 &middot; Live Biometric Sandbox
                </span>
                <h1 class="h2 fw-bold mb-2">Argus AI 外部串接文件與互動式人臉／聲紋測試沙盒</h1>
                <p class="text-white-50 mb-3">
                    支援外部系統上傳人臉照片與語音產生聲紋（成功／失敗皆完整寫入稽核紀錄）、自動建立內部使用者編碼 <code>internal_user_code</code> 與外部識別碼 <code>external_user_id</code> 雙重綁定、開立新測評，並於測評輸入前執行內部或外部驗證及考前人臉／聲紋雙重確認。
                </p>
                <div class="d-flex flex-wrap gap-2">
                    <a href="#sandbox-section" class="btn btn-argus px-3 py-2">
                        <i class="bi bi-camera-video me-1"></i>開始互動實測（錄人臉與聲音）
                    </a>
                    <a href="#docs-section" class="btn btn-outline-light px-3 py-2 rounded-3">
                        <i class="bi bi-file-earmark-code me-1"></i>查看外部串接規格文件
                    </a>
                    <a href="#logs-section" class="btn btn-outline-info px-3 py-2 rounded-3">
                        <i class="bi bi-journal-check me-1"></i>檢視建檔與驗證紀錄
                    </a>
                </div>
            </div>
            <div class="col-12 col-lg-4">
                <div class="p-3 rounded-4" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12);">
                    <label class="form-label small text-info fw-semibold mb-1">外部整合 API Key (<code>X-Argus-Api-Key</code>)</label>
                    <input type="text" id="globalApiKey" class="form-control form-control-sm bg-dark text-white border-secondary mb-2" value="{{ $defaultApiKey }}" placeholder="{{ ($isAdminViewer ?? false) ? '' : '請輸入管理員核發之外部 API Key' }}">
                    @if (! ($isAdminViewer ?? false))
                        <div class="text-warning mb-1" style="font-size: 0.72rem;">安全政策：未登入管理員時不預設帶入金鑰。</div>
                    @endif
                    <div class="small text-white-50">
                        Base URL: <code class="text-info" id="globalBaseUrlLabel"></code><br>
                        人臉門檻: <code>{{ $faceThreshold }}</code> &middot; 聲紋門檻: <code>{{ $voiceThreshold }}</code>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- INTERACTIVE SANDBOX --}}
    <div id="sandbox-section" class="mb-5">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="h4 fw-bold mb-0"><i class="bi bi-sliders2 me-2 text-primary"></i>互動式串接流程實測工作台</h2>
            <span class="badge bg-primary-subtle text-primary px-3 py-2 rounded-pill">Step 1 &rarr; Step 2 &rarr; Step 3</span>
        </div>

        {{-- STEP 1: BIOMETRIC ENROLLMENT --}}
        <div class="la-card p-4 mb-4">
            <div class="d-flex align-items-center gap-2 mb-3">
                <span class="step-badge">1</span>
                <div>
                    <h3 class="h5 fw-bold mb-0">步驟一：直接錄製人臉與聲音，送出產生人臉特徵與聲紋</h3>
                    <div class="text-muted small">端點：<code>POST /api/v1/external/biometrics/enroll</code>（自動配發內部編碼 <code>internal_user_code</code> 並記錄成敗）</div>
                </div>
            </div>

            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">外部使用者唯一碼 (<code>external_user_id</code>) <span class="text-danger">*</span></label>
                    <input type="text" id="enrollExtUserId" class="form-control" value="EXT-CAND-2026001">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">受測者姓名 (<code>candidate_name</code>)</label>
                    <input type="text" id="enrollCandidateName" class="form-control" value="沙盒測試受測者">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">預設測評平台 (<code>platform_slug</code>)</label>
                    <select id="enrollPlatformSlug" class="form-select">
                        @foreach ($platforms as $platform)
                            <option value="{{ $platform->slug }}">{{ $platform->title }} ({{ $platform->slug }})</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="row g-4">
                {{-- Face Capture Column --}}
                <div class="col-12 col-lg-6">
                    <div class="border rounded-3 p-3 h-100 bg-light-subtle">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold small"><i class="bi bi-person-bounding-box me-1 text-primary"></i>人臉拍攝 / 照片提供</span>
                            <span class="badge bg-secondary-subtle text-secondary" id="enrollFaceBadge">尚未擷取</span>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <div class="media-preview-box">
                                    <video id="enrollVideo" autoplay playsinline muted class="d-none"></video>
                                    <span id="enrollVideoPlaceholder" class="small text-center px-2">點擊下方「開啟攝影機」進行即時人臉拍攝</span>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="media-preview-box">
                                    <canvas id="enrollFaceCanvas" width="320" height="240" class="d-none"></canvas>
                                    <img id="enrollFacePreviewImg" alt="Face Snapshot" class="d-none">
                                    <span id="enrollFacePlaceholder" class="small text-center px-2">拍攝後預覽照片顯示於此</span>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-primary" onclick="ArgusSandbox.startCamera('enroll')"><i class="bi bi-camera-video me-1"></i>開啟攝影機</button>
                            <button type="button" class="btn btn-sm btn-success" onclick="ArgusSandbox.captureFace('enroll')"><i class="bi bi-camera me-1"></i>拍照擷取</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="ArgusSandbox.stopCamera('enroll')">關閉鏡頭</button>
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="ArgusSandbox.generateSyntheticFace('enroll', false)">一鍵合成清晰測試人臉</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="ArgusSandbox.generateSyntheticFace('enroll', true)">模擬黑畫面（測試失敗紀錄）</button>
                            <label class="btn btn-sm btn-outline-dark mb-0">
                                上傳照片 <input type="file" accept="image/*" hidden onchange="ArgusSandbox.loadFaceFile('enroll', this)">
                            </label>
                        </div>
                    </div>
                </div>

                {{-- Voice Capture Column --}}
                <div class="col-12 col-lg-6">
                    <div class="border rounded-3 p-3 h-100 bg-light-subtle">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold small"><i class="bi bi-mic me-1 text-primary"></i>聲音錄製 / 聲紋生成</span>
                            <span class="badge bg-secondary-subtle text-secondary" id="enrollVoiceBadge">尚未錄音</span>
                        </div>
                        <div class="alert alert-info py-2 px-3 small mb-2">
                            請在安靜環境朗讀 5–10 秒（最長 30 秒）；舊版聲紋需重新建檔。<br><strong>建議朗讀文稿：</strong>{{ $defaultPromptText }}
                        </div>
                        <div class="mb-2">
                            <div class="d-flex justify-content-between small text-muted mb-1">
                                <span>即時麥克風音量 (VU)</span>
                                <span id="enrollVoiceTimer">0.0 s</span>
                            </div>
                            <div class="vu-track">
                                <div class="vu-fill" id="enrollVuBar"></div>
                            </div>
                        </div>
                        <audio id="enrollAudioPreview" controls class="w-100 mb-2" style="height: 38px;"></audio>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-danger" id="enrollRecStartBtn" onclick="ArgusSandbox.startRecording('enroll')"><i class="bi bi-record-circle me-1"></i>開始錄音</button>
                            <button type="button" class="btn btn-sm btn-dark" id="enrollRecStopBtn" disabled onclick="ArgusSandbox.stopRecording('enroll')"><i class="bi bi-stop-circle me-1"></i>停止並產生 WAV</button>
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="ArgusSandbox.generateSyntheticVoice('enroll', false, 145)">產生 2 秒純音（非人聲，應拒絕）</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="ArgusSandbox.generateSyntheticVoice('enroll', true, 145)">模擬靜音過短（測試失敗紀錄）</button>
                            <label class="btn btn-sm btn-outline-dark mb-0">
                                上傳音檔 <input type="file" accept="audio/*" hidden onchange="ArgusSandbox.loadVoiceFile('enroll', this)">
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mt-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <button type="button" class="btn btn-argus px-4" onclick="ArgusSandbox.submitEnroll()">
                        <i class="bi bi-cloud-upload me-1"></i>送出建檔（產生內部編碼、人臉特徵與聲紋）
                    </button>
                    <button type="button" class="btn btn-outline-secondary" onclick="ArgusSandbox.queryUserProfile()">
                        <i class="bi bi-search me-1"></i>查詢此外部編碼目前狀態
                    </button>
                </div>
                <div id="enrollInternalCodePill" class="fw-semibold small text-primary"></div>
            </div>
            <pre class="json-console mt-3 mb-0" id="enrollResponseBox">等待執行步驟一...</pre>
        </div>

        {{-- STEP 2: CREATE ASSESSMENT --}}
        <div class="la-card p-4 mb-4">
            <div class="d-flex align-items-center gap-2 mb-3">
                <span class="step-badge">2</span>
                <div>
                    <h3 class="h5 fw-bold mb-0">步驟二：建立新的測評（設定對應人臉／聲紋要求與內外部驗證模式）</h3>
                    <div class="text-muted small">端點：<code>POST /api/v1/external/assessments</code></div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">測評平台 (<code>platform_slug</code>)</label>
                    <select id="assessPlatformSlug" class="form-select">
                        @foreach ($platforms as $platform)
                            <option value="{{ $platform->slug }}">{{ $platform->title }} ({{ $platform->slug }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">外部使用者碼 (<code>external_user_id</code>)</label>
                    <input type="text" id="assessExtUserId" class="form-control" value="EXT-CAND-2026001">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">外部測評單號 (<code>external_assessment_id</code>)</label>
                    <input type="text" id="assessExtId" class="form-control" value="EXT-EXAM-2026-001">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">驗證模式 (<code>verification_mode</code>)</label>
                    <select id="assessVerifyMode" class="form-select">
                        <option value="internal">internal（僅內部驗證）</option>
                        <option value="hybrid" selected>hybrid（內部 + 往外部驗證）</option>
                        <option value="external">external（往外部驗證）</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold">外部驗證 Webhook URL (<code>external_verify_url</code>)</label>
                    <input type="text" id="assessExternalUrl" class="form-control" value="">
                    <div class="form-text">預設指向內建測試端點 <code>/api/v1/external/mock-webhook/verify</code>（若序號含 <code>DENY</code> 會模擬外部拒絕）。</div>
                </div>
                <div class="col-md-6 d-flex flex-wrap align-items-center gap-3 pt-3">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="assessReqFace" checked>
                        <label class="form-check-label small fw-semibold" for="assessReqFace">必驗人臉 (<code>require_face_verify</code>)</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="assessReqVoice" checked>
                        <label class="form-check-label small fw-semibold" for="assessReqVoice">必驗聲紋 (<code>require_voice_verify</code>)</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="assessEnforceEnrolled" checked>
                        <label class="form-check-label small fw-semibold" for="assessEnforceEnrolled">檢查必須先完成建檔 (<code>require_biometrics_enrolled</code>)</label>
                    </div>
                </div>
            </div>

            <div class="mt-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                <button type="button" class="btn btn-argus px-4" onclick="ArgusSandbox.createAssessment()">
                    <i class="bi bi-plus-circle me-1"></i>建立新測評並產生測評代號
                </button>
                <div id="assessSerialPill" class="fw-semibold small text-success"></div>
            </div>
            <pre class="json-console mt-3 mb-0" id="assessResponseBox">等待執行步驟二...</pre>
        </div>

        {{-- STEP 3: ENTER ASSESSMENT & VERIFY BIOMETRICS --}}
        <div class="la-card p-4">
            <div class="d-flex align-items-center gap-2 mb-3">
                <span class="step-badge">3</span>
                <div>
                    <h3 class="h5 fw-bold mb-0">步驟三：輸入測評代號 &rarr; 內／外部驗證 &rarr; 考前人臉與聲紋確認進入測評</h3>
                    <div class="text-muted small">端點：<code>POST /api/v1/proctor/verify-serial</code> &rarr; <code>POST /api/v1/proctor/verify-biometrics</code></div>
                </div>
            </div>

            <div class="row g-3 align-items-end mb-3">
                <div class="col-md-5">
                    <label class="form-label small fw-semibold">輸入測評代號 (<code>serial_code</code>)</label>
                    <input type="text" id="verifySerialInput" class="form-control" placeholder="由步驟二自動帶入或手動輸入">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">測評平台 (<code>platform_slug</code>)</label>
                    <input type="text" id="verifyPlatformSlug" class="form-control" value="noesis">
                </div>
                <div class="col-md-4">
                    <button type="button" class="btn btn-argus w-100" onclick="ArgusSandbox.verifySerial()">
                        <i class="bi bi-shield-check me-1"></i>3A. 驗證測評代號（內／外部）
                    </button>
                </div>
            </div>
            <pre class="json-console mb-3" id="verifySerialBox">等待執行 3A 驗證測評代號...</pre>

            <div class="border rounded-3 p-3 bg-light-subtle">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                    <div>
                        <span class="fw-bold"><i class="bi bi-person-check me-1 text-primary"></i>3B. 考前人臉與聲紋確認閘門（通過後才解鎖 <code>exam_url</code>）</span>
                        <div class="small text-muted">請即時拍攝/錄製考生當前人臉與聲音，或點選按鈕快速沿用/模擬不同人臉聲音進行比對測試。</div>
                    </div>
                    <span class="badge bg-warning-subtle text-warning" id="verifyGateBadge">尚未進行 3A</span>
                </div>

                <div class="row g-4">
                    <div class="col-12 col-lg-6">
                        <div class="media-preview-box mb-2">
                            <video id="verifyVideo" autoplay playsinline muted class="d-none"></video>
                            <canvas id="verifyFaceCanvas" width="320" height="240" class="d-none"></canvas>
                            <img id="verifyFacePreviewImg" alt="Verify Face" class="d-none">
                            <span id="verifyFacePlaceholder" class="small text-center px-2">尚未擷取考前即時人臉</span>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-sm btn-primary" onclick="ArgusSandbox.startCamera('verify')">開啟鏡頭</button>
                            <button type="button" class="btn btn-sm btn-success" onclick="ArgusSandbox.captureFace('verify')">拍攝即時人臉</button>
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="ArgusSandbox.reuseEnrollFace()">沿用步驟 1 人臉（同人應通過）</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="ArgusSandbox.generateSyntheticFace('verify', false, true)">模擬不同人臉（應拒絕）</button>
                        </div>
                    </div>
                    <div class="col-12 col-lg-6">
                        <div class="mb-2">
                            <div class="d-flex justify-content-between small text-muted mb-1">
                                <span>考前即時麥克風音量</span>
                                <span id="verifyVoiceTimer">0.0 s</span>
                            </div>
                            <div class="vu-track"><div class="vu-fill" id="verifyVuBar"></div></div>
                        </div>
                        <div class="alert alert-info py-2 small">請本人重新朗讀 5–10 秒，最長 30 秒；須含至少 2 秒有效人聲。舊版聲紋需重新建檔。沿用錄音只能測試流程，不能證明防重播能力。</div>
                        <audio id="verifyAudioPreview" controls class="w-100 mb-2" style="height: 38px;"></audio>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-danger" id="verifyRecStartBtn" onclick="ArgusSandbox.startRecording('verify')">開始錄製驗證語音</button>
                            <button type="button" class="btn btn-sm btn-dark" id="verifyRecStopBtn" disabled onclick="ArgusSandbox.stopRecording('verify')">停止錄音</button>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="ArgusSandbox.reuseEnrollVoice()">沿用建檔錄音（僅測試重播）</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="ArgusSandbox.generateSyntheticVoice('verify', false, 680)">產生 680Hz 純音（非人聲，應拒絕）</button>
                        </div>
                    </div>
                </div>

                <div class="mt-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <button type="button" class="btn btn-success px-4 fw-semibold" onclick="ArgusSandbox.verifyBiometrics()">
                        <i class="bi bi-unlock me-1"></i>3B. 送出考前人臉與聲紋確認並進入測評
                    </button>
                    <div id="unlockedExamBox"></div>
                </div>
                <pre class="json-console mt-3 mb-0" id="verifyBioBox">等待執行 3B 考前生物辨識確認...</pre>
            </div>
        </div>
    </div>

    {{-- EXTERNAL API DOCUMENTATION --}}
    <div id="docs-section" class="la-card p-4 mb-4">
        <h2 class="h4 fw-bold mb-3"><i class="bi bi-book me-2 text-primary"></i>外部系統串接規格文件 (External Integration Guide)</h2>

        <ul class="nav nav-pills mb-3" role="tablist">
            <li class="nav-item"><button class="nav-link active" data-bs-toggle="pill" data-bs-target="#tabFlow" type="button">1. 流程與雙重編碼</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tabEndpoints" type="button">2. API 端點規格</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tabWebhook" type="button">3. 往外部驗證 Webhook 驗簽</button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tabErrors" type="button">4. 錯誤碼對照表</button></li>
        </ul>

        <div class="tab-content">
            <div class="tab-pane fade show active" id="tabFlow">
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="border rounded-3 p-3 h-100">
                            <h4 class="h6 fw-bold text-primary">雙重使用者識別編碼規範</h4>
                            <ul class="small mb-0 ps-3">
                                <li class="mb-2"><code>external_user_id</code>：由外部合作系統傳入之唯一使用者代碼（如員工編號、學號、系統 UUID）。</li>
                                <li class="mb-2"><code>internal_user_code</code>：Argus 內部自動產生並永久綁定之唯一定義碼（格式 <code>USR-YYYYMMDD-XXXXXX</code>），供內部儲存人臉向量、聲紋模型與稽核紀錄，避免在桌面端與監考紀錄外洩外部敏感識別資訊。</li>
                                <li>任何建檔結果（無論人臉／聲紋<strong>成功或失敗</strong>）皆寫入 <code>biometric_enrollment_logs</code>，若之前已有有效特徵，新的失敗嘗試不會覆蓋舊有已生效特徵。</li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="border rounded-3 p-3 h-100">
                            <h4 class="h6 fw-bold text-primary">進入測評三種驗證模式 (<code>verification_mode</code>)</h4>
                            <ul class="small mb-0 ps-3">
                                <li class="mb-2"><code>internal</code>：完全由 Argus 資料庫驗證序號與比對受測者人臉／聲紋。</li>
                                <li class="mb-2"><code>external</code>：輸入測評代號或考前驗證時，Argus 帶 HMAC-SHA256 簽章向外部 <code>external_verify_url</code> 發送即時驗證確認。</li>
                                <li><code>hybrid</code>：先完成 Argus 內部序號與人臉／聲紋比對，同時呼叫外部 <code>external_verify_url</code> 核可後才正式核發 <code>exam_url</code> 進入測評。</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="tab-pane fade" id="tabEndpoints">
                <div class="table-responsive mb-3">
                    <table class="table table-sm table-bordered align-middle small">
                        <thead class="table-light">
                            <tr>
                                <th>端點</th>
                                <th>認證方式</th>
                                <th>主要用途</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><code>POST /api/v1/external/biometrics/enroll</code></td>
                                <td><code>X-Argus-Api-Key</code></td>
                                <td>傳入 <code>external_user_id</code>、<code>face_image</code>、<code>voice_audio</code> 產生人臉特徵與聲紋並記錄成敗，回傳 <code>internal_user_code</code>。</td>
                            </tr>
                            <tr>
                                <td><code>GET /api/v1/external/users/{external_user_id}/biometrics</code></td>
                                <td><code>X-Argus-Api-Key</code></td>
                                <td>查詢外部使用者的 <code>internal_user_code</code>、人臉／聲紋就緒狀態與歷次成敗紀錄。</td>
                            </tr>
                            <tr>
                                <td><code>POST /api/v1/external/assessments</code></td>
                                <td><code>X-Argus-Api-Key</code></td>
                                <td>建立新測評並綁定人臉／聲紋要求、<code>verification_mode</code> 與 <code>external_verify_url</code>，回傳 <code>serial_code</code>。</td>
                            </tr>
                            <tr>
                                <td><code>GET /api/v1/external/assessments/{serial_code}</code></td>
                                <td><code>X-Argus-Api-Key</code></td>
                                <td>查詢指定測評的設定、雙重編碼與考前／考中生物特徵驗證歷史紀錄。</td>
                            </tr>
                            <tr>
                                <td><code>POST /api/v1/external/platforms</code></td>
                                <td><code>X-Argus-Api-Key</code></td>
                                <td>外部建立或更新測評平台定義並自動封裝桌面端執行檔 Bundle。</td>
                            </tr>
                            <tr>
                                <td><code>POST /api/v1/proctor/verify-serial</code></td>
                                <td>Public (桌面端呼叫)</td>
                                <td>輸入 <code>serial_code</code> 執行內／外部資格驗證；若需人臉或聲紋驗證，回傳 <code>status="pending_biometrics"</code> 且暫扣 <code>exam_url=null</code>。</td>
                            </tr>
                            <tr>
                                <td><code>POST /api/v1/proctor/verify-biometrics</code></td>
                                <td><code>Bearer &lt;session_token&gt;</code></td>
                                <td>上傳即時人臉照與朗讀 WAV 音檔比對；通過後將 Session 升級為 <code>active</code> 並回傳正式 <code>exam_url</code>。</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <h5 class="h6 fw-bold">cURL 串接範例</h5>
                <pre class="code-doc-block mb-0">curl -X POST "{{ url('/api/v1/external/biometrics/enroll') }}" \
  -H "X-Argus-Api-Key: YOUR_EXTERNAL_API_KEY" \
  -F "external_user_id=EXT-CAND-2026001" \
  -F "candidate_name=王小明" \
  -F "platform_slug=noesis" \
  -F "face_image=@/path/to/face.png" \
  -F "voice_audio=@/path/to/voice.wav"</pre>
            </div>

            <div class="tab-pane fade" id="tabWebhook">
                <p class="small text-muted mb-2">當測評之 <code>verification_mode</code> 為 <code>external</code> 或 <code>hybrid</code> 時，Argus 會對外部系統的 <code>external_verify_url</code> 發出 <code>POST</code> 請求，並在 Header 附上 <code>X-Argus-Signature</code>（以 <code>ARGUS_WEBHOOK_SECRET</code> 對 Raw JSON Body 計算之 HMAC-SHA256 Hex）。</p>
                <pre class="code-doc-block mb-2">// 外部端點收到之 Payload 範例：
{
  "event": "assessment.verify_entry",
  "serial_code": "NOESIS-20261115-ABC123",
  "external_assessment_id": "EXT-EXAM-2026-001",
  "platform_slug": "noesis",
  "external_user_id": "EXT-CAND-2026001",
  "internal_user_code": "USR-20261115-9F8A2B",
  "timestamp": "2026-11-15T23:30:00+08:00"
}

// 外部端點請回傳 HTTP 200 JSON：
{
  "allowed": true,
  "message": "核准進入測評",
  "exam_url_override": null
}</pre>
            </div>

            <div class="tab-pane fade" id="tabErrors">
                <div class="table-responsive">
                    <table class="table table-sm table-bordered small mb-0">
                        <thead class="table-light">
                            <tr><th>錯誤碼 (<code>error_code</code>)</th><th>HTTP</th><th>觸發原因</th></tr>
                        </thead>
                        <tbody>
                            <tr><td><code>no_face_detected</code></td><td>422</td><td>照片過暗、無有效對比或未偵測到人臉輪廓</td></tr>
                            <tr><td><code>multiple_faces_detected</code></td><td>422</td><td>照片出現多張人臉</td></tr>
                            <tr><td><code>face_too_small</code></td><td>422</td><td>人臉解析度低於 48x48 像素</td></tr>
                            <tr><td><code>audio_too_short</code></td><td>422</td><td>錄音少於 3 秒；有效人聲至少 2 秒，建議連續朗讀 5–10 秒</td></tr>
                            <tr><td><code>silence_only</code></td><td>422</td><td>音訊無有效人聲波形</td></tr>
                            <tr><td><code>biometrics_not_ready</code></td><td>422</td><td>設定強制檢查時，該外部使用者尚未完成對應人臉/聲紋建檔</td></tr>
                            <tr><td><code>biometrics_not_enrolled</code></td><td>403</td><td>考生輸入代號時尚未有已生效的基準人臉或聲紋</td></tr>
                            <tr><td><code>face_mismatch</code> / <code>voice_mismatch</code></td><td>403</td><td>考前比對分數低於設定門檻</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    {{-- RECENT LOGS --}}
    <div id="logs-section" class="row g-4">
        <div class="col-12 col-xl-6">
            <div class="la-card p-4 h-100">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-person-lines-fill me-2 text-primary"></i>最近人臉／聲紋建檔紀錄（含失敗紀錄）</h3>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="location.reload()">重新整理</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>外部碼 / 內部碼</th>
                                <th>人臉</th>
                                <th>聲紋</th>
                                <th>時間</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($enrollmentLogs as $log)
                                <tr>
                                    <td>
                                        <div class="fw-semibold"><code>{{ $log->external_user_id }}</code></div>
                                        <div class="text-muted" style="font-size: 0.72rem;">{{ $log->internal_user_code }}</div>
                                    </td>
                                    <td>
                                        <span class="badge {{ $log->face_status === 'succeeded' ? 'bg-success-subtle text-success' : ($log->face_status === 'failed' ? 'bg-danger-subtle text-danger' : 'bg-secondary-subtle text-secondary') }}">{{ $log->face_status }}</span>
                                        @if ($log->face_error_code)
                                            <div class="text-danger" style="font-size: 0.72rem;">{{ $log->face_error_code }}</div>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="badge {{ $log->voice_status === 'succeeded' ? 'bg-success-subtle text-success' : ($log->voice_status === 'failed' ? 'bg-danger-subtle text-danger' : 'bg-secondary-subtle text-secondary') }}">{{ $log->voice_status }}</span>
                                        @if ($log->voice_error_code)
                                            <div class="text-danger" style="font-size: 0.72rem;">{{ $log->voice_error_code }}</div>
                                        @endif
                                    </td>
                                    <td class="text-muted">{{ $log->created_at?->format('m-d H:i:s') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted py-3">尚無建檔紀錄</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-6">
            <div class="la-card p-4 h-100">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h3 class="h6 fw-bold mb-0"><i class="bi bi-shield-check me-2 text-success"></i>最近考前／考中驗證紀錄</h3>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="location.reload()">重新整理</button>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>序號 / 使用者</th>
                                <th>模式</th>
                                <th>人臉 / 聲紋分數</th>
                                <th>結果</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($verificationLogs as $vlog)
                                <tr>
                                    <td>
                                        <code>{{ $vlog->serial?->serial_code ?? '-' }}</code>
                                        <div class="text-muted" style="font-size: 0.72rem;">{{ $vlog->external_user_id ?: $vlog->internal_user_code }}</div>
                                    </td>
                                    <td><span class="badge bg-info-subtle text-info">{{ $vlog->verification_mode }}</span></td>
                                    <td>
                                        <div>人臉: {{ $vlog->face_score !== null ? number_format($vlog->face_score, 3) : '-' }}</div>
                                        <div>聲紋: {{ $vlog->voice_score !== null ? number_format($vlog->voice_score, 3) : '-' }}</div>
                                    </td>
                                    <td>
                                        <span class="badge {{ $vlog->overall_passed ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger' }}">
                                            {{ $vlog->overall_passed ? 'PASS' : 'REJECT' }}
                                        </span>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted py-3">尚無驗證紀錄</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
window.ArgusSandbox = (function () {
    const baseUrl = window.location.origin;
    const state = {
        enroll: { stream: null, faceBlob: null, voiceBlob: null, audioCtx: null, audioStream: null, chunks: [], timerId: null, startedAt: 0 },
        verify: { stream: null, faceBlob: null, voiceBlob: null, audioCtx: null, audioStream: null, chunks: [], timerId: null, startedAt: 0 },
        sessionToken: null,
        sessionUuid: null
    };

    document.addEventListener('DOMContentLoaded', () => {
        const baseLbl = document.getElementById('globalBaseUrlLabel');
        if (baseLbl) baseLbl.textContent = baseUrl;
        const extUrlInput = document.getElementById('assessExternalUrl');
        if (extUrlInput && !extUrlInput.value) {
            extUrlInput.value = baseUrl + '/api/v1/external/mock-webhook/verify';
        }
    });

    function apiKey() {
        return (document.getElementById('globalApiKey')?.value || '').trim();
    }

    function setJson(id, obj) {
        const el = document.getElementById(id);
        if (el) el.textContent = typeof obj === 'string' ? obj : JSON.stringify(obj, null, 2);
    }

    function setFacePreview(scope, blob, labelText) {
        state[scope].faceBlob = blob;
        const badge = document.getElementById(scope + 'FaceBadge');
        if (badge) {
            badge.className = 'badge bg-success-subtle text-success';
            badge.textContent = labelText || ('已備妥 (' + Math.round(blob.size / 1024) + ' KB)');
        }
        const img = document.getElementById(scope + 'FacePreviewImg');
        const canvas = document.getElementById(scope + 'FaceCanvas');
        const placeholder = document.getElementById(scope + 'FacePlaceholder');
        if (canvas) canvas.classList.add('d-none');
        if (placeholder) placeholder.classList.add('d-none');
        if (img) {
            img.src = URL.createObjectURL(blob);
            img.classList.remove('d-none');
        }
    }

    function setVoicePreview(scope, blob, labelText) {
        state[scope].voiceBlob = blob;
        const badge = document.getElementById(scope + 'VoiceBadge');
        if (badge) {
            badge.className = 'badge bg-success-subtle text-success';
            badge.textContent = labelText || ('WAV 已備妥 (' + (blob.size / 1024).toFixed(1) + ' KB)');
        }
        const audio = document.getElementById(scope + 'AudioPreview');
        if (audio) {
            audio.src = URL.createObjectURL(blob);
        }
    }

    async function startCamera(scope) {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            alert('瀏覽器不支援攝影機或目前非安全來源 (HTTPS/localhost)，請使用一鍵合成測試人臉或上傳照片。');
            return;
        }
        try {
            stopCamera(scope);
            const stream = await navigator.mediaDevices.getUserMedia({ video: { width: 640, height: 480 }, audio: false });
            state[scope].stream = stream;
            const video = document.getElementById(scope + 'Video');
            const ph = document.getElementById(scope + 'VideoPlaceholder');
            if (ph) ph.classList.add('d-none');
            if (video) {
                video.srcObject = stream;
                video.classList.remove('d-none');
            }
        } catch (err) {
            alert('無法開啟攝影機：' + err.message + '\n（若於無攝影機環境，可點擊「一鍵合成清晰測試人臉」）');
        }
    }

    function stopCamera(scope) {
        const s = state[scope].stream;
        if (s) {
            s.getTracks().forEach(t => t.stop());
            state[scope].stream = null;
        }
        const video = document.getElementById(scope + 'Video');
        if (video) {
            video.srcObject = null;
            video.classList.add('d-none');
        }
        const ph = document.getElementById(scope + 'VideoPlaceholder');
        if (ph) ph.classList.remove('d-none');
    }

    function captureFace(scope) {
        const video = document.getElementById(scope + 'Video');
        if (!video || !state[scope].stream) {
            alert('請先點選「開啟攝影機」，或直接使用「一鍵合成清晰測試人臉」。');
            return;
        }
        const canvas = document.getElementById(scope + 'FaceCanvas');
        const ctx = canvas.getContext('2d');
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
        canvas.toBlob(blob => {
            if (blob) setFacePreview(scope, blob, '已拍攝即時人臉');
        }, 'image/png');
    }

    function generateSyntheticFace(scope, darkFailure = false, differentPerson = false) {
        const canvas = document.getElementById(scope + 'FaceCanvas');
        const ctx = canvas.getContext('2d');
        const w = canvas.width, h = canvas.height;
        if (darkFailure) {
            ctx.fillStyle = '#000000';
            ctx.fillRect(0, 0, w, h);
        } else if (differentPerson) {
            ctx.fillStyle = '#1e293b';
            ctx.fillRect(0, 0, w, h);
            ctx.fillStyle = '#cbd5e1';
            ctx.fillRect(70, 30, 180, 190);
            ctx.fillStyle = '#0f172a';
            ctx.fillRect(95, 80, 45, 22);
            ctx.fillRect(180, 80, 45, 22);
            ctx.fillStyle = '#b91c1c';
            ctx.fillRect(120, 165, 80, 18);
        } else {
            const grad = ctx.createLinearGradient(0, 0, 0, h);
            grad.addColorStop(0, '#e2e8f0');
            grad.addColorStop(1, '#94a3b8');
            ctx.fillStyle = grad;
            ctx.fillRect(0, 0, w, h);

            ctx.fillStyle = '#f1c27d';
            ctx.beginPath();
            ctx.ellipse(w / 2, h / 2, 74, 96, 0, 0, Math.PI * 2);
            ctx.fill();

            ctx.fillStyle = '#1f2937';
            ctx.beginPath();
            ctx.ellipse(w / 2, h / 2 - 68, 76, 36, 0, Math.PI, Math.PI * 2);
            ctx.fill();

            ctx.fillStyle = '#111827';
            ctx.beginPath();
            ctx.arc(w / 2 - 28, h / 2 - 14, 8, 0, Math.PI * 2);
            ctx.arc(w / 2 + 28, h / 2 - 14, 8, 0, Math.PI * 2);
            ctx.fill();

            ctx.strokeStyle = '#9a3412';
            ctx.lineWidth = 4;
            ctx.beginPath();
            ctx.arc(w / 2, h / 2 + 28, 22, 0.1 * Math.PI, 0.9 * Math.PI);
            ctx.stroke();
        }
        canvas.toBlob(blob => {
            if (blob) {
                setFacePreview(
                    scope,
                    blob,
                    darkFailure ? '黑畫面測試照 (應失敗)' : (differentPerson ? '不同人臉測試照' : '合成清晰人臉')
                );
            }
        }, 'image/png');
    }

    function loadFaceFile(scope, input) {
        const file = input.files?.[0];
        if (file) setFacePreview(scope, file, '已選取檔案: ' + file.name);
    }

    function encodeWav16kMono(floatSamples, inputSampleRate) {
        const targetRate = inputSampleRate < 16000 ? inputSampleRate : 16000;
        let samples = floatSamples;
        if (inputSampleRate > targetRate) {
            const ratio = inputSampleRate / targetRate;
            const outLen = Math.floor(floatSamples.length / ratio);
            const resampled = new Float32Array(outLen);
            for (let i = 0; i < outLen; i++) {
                resampled[i] = floatSamples[Math.floor(i * ratio)] || 0;
            }
            samples = resampled;
        }
        const buffer = new ArrayBuffer(44 + samples.length * 2);
        const view = new DataView(buffer);
        const writeStr = (off, s) => { for (let i = 0; i < s.length; i++) view.setUint8(off + i, s.charCodeAt(i)); };
        writeStr(0, 'RIFF');
        view.setUint32(4, 36 + samples.length * 2, true);
        writeStr(8, 'WAVE');
        writeStr(12, 'fmt ');
        view.setUint32(16, 16, true);
        view.setUint16(20, 1, true);
        view.setUint16(22, 1, true);
        view.setUint32(24, targetRate, true);
        view.setUint32(28, targetRate * 2, true);
        view.setUint16(32, 2, true);
        view.setUint16(34, 16, true);
        writeStr(36, 'data');
        view.setUint32(40, samples.length * 2, true);
        let offset = 44;
        for (let i = 0; i < samples.length; i++) {
            const clamped = Math.max(-1, Math.min(1, samples[i]));
            view.setInt16(offset, clamped < 0 ? clamped * 0x8000 : clamped * 0x7FFF, true);
            offset += 2;
        }
        return new Blob([view], { type: 'audio/wav' });
    }

    async function startRecording(scope) {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            alert('瀏覽器不支援麥克風錄音，請換用支援麥克風的瀏覽器，或上傳本人錄音；純音不能通過聲紋驗證。');
            return;
        }
        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: true, video: false });
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            const ctx = new AudioCtx();
            const source = ctx.createMediaStreamSource(stream);
            const processor = ctx.createScriptProcessor(4096, 1, 1);

            state[scope].audioStream = stream;
            state[scope].audioCtx = ctx;
            state[scope].processor = processor;
            state[scope].chunks = [];
            state[scope].startedAt = performance.now();

            processor.onaudioprocess = (e) => {
                const input = e.inputBuffer.getChannelData(0);
                state[scope].chunks.push(new Float32Array(input));
                let sum = 0;
                for (let i = 0; i < input.length; i++) sum += input[i] * input[i];
                const rms = Math.sqrt(sum / input.length);
                const vu = document.getElementById(scope + 'VuBar');
                if (vu) vu.style.width = Math.min(100, Math.round(rms * 350)) + '%';
            };

            source.connect(processor);
            processor.connect(ctx.destination);

            document.getElementById(scope + 'RecStartBtn').disabled = true;
            document.getElementById(scope + 'RecStopBtn').disabled = false;

            state[scope].timerId = setInterval(() => {
                const sec = ((performance.now() - state[scope].startedAt) / 1000).toFixed(1);
                const lbl = document.getElementById(scope + 'VoiceTimer');
                if (lbl) lbl.textContent = sec + ' s';
            }, 100);
        } catch (err) {
            alert('無法開啟麥克風：' + err.message + '\n（可上傳本人錄音；合成純音僅用於拒絕測試）');
        }
    }

    function stopRecording(scope) {
        const s = state[scope];
        if (s.timerId) { clearInterval(s.timerId); s.timerId = null; }
        if (s.processor) { try { s.processor.disconnect(); } catch (_) {} }
        if (s.audioStream) { s.audioStream.getTracks().forEach(t => t.stop()); }
        const sampleRate = s.audioCtx ? s.audioCtx.sampleRate : 16000;
        if (s.audioCtx) { try { s.audioCtx.close(); } catch (_) {} }

        document.getElementById(scope + 'RecStartBtn').disabled = false;
        document.getElementById(scope + 'RecStopBtn').disabled = true;
        const vu = document.getElementById(scope + 'VuBar');
        if (vu) vu.style.width = '0%';

        const totalLen = s.chunks.reduce((acc, c) => acc + c.length, 0);
        const merged = new Float32Array(totalLen);
        let off = 0;
        for (const chunk of s.chunks) {
            merged.set(chunk, off);
            off += chunk.length;
        }
        const wavBlob = encodeWav16kMono(merged, sampleRate);
        setVoicePreview(scope, wavBlob, '已錄製 WAV (' + (wavBlob.size / 1024).toFixed(1) + ' KB)');
    }

    function generateSyntheticVoice(scope, silenceFailure = false, baseFreq = 145) {
        const sr = 16000;
        const durationSec = silenceFailure ? 0.25 : 2.0;
        const count = Math.floor(sr * durationSec);
        const samples = new Float32Array(count);
        if (!silenceFailure) {
            for (let i = 0; i < count; i++) {
                const t = i / sr;
                const env = 0.45 * (0.6 + 0.4 * Math.sin(2 * Math.PI * 2.5 * t));
                samples[i] = env * (
                    0.55 * Math.sin(2 * Math.PI * baseFreq * t) +
                    0.28 * Math.sin(2 * Math.PI * (baseFreq * 2) * t) +
                    0.17 * Math.sin(2 * Math.PI * (baseFreq * 3.1) * t)
                );
            }
        }
        const wavBlob = encodeWav16kMono(samples, sr);
        const lbl = document.getElementById(scope + 'VoiceTimer');
        if (lbl) lbl.textContent = durationSec.toFixed(1) + ' s';
        setVoicePreview(
            scope,
            wavBlob,
            silenceFailure ? '靜音過短測試音檔 (應失敗)' : `合成純音 ${baseFreq}Hz（非人聲，應拒絕）`
        );
    }

    function loadVoiceFile(scope, input) {
        const file = input.files?.[0];
        if (file) setVoicePreview(scope, file, '已選取音檔: ' + file.name);
    }

    async function submitEnroll() {
        const extUserId = document.getElementById('enrollExtUserId').value.trim();
        if (!extUserId) { alert('請填寫 external_user_id'); return; }
        if (!state.enroll.faceBlob && !state.enroll.voiceBlob) {
            alert('請先拍攝／合成人臉照片，或錄製／合成語音！');
            return;
        }
        const fd = new FormData();
        fd.append('external_user_id', extUserId);
        fd.append('candidate_name', document.getElementById('enrollCandidateName').value.trim());
        fd.append('platform_slug', document.getElementById('enrollPlatformSlug').value);
        if (state.enroll.faceBlob) fd.append('face_image', state.enroll.faceBlob, 'face.png');
        if (state.enroll.voiceBlob) fd.append('voice_audio', state.enroll.voiceBlob, 'voice.wav');

        const res = await fetch(baseUrl + '/api/v1/external/biometrics/enroll', {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Argus-Api-Key': apiKey() },
            body: fd
        });
        const data = await res.json();
        setJson('enrollResponseBox', { http_status: res.status, body: data });

        if (data?.user?.internal_user_code) {
            document.getElementById('enrollInternalCodePill').innerHTML =
                `內部自動編碼：<code>${data.user.internal_user_code}</code> &harr; 外部識別碼：<code>${data.user.external_user_id}</code>`;
            document.getElementById('assessExtUserId').value = data.user.external_user_id;
        }
    }

    async function queryUserProfile() {
        const extUserId = document.getElementById('enrollExtUserId').value.trim();
        if (!extUserId) return;
        const res = await fetch(baseUrl + '/api/v1/external/users/' + encodeURIComponent(extUserId) + '/biometrics', {
            headers: { 'Accept': 'application/json', 'X-Argus-Api-Key': apiKey() }
        });
        const data = await res.json();
        setJson('enrollResponseBox', { http_status: res.status, body: data });
    }

    async function createAssessment() {
        const payload = {
            platform_slug: document.getElementById('assessPlatformSlug').value,
            external_user_id: document.getElementById('assessExtUserId').value.trim(),
            external_assessment_id: document.getElementById('assessExtId').value.trim(),
            verification_mode: document.getElementById('assessVerifyMode').value,
            external_verify_url: document.getElementById('assessExternalUrl').value.trim(),
            require_face_verify: document.getElementById('assessReqFace').checked,
            require_voice_verify: document.getElementById('assessReqVoice').checked,
            require_biometrics_enrolled: document.getElementById('assessEnforceEnrolled').checked
        };
        const res = await fetch(baseUrl + '/api/v1/external/assessments', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-Argus-Api-Key': apiKey()
            },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        setJson('assessResponseBox', { http_status: res.status, body: data });
        if (data?.assessment?.serial_code) {
            document.getElementById('assessSerialPill').innerHTML =
                `已開立測評代號：<code>${data.assessment.serial_code}</code>`;
            document.getElementById('verifySerialInput').value = data.assessment.serial_code;
            document.getElementById('verifyPlatformSlug').value = data.assessment.platform_slug;
        }
    }

    async function verifySerial() {
        const serialCode = document.getElementById('verifySerialInput').value.trim();
        const slug = document.getElementById('verifyPlatformSlug').value.trim();
        if (!serialCode) { alert('請輸入 serial_code'); return; }
        state.sessionToken = null;
        state.sessionUuid = null;
        document.getElementById('unlockedExamBox').innerHTML = '';

        const res = await fetch(baseUrl + '/api/v1/proctor/verify-serial', {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({
                serial_code: serialCode,
                platform_slug: slug,
                client_version: '1.2.0',
                bundle_version: 1,
                os_platform: 'win-x64'
            })
        });
        const data = await res.json();
        setJson('verifySerialBox', { http_status: res.status, body: data });

        const gateBadge = document.getElementById('verifyGateBadge');
        if (res.ok && data.token) {
            state.sessionToken = data.token;
            state.sessionUuid = data.session_uuid;
            if (data.biometric_gate_required) {
                gateBadge.className = 'badge bg-warning text-dark';
                gateBadge.textContent = 'pending_biometrics：請完成考前人臉與聲紋確認';
            } else {
                gateBadge.className = 'badge bg-success';
                gateBadge.textContent = 'active：免考前生物確認，已直接放行';
            }
        } else {
            gateBadge.className = 'badge bg-danger';
            gateBadge.textContent = '驗證拒絕 (' + (data.error || res.status) + ')';
        }
    }

    function reuseEnrollFace() {
        if (!state.enroll.faceBlob) { alert('步驟一尚未建立人臉照片'); return; }
        setFacePreview('verify', state.enroll.faceBlob, '已沿用步驟一人臉');
    }

    function reuseEnrollVoice() {
        if (!state.enroll.voiceBlob) { alert('步驟一尚未建立語音錄音'); return; }
        setVoicePreview('verify', state.enroll.voiceBlob, '已沿用步驟一語音');
    }

    async function verifyBiometrics() {
        if (!state.sessionToken) {
            alert('請先執行 3A 驗證測評代號以取得 Session Bearer Token。');
            return;
        }
        const fd = new FormData();
        fd.append('stage', 'entry');
        if (state.verify.faceBlob) fd.append('face_image', state.verify.faceBlob, 'verify_face.png');
        if (state.verify.voiceBlob) fd.append('voice_audio', state.verify.voiceBlob, 'verify_voice.wav');

        const res = await fetch(baseUrl + '/api/v1/proctor/verify-biometrics', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Authorization': 'Bearer ' + state.sessionToken
            },
            body: fd
        });
        const data = await res.json();
        setJson('verifyBioBox', { http_status: res.status, body: data });

        const box = document.getElementById('unlockedExamBox');
        if (res.ok && data.verified && data.exam_url) {
            box.innerHTML = `<a href="${data.exam_url}" target="_blank" class="btn btn-sm btn-primary"><i class="bi bi-box-arrow-up-right me-1"></i>驗證通過！已解鎖測評網址：${data.exam_url}</a>`;
            document.getElementById('verifyGateBadge').className = 'badge bg-success';
            document.getElementById('verifyGateBadge').textContent = 'active：人臉與聲紋驗證通過';
        } else {
            box.innerHTML = `<span class="badge bg-danger-subtle text-danger px-3 py-2">${data.message || '驗證失敗，無法進入測評'}</span>`;
        }
    }

    return {
        startCamera, stopCamera, captureFace, generateSyntheticFace, loadFaceFile,
        startRecording, stopRecording, generateSyntheticVoice, loadVoiceFile,
        submitEnroll, queryUserProfile, createAssessment, verifySerial,
        reuseEnrollFace, reuseEnrollVoice, verifyBiometrics
    };
})();
</script>
@endpush
