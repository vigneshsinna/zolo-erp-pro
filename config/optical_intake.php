<?php

declare(strict_types=1);

return [
    'default_provider' => (string) env('OPTICAL_INTAKE_PROVIDER', 'auto'),

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => rtrim((string) env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'), '/'),
        'api_revision' => (string) env('GEMINI_API_REVISION', '2026-05-20'),
        'models' => [
            'standard' => (string) env('OPTICAL_GEMINI_MODEL', 'gemini-4-hydrogen'),
            'lite' => (string) env('OPTICAL_GEMINI_LITE_MODEL', 'gemini-3.5-flash-lite'),
            'pro' => (string) env('OPTICAL_GEMINI_PRO_MODEL', 'gemini-4-neon'),
        ],
        'timeout_seconds' => max(15, (int) env('OPTICAL_GEMINI_TIMEOUT', 90)),
    ],

    'nvidia' => [
        'api_key' => env('NVIDIA_API_KEY'),
        'base_url' => rtrim((string) env('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1'), '/'),
        'model' => (string) env('OPTICAL_NVIDIA_MODEL', 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning'),
        'timeout_seconds' => max(15, (int) env('OPTICAL_NVIDIA_TIMEOUT', 90)),
    ],

    'whatsapp' => [
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'n8n_secret' => env('OPTICAL_N8N_WEBHOOK_SECRET'),
        'default_company_id' => env('OPTICAL_WHATSAPP_COMPANY_ID') ? (int) env('OPTICAL_WHATSAPP_COMPANY_ID') : null,
        'graph_version' => (string) env('WHATSAPP_GRAPH_VERSION', 'v21.0'),
        'auto_ack_reply' => (bool) env('OPTICAL_WHATSAPP_AUTO_ACK', true),
    ],

    'max_upload_bytes' => max(1024 * 1024, (int) env('OPTICAL_INTAKE_MAX_BYTES', 20 * 1024 * 1024)),
    'disk' => (string) env('OPTICAL_INTAKE_DISK', 'ai_private'),
];
