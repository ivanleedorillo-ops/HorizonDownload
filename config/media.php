<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Media Processing Binaries & Paths
    |--------------------------------------------------------------------------
    */
    'python_binary' => env('PYTHON_BINARY', 'python'),
    'python_path' => env('PYTHONPATH', 'C:/Users/johnr/AppData/Roaming/Python/Python312/site-packages'),
    'yt_dlp_binary' => env('YT_DLP_BINARY', 'yt-dlp'),
    'ffmpeg_binary' => env('FFMPEG_BINARY', 'C:/Users/johnr/AppData/Local/ffmpegio/ffmpeg-downloader/ffmpeg/bin/ffmpeg.exe'),
    'ffprobe_binary' => env('FFPROBE_BINARY', 'C:/Users/johnr/AppData/Local/ffmpegio/ffmpeg-downloader/ffmpeg/bin/ffprobe.exe'),
    'node_binary' => env('NODE_BINARY', 'C:/Program Files/nodejs/node.exe'),

    /*
    |--------------------------------------------------------------------------
    | Storage & Cleanup Settings
    |--------------------------------------------------------------------------
    */
    'temp_path' => storage_path('app/temp_media'),
    'temp_file_lifetime_minutes' => (int) env('TEMP_FILE_LIFETIME_MINUTES', 60),
    'max_duration_seconds' => (int) env('MAX_MEDIA_DURATION_SECONDS', 14400), // 4 hours max

    /*
    |--------------------------------------------------------------------------
    | Rate Limits (requests per minute per IP)
    |--------------------------------------------------------------------------
    */
    'rate_limits' => [
        'process' => (int) env('RATE_LIMIT_PROCESS_PER_MINUTE', 10),
        'download' => (int) env('RATE_LIMIT_DOWNLOAD_PER_MINUTE', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | Metadata Cache TTL (in seconds)
    |--------------------------------------------------------------------------
    */
    'cache_ttl_seconds' => (int) env('MEDIA_CACHE_TTL_SECONDS', 1800), // 30 minutes cache

    /*
    |--------------------------------------------------------------------------
    | Concurrency & Background Task Limits
    |--------------------------------------------------------------------------
    */
    'max_concurrent_downloads' => (int) env('MAX_CONCURRENT_DOWNLOADS', 3),
    'task_timeout_seconds' => (int) env('MEDIA_TASK_TIMEOUT_SECONDS', 900), // 15 minutes max
    'task_heartbeat_timeout_seconds' => (int) env('MEDIA_TASK_HEARTBEAT_TIMEOUT', 45), // 45s without status poll cancels task

    /*
    |--------------------------------------------------------------------------
    | Supported Formats Whitelist
    |--------------------------------------------------------------------------
    */
    'allowed_extensions' => ['mp4', 'webm', 'mp3', 'm4a', 'aac', 'opus'],
];
