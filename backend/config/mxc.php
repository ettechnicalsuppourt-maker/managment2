<?php

return [
    /*
    |--------------------------------------------------------------------------
    | MXC Screenshot Extraction Driver
    |--------------------------------------------------------------------------
    |
    | Supported drivers: "auto", "gemini", "openai", "local_ocr"
    | In "auto" mode: uses Gemini Vision if GEMINI_API_KEY is set, else OpenAI
    | Vision if OPENAI_API_KEY is set, else falls back to local visual card
    | detection + OCR pipeline.
    |
    */
    'driver' => env('MXC_EXTRACTION_DRIVER', 'auto'),

    'gemini' => [
        'api_key' => env('MXC_GEMINI_API_KEY', env('GEMINI_API_KEY')),
        'model' => env('MXC_GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'endpoint' => env('MXC_GEMINI_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('MXC_VISION_TIMEOUT', 60),
    ],

    'openai' => [
        'api_key' => env('MXC_OPENAI_API_KEY', env('OPENAI_API_KEY')),
        'model' => env('MXC_OPENAI_MODEL', 'gpt-4o-mini'),
        'endpoint' => env('MXC_OPENAI_ENDPOINT', 'https://api.openai.com/v1/chat/completions'),
        'timeout' => (int) env('MXC_VISION_TIMEOUT', 60),
    ],

    'storage' => [
        'disk' => env('MXC_SCREENSHOT_DISK', 'local'),
        'directory' => 'mxc-screenshots',
        'retention_days' => (int) env('MXC_SCREENSHOT_RETENTION_DAYS', 90),
        'max_upload_size_kb' => (int) env('MXC_MAX_UPLOAD_SIZE_KB', 10240),
        'max_files_per_batch' => (int) env('MXC_MAX_FILES_PER_BATCH', 10),
    ],

    'python_binary' => env('MXC_PYTHON_BINARY', 'python'),
    'card_detector_script' => base_path('scripts/mxc_card_detector.py'),
];
