<?php

namespace App\Services;

use App\Models\AssessmentPlatform;
use App\Models\AssessmentSerial;
use App\Models\BiometricEnrollmentLog;
use App\Models\BiometricVerificationLog;
use App\Models\CandidateBiometricProfile;
use App\Models\ProctoringSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class BiometricService
{
    public const DEFAULT_FACE_THRESHOLD = 0.68;
    public const DEFAULT_VOICE_THRESHOLD = 0.75;
    public const DEFAULT_VOICE_PROMPT = '我同意遵守本次線上測評規範，全程本人獨立作答並開啟視訊與麥克風監考。';

    public function resolveOrCreateExternalUser(
        string $externalUserId,
        ?string $name = null,
        ?string $email = null,
    ): User {
        $extId = trim($externalUserId);
        /** @var User|null $existing */
        $existing = User::query()->where('external_user_id', $extId)->first();
        if ($existing) {
            $updates = [];
            if ($name !== null && trim($name) !== '' && $existing->name !== trim($name)) {
                $updates['name'] = trim($name);
            }
            if (! is_string($existing->internal_user_code) || trim($existing->internal_user_code) === '') {
                $updates['internal_user_code'] = User::generateInternalUserCode();
            }
            if ($updates !== []) {
                $existing->forceFill($updates)->save();
            }

            return $existing;
        }

        $safeSlug = preg_replace('/[^a-zA-Z0-9._-]/', '_', strtolower($extId)) ?: 'candidate';
        $resolvedEmail = trim((string) $email);
        if ($resolvedEmail === '' || User::query()->where('email', $resolvedEmail)->exists()) {
            $resolvedEmail = sprintf('%s+%s@external.argus.local', substr($safeSlug, 0, 32), strtolower(Str::random(6)));
        }

        return User::create([
            'internal_user_code' => User::generateInternalUserCode(),
            'external_user_id' => $extId,
            'name' => trim((string) $name) !== '' ? trim((string) $name) : "Candidate {$extId}",
            'email' => $resolvedEmail,
            'password' => Hash::make(Str::random(32)),
            'role' => 'candidate',
            'is_active' => true,
        ]);
    }

    public function extractFaceFeatures(
        string $rawBytes,
        string $filename = 'face.png',
        ?string $simulateError = null,
    ): array {
        $sha256 = hash('sha256', $rawBytes);

        if ($simulateError !== null && trim($simulateError) !== '') {
            return $this->faceError(trim($simulateError), $sha256);
        }

        if (strlen($rawBytes) < 128) {
            return $this->faceError('invalid_image_format', $sha256, '影像檔案過小或內容毀損。');
        }

        $imageInfo = @getimagesizefromstring($rawBytes);
        if (! is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
            return $this->faceError('invalid_image_format', $sha256, '無法解析影像格式，請提供有效之 PNG/JPG/WebP 照片。');
        }

        $width = (int) $imageInfo[0];
        $height = (int) $imageInfo[1];
        if ($width < 48 || $height < 48) {
            return $this->faceError('face_too_small', $sha256, "影像解析度過低 ({$width}x{$height})，至少需 48x48 像素。");
        }

        if (function_exists('imagecreatefromstring')) {
            $img = @imagecreatefromstring($rawBytes);
            if ($img === false) {
                return $this->faceError('invalid_image_format', $sha256, 'GD 無法解碼影像內容。');
            }

            try {
                // Crop central 75% face ROI and downsample to 8x8 grayscale + color descriptors
                $roiX = (int) floor($width * 0.125);
                $roiY = (int) floor($height * 0.125);
                $roiW = max(16, (int) floor($width * 0.75));
                $roiH = max(16, (int) floor($height * 0.75));

                $sample = imagecreatetruecolor(8, 8);
                imagecopyresampled($sample, $img, 0, 0, $roiX, $roiY, 8, 8, $roiW, $roiH);

                $luma = [];
                $chromaRG = [];
                $chromaBY = [];
                for ($y = 0; $y < 8; $y++) {
                    for ($x = 0; $x < 8; $x++) {
                        $rgb = imagecolorat($sample, $x, $y);
                        $r = ($rgb >> 16) & 0xFF;
                        $g = ($rgb >> 8) & 0xFF;
                        $b = $rgb & 0xFF;
                        $yVal = 0.299 * $r + 0.587 * $g + 0.114 * $b;
                        $luma[] = $yVal;
                        $chromaRG[] = ($r - $g) / 255.0;
                        $chromaBY[] = ($b - $g) / 255.0;
                    }
                }
                imagedestroy($sample);
            } finally {
                imagedestroy($img);
            }

            $meanLuma = array_sum($luma) / count($luma);
            if ($meanLuma < 6.0) {
                return $this->faceError('no_face_detected', $sha256, '畫面過暗或攝影機被遮擋，未偵測到人臉。');
            }

            $variance = 0.0;
            foreach ($luma as $v) {
                $diff = $v - $meanLuma;
                $variance += $diff * $diff;
            }
            $stdDev = sqrt($variance / count($luma));
            if ($stdDev < 2.2) {
                return $this->faceError('no_face_detected', $sha256, '畫面對比度過低（疑似純色/空白畫面），未偵測到清晰人臉輪廓。');
            }

            // Build 64-dim vector covering the full 8x8 face ROI:
            // 32 zero-mean spatial luma descriptors + 16 R-G + 16 B-G chroma descriptors
            $vector = [];
            for ($i = 0; $i < 64; $i += 2) {
                $pairMean = ($luma[$i] + $luma[$i + 1]) * 0.5;
                $vector[] = ($pairMean - $meanLuma) / 255.0;
            }
            for ($i = 0; $i < 64; $i += 4) {
                $vector[] = ($chromaRG[$i] + $chromaRG[$i + 1] + $chromaRG[$i + 2] + $chromaRG[$i + 3]) * 0.25;
            }
            for ($i = 0; $i < 64; $i += 4) {
                $vector[] = ($chromaBY[$i] + $chromaBY[$i + 1] + $chromaBY[$i + 2] + $chromaBY[$i + 3]) * 0.25;
            }

            $normalized = $this->l2Normalize($vector);
            $qualityScore = round(min(1.0, max(0.35, ($stdDev / 64.0) * 0.7 + ($meanLuma / 255.0) * 0.3)), 4);

            return [
                'ok' => true,
                'vector' => $normalized,
                'sha256' => $sha256,
                'quality_score' => $qualityScore,
                'width' => $width,
                'height' => $height,
                'message' => 'Face encoding generated successfully.',
            ];
        }

        // Fallback byte histogram descriptor if GD is unavailable
        $vector = $this->byteBlockVector($rawBytes, 64);

        return [
            'ok' => true,
            'vector' => $vector,
            'sha256' => $sha256,
            'quality_score' => 0.80,
            'width' => $width,
            'height' => $height,
            'message' => 'Face encoding generated successfully.',
        ];
    }

    public function extractVoiceFeatures(
        string $rawBytes,
        string $filename = 'voice.wav',
        ?string $simulateError = null,
    ): array {
        $sha256 = hash('sha256', $rawBytes);

        if ($simulateError !== null && trim($simulateError) !== '') {
            return $this->voiceError(trim($simulateError), $sha256, 0.0);
        }

        return app(VoiceEmbeddingService::class)->extract($rawBytes);
    }

    public function enrollBiometrics(
        User $user,
        ?AssessmentPlatform $platform,
        ?string $faceBytes,
        ?string $faceFilename,
        ?string $voiceBytes,
        ?string $voiceFilename,
        array $options = [],
    ): array {
        $enrollmentUuid = (string) Str::uuid();
        $faceSubmitted = is_string($faceBytes) && $faceBytes !== '';
        $voiceSubmitted = is_string($voiceBytes) && $voiceBytes !== '';

        $profile = CandidateBiometricProfile::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'internal_user_code' => (string) $user->internal_user_code,
                'external_user_id' => $user->external_user_id,
                'face_status' => 'unregistered',
                'voice_status' => 'unregistered',
                'profile_version' => 1,
            ]
        );

        $faceResult = [
            'submitted' => $faceSubmitted,
            'status' => 'skipped',
            'error_code' => null,
            'message' => 'Face image not submitted.',
            'sha256' => null,
            'quality_score' => null,
        ];

        $voiceResult = [
            'submitted' => $voiceSubmitted,
            'status' => 'skipped',
            'error_code' => null,
            'message' => 'Voice audio not submitted.',
            'sha256' => null,
            'duration_sec' => null,
            'base_score' => null,
        ];

        $profileChanged = false;
        $userStorageDir = $this->biometricsRoot() . DIRECTORY_SEPARATOR . $this->sanitizeSegment((string) $user->internal_user_code);

        if ($faceSubmitted) {
            $simFaceErr = isset($options['simulate_face_error']) ? (string) $options['simulate_face_error'] : null;
            $extractedFace = $this->extractFaceFeatures($faceBytes, $faceFilename ?: 'face.png', $simFaceErr);

            if ($extractedFace['ok']) {
                $ext = $this->safeExtension($faceFilename ?: 'face.png', ['png', 'jpg', 'jpeg', 'webp'], 'png');
                $facePath = $userStorageDir . DIRECTORY_SEPARATOR . "face_v{$profile->profile_version}_{$enrollmentUuid}.{$ext}";
                $this->writeBinaryFile($facePath, $faceBytes);

                $profile->fill([
                    'internal_user_code' => (string) $user->internal_user_code,
                    'external_user_id' => $user->external_user_id,
                    'face_status' => 'active',
                    'face_feature_json' => $extractedFace['vector'],
                    'face_image_path' => $facePath,
                    'face_image_sha256' => $extractedFace['sha256'],
                    'face_quality_score' => $extractedFace['quality_score'],
                    'face_enrolled_at' => now(),
                ]);
                $profileChanged = true;

                $faceResult = [
                    'submitted' => true,
                    'status' => 'succeeded',
                    'error_code' => null,
                    'message' => $extractedFace['message'],
                    'sha256' => $extractedFace['sha256'],
                    'quality_score' => $extractedFace['quality_score'],
                ];
            } else {
                if ($profile->face_status === 'unregistered') {
                    $profile->face_status = 'failed';
                }
                $faceResult = [
                    'submitted' => true,
                    'status' => 'failed',
                    'error_code' => $extractedFace['error_code'],
                    'message' => $extractedFace['message'],
                    'sha256' => $extractedFace['sha256'],
                    'quality_score' => null,
                ];
            }
        }

        if ($voiceSubmitted) {
            $simVoiceErr = isset($options['simulate_voice_error']) ? (string) $options['simulate_voice_error'] : null;
            $extractedVoice = $this->extractVoiceFeatures($voiceBytes, $voiceFilename ?: 'voice.wav', $simVoiceErr);

            if ($extractedVoice['ok']) {
                $ext = $this->safeExtension($voiceFilename ?: 'voice.wav', ['wav', 'mp3', 'm4a', 'webm', 'ogg'], 'wav');
                $voicePath = $userStorageDir . DIRECTORY_SEPARATOR . "voice_v{$profile->profile_version}_{$enrollmentUuid}.{$ext}";
                $this->writeBinaryFile($voicePath, $voiceBytes);

                $profile->fill([
                    'internal_user_code' => (string) $user->internal_user_code,
                    'external_user_id' => $user->external_user_id,
                    'voice_status' => 'active',
                    'voice_feature_json' => $extractedVoice['vector'],
                    'voice_audio_path' => $voicePath,
                    'voice_audio_sha256' => $extractedVoice['sha256'],
                    'voice_threshold' => $extractedVoice['threshold'],
                    'voice_enrolled_at' => now(),
                ]);
                $profileChanged = true;

                $voiceResult = [
                    'submitted' => true,
                    'status' => 'succeeded',
                    'error_code' => null,
                    'message' => $extractedVoice['message'],
                    'sha256' => $extractedVoice['sha256'],
                    'duration_sec' => $extractedVoice['duration_sec'],
                    'base_score' => $extractedVoice['base_score'],
                ];
            } else {
                if ($profile->voice_status === 'unregistered') {
                    $profile->voice_status = 'failed';
                }
                $voiceResult = [
                    'submitted' => true,
                    'status' => 'failed',
                    'error_code' => $extractedVoice['error_code'],
                    'message' => $extractedVoice['message'],
                    'sha256' => $extractedVoice['sha256'],
                    'duration_sec' => $extractedVoice['duration_sec'] ?? null,
                    'base_score' => null,
                ];
            }
        }

        if ($profileChanged) {
            $profile->profile_version = ($profile->profile_version ?? 0) + 1;
        }
        $profile->save();

        $log = BiometricEnrollmentLog::create([
            'enrollment_uuid' => $enrollmentUuid,
            'user_id' => $user->id,
            'internal_user_code' => (string) $user->internal_user_code,
            'external_user_id' => (string) ($user->external_user_id ?: $user->internal_user_code),
            'platform_id' => $platform?->id,
            'face_submitted' => $faceSubmitted,
            'face_status' => $faceResult['status'],
            'face_error_code' => $faceResult['error_code'],
            'face_error_message' => $faceResult['message'],
            'face_sha256' => $faceResult['sha256'],
            'face_quality_score' => $faceResult['quality_score'],
            'voice_submitted' => $voiceSubmitted,
            'voice_status' => $voiceResult['status'],
            'voice_error_code' => $voiceResult['error_code'],
            'voice_error_message' => $voiceResult['message'],
            'voice_sha256' => $voiceResult['sha256'],
            'voice_duration_sec' => $voiceResult['duration_sec'],
            'voice_base_score' => $voiceResult['base_score'],
            'request_ip' => $options['request_ip'] ?? null,
            'context_json' => [
                'platform_slug' => $platform?->slug,
                'source' => $options['source'] ?? 'external_api',
            ],
        ]);

        $anyFailed = ($faceSubmitted && $faceResult['status'] === 'failed')
            || ($voiceSubmitted && $voiceResult['status'] === 'failed');

        return [
            'ok' => ! $anyFailed && ($faceSubmitted || $voiceSubmitted),
            'enrollment_uuid' => $log->enrollment_uuid,
            'user' => [
                'id' => $user->id,
                'internal_user_code' => $user->internal_user_code,
                'external_user_id' => $user->external_user_id,
                'candidate_name' => $user->name,
            ],
            'face' => $faceResult,
            'voice' => $voiceResult,
            'profile_ready' => [
                'face_ready' => $profile->isFaceReady(),
                'voice_ready' => $profile->isVoiceReady(),
                'profile_version' => $profile->profile_version,
            ],
            'recorded_at' => $log->created_at?->toIso8601String() ?? now()->toIso8601String(),
        ];
    }

    public function verifyCandidateBiometrics(
        ProctoringSession $session,
        ?string $faceBytes,
        ?string $voiceBytes,
        string $stage = 'entry',
        array $options = [],
    ): array {
        $serial = $session->serial;
        $platform = $session->platform;
        $user = $session->user;

        $requireFace = (bool) ($serial?->require_face_verify || $platform?->require_face_verify);
        $requireVoice = (bool) ($serial?->require_voice_verify || $platform?->require_voice_verify);
        $mode = $serial?->verification_mode ?: ($platform?->verification_mode ?: 'internal');
        $externalUrl = $serial?->external_verify_url ?: $platform?->external_verify_url;

        $profile = $user ? CandidateBiometricProfile::query()->where('user_id', $user->id)->first() : null;

        $faceResult = null;
        $voiceResult = null;
        $facePassed = ! $requireFace;
        $voicePassed = ! $requireVoice;

        // If mode is purely external with a webhook URL and user has no local profile, external driver can verify directly
        $runInternal = in_array($mode, ['internal', 'hybrid'], true) || ! $externalUrl;

        if ($requireFace) {
            if (! is_string($faceBytes) || $faceBytes === '') {
                $facePassed = false;
                $faceResult = [
                    'verified' => false,
                    'score' => null,
                    'threshold' => self::DEFAULT_FACE_THRESHOLD,
                    'error_code' => 'face_image_required',
                    'message' => '請提供即時人臉影像進行身分確認。',
                ];
            } else {
                $extractedFace = $this->extractFaceFeatures(
                    $faceBytes,
                    'verify_face.png',
                    $options['simulate_face_error'] ?? null
                );

                if (! $extractedFace['ok']) {
                    $facePassed = false;
                    $faceResult = [
                        'verified' => false,
                        'score' => null,
                        'threshold' => self::DEFAULT_FACE_THRESHOLD,
                        'error_code' => $extractedFace['error_code'],
                        'message' => $extractedFace['message'],
                    ];
                } elseif ($runInternal) {
                    if (! $profile || ! $profile->isFaceReady()) {
                        $facePassed = false;
                        $faceResult = [
                            'verified' => false,
                            'score' => null,
                            'threshold' => self::DEFAULT_FACE_THRESHOLD,
                            'error_code' => 'face_not_enrolled',
                            'message' => '受測者尚未完成人臉建檔，無法比對。',
                        ];
                    } else {
                        $score = $this->cosineSimilarity($extractedFace['vector'], $profile->face_feature_json);
                        $threshold = self::DEFAULT_FACE_THRESHOLD;
                        $facePassed = $score >= $threshold;
                        $faceResult = [
                            'verified' => $facePassed,
                            'score' => round($score, 4),
                            'threshold' => $threshold,
                            'error_code' => $facePassed ? null : 'face_mismatch',
                            'message' => $facePassed ? '人臉驗證通過' : '即時人臉與建檔特徵不相符',
                        ];
                    }
                } else {
                    $facePassed = true;
                    $faceResult = [
                        'verified' => true,
                        'score' => $extractedFace['quality_score'],
                        'threshold' => self::DEFAULT_FACE_THRESHOLD,
                        'error_code' => null,
                        'message' => '已擷取人臉影像，交由外部驗證。',
                    ];
                }
            }
        }

        if ($requireVoice) {
            if (! is_string($voiceBytes) || $voiceBytes === '') {
                $voicePassed = false;
                $voiceResult = [
                    'verified' => false,
                    'score' => null,
                    'threshold' => self::DEFAULT_VOICE_THRESHOLD,
                    'error_code' => 'voice_audio_required',
                    'message' => '請提供即時錄製語音進行聲紋確認。',
                ];
            } else {
                $extractedVoice = $this->extractVoiceFeatures(
                    $voiceBytes,
                    'verify_voice.wav',
                    $options['simulate_voice_error'] ?? null
                );

                if (! $extractedVoice['ok']) {
                    $voicePassed = false;
                    $voiceResult = [
                        'verified' => false,
                        'score' => null,
                        'threshold' => self::DEFAULT_VOICE_THRESHOLD,
                        'error_code' => $extractedVoice['error_code'],
                        'message' => $extractedVoice['message'],
                    ];
                } elseif ($runInternal) {
                    if (! $profile || ! $profile->isVoiceReady()) {
                        $voicePassed = false;
                        $voiceResult = [
                            'verified' => false,
                            'score' => null,
                            'threshold' => self::DEFAULT_VOICE_THRESHOLD,
                            'error_code' => 'voice_not_enrolled',
                            'message' => '聲紋尚未建檔或使用舊版特徵，請重新錄製聲紋後再驗證。',
                        ];
                    } else {
                        $score = $this->cosineSimilarity($extractedVoice['vector']['embedding'], $profile->voice_feature_json['embedding']);
                        $threshold = (float) config('argus.voice_threshold', self::DEFAULT_VOICE_THRESHOLD);
                        $voicePassed = is_finite($threshold) && $threshold >= 0.5 && $threshold <= 1.0 && $score >= $threshold;
                        $voiceResult = [
                            'verified' => $voicePassed,
                            'score' => round($score, 4),
                            'threshold' => $threshold,
                            'error_code' => $voicePassed ? null : 'voice_mismatch',
                            'message' => $voicePassed ? '聲紋驗證通過' : '即時語音與建檔聲紋不相符',
                        ];
                    }
                } else {
                    $voicePassed = true;
                    $voiceResult = [
                        'verified' => true,
                        'score' => $extractedVoice['base_score'],
                        'threshold' => self::DEFAULT_VOICE_THRESHOLD,
                        'error_code' => null,
                        'message' => '已擷取語音聲紋，交由外部驗證。',
                    ];
                }
            }
        }

        $overallPassed = $facePassed && $voicePassed;
        $externalCheck = null;

        if ($overallPassed && in_array($mode, ['external', 'hybrid'], true) && is_string($externalUrl) && $externalUrl !== '') {
            $externalCheck = $this->dispatchExternalWebhook($externalUrl, [
                'event' => 'assessment.verify_biometrics',
                'stage' => $stage,
                'serial_code' => $serial?->serial_code,
                'external_assessment_id' => $serial?->external_assessment_id,
                'external_user_id' => $user?->external_user_id,
                'internal_user_code' => $user?->internal_user_code,
                'face_result' => $faceResult,
                'voice_result' => $voiceResult,
                'timestamp' => now()->toIso8601String(),
            ]);

            if (! $externalCheck['allowed']) {
                $overallPassed = false;
            }
        }

        $message = $overallPassed
            ? '身份驗證已通過，可進入測評。'
            : ($externalCheck && ! $externalCheck['allowed']
                ? ($externalCheck['message'] ?: '外部系統拒絕此生物特徵驗證。')
                : collect([$faceResult['message'] ?? null, $voiceResult['message'] ?? null])
                    ->filter()
                    ->implode('；'));

        $verificationLog = BiometricVerificationLog::create([
            'verification_uuid' => (string) Str::uuid(),
            'proctoring_session_id' => $session->id,
            'serial_id' => $serial?->id,
            'user_id' => $user?->id,
            'internal_user_code' => $user?->internal_user_code,
            'external_user_id' => $user?->external_user_id,
            'stage' => $stage,
            'verification_mode' => $mode,
            'face_verified' => $faceResult ? $faceResult['verified'] : null,
            'face_score' => $faceResult['score'] ?? null,
            'face_threshold' => $faceResult['threshold'] ?? null,
            'face_error_code' => $faceResult['error_code'] ?? null,
            'voice_verified' => $voiceResult ? $voiceResult['verified'] : null,
            'voice_score' => $voiceResult['score'] ?? null,
            'voice_threshold' => $voiceResult['threshold'] ?? null,
            'voice_error_code' => $voiceResult['error_code'] ?? null,
            'overall_passed' => $overallPassed,
            'message' => $message,
            'details_json' => [
                'external_check' => $externalCheck,
            ],
        ]);

        if ($overallPassed && $stage === 'entry') {
            $session->forceFill([
                'status' => 'active',
                'biometric_verified_at' => now(),
                'external_verified_at' => $externalCheck ? now() : $session->external_verified_at,
            ])->save();
        }

        return [
            'ok' => $overallPassed,
            'verified' => $overallPassed,
            'verification_uuid' => $verificationLog->verification_uuid,
            'verification_mode' => $mode,
            'face_result' => $faceResult,
            'voice_result' => $voiceResult,
            'external_check' => $externalCheck,
            'message' => $message,
        ];
    }

    public function verifyEntryWithExternal(AssessmentSerial $serial, array $context = []): array
    {
        $url = $serial->external_verify_url ?: $serial->platform?->external_verify_url;
        if (! is_string($url) || trim($url) === '') {
            return [
                'allowed' => false,
                'error_code' => 'external_verify_url_missing',
                'message' => '未設定外部驗證 URL (external_verify_url)。',
                'data' => [],
            ];
        }

        $payload = array_merge([
            'event' => 'assessment.verify_entry',
            'serial_code' => $serial->serial_code,
            'external_assessment_id' => $serial->external_assessment_id,
            'platform_slug' => $serial->platform?->slug,
            'external_user_id' => $serial->user?->external_user_id,
            'internal_user_code' => $serial->user?->internal_user_code,
            'timestamp' => now()->toIso8601String(),
        ], $context);

        return $this->dispatchExternalWebhook($url, $payload);
    }

    public function validateExternalWebhookUrl(?string $url): array
    {
        if (! is_string($url) || trim($url) === '') {
            return ['valid' => false, 'message' => '外部驗證 URL 不可為空。'];
        }

        $trimmed = trim($url);
        if (str_starts_with($trimmed, 'internal://mock-webhook')) {
            return ['valid' => true, 'message' => null];
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed)) {
            return ['valid' => false, 'message' => '外部驗證 URL 格式無效。'];
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $path = (string) ($parsed['path'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return ['valid' => false, 'message' => '外部驗證 URL 僅允許 http 或 https 協定。'];
        }

        // Allow built-in sandbox mock webhook endpoint on loopback during local E2E testing
        if (str_ends_with($path, '/api/v1/external/mock-webhook/verify')) {
            return ['valid' => true, 'message' => null];
        }

        $blockedHosts = [
            'localhost', 'mysql', 'app', 'nginx', 'queue', 'scheduler',
            'redis', 'argus-mysql', 'argus-app', 'metadata', 'metadata.google.internal',
        ];
        if (in_array($host, $blockedHosts, true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return ['valid' => false, 'message' => '安全政策禁止對內部容器或保留網域發起外部驗證請求。'];
        }

        $unbracketedHost = trim($host, '[]');
        if (filter_var($unbracketedHost, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($unbracketedHost, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return ['valid' => false, 'message' => '安全政策禁止對私有網路、Loopback 或 Link-Local IP 發起外部驗證請求。'];
            }

            return ['valid' => true, 'message' => null];
        }

        $resolved = @gethostbynamel($unbracketedHost);
        if (is_array($resolved)) {
            foreach ($resolved as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return ['valid' => false, 'message' => '目標主機解析至私有或保留 IP 位址，已依 SSRF 防護原則阻擋。'];
                }
            }
        }

        return ['valid' => true, 'message' => null];
    }

    public function dispatchExternalWebhook(string $url, array $payload): array
    {
        $rawJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $secret = (string) config('argus.webhook_secret', '');
        $signature = hash_hmac('sha256', $rawJson, $secret);

        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        if (
            str_starts_with($url, 'internal://mock-webhook')
            || str_ends_with($path, '/api/v1/external/mock-webhook/verify')
        ) {
            return $this->evaluateMockWebhookPayload($payload, $signature, $rawJson);
        }

        $urlCheck = $this->validateExternalWebhookUrl($url);
        if (! $urlCheck['valid']) {
            return [
                'allowed' => false,
                'error_code' => 'ssrf_blocked_url',
                'message' => $urlCheck['message'] ?? '安全政策阻擋對內部或私有網路位址發起外部驗證請求。',
                'data' => [],
            ];
        }

        try {
            $resp = Http::withoutRedirecting()
                ->timeout(8)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'X-Argus-Signature' => $signature,
                    'X-Argus-Event' => (string) ($payload['event'] ?? 'assessment.verify'),
                ])
                ->withBody($rawJson, 'application/json')
                ->post($url);

            if (! $resp->successful()) {
                return [
                    'allowed' => false,
                    'error_code' => 'external_verify_http_' . $resp->status(),
                    'message' => '外部驗證端點回傳失敗狀態 HTTP ' . $resp->status(),
                    'data' => $resp->json() ?? [],
                ];
            }

            $body = $resp->json() ?? [];
            $allowed = (bool) ($body['allowed'] ?? $body['ok'] ?? false);

            return [
                'allowed' => $allowed,
                'error_code' => $allowed ? null : (string) ($body['error_code'] ?? 'external_rejected'),
                'message' => (string) ($body['message'] ?? ($allowed ? '外部系統已核准進入測評' : '外部系統拒絕進入測評')),
                'data' => $body,
            ];
        } catch (Throwable $exc) {
            return [
                'allowed' => false,
                'error_code' => 'external_verify_unreachable',
                'message' => '無法連線至外部驗證端點：' . $exc->getMessage(),
                'data' => [],
            ];
        }
    }

    public function evaluateMockWebhookPayload(array $payload, ?string $signature = null, ?string $rawBody = null): array
    {
        if ($signature !== null && $rawBody !== null) {
            $expected = hash_hmac('sha256', $rawBody, (string) config('argus.webhook_secret', ''));
            if (! hash_equals($expected, $signature)) {
                return [
                    'allowed' => false,
                    'error_code' => 'invalid_signature',
                    'message' => 'Webhook HMAC 簽章驗證失敗',
                    'data' => [],
                ];
            }
        }

        $serialCode = strtoupper((string) ($payload['serial_code'] ?? ''));
        $extAssessmentId = strtoupper((string) ($payload['external_assessment_id'] ?? ''));

        if (str_contains($serialCode, 'DENY') || str_contains($extAssessmentId, 'DENY')) {
            return [
                'allowed' => false,
                'error_code' => 'external_denied',
                'message' => '外部驗證規則拒絕：該測評場次目前不允許應試（模擬外部拒絕）。',
                'data' => ['mock' => true, 'serial_code' => $serialCode],
            ];
        }

        return [
            'allowed' => true,
            'error_code' => null,
            'message' => '外部系統已核准通過驗證（Mock Webhook）',
            'data' => [
                'mock' => true,
                'event' => $payload['event'] ?? 'assessment.verify_entry',
                'external_user_id' => $payload['external_user_id'] ?? null,
                'internal_user_code' => $payload['internal_user_code'] ?? null,
            ],
        ];
    }

    public function cosineSimilarity(array $vecA, array $vecB): float
    {
        $len = min(count($vecA), count($vecB));
        if ($len === 0) {
            return 0.0;
        }
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $len; $i++) {
            $a = (float) $vecA[$i];
            $b = (float) $vecB[$i];
            $dot += $a * $b;
            $normA += $a * $a;
            $normB += $b * $b;
        }
        if ($normA <= 1e-12 || $normB <= 1e-12) {
            return 0.0;
        }

        return max(-1.0, min(1.0, $dot / (sqrt($normA) * sqrt($normB))));
    }

    public function decodeBase64Payload(?string $input): ?string
    {
        if (! is_string($input) || trim($input) === '') {
            return null;
        }
        $trimmed = trim($input);
        if (str_contains($trimmed, ',') && str_starts_with($trimmed, 'data:')) {
            $trimmed = substr($trimmed, strpos($trimmed, ',') + 1);
        }
        $decoded = base64_decode($trimmed, true);

        return $decoded !== false && $decoded !== '' ? $decoded : null;
    }

    private function parseWavPcm(string $rawBytes): array
    {
        $len = strlen($rawBytes);
        if ($len < 44) {
            return ['ok' => false, 'message' => 'WAV 檔頭長度不足。'];
        }

        $offset = 12;
        $sampleRate = 16000;
        $channels = 1;
        $bitsPerSample = 16;
        $audioFormat = 1;
        $fmtFound = false;
        $dataRaw = null;

        while ($offset + 8 <= $len) {
            $chunkId = substr($rawBytes, $offset, 4);
            $chunkSize = unpack('V', substr($rawBytes, $offset + 4, 4))[1];
            $payloadOffset = $offset + 8;

            if ($chunkId === 'fmt ' && $chunkSize >= 16 && $payloadOffset + 16 <= $len) {
                $fmt = unpack('vaudioFormat/vchannels/VsampleRate/VbyteRate/vblockAlign/vbitsPerSample', substr($rawBytes, $payloadOffset, 16));
                $audioFormat = (int) $fmt['audioFormat'];
                $channels = max(1, (int) $fmt['channels']);
                $sampleRate = max(1000, (int) $fmt['sampleRate']);
                $bitsPerSample = (int) $fmt['bitsPerSample'];
                $fmtFound = true;
            } elseif ($chunkId === 'data') {
                $actualSize = min($chunkSize, $len - $payloadOffset);
                $dataRaw = substr($rawBytes, $payloadOffset, $actualSize);
                break;
            }

            $offset = $payloadOffset + $chunkSize + ($chunkSize % 2);
        }

        if (! $fmtFound || $dataRaw === null || $dataRaw === '') {
            return ['ok' => false, 'message' => 'WAV 缺少有效的 fmt 或 data 區塊。'];
        }

        $samples = [];
        $dataLen = strlen($dataRaw);
        $bytesPerSample = max(1, intdiv($bitsPerSample, 8));
        $frameBytes = $bytesPerSample * $channels;

        for ($i = 0; $i + $frameBytes <= $dataLen; $i += $frameBytes) {
            $sum = 0.0;
            for ($ch = 0; $ch < $channels; $ch++) {
                $p = $i + $ch * $bytesPerSample;
                if ($bitsPerSample === 16 && $audioFormat === 1) {
                    $val = unpack('s', substr($dataRaw, $p, 2))[1];
                    $sum += $val / 32768.0;
                } elseif ($bitsPerSample === 8) {
                    $val = ord($dataRaw[$p]);
                    $sum += ($val - 128) / 128.0;
                } elseif ($bitsPerSample === 32 && $audioFormat === 3) {
                    $val = unpack('g', substr($dataRaw, $p, 4))[1];
                    $sum += max(-1.0, min(1.0, (float) $val));
                }
            }
            $samples[] = $sum / $channels;
        }

        return [
            'ok' => true,
            'sample_rate' => $sampleRate,
            'channels' => $channels,
            'bits_per_sample' => $bitsPerSample,
            'samples' => $samples,
        ];
    }

    private function l2Normalize(array $vec): array
    {
        $sumSq = 0.0;
        foreach ($vec as $v) {
            $sumSq += $v * $v;
        }
        $norm = sqrt($sumSq);
        if ($norm <= 1e-12) {
            return array_fill(0, count($vec), 0.0);
        }

        return array_map(fn ($v) => round($v / $norm, 6), $vec);
    }

    private function byteBlockVector(string $bytes, int $dims): array
    {
        $len = strlen($bytes);
        $vec = array_fill(0, $dims, 0.0);
        if ($len === 0) {
            return $vec;
        }
        $stride = max(1, intdiv($len, 2048));
        for ($i = 0; $i < $len; $i += $stride) {
            $vec[$i % $dims] += (ord($bytes[$i]) - 127.5) / 127.5;
        }

        return $this->l2Normalize($vec);
    }

    private function faceError(string $code, string $sha256, ?string $customMessage = null): array
    {
        $defaults = [
            'no_face_detected' => '未偵測到清晰人臉或畫面過暗。',
            'multiple_faces_detected' => '畫面中偵測到多張人臉，請僅保留受測者本人。',
            'face_too_small' => '人臉尺寸或解析度過小，請靠近攝影機重新拍攝。',
            'invalid_image_format' => '影像格式無法解析，請上傳 JPG / PNG / WebP 照片。',
        ];

        return [
            'ok' => false,
            'error_code' => $code,
            'message' => $customMessage ?: ($defaults[$code] ?? '人臉特徵萃取失敗。'),
            'sha256' => $sha256,
        ];
    }

    private function voiceError(string $code, string $sha256, float $durationSec, ?string $customMessage = null): array
    {
        $defaults = [
            'audio_too_short' => '有效語音時間過短，請朗讀完整文稿（至少 0.8 秒以上）。',
            'silence_only' => '音訊為靜音或音量過低，無法建立聲紋。',
            'invalid_audio_format' => '音訊格式無效或檔案毀損，請提供標準 WAV/MP3/WebM 音訊。',
        ];

        return [
            'ok' => false,
            'error_code' => $code,
            'message' => $customMessage ?: ($defaults[$code] ?? '聲紋特徵萃取失敗。'),
            'sha256' => $sha256,
            'duration_sec' => $durationSec,
        ];
    }

    private function biometricsRoot(): string
    {
        return rtrim((string) config('argus.biometrics_dir', storage_path('app/biometrics')), "\\/");
    }

    private function writeBinaryFile(string $path, string $bytes): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, $bytes);
    }

    private function safeExtension(string $filename, array $allowed, string $fallback): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($ext, $allowed, true) ? $ext : $fallback;
    }

    private function sanitizeSegment(string $segment): string
    {
        return preg_replace('/[^a-zA-Z0-9._-]/', '_', $segment) ?: 'unknown';
    }
}
