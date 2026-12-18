<?php

namespace App\Http\Controllers;

use App\Models\AssessmentPlatform;
use App\Models\BiometricEnrollmentLog;
use App\Models\BiometricVerificationLog;
use App\Services\BiometricService;
use Illuminate\View\View;

class ApiDocsController extends Controller
{
    public function index(): View
    {
        $isAdminViewer = auth()->check() && auth()->user()?->isAdmin();

        $platforms = AssessmentPlatform::query()
            ->where('is_active', true)
            ->orderBy('title')
            ->get();

        $enrollmentLogs = $isAdminViewer
            ? BiometricEnrollmentLog::query()->latest('id')->limit(15)->get()
            : collect();

        $verificationLogs = $isAdminViewer
            ? BiometricVerificationLog::query()->with('serial')->latest('id')->limit(15)->get()
            : collect();

        return view('docs.api-sandbox', [
            'platforms' => $platforms,
            'enrollmentLogs' => $enrollmentLogs,
            'verificationLogs' => $verificationLogs,
            'defaultApiKey' => $isAdminViewer ? (string) config('argus.external_api_key', '') : '',
            'isAdminViewer' => $isAdminViewer,
            'defaultPromptText' => BiometricService::DEFAULT_VOICE_PROMPT,
            'faceThreshold' => BiometricService::DEFAULT_FACE_THRESHOLD,
            'voiceThreshold' => config('argus.voice_threshold', BiometricService::DEFAULT_VOICE_THRESHOLD),
        ]);
    }
}
