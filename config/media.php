<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Media Processing Binaries & Paths
    |--------------------------------------------------------------------------
    */
    'python_binary' => env('PYTHON_BINARY', 'python'),
    'python_path' => env('PYTHONPATH', null),
    'yt_dlp_binary' => env('YT_DLP_BINARY', 'yt-dlp'),
    'ffmpeg_binary' => env('FFMPEG_BINARY', 'ffmpeg'),
    'ffprobe_binary' => env('FFPROBE_BINARY', 'ffprobe'),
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
    | Metadata Cache & Analysis Session TTL
    |--------------------------------------------------------------------------
    */
    'cache_ttl_seconds' => (int) env('MEDIA_CACHE_TTL_SECONDS', 1800), // 30 minutes cache
    'analysis_ttl_seconds' => (int) env('MEDIA_ANALYSIS_TTL_SECONDS', 1800),
    'max_selections_per_analysis' => (int) env('MEDIA_MAX_SELECTIONS_PER_ANALYSIS', 50),
    'max_redirect_limit' => (int) env('MEDIA_MAX_REDIRECT_LIMIT', 5),

    /*
    |--------------------------------------------------------------------------
    | Preparation, Concurrency & Supervision Timeouts
    |--------------------------------------------------------------------------
    */
    'max_concurrent_downloads' => (int) env('MAX_CONCURRENT_DOWNLOADS', 3),
    'preparation_ttl_seconds' => (int) env('MEDIA_PREPARATION_TTL_SECONDS', 3600), // 1 hour task lifecycle
    'process_timeout_seconds' => (int) env('MEDIA_PROCESS_TIMEOUT_SECONDS', 1200), // 20 minutes yt-dlp/ffmpeg
    'job_timeout_seconds' => (int) env('MEDIA_JOB_TIMEOUT_SECONDS', 1260), // 21 minutes queue job
    'queue_retry_after' => (int) env('MEDIA_QUEUE_RETRY_AFTER', 1320), // 22 minutes database queue retry_after
    'lease_duration_seconds' => (int) env('MEDIA_LEASE_DURATION_SECONDS', 60),
    'lease_heartbeat_tolerance_seconds' => (int) env('MEDIA_LEASE_HEARTBEAT_TOLERANCE_SECONDS', 120),

    /*
    |--------------------------------------------------------------------------
    | Supported Formats Whitelist
    |--------------------------------------------------------------------------
    */
    'allowed_extensions' => ['mp4', 'webm', 'mp3', 'm4a', 'aac', 'opus'],
];
