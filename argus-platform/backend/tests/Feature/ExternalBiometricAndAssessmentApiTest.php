<?php

namespace Tests\Feature;

use App\Models\BiometricEnrollmentLog;
use App\Models\BiometricVerificationLog;
use App\Models\CandidateBiometricProfile;
use App\Models\ProctoringSession;
use App\Models\User;
use App\Services\VoiceEmbeddingService;
use Illuminate\Support\Facades\Http;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ExternalBiometricAndAssessmentApiTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'argus-feat-bio-' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);
        config([
            'argus.base_builds_dir' => $this->tempDir . DIRECTORY_SEPARATOR . 'base',
            'argus.bundles_dir' => $this->tempDir . DIRECTORY_SEPARATOR . 'bundles',
            'argus.evidence_dir' => $this->tempDir . DIRECTORY_SEPARATOR . 'evidence',
            'argus.biometrics_dir' => $this->tempDir . DIRECTORY_SEPARATOR . 'biometrics',
            'argus.external_api_key' => 'test-external-api-key',
            'argus.webhook_secret' => 'test-webhook-secret',
            'argus.voice_service_url' => 'http://voice.test',
            'argus.voice_service_token' => str_repeat('t', 40),
        ]);
        // Transport/state-machine fixture, NOT a speaker-accuracy test.
        // Real model/real recordings are evaluated separately by voice-service tests.
        Http::fake(['voice.test/*' => function ($request) {
            $pcm = unpack('v*', substr($request->body(), 44));
            $crossings = 0;
            $previous = false;
            foreach ($pcm as $value) {
                $negative = $value >= 32768;
                if ($negative !== $previous) { $crossings++; }
                $previous = $negative;
            }
            if ($crossings === 0) {
                return Http::response(['ok' => false, 'error_code' => 'silence_only'], 422);
            }
            $vector = array_fill(0, 192, 0.0);
            $vector[$crossings > 1000 ? 1 : 0] = 1.0;
            return Http::response(['ok' => true, 'schema' => 2,
                'model_id' => VoiceEmbeddingService::MODEL_ID, 'embedding' => $vector,
                'duration_sec' => 4.0, 'total_duration_sec' => 5.0]);
        }]);
    }

    public function test_external_biometric_enrollment_success_failure_logging_and_assessment_gate_flow(): void
    {
        $this->seed(DatabaseSeeder::class);

        // 1. Auth check on external API
        $this->postJson('/api/v1/external/biometrics/enroll', [
            'external_user_id' => 'EXT-1001',
        ])->assertStatus(401);

        // 2. Successful face + voice enrollment via external API
        $faceA = $this->makeFaceImageUpload('face_a.png', variant: 'person_a');
        $voiceA = $this->makeWavUpload('voice_a.wav', durationSec: 2.0, freqHz: 150.0, amplitude: 0.55);

        $enrollOk = $this->withHeaders(['X-Argus-Api-Key' => 'test-external-api-key'])
            ->post('/api/v1/external/biometrics/enroll', [
                'external_user_id' => 'EXT-1001',
                'candidate_name' => '測試考生一',
                'platform_slug' => 'noesis',
                'face_image' => $faceA,
                'voice_audio' => $voiceA,
            ]);

        $enrollOk->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('user.external_user_id', 'EXT-1001')
            ->assertJsonPath('face.status', 'succeeded')
            ->assertJsonPath('voice.status', 'succeeded')
            ->assertJsonPath('profile_ready.face_ready', true)
            ->assertJsonPath('profile_ready.voice_ready', true);

        $internalCode = $enrollOk->json('user.internal_user_code');
        $this->assertStringStartsWith('USR-', $internalCode);

        $user = User::query()->where('external_user_id', 'EXT-1001')->firstOrFail();
        $this->assertSame($internalCode, $user->internal_user_code);

        // 3. Failed enrollment (black image & silent short wav) logs failure without erasing active profile
        $darkFace = $this->makeDarkImageUpload('dark.png');
        $silentVoice = $this->makeWavUpload('silent.wav', durationSec: 0.25, freqHz: 150.0, amplitude: 0.0);

        $enrollFail = $this->withHeaders(['X-Argus-Api-Key' => 'test-external-api-key'])
            ->post('/api/v1/external/biometrics/enroll', [
                'external_user_id' => 'EXT-1001',
                'platform_slug' => 'noesis',
                'face_image' => $darkFace,
                'voice_audio' => $silentVoice,
            ]);

        $enrollFail->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('face.status', 'failed')
            ->assertJsonPath('face.error_code', 'no_face_detected')
            ->assertJsonPath('voice.status', 'failed')
            ->assertJsonPath('voice.error_code', 'silence_only')
            ->assertJsonPath('profile_ready.face_ready', true)
            ->assertJsonPath('profile_ready.voice_ready', true);

        $this->assertSame(2, BiometricEnrollmentLog::query()->where('user_id', $user->id)->count());
        $profile = CandidateBiometricProfile::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertTrue($profile->isFaceReady());
        $this->assertTrue($profile->isVoiceReady());

        // 4. Query user biometrics endpoint
        $this->withHeaders(['X-Argus-Api-Key' => 'test-external-api-key'])
            ->getJson('/api/v1/external/users/EXT-1001/biometrics')
            ->assertOk()
            ->assertJsonPath('user.internal_user_code', $internalCode)
            ->assertJsonCount(2, 'enrollment_logs');

        // 5. Creating assessment for unenrolled user with require_biometrics_enrolled=true fails cleanly
        $this->withHeaders(['X-Argus-Api-Key' => 'test-external-api-key'])
            ->postJson('/api/v1/external/assessments', [
                'platform_slug' => 'noesis',
                'external_user_id' => 'EXT-UNENROLLED-999',
                'require_face_verify' => true,
                'require_voice_verify' => true,
                'require_biometrics_enrolled' => true,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'biometrics_not_ready');

        // 6. Create assessment with DENY serial to verify external webhook rejection
        $this->withHeaders(['X-Argus-Api-Key' => 'test-external-api-key'])
            ->postJson('/api/v1/external/assessments', [
                'platform_slug' => 'noesis',
                'external_user_id' => 'EXT-1001',
                'external_assessment_id' => 'EXAM-DENY-01',
                'serial_code' => 'NOESIS-DENY-001',
                'verification_mode' => 'external',
                'external_verify_url' => 'http://127.0.0.1/api/v1/external/mock-webhook/verify',
                'require_face_verify' => true,
                'require_voice_verify' => true,
            ])
            ->assertCreated();

        $this->postJson('/api/v1/proctor/verify-serial', [
            'serial_code' => 'NOESIS-DENY-001',
            'platform_slug' => 'noesis',
            'client_version' => '1.2.0',
        ])->assertStatus(403)
            ->assertJsonPath('error', 'external_denied');

        // 7. Create valid hybrid assessment requiring face & voice verification
        $createRes = $this->withHeaders(['X-Argus-Api-Key' => 'test-external-api-key'])
            ->postJson('/api/v1/external/assessments', [
                'platform_slug' => 'noesis',
                'external_user_id' => 'EXT-1001',
                'external_assessment_id' => 'EXAM-OK-2026',
                'verification_mode' => 'hybrid',
                'external_verify_url' => 'http://127.0.0.1/api/v1/external/mock-webhook/verify',
                'require_face_verify' => true,
                'require_voice_verify' => true,
                'require_biometrics_enrolled' => true,
            ]);

        $createRes->assertCreated()
            ->assertJsonPath('assessment.internal_user_code', $internalCode)
            ->assertJsonPath('assessment.verification_mode', 'hybrid')
            ->assertJsonPath('assessment.require_face_verify', true)
            ->assertJsonPath('assessment.require_voice_verify', true);

        $serialCode = $createRes->json('assessment.serial_code');

        // 8. Verify serial returns pending_biometrics and withholds exam_url until face/voice verified
        $serialRes = $this->postJson('/api/v1/proctor/verify-serial', [
            'serial_code' => $serialCode,
            'platform_slug' => 'noesis',
            'client_version' => '1.2.0',
        ]);

        $serialRes->assertOk()
            ->assertJsonPath('status', 'pending_biometrics')
            ->assertJsonPath('biometric_gate_required', true)
            ->assertJsonPath('exam_url', null)
            ->assertJsonPath('user.internal_user_code', $internalCode)
            ->assertJsonPath('external_verification.allowed', true);

        $sessionToken = $serialRes->json('token');
        $sessionUuid = $serialRes->json('session_uuid');

        // 9. Biometric mismatch rejects & keeps session pending_biometrics
        $wrongFace = $this->makeFaceImageUpload('wrong_face.png', variant: 'person_b');
        $wrongVoice = $this->makeWavUpload('wrong_voice.wav', durationSec: 2.0, freqHz: 740.0, amplitude: 0.55);

        $mismatchRes = $this->withToken($sessionToken)
            ->post('/api/v1/proctor/verify-biometrics', [
                'stage' => 'entry',
                'face_image' => $wrongFace,
                'voice_audio' => $wrongVoice,
            ]);

        $mismatchRes->assertStatus(403)
            ->assertJsonPath('verified', false)
            ->assertJsonPath('exam_url', null)
            ->assertJsonPath('face_result.verified', false)
            ->assertJsonPath('voice_result.verified', false);

        // 10. Matching face + voice unlocks exam_url & upgrades session to active
        $matchFace = $this->makeFaceImageUpload('match_face.png', variant: 'person_a');
        $matchVoice = $this->makeWavUpload('match_voice.wav', durationSec: 2.0, freqHz: 150.0, amplitude: 0.55);

        $matchRes = $this->withToken($sessionToken)
            ->post('/api/v1/proctor/verify-biometrics', [
                'stage' => 'entry',
                'face_image' => $matchFace,
                'voice_audio' => $matchVoice,
            ]);

        $matchRes->assertOk()
            ->assertJsonPath('verified', true)
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('exam_url', 'https://noesis.holistic-x.com')
            ->assertJsonPath('face_result.verified', true)
            ->assertJsonPath('voice_result.verified', true);

        $session = ProctoringSession::query()->where('session_uuid', $sessionUuid)->firstOrFail();
        $this->assertSame('active', $session->status);
        $this->assertNotNull($session->biometric_verified_at);
        $this->assertNotNull($session->external_verified_at);
        $this->assertSame(2, BiometricVerificationLog::query()->where('proctoring_session_id', $session->id)->count());
    }

    public function test_external_platform_upsert_and_interactive_api_docs_page(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->withHeaders(['X-Argus-Api-Key' => 'test-external-api-key'])
            ->postJson('/api/v1/external/platforms', [
                'title' => 'Partner Assessment',
                'slug' => 'partner-exam',
                'exam_url' => 'https://partner.example.com/exam',
                'verification_mode' => 'hybrid',
                'external_verify_url' => 'http://127.0.0.1/api/v1/external/mock-webhook/verify',
                'require_face_verify' => true,
                'require_voice_verify' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('platform.slug', 'partner-exam')
            ->assertJsonPath('platform.require_face_verify', true);

        $this->get('/api-docs')
            ->assertOk()
            ->assertSee('Argus AI')
            ->assertSee('startCamera')
            ->assertSee('startRecording')
            ->assertSee('encodeWav16kMono');
    }

    private function makeFaceImageUpload(string $filename, string $variant): UploadedFile
    {
        $im = imagecreatetruecolor(240, 240);
        if ($variant === 'person_a') {
            $bg = imagecolorallocate($im, 230, 238, 248);
            imagefilledrectangle($im, 0, 0, 239, 239, $bg);
            $skin = imagecolorallocate($im, 241, 194, 125);
            imagefilledellipse($im, 120, 120, 130, 165, $skin);
            $hair = imagecolorallocate($im, 35, 35, 45);
            imagefilledellipse($im, 120, 56, 132, 54, $hair);
            $eye = imagecolorallocate($im, 20, 20, 25);
            imagefilledellipse($im, 95, 108, 14, 14, $eye);
            imagefilledellipse($im, 145, 108, 14, 14, $eye);
            $mouth = imagecolorallocate($im, 165, 65, 55);
            imagefilledrectangle($im, 98, 152, 142, 162, $mouth);
        } else {
            // Distinct dark inverted asymmetric pattern for mismatch testing
            $bg = imagecolorallocate($im, 20, 32, 68);
            imagefilledrectangle($im, 0, 0, 239, 239, $bg);
            $block = imagecolorallocate($im, 60, 210, 230);
            imagefilledrectangle($im, 40, 35, 200, 115, $block);
            $lower = imagecolorallocate($im, 25, 45, 90);
            imagefilledrectangle($im, 50, 120, 190, 210, $lower);
        }

        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        $path = $this->tempDir . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $filename, 'image/png', null, true);
    }

    private function makeDarkImageUpload(string $filename): UploadedFile
    {
        $im = imagecreatetruecolor(240, 240);
        $black = imagecolorallocate($im, 0, 0, 0);
        imagefilledrectangle($im, 0, 0, 239, 239, $black);

        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        $path = $this->tempDir . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $filename, 'image/png', null, true);
    }

    private function makeWavUpload(string $filename, float $durationSec, float $freqHz, float $amplitude): UploadedFile
    {
        $sampleRate = 16000;
        $numSamples = (int) round($sampleRate * $durationSec);
        $pcm = '';

        for ($i = 0; $i < $numSamples; $i++) {
            $t = $i / $sampleRate;
            if ($amplitude <= 0.0) {
                $val = 0;
            } else {
                $env = 0.5 + 0.5 * sin(2 * M_PI * 2.5 * $t);
                $sample = $amplitude * $env * (
                    0.6 * sin(2 * M_PI * $freqHz * $t)
                    + 0.25 * sin(2 * M_PI * ($freqHz * 2.0) * $t)
                    + 0.15 * sin(2 * M_PI * ($freqHz * 3.1) * $t)
                );
                $val = (int) max(-32768, min(32767, round($sample * 32767)));
            }
            $pcm .= pack('s', $val);
        }

        $dataSize = strlen($pcm);
        $header = 'RIFF'
            . pack('V', 36 + $dataSize)
            . 'WAVE'
            . 'fmt '
            . pack('VvvVVvv', 16, 1, 1, $sampleRate, $sampleRate * 2, 2, 16)
            . 'data'
            . pack('V', $dataSize);

        $path = $this->tempDir . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($path, $header . $pcm);

        return new UploadedFile($path, $filename, 'audio/wav', null, true);
    }
}
