<?php

namespace Tests\Unit;

use App\Models\CandidateBiometricProfile;
use App\Services\BiometricService;
use App\Services\VoiceEmbeddingService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VoiceEmbeddingServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['argus.voice_service_url' => 'http://voice.test',
            'argus.voice_service_token' => str_repeat('t', 40), 'argus.voice_threshold' => 0.75]);
        Http::preventStrayRequests();
    }

    private function response(): array
    {
        return ['ok' => true, 'schema' => 2, 'model_id' => VoiceEmbeddingService::MODEL_ID,
            'embedding' => array_merge([1.0], array_fill(0, 191, 0.0)),
            'duration_sec' => 4.0, 'total_duration_sec' => 5.0];
    }

    public function test_plain_text_never_uses_a_byte_vector_fallback(): void
    {
        Http::fake(['voice.test/*' => Http::response(['ok' => false, 'error_code' => 'invalid_audio_format'], 422)]);
        $result = app(BiometricService::class)->extractVoiceFeatures(str_repeat('A', 4096), 'a.webm');
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_audio_format', $result['error_code']);
        $this->assertArrayNotHasKey('vector', $result);
        Http::assertSentCount(1);
    }

    public function test_valid_pinned_embedding_is_stored_with_its_model_identity(): void
    {
        Http::fake(['voice.test/*' => Http::response($this->response())]);
        $result = app(VoiceEmbeddingService::class)->extract(str_repeat('W', 4096));
        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['vector']['schema']);
        $this->assertSame(0.75, $result['threshold']);
        $this->assertNull($result['base_score']);
        $this->assertTrue(VoiceEmbeddingService::validTemplate($result['vector']));
    }

    public function test_unavailable_service_and_redirects_never_pass(): void
    {
        foreach ([503, 302, 401] as $status) {
            Http::fake(['voice.test/*' => Http::response($this->response(), $status)]);
            $this->assertFalse(app(VoiceEmbeddingService::class)->extract(str_repeat('W', 4096))['ok']);
        }
        Http::fake(['voice.test/*' => Http::failedConnection()]);
        $this->assertFalse(app(VoiceEmbeddingService::class)->extract(str_repeat('W', 4096))['ok']);
    }

    public function test_malformed_wrong_model_and_wrong_dimensions_never_pass(): void
    {
        $valid = $this->response();
        foreach ([array_replace($valid, ['model_id' => 'other']),
            array_replace($valid, ['embedding' => [1.0]]),
            array_replace($valid, ['embedding' => array_fill(0, 192, 0.0)]),
            array_replace($valid, ['embedding' => array_fill(0, 192, '0.1')]),
            array_replace($valid, ['schema' => 1]),
            array_replace($valid, ['ok' => 'true']),
            array_replace($valid, ['duration_sec' => 99]),
            array_replace($valid, ['total_duration_sec' => 0.1]),
            ['error' => 'missing output']] as $bad) {
            Http::fake(['voice.test/*' => Http::response($bad)]);
            $this->assertFalse(app(VoiceEmbeddingService::class)->extract(str_repeat('W', 4096))['ok']);
        }
    }

    public function test_invalid_token_threshold_and_small_file_fail_before_network(): void
    {
        Http::fake();
        foreach ([-1, 0, 0.49, 1.01, 'banana', INF, NAN] as $value) {
            config(['argus.voice_threshold' => $value]);
            $this->assertFalse(app(VoiceEmbeddingService::class)->extract(str_repeat('W', 4096))['ok']);
        }
        config(['argus.voice_threshold' => 0.75, 'argus.voice_service_token' => '']);
        $this->assertFalse(app(VoiceEmbeddingService::class)->extract(str_repeat('W', 4096))['ok']);
        $this->assertFalse(app(VoiceEmbeddingService::class)->extract('tiny')['ok']);
        Http::assertNothingSent();
    }

    public function test_legacy_and_nonfinite_profiles_require_reenrollment(): void
    {
        $legacy = new CandidateBiometricProfile(['voice_status' => 'active', 'voice_feature_json' => array_fill(0, 32, 0.1)]);
        $this->assertFalse($legacy->isVoiceReady());
        $invalid = new CandidateBiometricProfile(['voice_status' => 'active', 'voice_feature_json' => 'broken']);
        $this->assertFalse($invalid->isVoiceReady());
        $valid = $this->response();
        $profile = new CandidateBiometricProfile(['voice_status' => 'active', 'voice_feature_json' => $valid]);
        $this->assertTrue($profile->isVoiceReady());
        $valid['embedding'][0] = INF;
        $this->assertFalse(VoiceEmbeddingService::validTemplate($valid));
        $valid['embedding'][0] = NAN;
        $this->assertFalse(VoiceEmbeddingService::validTemplate($valid));
    }
}
