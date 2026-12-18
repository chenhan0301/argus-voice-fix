<?php

return [
    'voice_service_url' => env('ARGUS_VOICE_SERVICE_URL', 'http://voice:8091'),
    'voice_service_token' => env('ARGUS_VOICE_SERVICE_TOKEN', ''),
    'voice_threshold' => env('ARGUS_VOICE_THRESHOLD', '0.75'),
    'bundle_secret' => env('ARGUS_BUNDLE_SECRET', ''),
    'base_builds_dir' => env('ARGUS_BASE_BUILDS_DIR', storage_path('app/base-builds')),
    'bundles_dir' => env('ARGUS_BUNDLES_DIR', storage_path('app/bundles')),
    'evidence_dir' => env('ARGUS_EVIDENCE_DIR', storage_path('app/evidence')),
    'biometrics_dir' => env('ARGUS_BIOMETRICS_DIR', storage_path('app/biometrics')),
    'backups_dir' => env('ARGUS_BACKUPS_DIR', storage_path('app/backups')),
    'max_payload_bytes' => (int) env('ARGUS_MAX_PAYLOAD_BYTES', 50 * 1024 * 1024),
    'min_client_version' => env('ARGUS_MIN_CLIENT_VERSION', '1.0.0'),
    'external_api_key' => env('ARGUS_EXTERNAL_API_KEY', ''),
    'webhook_secret' => env('ARGUS_WEBHOOK_SECRET', ''),
];
