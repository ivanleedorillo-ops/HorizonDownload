<?php

namespace App\Services\Media;

use App\Exceptions\MediaProcessingException;
use App\Models\DownloadLog;
use App\Models\Platform;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Process\Process;

class MediaProcessor
{
    public function __construct(
        protected ?\App\Services\Security\SafeRedirectResolver $safeRedirectResolver = null
    ) {
        $this->safeRedirectResolver = $safeRedirectResolver ?? app(\App\Services\Security\SafeRedirectResolver::class);
    }

    /**
     * Sanitize stderr and error strings to prevent leaking URLs, query tokens, or credentials in logs.
     */
    protected function sanitizeErrorOutput(?string $stderr): string
    {
        if (!$stderr) {
            return '';
        }
        $sanitized = preg_replace('~https?://[^\s]+~i', '[URL_REDACTED]', $stderr);
        $sanitized = preg_replace('~(?:token|auth|key|secret|cookie|sig)=[^&\s]+~i', '$1=[REDACTED]', $sanitized);
        return substr($sanitized, 0, 500);
    }

    /**
     * Ensure the temporary media storage directory exists and is secured.
     */
    public function ensureTempDirectory(): string
    {
        $tempPath = config('media.temp_path', storage_path('app/temp_media'));
        if (!File::exists($tempPath)) {
            File::makeDirectory($tempPath, 0755, true);
        }
        return $tempPath;
    }

    /**
     * Update task progress directly in the unified download_task cache.
     */
    public function updateTaskProgress(?string $taskId, array $fields, bool $force = false): void
    {
        if (!$taskId) {
            return;
        }

        static $lastUpdate = [];
        $now = microtime(true);
        $last = $lastUpdate[$taskId] ?? 0;

        // Throttle updates to at most once per 200ms unless forced or stage changed
        if (!$force && ($now - $last) < 0.20) {
            return;
        }
        $lastUpdate[$taskId] = $now;

        $task = Cache::get("download_task:{$taskId}") ?? [];

        foreach ($fields as $k => $v) {
            $task[$k] = $v;
        }

        $task['last_heartbeat'] = now()->timestamp;

        Cache::put("download_task:{$taskId}", $task, config('media.task_timeout_seconds', 900));
        Cache::put("download_progress_{$taskId}", $task, 300);
    }

    /**
     * Human-readable byte formatting.
     */
    public static function formatBytes(float|int $bytes, int $decimals = 1): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);
        $val = $bytes / pow(1024, $power);
        return round($val, $decimals) . ' ' . $units[$power];
    }

    /**
     * Human-readable download speed formatting.
     */
    public static function formatSpeed(float|int $bytesPerSec): string
    {
        if ($bytesPerSec <= 0) {
            return '';
        }
        return self::formatBytes($bytesPerSec, 1) . '/s';
    }

    /**
     * Human-readable ETA formatting.
     */
    public static function formatEta(int $seconds): string
    {
        if ($seconds <= 0) {
            return '';
        }
        if ($seconds < 60) {
            return "{$seconds}s";
        }
        $mins = (int) floor($seconds / 60);
        $secs = $seconds % 60;
        return "{$mins}m " . ($secs > 0 ? "{$secs}s" : '');
    }

    /**
     * Download or extract a format safely into a temporary local file.
     *
     * @throws MediaProcessingException
     */
    public function processDownload(string $url, string $formatId, string $platformSlug, ?string $progressKey = null): array
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $this->ensureTempDirectory();
        $startTime = microtime(true);
        $randomHash = Str::random(24);

        $this->updateTaskProgress($progressKey, [
            'status' => 'processing',
            'stage' => 'initializing',
            'percent' => 5,
            'message' => 'Connecting to video source & resolving streams...',
            'speed_human' => null,
            'eta_human' => null,
        ], true);

        if ($platformSlug === 'tiktok') {
            try {
                return $this->processTikTokDownload($url, $formatId, $progressKey, $startTime, $randomHash);
            } catch (\Throwable $e) {
                Log::warning('TikTok direct stream fallback triggered', \App\Services\Security\LogSanitizer::sanitizeContext([
                    'error' => $e->getMessage(),
                ]));
            }
        }


        return $this->processGenericDownload($url, $formatId, $platformSlug, $progressKey, $startTime, $randomHash);
    }

    protected function processGenericDownload(string $url, string $formatId, string $platformSlug, ?string $progressKey, float $startTime, string $randomHash): array
    {
        @set_time_limit(0);
        $tempDir = rtrim(str_replace('\\', '/', $this->ensureTempDirectory()), '/');
        
        $binary = config('media.yt_dlp_binary', 'yt-dlp');
        $python = config('media.python_binary', 'python');
        $nodeBinary = config('media.node_binary', 'C:/Program Files/nodejs/node.exe');
        $ffmpegBinary = config('media.ffmpeg_binary');

        $isAudio = ($formatId === 'audio_mp3');
        $timeoutSeconds = 1200; // 20 minutes max for massive 4K files
        $outputTemplate = $tempDir . "/hzd_{$randomHash}.%(ext)s";

        $cmd = [$python, '-m', 'yt_dlp'];

        if ($ffmpegBinary && file_exists($ffmpegBinary)) {
            $cmd = array_merge($cmd, ['--ffmpeg-location', $ffmpegBinary]);
        }

        $jsRuntimeArg = file_exists($nodeBinary) ? "node:{$nodeBinary}" : 'node';
        $progressTemplate = 'download:[HZD_PROG]%(progress.status)s|%(progress._percent_str)s|%(progress.downloaded_bytes)s|%(progress.total_bytes)s|%(progress.total_bytes_estimate)s|%(progress.speed)s|%(progress.eta)s|%(progress.info_dict.vcodec)s|%(progress.info_dict.acodec)s|%(progress.filename)s';

        $commonArgs = [
            '--remote-components', 'ejs:github',
            '--js-runtimes', $jsRuntimeArg,
            '--progress-template', $progressTemplate,
            '--format-sort', 'res,vcodec:h264,vcodec:vp9,vcodec:av1,fps',
            '--http-chunk-size', '10M',
            '--newline',
            '--no-playlist',
            '--no-warnings',
            '--socket-timeout', '30',
            '--retries', '3',
            '--fragment-retries', '3',
        ];

        if ($platformSlug === 'youtube' || str_contains(strtolower($url), 'youtube.com') || str_contains(strtolower($url), 'youtu.be')) {
            $commonArgs = array_merge($commonArgs, [
                '--extractor-args', 'youtube:player_client=web_embedded,web,android_vr'
            ]);
        } elseif ($platformSlug === 'tiktok') {
            $commonArgs = array_merge($commonArgs, [
                '--extractor-args', 'tiktok:api_hostname=api22-core-c-useast1a.tiktokv.com;app_version=20.2.1'
            ]);
        }

        if ($isAudio) {
            $cmd = array_merge($cmd, $commonArgs, [
                '--extract-audio',
                '--audio-format', 'mp3',
                '--audio-quality', '0',
                '--postprocessor-args', 'ExtractAudio:-c:a libmp3lame -b:a 320k -id3v2_version 3',
                '--output', $outputTemplate,
                '--',
                $url
            ]);
        } else {
            $formatSelector = $this->buildFormatSelector($formatId);

            $cmd = array_merge($cmd, $commonArgs, [
                '--format', $formatSelector,
                '--merge-output-format', 'mp4',
                '--output', $outputTemplate,
                '--',
                $url
            ]);
        }

        $env = array_merge($_SERVER, getenv());
        $env['PYTHONUNBUFFERED'] = '1';
        $pythonPath = config('media.python_path');
        if ($pythonPath) {
            $env['PYTHONPATH'] = $pythonPath;
        }

        // Run strictly within the temporary directory to isolate segment/part files
        $process = new Process($cmd, $tempDir, $env);
        $process->setTimeout($timeoutSeconds);

        $this->updateTaskProgress($progressKey, [
            'status' => 'processing',
            'stage' => $isAudio ? 'downloading_audio' : 'downloading_video',
            'percent' => 5,
            'message' => $isAudio ? 'Downloading high-quality audio stream...' : 'Downloading video stream...',
            'speed_human' => null,
            'eta_human' => null,
        ], true);

        $activeStream = $isAudio ? 'audio' : 'video';
        $videoProgress = 0.0;
        $audioProgress = 0.0;

        try {
            $process->run(function ($type, $buffer) use ($progressKey, $isAudio, &$activeStream, &$videoProgress, &$audioProgress) {
                if (!$progressKey || !is_string($buffer)) {
                    return;
                }

                $lines = preg_split('/[\r\n]+/', $buffer);

                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }

                    // Check for Merger / Muxing stage
                    if (str_contains($line, '[Merger]') || str_contains($line, 'Merging formats')) {
                        $this->updateTaskProgress($progressKey, [
                            'status' => 'processing',
                            'stage' => 'merging',
                            'percent' => 86,
                            'message' => 'Merging high-definition video and audio streams (FFmpeg)...',
                            'speed_human' => null,
                            'eta_human' => null,
                        ], true);
                        continue;
                    }

                    // Check for Audio Extraction / Transcoding stage
                    if (str_contains($line, '[ExtractAudio]') || (str_contains($line, 'Destination:') && str_ends_with($line, '.mp3'))) {
                        $this->updateTaskProgress($progressKey, [
                            'status' => 'processing',
                            'stage' => 'transcoding',
                            'percent' => 88,
                            'message' => 'Transcoding pristine MP3 audio track...',
                            'speed_human' => null,
                            'eta_human' => null,
                        ], true);
                        continue;
                    }

                    // Parse structured [HZD_PROG] template line
                    if (str_contains($line, '[HZD_PROG]')) {
                        $payload = substr($line, strpos($line, '[HZD_PROG]') + 10);
                        $parts = explode('|', $payload);
                        if (count($parts) >= 7) {
                            $pStatus = trim($parts[0]);
                            $pPercentStr = trim(str_replace('%', '', $parts[1]));
                            $pDownloaded = is_numeric($parts[2]) ? (float) $parts[2] : null;
                            $pTotal = is_numeric($parts[3]) ? (float) $parts[3] : (is_numeric($parts[4]) ? (float) $parts[4] : null);
                            $pSpeed = is_numeric($parts[5]) ? (float) $parts[5] : null;
                            $pEta = is_numeric($parts[6]) ? (int) $parts[6] : null;
                            $pVcodec = isset($parts[7]) ? trim($parts[7]) : '';
                            $pAcodec = isset($parts[8]) ? trim($parts[8]) : '';
                            $pFilename = $parts[9] ?? ($parts[7] ?? '');

                            // Unambiguously identify if stream is video or audio
                            if (!$isAudio) {
                                if ($pVcodec === 'none' && $pAcodec !== 'none' && $pAcodec !== '') {
                                    $activeStream = 'audio';
                                } elseif ($pVcodec !== 'none' && $pVcodec !== '') {
                                    $activeStream = 'video';
                                } elseif (str_contains($pFilename, '.f140.') || str_contains($pFilename, '.f251.') || str_contains($pFilename, '.fba.') || str_contains(strtolower($pFilename), 'audio')) {
                                    $activeStream = 'audio';
                                }
                            } else {
                                $activeStream = 'audio';
                            }

                            $streamPct = is_numeric($pPercentStr) ? (float) $pPercentStr : 0.0;

                            if ($activeStream === 'video') {
                                $videoProgress = max($videoProgress, $streamPct);
                                // Video stage: 5% to 75%
                                $overallPct = min(75, max(5, (int) round(5 + ($videoProgress * 0.70))));
                                $stage = 'downloading_video';
                                $message = 'Downloading video stream (' . round($streamPct) . '%)...';
                            } else {
                                $audioProgress = max($audioProgress, $streamPct);
                                if ($isAudio) {
                                    // Audio-only: 5% to 80%
                                    $overallPct = min(80, max(5, (int) round(5 + ($audioProgress * 0.75))));
                                    $stage = 'downloading_audio';
                                    $message = 'Downloading audio track (' . round($streamPct) . '%)...';
                                } else {
                                    // Video + Audio: 75% to 85%
                                    $overallPct = min(85, max(75, (int) round(75 + ($audioProgress * 0.10))));
                                    $stage = 'downloading_audio';
                                    $message = 'Downloading audio track (' . round($streamPct) . '%)...';
                                }
                            }

                            $this->updateTaskProgress($progressKey, [
                                'status' => 'processing',
                                'stage' => $stage,
                                'percent' => $overallPct,
                                'message' => $message,
                                'downloaded_bytes' => $pDownloaded ? (int) $pDownloaded : null,
                                'total_bytes' => $pTotal ? (int) $pTotal : null,
                                'downloaded_human' => $pDownloaded ? self::formatBytes($pDownloaded) : null,
                                'total_human' => $pTotal ? self::formatBytes($pTotal) : null,
                                'speed' => $pSpeed ? (int) $pSpeed : null,
                                'speed_human' => $pSpeed ? self::formatSpeed($pSpeed) : null,
                                'eta' => $pEta && $pEta > 0 ? $pEta : null,
                                'eta_human' => $pEta && $pEta > 0 ? self::formatEta($pEta) : null,
                                'stream' => $activeStream,
                            ]);
                            continue;
                        }
                    }

                    // Fallback: standard yt-dlp [download] XX.X% line regex parsing
                    if (preg_match('/\[download\]\s+([\d\.]+)%\s+of\s+(?:~?\s*([\d\.]+\s*[KMGT]?i?B))?(?:\s+at\s+([\d\.]+\s*[KMGT]?i?B\/s))?(?:\s+ETA\s+([\d:]+))?/i', $line, $matches)) {
                        $rawPct = (float) ($matches[1] ?? 0);
                        $totalStr = $matches[2] ?? null;
                        $speedStr = $matches[3] ?? null;
                        $etaStr = $matches[4] ?? null;

                        if ($activeStream === 'video') {
                            $videoProgress = max($videoProgress, $rawPct);
                            $overallPct = min(75, max(5, (int) round(5 + ($videoProgress * 0.70))));
                            $stage = 'downloading_video';
                            $message = "Downloading video stream (" . round($rawPct) . "%)...";
                        } else {
                            $audioProgress = max($audioProgress, $rawPct);
                            $overallPct = $isAudio 
                                ? min(80, max(5, (int) round(5 + ($audioProgress * 0.75))))
                                : min(85, max(75, (int) round(75 + ($audioProgress * 0.10))));
                            $stage = 'downloading_audio';
                            $message = "Downloading audio track (" . round($rawPct) . "%)...";
                        }

                        $this->updateTaskProgress($progressKey, [
                            'status' => 'processing',
                            'stage' => $stage,
                            'percent' => $overallPct,
                            'message' => $message,
                            'total_human' => $totalStr ? trim($totalStr) : null,
                            'speed_human' => $speedStr ? trim($speedStr) : null,
                            'eta_human' => $etaStr ? "ETA " . trim($etaStr) : null,
                            'stream' => $activeStream,
                        ]);
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->cleanTemporaryFiles($tempDir, $randomHash);
            $this->updateTaskProgress($progressKey, [
                'status' => 'failed',
                'stage' => 'error',
                'percent' => 0,
                'message' => 'Media processing timed out or encountered an execution failure.',
                'error' => 'Media processing timed out or encountered an execution failure.',
            ], true);
            Log::error('Media download process execution failed', \App\Services\Security\LogSanitizer::sanitizeContext([
                'error' => $e->getMessage(),
                'url' => $url,
                'formatId' => $formatId,
            ]));
            throw new MediaProcessingException('Download processing failed to complete in the allotted time.');
        }

        // Clear Windows filesystem cache for fresh stat lookups
        clearstatcache();

        // Find the generated final file
        $expectedExt = $isAudio ? 'mp3' : 'mp4';
        $finalFile = $tempDir . "/hzd_{$randomHash}.{$expectedExt}";

        if (!file_exists($finalFile)) {
            $allCandidates = glob($tempDir . "/hzd_{$randomHash}.*");
            foreach ($allCandidates as $candidate) {
                $candExt = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
                if (in_array($candExt, ['mp4', 'mkv', 'webm', 'mp3', 'm4a']) && !str_contains($candidate, '.f') && !str_contains($candidate, '.part') && !str_contains($candidate, '.temp')) {
                    $finalFile = $candidate;
                    break;
                }
            }
        }

        clearstatcache(true, $finalFile);

        $primaryError = $process->getErrorOutput() ?: '';
        if (str_contains(strtolower($primaryError), 'requested format is not available')) {
            $this->cleanTemporaryFiles($tempDir, $randomHash);
            throw new MediaProcessingException("The requested resolution format ({$formatId}) is not available for this media.");
        }

        // If primary attempt failed or produced an incomplete file, attempt targeted retry
        if (!$process->isSuccessful() || !file_exists($finalFile) || filesize($finalFile) < 10000) {
            $this->cleanTemporaryFiles($tempDir, $randomHash);

            Log::warning('Primary yt-dlp download incomplete or failed; attempting alternate client retry', \App\Services\Security\LogSanitizer::sanitizeContext([
                'exit_code' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
                'url' => $url,
                'format' => $formatId,
            ]));

            $fallbackCmd = [$python, '-m', 'yt_dlp'];
            if ($ffmpegBinary && file_exists($ffmpegBinary)) {
                $fallbackCmd = array_merge($fallbackCmd, ['--ffmpeg-location', $ffmpegBinary]);
            }
            $fallbackCmd = array_merge($fallbackCmd, [
                '--remote-components', 'ejs:github',
                '--js-runtimes', $jsRuntimeArg,
                '--progress-template', $progressTemplate,
                '--format-sort', 'res,vcodec:h264,vcodec:vp9,vcodec:av1,fps',
                '--http-chunk-size', '10M',
                '--newline',
                '--no-playlist',
                '--no-warnings',
                '--socket-timeout', '30',
                '--retries', '3',
                '--fragment-retries', '3',
            ]);

            if ($platformSlug === 'youtube' || str_contains(strtolower($url), 'youtube.com') || str_contains(strtolower($url), 'youtu.be')) {
                $fallbackCmd = array_merge($fallbackCmd, [
                    '--extractor-args', 'youtube:player_client=web_embedded,web,android_vr'
                ]);
            } elseif ($platformSlug === 'tiktok') {
                $fallbackCmd = array_merge($fallbackCmd, [
                    '--extractor-args', 'tiktok:api_hostname=api22-core-c-useast1a.tiktokv.com;app_version=20.2.1'
                ]);
            }

            if ($isAudio) {
                $fallbackCmd = array_merge($fallbackCmd, [
                    '--extract-audio',
                    '--audio-format', 'mp3',
                    '--audio-quality', '0',
                    '--postprocessor-args', 'ExtractAudio:-c:a libmp3lame -b:a 320k -id3v2_version 3',
                    '--output', $outputTemplate,
                    '--',
                    $url
                ]);
            } else {
                $fallbackCmd = array_merge($fallbackCmd, [
                    '--format', $this->buildFormatSelector($formatId),
                    '--merge-output-format', 'mp4',
                    '--output', $outputTemplate,
                    '--',
                    $url
                ]);
            }

            $fallbackProc = new Process($fallbackCmd, $tempDir, $env);
            $fallbackProc->setTimeout($timeoutSeconds);
            $fallbackProc->run();

            clearstatcache();

            if (!file_exists($finalFile)) {
                $allCandidates = glob($tempDir . "/hzd_{$randomHash}.*");
                foreach ($allCandidates as $candidate) {
                    $candExt = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
                    if (in_array($candExt, ['mp4', 'mkv', 'webm', 'mp3', 'm4a']) && !str_contains($candidate, '.f') && !str_contains($candidate, '.part') && !str_contains($candidate, '.temp')) {
                        $finalFile = $candidate;
                        break;
                    }
                }
            }
        }

        clearstatcache(true, $finalFile);

        if (!file_exists($finalFile) || filesize($finalFile) < 10000) {
            $this->cleanTemporaryFiles($tempDir, $randomHash);
            $err = $process->getErrorOutput() ?: ($fallbackProc ?? null)?->getErrorOutput();

            $this->updateTaskProgress($progressKey, [
                'status' => 'failed',
                'stage' => 'error',
                'percent' => 0,
                'message' => "The requested resolution format ({$formatId}) is not available on this media or could not be downloaded.",
                'error' => "The requested resolution format ({$formatId}) is not available on this media.",
            ], true);

            Log::error('Requested media stream was not found or could not be downloaded', \App\Services\Security\LogSanitizer::sanitizeContext([
                'exit_code' => $process->getExitCode(),
                'stderr' => $err,
                'format' => $formatId,
                'url' => $url,
            ]));

            throw new MediaProcessingException("The requested resolution format ({$formatId}) is not available for this media.");
        }

        // Clean up any remaining .part or segment files for this hash
        foreach (glob($tempDir . "/hzd_{$randomHash}*.part") as $partFile) {
            @unlink($partFile);
        }
        foreach (glob($tempDir . "/hzd_{$randomHash}*.temp") as $tempFile) {
            @unlink($tempFile);
        }

        // Universal Media Codec Normalization Layer: Intelligently ensures H.264 + AAC MP4 with faststart
        $filePath = $this->normalizeMediaCompatibility(
            $finalFile,
            $progressKey,
            $isAudio,
            $tempDir,
            $randomHash,
            $platformSlug,
            $formatId
        );
        $actualExtension = pathinfo($filePath, PATHINFO_EXTENSION);

        clearstatcache(true, $filePath);

        // Final FFprobe Validation before creating the download ticket
        $this->updateTaskProgress($progressKey, [
            'status' => 'processing',
            'stage' => 'validating',
            'percent' => 97,
            'message' => 'Validating media stream dimensions and audio tracks...',
            'speed_human' => null,
            'eta_human' => null,
        ], true);

        $probe = $this->probeMediaStream($filePath);

        if (!$isAudio) {
            if (empty($probe['width']) || empty($probe['height'])) {
                @unlink($filePath);
                throw new MediaProcessingException("Downloaded video failed stream integrity validation.");
            }

            // Mandatory Audio Track Verification for Video Downloads
            if (empty($probe['has_audio'])) {
                @unlink($filePath);
                Log::error('Video download audio verification FAIL — audio track missing', \App\Services\Security\LogSanitizer::sanitizeContext([
                    'format_id' => $formatId,
                    'url' => $url,
                    'file' => $filePath,
                ]));
                throw new MediaProcessingException("The downloaded video does not contain an audio track. Download aborted to protect media integrity.");
            }

            // Strict Resolution Tier Quality Validation
            $actualWidth = (int) $probe['width'];
            $actualHeight = (int) $probe['height'];
            $shortDim = min($actualWidth, $actualHeight);
            $longDim = max($actualWidth, $actualHeight);

            $tierPassed = match ($formatId) {
                // longDim = max(width, height) — works for both landscape AND portrait.
                // For landscape 1920×1080: longDim=1920, shortDim=1080.
                // For portrait 1080×1920: longDim=1920, shortDim=1080.   (same result — correct)
                // For portrait  608×1080: longDim=1080, shortDim=608.    (longDim >= 900 → PASS — fixed)
                // For portrait  720×1280: longDim=1280, shortDim=720.    (longDim >= 900 → PASS — fixed)
                'res_2160', 'res_4k'              => ($longDim >= 2000 || $shortDim >= 1800),
                'res_1440', 'res_2k'              => ($longDim >= 1300 || $shortDim >= 1100),
                'res_1080', 'tiktok_hd', 'fb_hd' => ($longDim >= 900  || $shortDim >= 700),
                'res_720',  'best_video'          => ($longDim >= 600  || $shortDim >= 500),
                'res_480',  'tiktok_sd'           => ($longDim >= 400  || $shortDim >= 330),
                'fb_sd',    'res_360'             => ($longDim >= 300  || $shortDim >= 250),
                'res_240'                         => ($longDim >= 200  || $shortDim >= 160),
                'res_144'                         => true,
                default                           => true,
            };

            if (!$tierPassed) {
                @unlink($filePath);
                Log::error('Resolution quality validation FAIL', \App\Services\Security\LogSanitizer::sanitizeContext([
                    'format_id' => $formatId,
                    'url' => $url,
                    'expected_tier' => $formatId,
                    'actual_dimensions' => "{$actualWidth}x{$actualHeight}",
                ]));
                throw new MediaProcessingException("Resolution quality validation failed: requested {$formatId}, but obtained {$actualWidth}x{$actualHeight}. Download aborted to protect quality integrity.");
            }
        } else {
            // Validate MP3 Audio Stream
            if (empty($probe['has_audio']) && ($probe['audio_codec'] ?? '') === 'unknown') {
                @unlink($filePath);
                throw new MediaProcessingException("Downloaded audio failed stream integrity validation.");
            }
        }

        clearstatcache(true, $filePath);
        $fileSize = filesize($filePath);
        $processingTimeMs = (int) round((microtime(true) - $startTime) * 1000);

        Log::info('Media processing format selection and verification PASS', \App\Services\Security\LogSanitizer::sanitizeContext([
            'url' => $url,
            'user_selected_format' => $formatId,
            'format_selector' => !$isAudio ? $this->buildFormatSelector($formatId) : 'extract-audio mp3',
            'final_file_path' => $filePath,
            'file_size' => $fileSize,
            'probed_resolution' => !$isAudio ? "{$probe['width']}x{$probe['height']}" : 'audio',
            'video_codec' => $probe['codec'] ?? null,
            'audio_codec' => $probe['audio_codec'] ?? ($isAudio ? 'mp3' : null),
            'has_audio' => $probe['has_audio'] ?? ($isAudio ? true : false),
            'duration' => $probe['duration'] ?? null,
            'validation_result' => 'PASS',
        ]));

        // Generate download ticket with 60-minute lifetime
        $ticketId = Str::uuid()->toString();
        $ticketData = [
            'file_path' => $filePath,
            'filename' => "horizon_{$platformSlug}_" . time() . ".{$actualExtension}",
            'mime' => $isAudio ? 'audio/mpeg' : 'video/mp4',
            'file_size' => $fileSize,
            'created_at' => now()->timestamp,
        ];

        Cache::put("download_ticket:{$ticketId}", $ticketData, now()->addMinutes((int) config('media.temp_file_lifetime_minutes', 60)));

        $this->updateTaskProgress($progressKey, [
            'status' => 'completed',
            'stage' => 'ready',
            'percent' => 100,
            'message' => 'Media ready! Starting your download...',
            'download_url' => route('media.download.stream', ['ticket' => $ticketId], false),
            'filename' => $ticketData['filename'],
            'filesize' => $fileSize,
            'ticket_id' => $ticketId,
            'downloaded_bytes' => $fileSize,
            'total_bytes' => $fileSize,
            'downloaded_human' => self::formatBytes($fileSize),
            'total_human' => self::formatBytes($fileSize),
            'speed_human' => null,
            'eta_human' => null,
        ], true);

        return [
            'ticket_id' => $ticketId,
            'download_url' => route('media.download.stream', ['ticket' => $ticketId], false),
            'filename' => $ticketData['filename'],
            'filesize' => $fileSize,
            'processing_time_ms' => $processingTimeMs,
        ];
    }

    /**
     * Dedicated direct stream downloader and universal transcoder for TikTok.
     */
    protected function processTikTokDownload(string $url, string $formatId, ?string $progressKey, float $startTime, string $randomHash): array
    {
        $tempDir = rtrim(str_replace('\\', '/', $this->ensureTempDirectory()), '/');
        $isAudio = ($formatId === 'audio_mp3');
        $ffmpegBinary = config('media.ffmpeg_binary');

        $this->updateTaskProgress($progressKey, [
            'status' => 'processing',
            'stage' => 'downloading',
            'percent' => 20,
            'message' => 'Connecting to high-speed TikTok media server...',
            'speed_human' => null,
            'eta_human' => null,
        ], true);

        $extractor = app(\App\Services\Media\Extractors\TikTokExtractor::class);
        $metadata = $extractor->extractMetadata($url);
        
        $streamUrl = null;
        if ($isAudio) {
            foreach ($metadata->formats as $fmt) {
                if ($fmt->formatId === 'audio_mp3' && !empty($fmt->directUrl)) {
                    $streamUrl = $fmt->directUrl;
                    break;
                }
            }
        } else {
            // 1. Search for the exact requested format
            foreach ($metadata->formats as $fmt) {
                if ($fmt->formatId === $formatId && !empty($fmt->directUrl)) {
                    $streamUrl = $fmt->directUrl;
                    break;
                }
            }

            // 2. If an SD tier was requested (tiktok_sd, res_480, res_360, res_240), find tiktok_sd
            if (!$streamUrl && in_array($formatId, ['tiktok_sd', 'res_480', 'res_360', 'res_240'], true)) {
                foreach ($metadata->formats as $fmt) {
                    if ($fmt->formatId === 'tiktok_sd' && !empty($fmt->directUrl)) {
                        $streamUrl = $fmt->directUrl;
                        break;
                    }
                }
            }

            // 3. Fallback to tiktok_hd
            if (!$streamUrl) {
                foreach ($metadata->formats as $fmt) {
                    if ($fmt->formatId === 'tiktok_hd' && !empty($fmt->directUrl)) {
                        $streamUrl = $fmt->directUrl;
                        break;
                    }
                }
            }
        }

        if (!$streamUrl && !empty($metadata->formats[0]->directUrl)) {
            $streamUrl = $metadata->formats[0]->directUrl;
        }

        if ($streamUrl) {
            $rawPath = $tempDir . "/hzd_raw_{$randomHash}." . ($isAudio ? 'mp3' : 'mp4');
            $finalPath = $tempDir . "/hzd_opt_{$randomHash}." . ($isAudio ? 'mp3' : 'mp4');

            $this->updateTaskProgress($progressKey, [
                'status' => 'processing',
                'stage' => 'downloading',
                'percent' => 45,
                'message' => 'Streaming TikTok media...',
            ], true);

            // Download stream chunks using SafeRedirectResolver with DNS pinning and redirect verification
            try {
                $this->safeRedirectResolver->downloadStreamToFile($streamUrl, $rawPath);
            } catch (\Throwable $e) {
                Log::warning('Direct TikTok stream download failure', \App\Services\Security\LogSanitizer::sanitizeContext([
                    'error' => $e->getMessage(),
                ]));
            }


            clearstatcache(true, $rawPath);

            if (file_exists($rawPath) && filesize($rawPath) > 10000) {
                // Universal Media Codec Normalization Layer: Intelligently ensures H.264 + AAC MP4 with faststart
                $filePath = $this->normalizeMediaCompatibility(
                    $rawPath,
                    $progressKey,
                    $isAudio,
                    $tempDir,
                    $randomHash,
                    'tiktok',
                    $formatId
                );

                clearstatcache(true, $filePath);
                $fileSize = filesize($filePath);
                $actualExtension = $isAudio ? 'mp3' : 'mp4';
                $ticketId = Str::uuid()->toString();
                $ticketData = [
                    'file_path' => $filePath,
                    'filename' => "horizon_tiktok_" . time() . ".{$actualExtension}",
                    'mime' => $isAudio ? 'audio/mpeg' : 'video/mp4',
                    'file_size' => $fileSize,
                    'created_at' => now()->timestamp,
                ];

                Cache::put("download_ticket:{$ticketId}", $ticketData, now()->addMinutes((int) config('media.temp_file_lifetime_minutes', 60)));

                $this->updateTaskProgress($progressKey, [
                    'status' => 'completed',
                    'stage' => 'ready',
                    'percent' => 100,
                    'message' => 'Media ready! Starting your download...',
                    'download_url' => route('media.download.stream', ['ticket' => $ticketId], false),
                    'filename' => $ticketData['filename'],
                    'filesize' => $fileSize,
                    'ticket_id' => $ticketId,
                    'downloaded_bytes' => $fileSize,
                    'total_bytes' => $fileSize,
                    'downloaded_human' => self::formatBytes($fileSize),
                    'total_human' => self::formatBytes($fileSize),
                ], true);

                return [
                    'ticket_id' => $ticketId,
                    'download_url' => route('media.download.stream', ['ticket' => $ticketId], false),
                    'filename' => $ticketData['filename'],
                    'filesize' => $fileSize,
                    'processing_time_ms' => (int) round((microtime(true) - $startTime) * 1000),
                ];
            }
        }

        // Fallback to generic yt-dlp flow if direct stream could not be obtained
        return $this->processGenericDownload($url, $formatId, 'tiktok', $progressKey, $startTime, $randomHash);
    }

    /**
     * Platform-Agnostic Universal Media Codec Compatibility & Normalization Layer.
     * 
     * Ensures all downloaded videos produce universally playable H.264 + AAC MP4 containers
     * with faststart progressive download support.
     * 
     * Intelligently avoids re-encoding when media is already H.264 + AAC.
     * Transcodes HEVC/H.265, VP9, AV1, and incompatible audio streams to H.264 + AAC while
     * strictly preserving original resolution, frame rate, aspect ratio, and audio channels.
     *
     * Emits real-time transcoding progress to the frontend.
     */
    public function normalizeMediaCompatibility(
        string $inputPath,
        ?string $progressKey,
        bool $isAudio,
        string $tempDir,
        string $randomHash,
        string $platformSlug = 'media',
        string $formatId = 'best'
    ): string {
        clearstatcache(true, $inputPath);
        if (!file_exists($inputPath) || filesize($inputPath) < 1000) {
            throw new MediaProcessingException("Source media file was empty or could not be found.");
        }

        $ffmpegBinary = config('media.ffmpeg_binary');
        if (!$ffmpegBinary || !file_exists($ffmpegBinary)) {
            $ffmpegBinary = 'ffmpeg';
        }

        // 1. Initial FFprobe Pre-Audit to inspect source streams
        $preProbe = $this->probeMediaStream($inputPath);
        if (empty($preProbe)) {
            Log::warning('FFprobe pre-audit failed to parse input stream metadata', ['file' => $inputPath]);
        }

        $sourceVideoCodec = strtolower($preProbe['codec'] ?? 'unknown');
        $sourceAudioCodec = strtolower($preProbe['audio_codec'] ?? 'unknown');
        $hasAudio = (bool) ($preProbe['has_audio'] ?? false);
        $duration = (float) ($preProbe['duration'] ?? 0);
        $sourceWidth = (int) ($preProbe['width'] ?? 0);
        $sourceHeight = (int) ($preProbe['height'] ?? 0);
        $sourceFps = $preProbe['fps'] ?? null;
        $sourceSize = filesize($inputPath);

        Log::info('Media Normalization Pre-Audit', [
            'platform' => $platformSlug,
            'format_id' => $formatId,
            'video_codec' => $sourceVideoCodec,
            'audio_codec' => $sourceAudioCodec,
            'has_audio' => $hasAudio,
            'resolution' => "{$sourceWidth}x{$sourceHeight}",
            'duration' => $duration,
            'size_bytes' => $sourceSize,
        ]);

        $outputExt = $isAudio ? 'mp3' : 'mp4';
        $outputPath = $tempDir . "/hzd_opt_{$randomHash}.{$outputExt}";
        $timeoutSeconds = config('media.task_timeout_seconds', 900);

        if ($isAudio) {
            // Audio-only pipeline: MP3 320k with ID3v2 metadata
            $needsAudioTranscode = ($sourceAudioCodec !== 'mp3');
            if (!$needsAudioTranscode && pathinfo($inputPath, PATHINFO_EXTENSION) === 'mp3') {
                // Already pristine MP3
                return $inputPath;
            }

            $this->updateTaskProgress($progressKey, [
                'status' => 'processing',
                'stage' => 'transcoding',
                'percent' => 88,
                'message' => 'Transcoding pristine MP3 audio track (320kbps)...',
                'speed_human' => null,
                'eta_human' => null,
            ], true);

            $ffmpegCmd = [
                $ffmpegBinary, '-y',
                '-i', $inputPath,
                '-vn',
                '-c:a', 'libmp3lame',
                '-b:a', '320k',
                '-af', 'aresample=async=1000:first_pts=0',
                '-id3v2_version', '3',
                '-progress', 'pipe:1',
                $outputPath
            ];
        } else {
            // Codec compatibility policy:
            // H.264/AVC  → always stream-copy (universally compatible)
            // VP9 / AV1  → stream-copy ONLY for resolutions above 1080p (1440p, 2160p);
            //              transcode to H.264 for ≤1080p for mobile/iOS Gallery compatibility.
            //              Transcoding 4K VP9→H264 is impractical (20-60+ min), so we keep
            //              VP9/AV1 at high resolutions and accept the reduced mobile compatibility.
            // HEVC/H.265 → always transcode to H.264 (current behavior, unchanged)
            // tiktok_sd  → always transcode + downscale (current behavior, unchanged)
            $isHighResolution     = ($sourceWidth > 1920 || $sourceHeight > 1920);
            $isH264Native         = in_array($sourceVideoCodec, ['h264', 'avc1', 'avc'], true);
            $isVp9OrAv1           = in_array($sourceVideoCodec, ['vp9', 'vp09', 'av1', 'av01'], true);
            $isAudioCompatible    = !$hasAudio || in_array($sourceAudioCodec, ['aac', 'mp4a.40.2', 'mp4a.40.5'], true);
            $sourceAudioChannels  = (int) ($preProbe['audio_channels'] ?? 2);
            $needsAudioDownmix    = ($hasAudio && $sourceAudioChannels > 2); // 5.1 → stereo for mobile

            // VP9/AV1: stream-copy only when resolution exceeds 1080p
            $isVideoDirectCompatible =
                ($isH264Native && $formatId !== 'tiktok_sd')
                || ($isVp9OrAv1 && $isHighResolution && $formatId !== 'tiktok_sd');

            if ($isVideoDirectCompatible) {
                $msg = $isAudioCompatible && !$needsAudioDownmix
                    ? 'Optimizing MP4 container for universal playback (faststart)...'
                    : 'Converting audio to standard AAC stereo and optimizing MP4 container...';

                $this->updateTaskProgress($progressKey, [
                    'status'  => 'processing',
                    'stage'   => 'optimizing',
                    'percent' => 92,
                    'message' => $msg,
                    'speed_human' => null,
                    'eta_human'   => null,
                ], true);

                $ffmpegCmd = [
                    $ffmpegBinary, '-y',
                    '-i', $inputPath,
                    '-map', '0:v:0',
                    '-map', '0:a:0?',
                    '-c:v', 'copy',
                ];

                if ($isAudioCompatible && !$needsAudioDownmix) {
                    $ffmpegCmd[] = '-c:a';
                    $ffmpegCmd[] = 'copy';
                } else {
                    $ffmpegCmd[] = '-c:a';
                    $ffmpegCmd[] = 'aac';
                    $ffmpegCmd[] = '-b:a';
                    $ffmpegCmd[] = '192k';
                    if ($needsAudioDownmix) {
                        // Downmix 5.1/multi-channel → stereo for mobile player compatibility
                        $ffmpegCmd[] = '-ac';
                        $ffmpegCmd[] = '2';
                    }
                }

                $ffmpegCmd[] = '-movflags';
                $ffmpegCmd[] = '+faststart';
                $ffmpegCmd[] = $outputPath;
            } else {
                // Incompatible video codecs (VP9/AV1 at ≤1080p, HEVC, other) or tiktok_sd:
                // Fast transcode to universal H.264. Resolution (width×height) is always
                // preserved — only the codec changes. No -vf scale filter is applied here.
                $isTikTokSd = ($formatId === 'tiktok_sd');
                $targetMsg = $isTikTokSd
                    ? "Scaling and optimizing video to standard definition (SD)..."
                    : "Converting {$sourceVideoCodec} video to universal H.264 (preserving {$sourceWidth}x{$sourceHeight})...";

                $this->updateTaskProgress($progressKey, [
                    'status'      => 'processing',
                    'stage'       => 'transcoding_video',
                    'percent'     => 86,
                    'message'     => $targetMsg,
                    'speed_human' => null,
                    'eta_human'   => null,
                ], true);

                $ffmpegCmd = [
                    $ffmpegBinary, '-y',
                    '-i', $inputPath,
                    '-map', '0:v:0',
                    '-map', '0:a:0?',
                    '-c:v', 'libx264',
                    '-crf', '22',
                    '-preset', 'veryfast',
                    '-threads', '0',
                    '-pix_fmt', 'yuv420p',
                    '-profile:v', 'high',
                ];

                if ($isTikTokSd) {
                    // Proportional downscale to 480p SD while preserving aspect ratio, never upscaling, and ensuring even pixel dimensions
                    $ffmpegCmd[] = '-vf';
                    $ffmpegCmd[] = "scale='trunc(min(1,480/min(iw,ih))*iw/2)*2:trunc(min(1,480/min(iw,ih))*ih/2)*2'";
                }

                $ffmpegCmd = array_merge($ffmpegCmd, [
                    '-c:a', 'aac',
                    '-b:a', '192k',
                ]);

                if ($needsAudioDownmix) {
                    // Downmix 5.1/multi-channel → stereo for mobile player compatibility
                    $ffmpegCmd[] = '-ac';
                    $ffmpegCmd[] = '2';
                }

                $ffmpegCmd = array_merge($ffmpegCmd, [
                    '-movflags', '+faststart',
                    '-progress', 'pipe:1',
                    $outputPath,
                ]);
            }
        }

        // Self-heartbeat: the background process writes its own heartbeat before
        // the synchronous FFmpeg run. During stream-copy (no -progress pipe output)
        // the frontend poll is the only other heartbeat source; if the browser tab
        // is backgrounded on mobile, polls can stall for 60s+, risking the
        // heartbeat timeout. Writing here ensures the task survives the FFmpeg pass.
        if ($progressKey) {
            $this->updateTaskProgress($progressKey, ['last_heartbeat_touch' => true], false);
        }

        // Execute FFmpeg normalization process with real-time progress parsing
        $process = new Process($ffmpegCmd, $tempDir);
        $process->setTimeout($timeoutSeconds);

        $lastProgressTime = 0.0;
        try {
            $process->run(function ($type, $buffer) use ($progressKey, $duration, $isAudio, &$lastProgressTime, $sourceVideoCodec, $sourceWidth, $sourceHeight) {
                if (!$progressKey || !is_string($buffer)) {
                    return;
                }

                $now = microtime(true);
                if (($now - $lastProgressTime) < 0.20) {
                    return;
                }

                // Parse key=value pairs from FFmpeg -progress pipe:1 output
                $lines = preg_split('/[\r\n]+/', $buffer);
                $progressData = [];
                foreach ($lines as $line) {
                    $line = trim($line);
                    if (str_contains($line, '=')) {
                        [$k, $v] = explode('=', $line, 2);
                        $progressData[trim($k)] = trim($v);
                    }
                }

                if (isset($progressData['out_time_us']) || isset($progressData['out_time'])) {
                    $outTimeSeconds = 0.0;
                    if (isset($progressData['out_time_us'])) {
                        $outTimeSeconds = ((float) $progressData['out_time_us']) / 1000000.0;
                    } elseif (isset($progressData['out_time'])) {
                        // format: HH:MM:SS.micro
                        $parts = explode(':', $progressData['out_time']);
                        if (count($parts) === 3) {
                            $outTimeSeconds = (((float) $parts[0]) * 3600) + (((float) $parts[1]) * 60) + ((float) $parts[2]);
                        }
                    }

                    $speedStr = isset($progressData['speed']) ? trim($progressData['speed']) : null;
                    $fpsStr = isset($progressData['fps']) ? trim($progressData['fps']) : null;
                    $frame = isset($progressData['frame']) ? (int) $progressData['frame'] : 0;

                    if ($duration > 0 && $outTimeSeconds > 0) {
                        $transPct = min(100.0, max(0.0, ($outTimeSeconds / $duration) * 100.0));
                        // Transcoding stage weighted from 86% to 96%
                        $overallPct = min(96, max(86, (int) round(86 + ($transPct * 0.10))));

                        $etaSec = null;
                        if (!empty($speedStr) && is_numeric(rtrim($speedStr, 'x')) && ((float) rtrim($speedStr, 'x')) > 0) {
                            $speedMultiplier = (float) rtrim($speedStr, 'x');
                            $remainingSec = max(0, $duration - $outTimeSeconds);
                            $etaSec = (int) round($remainingSec / $speedMultiplier);
                        }

                        $msg = "Transcoding video to standard H.264 (" . round($transPct) . "%)...";
                        if ($frame > 0 && !empty($fpsStr)) {
                            $msg = "Transcoding to H.264 (Frame {$frame}, {$fpsStr} fps)...";
                        }

                        $this->updateTaskProgress($progressKey, [
                            'status' => 'processing',
                            'stage' => 'transcoding_video',
                            'percent' => $overallPct,
                            'message' => $msg,
                            'speed_human' => $speedStr ? ($speedStr . ' speed') : null,
                            'eta' => $etaSec,
                            'eta_human' => $etaSec ? self::formatEta($etaSec) : null,
                        ]);
                        $lastProgressTime = $now;
                    }
                }
            });
        } catch (\Throwable $e) {
            @unlink($outputPath);
            Log::error('FFmpeg normalization execution error', \App\Services\Security\LogSanitizer::sanitizeContext(['error' => $e->getMessage()]));
            throw new MediaProcessingException("Failed during media normalization pass: " . $e->getMessage());
        }

        clearstatcache(true, $outputPath);

        if (!$process->isSuccessful() || !file_exists($outputPath) || filesize($outputPath) < 10000) {
            @unlink($outputPath);
            $errOutput = $process->getErrorOutput() ?: $process->getOutput();
            Log::error('FFmpeg normalization process failed', \App\Services\Security\LogSanitizer::sanitizeContext([
                'exit_code' => $process->getExitCode(),
                'stderr' => $errOutput,
                'cmd' => implode(' ', $ffmpegCmd),
            ]));
            throw new MediaProcessingException("Media compatibility normalization failed to generate valid output.");
        }

        // 3. Strict Post-Audit FFprobe Validation
        $this->updateTaskProgress($progressKey, [
            'status' => 'processing',
            'stage' => 'validating',
            'percent' => 97,
            'message' => 'Validating media stream dimensions and audio tracks...',
            'speed_human' => null,
            'eta_human' => null,
        ], true);

        $postProbe = $this->probeMediaStream($outputPath);

        if (empty($postProbe)) {
            @unlink($outputPath);
            throw new MediaProcessingException("Final output media failed stream inspection.");
        }

        if (!$isAudio) {
            $finalVideoCodec = strtolower($postProbe['codec'] ?? '');
            $finalAudioCodec = strtolower($postProbe['audio_codec'] ?? '');
            $finalHasAudio = (bool) ($postProbe['has_audio'] ?? false);
            $finalWidth = (int) ($postProbe['width'] ?? 0);
            $finalHeight = (int) ($postProbe['height'] ?? 0);

            if ($finalWidth <= 0 || $finalHeight <= 0) {
                @unlink($outputPath);
                throw new MediaProcessingException("Final normalized video has invalid dimensions ({$finalWidth}x{$finalHeight}).");
            }

            // Verify video codec is a valid web-compatible standard (H.264, HEVC, VP9, AV1)
            $validOutputCodecs = ['h264', 'avc1', 'avc', 'hevc', 'h265', 'hev1', 'hvc1', 'vp9', 'vp09', 'av1', 'av01'];
            if (!in_array($finalVideoCodec, $validOutputCodecs, true)) {
                @unlink($outputPath);
                Log::error('Media Normalization failed — output video codec is unsupported', \App\Services\Security\LogSanitizer::sanitizeContext([
                    'actual' => $finalVideoCodec,
                ]));
                throw new MediaProcessingException("Video normalization failed to produce compatible MP4 output ({$finalVideoCodec}).");
            }

            // Verify audio track was preserved if source contained audio
            if ($hasAudio && (!$finalHasAudio || $finalAudioCodec === 'none')) {
                @unlink($outputPath);
                Log::error('Media Normalization failed — audio track lost during normalization', \App\Services\Security\LogSanitizer::sanitizeContext([
                    'source_audio' => $sourceAudioCodec,
                    'post_has_audio' => $finalHasAudio,
                ]));
                throw new MediaProcessingException("The downloaded video audio track was lost during processing. Download aborted to protect media integrity.");
            }

            Log::info('Media Normalization Successful', \App\Services\Security\LogSanitizer::sanitizeContext([
                'platform' => $platformSlug,
                'source_codec' => $sourceVideoCodec,
                'output_codec' => $finalVideoCodec,
                'source_audio' => $sourceAudioCodec,
                'output_audio' => $finalAudioCodec,
                'source_size' => $sourceSize,
                'output_size' => filesize($outputPath),
                'resolution' => "{$finalWidth}x{$finalHeight}",
                'fps' => $postProbe['fps'] ?? $sourceFps,
                'duration' => $postProbe['duration'] ?? $duration,
            ]));
        }

        // Clean up input file if it was different from output path
        if ($inputPath !== $outputPath && file_exists($inputPath)) {
            @unlink($inputPath);
        }

        return $outputPath;
    }

    /**
     * Clean all temporary fragments for a specific hash.
     */
    protected function cleanTemporaryFiles(string $tempDir, string $randomHash): void
    {
        foreach (glob($tempDir . "/hzd*{$randomHash}*") as $f) {
            @unlink($f);
        }
    }

    /**
     * Stream a temporary file using the ticket ID, and log download activity.
     */
    public function streamFile(string $ticketId, ?string $clientIp = null): BinaryFileResponse
    {
        @set_time_limit(0);
        @ini_set('zlib.output_compression', 'Off');

        $ticketData = Cache::get("download_ticket:{$ticketId}");

        if (!$ticketData || !isset($ticketData['file_path'])) {
            abort(404, 'Download link has expired or the file is no longer available. Please request a new download.');
        }

        $filePath = $ticketData['file_path'];
        clearstatcache(true, $filePath);

        if (!file_exists($filePath)) {
            abort(404, 'Download file is no longer available on the server. Please request a new download.');
        }

        $rawFilename = $ticketData['filename'] ?? 'download.mp4';
        $fileSize = filesize($filePath);

        if ($fileSize <= 0) {
            abort(500, 'The requested media file is empty or corrupted.');
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $cleanBase = preg_replace('/[^\w\-\.]+/u', '_', pathinfo($rawFilename, PATHINFO_FILENAME));
        $cleanFilename = "{$cleanBase}.{$ext}";

        $mime = match ($ext) {
            'mp4' => 'video/mp4',
            'mp3' => 'audio/mpeg',
            'webm' => 'video/webm',
            'm4a' => 'audio/mp4',
            default => 'application/octet-stream',
        };

        if ($clientIp) {
            dispatch(function () use ($ticketData, $clientIp) {
                $this->logDownloadEvent($ticketData, $clientIp);
            })->afterResponse();
        }

        return response()->download($filePath, $cleanFilename, [
            'Content-Type' => $mime,
            'Content-Length' => (string) $fileSize,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Purge temporary files older than the configured threshold (60 minutes).
     */
    public function cleanupOldTempFiles(): int
    {
        $tempPath = $this->ensureTempDirectory();
        $lifetimeMinutes = config('media.temp_file_lifetime_minutes', 60);
        $thresholdTime = now()->subMinutes($lifetimeMinutes)->timestamp;
        $deletedCount = 0;

        clearstatcache();
        $files = File::files($tempPath);
        foreach ($files as $file) {
            if ($file->getMTime() < $thresholdTime) {
                File::delete($file->getRealPath());
                $deletedCount++;
            }
        }

        return $deletedCount;
    }

    /**
     * Log statistics in download_logs table.
     */
    protected function logDownloadEvent(array $ticketData, string $clientIp): void
    {
        try {
            DownloadLog::create([
                'platform_id' => null,
                'url_hash' => hash('sha256', $ticketData['filename'] ?? 'file'),
                'status' => 'completed',
                'format' => pathinfo($ticketData['filename'] ?? 'mp4', PATHINFO_EXTENSION),
                'file_size' => $ticketData['file_size'] ?? 0,
                'ip_hash' => hash('sha256', $clientIp),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to record download log', \App\Services\Security\LogSanitizer::sanitizeContext(['error' => $e->getMessage()]));
        }
    }

    /**
     * Inspect and validate media stream parameters using ffprobe.
     */
    public function probeMediaStream(string $filePath): array
    {
        clearstatcache(true, $filePath);
        if (!file_exists($filePath) || filesize($filePath) < 1000) {
            return [];
        }

        $ffprobeBinary = config('media.ffprobe_binary', 'ffprobe');
        $probeCmd = [
            $ffprobeBinary,
            '-v', 'error',
            '-show_entries', 'stream=index,codec_type,codec_name,width,height,channels,r_frame_rate,duration',
            '-of', 'json',
            $filePath
        ];

        try {
            $process = new Process($probeCmd);
            $process->setTimeout(20);
            $process->run();

            if ($process->isSuccessful()) {
                $json = json_decode($process->getOutput(), true);
                $result = [
                    'width' => 0,
                    'height' => 0,
                    'codec' => 'unknown',
                    'fps' => null,
                    'has_audio' => false,
                    'audio_codec' => null,
                    'audio_channels' => 0,
                    'duration' => null,
                ];

                if (!empty($json['streams']) && is_array($json['streams'])) {
                    foreach ($json['streams'] as $stream) {
                        $type = $stream['codec_type'] ?? '';
                        if ($type === 'video' && empty($result['width'])) {
                            $result['width'] = (int) ($stream['width'] ?? 0);
                            $result['height'] = (int) ($stream['height'] ?? 0);
                            $result['codec'] = $stream['codec_name'] ?? 'unknown';
                            $result['fps'] = $stream['r_frame_rate'] ?? null;
                            if (!empty($stream['duration'])) {
                                $result['duration'] = (float) $stream['duration'];
                            }
                        } elseif ($type === 'audio') {
                            $result['has_audio'] = true;
                            $result['audio_codec'] = $stream['codec_name'] ?? 'unknown';
                            $result['audio_channels'] = (int) ($stream['channels'] ?? 2);
                            if (empty($result['duration']) && !empty($stream['duration'])) {
                                $result['duration'] = (float) $stream['duration'];
                            }
                        }
                    }
                }

                return $result;
            }
        } catch (\Throwable $e) {
            Log::warning('FFprobe media stream inspection failed', \App\Services\Security\LogSanitizer::sanitizeContext(['file' => $filePath, 'error' => $e->getMessage()]));
        }

        return [];
    }

    /**
     * Build an exact, quality-guaranteed stream selector for the chosen format ID.
     * Prevents silent downscaling by strictly targeting the requested resolution tier.
     */
    public function buildFormatSelector(string $formatId): string
    {
        return match ($formatId) {
            'res_2160', 'res_4k' => 'bestvideo[height=2160]+bestaudio/bestvideo[width=2160]+bestaudio/bestvideo[height=3840]+bestaudio/bestvideo[width=3840]+bestaudio/bestvideo[height<=2160][height>=2000]+bestaudio/bestvideo[width<=2160][width>=2000]+bestaudio/bestvideo[width<=3840][width>=3600]+bestaudio/bestvideo[height<=3840][height>=3600]+bestaudio',
            'res_1440', 'res_2k' => 'bestvideo[height=1440]+bestaudio/bestvideo[width=1440]+bestaudio/bestvideo[height=2560]+bestaudio/bestvideo[width=2560]+bestaudio/bestvideo[height<=1440][height>=1300]+bestaudio/bestvideo[width<=1440][width>=1300]+bestaudio/bestvideo[width<=2560][width>=2300]+bestaudio/bestvideo[height<=2560][height>=2300]+bestaudio',
            'res_1080', 'tiktok_hd', 'fb_hd' => 'bestvideo[height=1080]+bestaudio/bestvideo[width=1080]+bestaudio/bestvideo[height=1920]+bestaudio/bestvideo[width=1920]+bestaudio/bestvideo[height<=1920][height>=1600]+bestaudio/bestvideo[width<=1920][width>=1600]+bestaudio/bestvideo[width<=1080][width>=900]+bestaudio/bestvideo[height<=1080][height>=900]+bestaudio',
            'res_720', 'best_video' => 'bestvideo[height=720]+bestaudio/bestvideo[width=720]+bestaudio/bestvideo[height=1280]+bestaudio/bestvideo[width=1280]+bestaudio/bestvideo[height<=1280][height>=1000]+bestaudio/bestvideo[width<=1280][width>=1000]+bestaudio/bestvideo[width<=720][width>=600]+bestaudio/bestvideo[height<=720][height>=600]+bestaudio',
            'res_480', 'tiktok_sd' => 'bestvideo[height=480]+bestaudio/bestvideo[width=480]+bestaudio/bestvideo[height=854]+bestaudio/bestvideo[width=854]+bestaudio/bestvideo[height<=854][height>=700]+bestaudio/bestvideo[width<=854][width>=700]+bestaudio/bestvideo[width<=540][width>=400]+bestaudio/bestvideo[height<=480][height>=400]+bestaudio',
            'fb_sd' => 'bestvideo[width<=540][width>=300]+bestaudio/bestvideo[height<=540][height>=300]+bestaudio/bestvideo[height<=480]+bestaudio/bestvideo[width<=480]+bestaudio/best[height<=480]/best[width<=480]/bestvideo[height<=360]+bestaudio/bestvideo[width<=360]+bestaudio/best[height<=360]/best[width<=360]/best[format_id=sd]/best',
            'res_360' => 'bestvideo[height=360]+bestaudio/bestvideo[width=360]+bestaudio/bestvideo[height=640]+bestaudio/bestvideo[width=640]+bestaudio/bestvideo[height<=360][height>=300]+bestaudio/bestvideo[width<=360][width>=300]+bestaudio/bestvideo[height<=640][height>=500]+bestaudio/bestvideo[width<=640][width>=500]+bestaudio/18',
            'res_240' => 'bestvideo[height<=240]+bestaudio/bestvideo[width<=240]+bestaudio/bestvideo[height<=426][height>=360]+bestaudio/bestvideo[width<=426][width>=360]+bestaudio',
            'res_144' => 'bestvideo[height<=144]+bestaudio/bestvideo[width<=144]+bestaudio/bestvideo[height<=256]+bestaudio/bestvideo[width<=256]+bestaudio',
            default => 'bestvideo+bestaudio',
        };
    }
}
