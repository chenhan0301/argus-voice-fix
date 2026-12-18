<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class VoiceEmbeddingService
{
    public const MODEL_ID = 'campplus-zh-en-16k:53cab20ba8f2eb2f6e2d89ecc18e88ef3222169b61b4419cbc13666744a4574b';
    public const DIMENSIONS = 192;

    /** Legacy acoustic and byte vectors are never eligible for identity checks. */
    public static function validTemplate(?array $template): bool
    {
        if (($template['schema'] ?? null) !== 2 || ($template['model_id'] ?? null) !== self::MODEL_ID) {
            return false;
        }
        $vector = $template['embedding'] ?? null;
        if (! is_array($vector) || ! array_is_list($vector) || count($vector) !== self::DIMENSIONS) {
            return false;
        }
        $norm = 0.0;
        foreach ($vector as $value) {
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
                return false;
            }
            $norm += $value * $value;
        }

        return $norm >= 0.99 && $norm <= 1.01;
    }

    /** Extract a real, pinned-model embedding; all failures remain failures. */
    public function extract(string $rawBytes): array
    {
        $fail = fn (string $code): array => [
            'ok' => false, 'error_code' => $code,
            'message' => $this->errorMessage($code),
            'sha256' => hash('sha256', $rawBytes), 'duration_sec' => 0.0,
        ];
        if (strlen($rawBytes) < 256 || strlen($rawBytes) > 8 * 1024 * 1024) {
            return $fail('invalid_audio_format');
        }
        $url = (string) config('argus.voice_service_url', '');
        $token = (string) config('argus.voice_service_token', '');
        $threshold = config('argus.voice_threshold', 0.75);
        if ($url === '' || strlen($token) < 32 || ! is_numeric($threshold)
            || ! is_finite((float) $threshold) || (float) $threshold < 0.5 || (float) $threshold > 1.0) {
            return $fail('voice_service_unavailable');
        }
        try {
            $response = Http::withToken($token)->acceptJson()->withoutRedirecting()
                ->connectTimeout(3)->timeout(15)->withBody($rawBytes, 'application/octet-stream')
                ->post(rtrim($url, '/') . '/embedding');
            if ($response->status() === 422) {
                $code = $response->json('error_code');
                $allowed = ['invalid_audio_format', 'audio_too_short', 'audio_too_long',
                    'silence_only', 'audio_clipped', 'insufficient_speech'];

                return $fail(in_array($code, $allowed, true) ? $code : 'invalid_audio_format');
            }
            if (! $response->successful()) {
                return $fail('voice_service_unavailable');
            }
            $data = $response->json();
            $duration = $data['duration_sec'] ?? null;
            $total = $data['total_duration_sec'] ?? null;
            if (! is_array($data) || ($data['ok'] ?? null) !== true || ! self::validTemplate($data)
                || ! is_numeric($duration) || ! is_finite((float) $duration) || $duration < 2 || $duration > 30
                || ! is_numeric($total) || ! is_finite((float) $total) || $total < 3 || $total > 30 || $duration > $total + 0.1) {
                return $fail('voice_model_response_invalid');
            }

            return [
                'ok' => true,
                'vector' => ['schema' => 2, 'model_id' => self::MODEL_ID, 'embedding' => $data['embedding']],
                'sha256' => hash('sha256', $rawBytes), 'duration_sec' => (float) $duration,
                'total_duration_sec' => (float) $total, 'base_score' => null,
                'threshold' => (float) $threshold, 'message' => '聲紋模型已建立。',
            ];
        } catch (Throwable) {
            return $fail('voice_service_unavailable');
        }
    }

    private function errorMessage(string $code): string
    {
        return match ($code) {
            'audio_too_short', 'insufficient_speech' => '有效人聲不足，請在安靜環境連續朗讀至少 5 秒後重試。',
            'audio_too_long' => '錄音超過 30 秒，請縮短後重試。',
            'silence_only' => '未偵測到足夠人聲，請確認麥克風及音量。',
            'audio_clipped' => '錄音破音，請調低麥克風音量或稍微遠離麥克風。',
            'invalid_audio_format' => '音訊格式無效或檔案毀損，請重新錄製。',
            default => '聲紋服務目前無法完成驗證，請稍後重試；本次未通過。',
        };
    }
}
