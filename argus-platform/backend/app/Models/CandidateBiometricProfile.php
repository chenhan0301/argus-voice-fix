<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CandidateBiometricProfile extends Model
{
    protected $fillable = [
        'user_id',
        'internal_user_code',
        'external_user_id',
        'face_status',
        'face_feature_json',
        'face_image_path',
        'face_image_sha256',
        'face_quality_score',
        'face_enrolled_at',
        'voice_status',
        'voice_feature_json',
        'voice_audio_path',
        'voice_audio_sha256',
        'voice_threshold',
        'voice_enrolled_at',
        'profile_version',
    ];

    protected function casts(): array
    {
        return [
            'face_feature_json' => 'array',
            'face_quality_score' => 'float',
            'face_enrolled_at' => 'datetime',
            'voice_feature_json' => 'array',
            'voice_threshold' => 'float',
            'voice_enrolled_at' => 'datetime',
            'profile_version' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isFaceReady(): bool
    {
        return $this->face_status === 'active' && is_array($this->face_feature_json) && count($this->face_feature_json) > 0;
    }

    public function isVoiceReady(): bool
    {
        return $this->voice_status === 'active'
            && is_array($this->voice_feature_json)
            && \App\Services\VoiceEmbeddingService::validTemplate($this->voice_feature_json);
    }
}
