<?php

namespace Tests\Integration;

use App\Models\AssessmentPlatform;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** Explicit integration suite: requires the isolated pinned-model voice service. */
class RealVoiceServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_recordings_enroll_then_reject_impostor_and_unlock_only_for_matching_speaker(): void
    {
        config(['argus.voice_service_url' => 'http://voice:8091',
            'argus.voice_service_token' => str_repeat('t', 40),
            'argus.voice_threshold' => 0.75, 'argus.external_api_key' => 'test-voice-api',
            'argus.biometrics_dir' => sys_get_temp_dir() . '/voice-acceptance-' . uniqid()]);
        $this->seed(DatabaseSeeder::class);
        AssessmentPlatform::query()->where('slug', 'noesis')->update([
            'require_face_verify' => false, 'require_voice_verify' => true, 'verification_mode' => 'internal',
        ]);
        $audio = fn (string $name) => new UploadedFile('/fixtures/' . $name . '.wav', $name . '.wav', 'audio/wav', null, true);
        $this->withHeaders(['X-Argus-Api-Key' => 'test-voice-api'])
            ->post('/api/v1/external/biometrics/enroll', [
                'external_user_id' => 'QA-REAL-VOICE', 'candidate_name' => 'Public fixture',
                'platform_slug' => 'noesis', 'voice_audio' => $audio('fangjun-sr-2'),
            ])->assertOk()->assertJsonPath('profile_ready.voice_ready', true);
        $created = $this->withHeaders(['X-Argus-Api-Key' => 'test-voice-api'])
            ->postJson('/api/v1/external/assessments', [
                'external_user_id' => 'QA-REAL-VOICE', 'platform_slug' => 'noesis',
                'verification_mode' => 'internal', 'require_face_verify' => false, 'require_voice_verify' => true,
            ])->assertCreated();
        $session = $this->postJson('/api/v1/proctor/verify-serial', [
            'serial_code' => $created->json('assessment.serial_code'),
            'platform_slug' => 'noesis', 'client_version' => '1.2.0',
        ])->assertOk()->assertJsonPath('status', 'pending_biometrics')->assertJsonPath('exam_url', null);
        $this->withToken($session->json('token'))->post('/api/v1/proctor/verify-biometrics', [
            'voice_audio' => $audio('leijun-test-sr-1'),
        ])->assertStatus(403)->assertJsonPath('voice_result.error_code', 'voice_mismatch')
            ->assertJsonPath('status', 'pending_biometrics')->assertJsonPath('exam_url', null);
        $this->withToken($session->json('token'))->post('/api/v1/proctor/verify-biometrics', [
            'voice_audio' => UploadedFile::fake()->createWithContent('invalid.webm', str_repeat('A', 4096)),
        ])->assertStatus(403)->assertJsonPath('voice_result.error_code', 'invalid_audio_format')->assertJsonPath('exam_url', null);
        $this->withToken($session->json('token'))->post('/api/v1/proctor/verify-biometrics', [
            'voice_audio' => $audio('fangjun-test-sr-1'),
        ])->assertOk()->assertJsonPath('voice_result.verified', true)->assertJsonPath('status', 'active');
    }
}
