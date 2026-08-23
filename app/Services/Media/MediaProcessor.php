<?php

namespace App\Services\Media;

use App\Contracts\PreparationProgressReporter;
use App\Exceptions\LeaseLostException;
use App\Exceptions\MediaDeadlineExceededException;
use App\Exceptions\MediaProcessingException;
use App\Exceptions\PreparationCancelledException;

use App\Models\DownloadLog;
use App\Services\Security\LogSanitizer;
use App\Services\Security\SafeRedirectResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Process\Process;

class MediaProcessor
{
    public float $heartbeatIntervalSeconds = 2.0;
    public float $deadlineHeadroomSeconds = 10.0;

    public function __construct(

        protected ?SafeRedirectResolver $safeRedirectResolver = null
    ) {
        $this->safeRedirectResolver = $safeRedirectResolver ?? app(SafeRedirectResolver::class);
    }


    /**
     * Resolve or instantiate a PreparationProgressReporter.
     */
    protected function resolveReporter(?PreparationProgressReporter $reporter): PreparationProgressReporter
    {
        return $reporter ?? new NullPreparationProgressReporter();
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
     * Returns the prepared artifact metadata without publishing a public download ticket.
     *
     * @throws MediaProcessingException|PreparationCancelledException|LeaseLostException
     */
    public function processDownload(
        string $url,
        string $formatId,
        string $platformSlug,
        ?PreparationProgressReporter $reporter = null
    ): array {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $activeReporter = $this->resolveReporter($reporter);
        $this->ensureTempDirectory();
        $startTime = microtime(true);
        $overallTimeoutSeconds = (int) config('media.process_timeout_seconds', 1200);
        $overallDeadline = $startTime + $overallTimeoutSeconds;
        $randomHash = Str::random(24);

        $activeReporter->report([
            'status' => 'processing',
            'stage' => 'initializing',
            'percent' => 5,
            'message' => 'Connecting to video source & resolving streams...',
            'speed_human' => null,
            'eta_human' => null,
        ], true);

        if ($platformSlug === 'tiktok') {
            try {
                return $this->processTikTokDownload($url, $formatId, $activeReporter, $startTime, $overallDeadline, $randomHash);
            } catch (\Throwable $e) {
                if ($e instanceof PreparationCancelledException || $e instanceof LeaseLostException || $e instanceof MediaProcessingException) {
                    throw $e;
                }
                Log::warning('TikTok direct stream fallback triggered', LogSanitizer::sanitizeContext([
                    'error' => $e->getMessage(),
                ]));
            }

        }

        return $this->processGenericDownload($url, $formatId, $platformSlug, $activeReporter, $startTime, $overallDeadline, $randomHash);
    }

    protected function processGenericDownload(
        string $url,
        string $formatId,
        string $platformSlug,
        PreparationProgressReporter $reporter,
        float $startTime,
        float $overallDeadline,
        string $randomHash
    ): array {
        @set_time_limit(0);
        $tempDir = rtrim(str_replace('\\', '/', $this->ensureTempDirectory()), '/');
        
        $binary = config('media.yt_dlp_binary', 'yt-dlp');
        $python = config('media.python_binary', 'python');
        $nodeBinary = config('media.node_binary', 'C:/Program Files/nodejs/node.exe');
        $ffmpegBinary = config('media.ffmpeg_binary');

        $isAudio = ($formatId === 'audio_mp3');
        $outputTemplate = $tempDir . "/hzd_{$randomHash}.%(ext)s";

        // Check overall deadline headroom before launching primary subprocess
        if (($overallDeadline - microtime(true)) < $this->deadlineHeadroomSeconds) {
            throw new MediaDeadlineExceededException("Overall media processing deadline exceeded.");
        }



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
            '--concurrent-fragments', '4',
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

        $cmd = array_merge($cmd, $commonArgs);

        if ($isAudio) {
            $cmd = array_merge($cmd, [
                '--extract-audio',
                '--audio-format', 'mp3',
                '--audio-quality', '0',
                '--output', $outputTemplate,
                '--',
                $url
            ]);
        } else {
            $formatSelector = $this->buildFormatSelector($formatId);
            $cmd = array_merge($cmd, [
                '-f', $formatSelector,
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

        $process = new Process($cmd, $tempDir, $env);
        $process->setTimeout(null); // Managed by our active supervision loop

        $reporter->report([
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

        $this->runSupervisedProcess(
            $process,
            $reporter,
            $overallDeadline,
            $tempDir,
            $randomHash,
            function (string $buffer) use ($reporter, $isAudio, &$activeStream, &$videoProgress, &$audioProgress) {
                $this->parseYtDlpOutput(
                    $buffer,
                    $reporter,
                    $isAudio,
                    $activeStream,
                    $videoProgress,
                    $audioProgress
                );
            }
        );

        clearstatcache();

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

        // Retry if primary failed or produced an empty file (and overall deadline allows)
        if (!$process->isSuccessful() || !file_exists($finalFile) || filesize($finalFile) < 10000) {
            $this->cleanTemporaryFiles($tempDir, $randomHash);

            if (($overallDeadline - microtime(true)) < $this->deadlineHeadroomSeconds) {
                throw new MediaDeadlineExceededException("Overall media processing deadline exceeded before fallback retry.");
            }



            Log::warning('Primary yt-dlp download incomplete or failed; attempting alternate client retry', LogSanitizer::sanitizeContext([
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
                    '--output', $tempDir . "/hzd_{$randomHash}.%(ext)s",
                    '--', $url
                ]);
            } else {
                $fallbackFormatSelector = $this->buildFallbackFormatSelector($formatId);
                $fallbackCmd = array_merge($fallbackCmd, [
                    '-f', $fallbackFormatSelector,
                    '--merge-output-format', 'mp4',
                    '--output', $tempDir . "/hzd_{$randomHash}.%(ext)s",
                    '--', $url
                ]);
            }

            $fallbackProc = new Process($fallbackCmd, $tempDir, $env);
            $fallbackProc->setTimeout(null);

            $this->runSupervisedProcess(
                $fallbackProc,
                $reporter,
                $overallDeadline,
                $tempDir,
                $randomHash,
                function () {}
            );

            clearstatcache();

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
        }

        if (!file_exists($finalFile) || filesize($finalFile) < 10000) {
            $this->cleanTemporaryFiles($tempDir, $randomHash);

            $reporter->report([
                'status' => 'failed',
                'stage' => 'error',
                'percent' => 0,
                'message' => "The requested resolution format ({$formatId}) is not available on this media or could not be downloaded.",
            ], true);

            Log::error('Requested media stream was not found or could not be downloaded', LogSanitizer::sanitizeContext([
                'exit_code' => $process->getExitCode(),
                'stderr' => $process->getErrorOutput(),
                'format' => $formatId,
                'url' => $url,
            ]));

            throw new MediaProcessingException("The requested resolution format ({$formatId}) is not available for this media.");
        }

        foreach (glob($tempDir . "/hzd_{$randomHash}*.part") as $partFile) {
            @unlink($partFile);
        }
        foreach (glob($tempDir . "/hzd_{$randomHash}*.temp") as $tempFile) {
            @unlink($tempFile);
        }

        // Universal Media Codec Normalization Layer
        $filePath = $this->normalizeMediaCompatibility(
            $finalFile,
            $reporter,
            $isAudio,
            $tempDir,
            $randomHash,
            $platformSlug,
            $formatId,
            $overallDeadline
        );
        $actualExtension = pathinfo($filePath, PATHINFO_EXTENSION);

        clearstatcache(true, $filePath);

        // Strict Post-Audit Validation
        $reporter->report([
            'status' => 'processing',
            'stage' => 'validating',
            'percent' => 97,
            'message' => 'Validating media stream dimensions and audio tracks...',
        ], true);

        $probe = $this->probeMediaStream($filePath);

        if (!$isAudio) {
            if (empty($probe['width']) || empty($probe['height'])) {
                @unlink($filePath);
                throw new MediaProcessingException("Downloaded video failed stream integrity validation.");
            }

            if (empty($probe['has_audio'])) {
                @unlink($filePath);
                Log::error('Video download audio verification FAIL — audio track missing', LogSanitizer::sanitizeContext([
                    'format_id' => $formatId,
                    'url' => $url,
                    'file' => $filePath,
                ]));
                throw new MediaProcessingException("The downloaded video does not contain an audio track. Download aborted to protect media integrity.");
            }

            $actualWidth = (int) $probe['width'];
            $actualHeight = (int) $probe['height'];
            $shortDim = min($actualWidth, $actualHeight);
            $longDim = max($actualWidth, $actualHeight);

            $tierPassed = match ($formatId) {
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
                Log::error('Resolution quality validation FAIL', LogSanitizer::sanitizeContext([
                    'format_id' => $formatId,
                    'url' => $url,
                    'expected_tier' => $formatId,
                    'actual_dimensions' => "{$actualWidth}x{$actualHeight}",
                ]));
                throw new MediaProcessingException("Resolution quality validation failed: requested {$formatId}, but obtained {$actualWidth}x{$actualHeight}. Download aborted to protect quality integrity.");
            }
        } else {
            if (empty($probe['has_audio']) && ($probe['audio_codec'] ?? '') === 'unknown') {
                @unlink($filePath);
                throw new MediaProcessingException("Downloaded audio failed stream integrity validation.");
            }
        }

        clearstatcache(true, $filePath);
        $fileSize = filesize($filePath);
        $processingTimeMs = (int) round((microtime(true) - $startTime) * 1000);
        $filename = "horizon_{$platformSlug}_" . time() . ".{$actualExtension}";

        Log::info('Media processing format selection and verification PASS', LogSanitizer::sanitizeContext([
            'url' => $url,
            'user_selected_format' => $formatId,
            'final_file_path' => $filePath,
            'file_size' => $fileSize,
            'validation_result' => 'PASS',
        ]));

        // Return unpublished prepared artifact for atomic coordination by the queue job
        return [
            'file_path' => $filePath,
            'filename' => $filename,
            'filesize' => $fileSize,
            'mime' => $isAudio ? 'audio/mpeg' : 'video/mp4',
            'processing_time_ms' => $processingTimeMs,
        ];
    }

    /**
     * Active subprocess supervisor running periodic heartbeat renewals and timeout assertions
     * independently of child process standard output.
     */
    public function runSupervisedProcess(
        Process $process,
        PreparationProgressReporter $reporter,
        float $overallDeadline,
        string $tempDir,
        string $randomHash,
        callable $outputHandler
    ): void {
        $process->start();
        $reporter->registerProcess($process);

        $lastHeartbeat = microtime(true);

        try {
            while ($process->isRunning()) {
                $now = microtime(true);

                // 1. Overall deadline assertion
                if ($now >= $overallDeadline) {
                    $process->stop(3);
                    $this->cleanTemporaryFiles($tempDir, $randomHash);
                    throw new MediaProcessingException("Processing exceeded overall deadline limit.");
                }

                // 2. Cancellation and independent lease heartbeat assertion
                if (($now - $lastHeartbeat) >= $this->heartbeatIntervalSeconds) {
                    $reporter->checkCancellation();
                    $renewed = $reporter->renewLease();
                    if (!$renewed) {
                        $process->stop(3);
                        $this->cleanTemporaryFiles($tempDir, $randomHash);
                        throw new LeaseLostException();
                    }
                    $lastHeartbeat = $now;
                }

                // 3. Collect incremental output
                $out = $process->getIncrementalOutput();
                $err = $process->getIncrementalErrorOutput();
                $chunk = $out . $err;

                if ($chunk !== '') {
                    $outputHandler($chunk);
                }

                usleep(25000); // 25ms polling interval
            }
        } catch (\Throwable $e) {
            $this->cleanTemporaryFiles($tempDir, $randomHash);
            throw $e;
        } finally {
            $reporter->unregisterProcess($process);
        }

    }


    /**
     * Parse yt-dlp progress buffer.
     */
    protected function parseYtDlpOutput(
        string $buffer,
        PreparationProgressReporter $reporter,
        bool $isAudio,
        string &$activeStream,
        float &$videoProgress,
        float &$audioProgress
    ): void {
        $lines = preg_split('/[\r\n]+/', $buffer);

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (str_contains($line, '[Merger]') || str_contains($line, 'Merging formats')) {
                $reporter->report([
                    'status' => 'processing',
                    'stage' => 'merging',
                    'percent' => 86,
                    'message' => 'Merging high-definition video and audio streams (FFmpeg)...',
                    'speed_human' => null,
                    'eta_human' => null,
                ], true);
                continue;
            }

            if (str_contains($line, '[ExtractAudio]') || (str_contains($line, 'Destination:') && str_ends_with($line, '.mp3'))) {
                $reporter->report([
                    'status' => 'processing',
                    'stage' => 'transcoding',
                    'percent' => 88,
                    'message' => 'Transcoding pristine MP3 audio track...',
                    'speed_human' => null,
                    'eta_human' => null,
                ], true);
                continue;
            }

            if (str_contains($line, '[HZD_PROG]')) {
                $payload = substr($line, strpos($line, '[HZD_PROG]') + 10);
                $parts = explode('|', $payload);
                if (count($parts) >= 7) {
                    $pPercentStr = trim(str_replace('%', '', $parts[1]));
                    $pDownloaded = is_numeric($parts[2]) ? (float) $parts[2] : null;
                    $pTotal = is_numeric($parts[3]) ? (float) $parts[3] : (is_numeric($parts[4]) ? (float) $parts[4] : null);
                    $pSpeed = is_numeric($parts[5]) ? (float) $parts[5] : null;
                    $pEta = is_numeric($parts[6]) ? (int) $parts[6] : null;
                    $pVcodec = isset($parts[7]) ? trim($parts[7]) : '';
                    $pAcodec = isset($parts[8]) ? trim($parts[8]) : '';
                    $pFilename = $parts[9] ?? ($parts[7] ?? '');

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
                        $overallPct = min(75, max(5, (int) round(5 + ($videoProgress * 0.70))));
                        $stage = 'downloading_video';
                        $message = 'Downloading video stream (' . round($streamPct) . '%)...';
                    } else {
                        $audioProgress = max($audioProgress, $streamPct);
                        if ($isAudio) {
                            $overallPct = min(80, max(5, (int) round(5 + ($audioProgress * 0.75))));
                            $stage = 'downloading_audio';
                            $message = 'Downloading audio track (' . round($streamPct) . '%)...';
                        } else {
                            $overallPct = min(85, max(75, (int) round(75 + ($audioProgress * 0.10))));
                            $stage = 'downloading_audio';
                            $message = 'Downloading audio track (' . round($streamPct) . '%)...';
                        }
                    }

                    $reporter->report([
                        'status' => 'processing',
                        'stage' => $stage,
                        'percent' => $overallPct,
                        'message' => $message,
                        'downloaded_bytes' => $pDownloaded ? (int) $pDownloaded : null,
                        'total_bytes' => $pTotal ? (int) $pTotal : null,
                        'speed_bytes_per_second' => $pSpeed ? (int) $pSpeed : null,
                        'eta_seconds' => $pEta && $pEta > 0 ? $pEta : null,
                    ]);
                    continue;
                }
            }

            if (preg_match('/\[download\]\s+([\d\.]+)%\s+of\s+(?:~?\s*([\d\.]+\s*[KMGT]?i?B))?(?:\s+at\s+([\d\.]+\s*[KMGT]?i?B\/s))?(?:\s+ETA\s+([\d:]+))?/i', $line, $matches)) {
                $rawPct = (float) ($matches[1] ?? 0);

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

                $reporter->report([
                    'status' => 'processing',
                    'stage' => $stage,
                    'percent' => $overallPct,
                    'message' => $message,
                ]);
            }
        }
    }

    /**
     * Dedicated direct stream downloader and universal transcoder for TikTok.
     */
    protected function processTikTokDownload(
        string $url,
        string $formatId,
        PreparationProgressReporter $reporter,
        float $startTime,
        float $overallDeadline,
        string $randomHash
    ): array {
        $tempDir = rtrim(str_replace('\\', '/', $this->ensureTempDirectory()), '/');
        $isAudio = ($formatId === 'audio_mp3');

        // Check overall deadline headroom before metadata extraction
        $remaining = $overallDeadline - microtime(true);
        if ($remaining < $this->deadlineHeadroomSeconds) {
            throw new MediaDeadlineExceededException("Overall media processing deadline exceeded before TikTok metadata extraction.");
        }


        $reporter->report([
            'status' => 'processing',
            'stage' => 'downloading',
            'percent' => 20,
            'message' => 'Connecting to high-speed TikTok media server...',
        ], true);

        $extractor = app(\App\Services\Media\Extractors\TikTokExtractor::class);
        $metadata = $extractor->extractMetadata($url, $overallDeadline);

        // Recheck overall deadline immediately after metadata extraction
        $remaining = $overallDeadline - microtime(true);
        if ($remaining < $this->deadlineHeadroomSeconds) {
            throw new MediaDeadlineExceededException("Overall media processing deadline exceeded after TikTok metadata extraction.");
        }

        
        $streamUrl = null;

        if ($isAudio) {
            foreach ($metadata->formats as $fmt) {
                if ($fmt->formatId === 'audio_mp3' && !empty($fmt->directUrl)) {
                    $streamUrl = $fmt->directUrl;
                    break;
                }
            }
        } else {
            foreach ($metadata->formats as $fmt) {
                if ($fmt->formatId === $formatId && !empty($fmt->directUrl)) {
                    $streamUrl = $fmt->directUrl;
                    break;
                }
            }

            if (!$streamUrl && in_array($formatId, ['tiktok_sd', 'res_480', 'res_360', 'res_240'], true)) {
                foreach ($metadata->formats as $fmt) {
                    if ($fmt->formatId === 'tiktok_sd' && !empty($fmt->directUrl)) {
                        $streamUrl = $fmt->directUrl;
                        break;
                    }
                }
            }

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
            // Check remaining deadline headroom before direct transfer
            $remaining = $overallDeadline - microtime(true);
            if ($remaining < $this->deadlineHeadroomSeconds) {
                throw new MediaDeadlineExceededException("Overall media processing deadline exceeded before TikTok direct download.");
            }


            $curlTimeout = max(5, min(90, (int) floor($remaining)));
            $rawPath = $tempDir . "/hzd_raw_{$randomHash}." . ($isAudio ? 'mp3' : 'mp4');

            $reporter->report([
                'status' => 'processing',
                'stage' => 'downloading',
                'percent' => 45,
                'message' => 'Streaming TikTok media...',
            ], true);

            $lastHeartbeat = microtime(true);
            $abortedDueToDeadline = false;

            try {
                $this->safeRedirectResolver->downloadStreamToFile(
                    $streamUrl,
                    $rawPath,
                    null,
                    $curlTimeout,
                    function (int $dlTotal, int $dlNow) use ($reporter, &$lastHeartbeat, $rawPath, $overallDeadline, &$abortedDueToDeadline) {
                        $now = microtime(true);

                        // 1. Overall deadline assertion in transfer callback
                        if ($now >= $overallDeadline) {
                            $abortedDueToDeadline = true;
                            @unlink($rawPath);
                            return true; // Abort cURL transfer immediately
                        }

                        // 2. Cancellation and independent lease heartbeat assertion
                        if (($now - $lastHeartbeat) >= $this->heartbeatIntervalSeconds) {
                            $reporter->checkCancellation();
                            $renewed = $reporter->renewLease();
                            if (!$renewed) {
                                @unlink($rawPath);
                                return true; // Abort cURL transfer immediately
                            }
                            $lastHeartbeat = $now;
                        }

                        if ($reporter->isCancelled()) {
                            @unlink($rawPath);
                            return true; // Abort cURL transfer immediately
                        }

                        if ($dlTotal > 0) {
                            $pct = (int) round(($dlNow / $dlTotal) * 35);
                            $reporter->report([
                                'stage' => 'downloading',
                                'percent' => 45 + $pct,
                                'downloaded_bytes' => $dlNow,
                                'total_bytes' => $dlTotal,
                            ]);
                        }
                        return false;
                    }
                );
            } catch (\Throwable $e) {
                @unlink($rawPath);
                if ($abortedDueToDeadline || microtime(true) >= $overallDeadline) {
                    throw new MediaDeadlineExceededException("Overall media processing deadline exceeded during TikTok download.");
                }
                if ($reporter->isCancelled()) {
                    throw new PreparationCancelledException();
                }
                if ($e instanceof LeaseLostException) {
                    throw $e;
                }
                Log::warning('Direct TikTok stream download failure', LogSanitizer::sanitizeContext([
                    'error' => $e->getMessage(),
                ]));
            }

            if ($abortedDueToDeadline || microtime(true) >= $overallDeadline) {
                @unlink($rawPath);
                throw new MediaDeadlineExceededException("Overall media processing deadline exceeded during TikTok download.");
            }


            clearstatcache(true, $rawPath);

            if (file_exists($rawPath) && filesize($rawPath) > 10000) {
                $filePath = $this->normalizeMediaCompatibility(
                    $rawPath,
                    $reporter,
                    $isAudio,
                    $tempDir,
                    $randomHash,
                    'tiktok',
                    $formatId,
                    $overallDeadline
                );

                clearstatcache(true, $filePath);
                $fileSize = filesize($filePath);
                $actualExtension = $isAudio ? 'mp3' : 'mp4';
                $filename = "horizon_tiktok_" . time() . ".{$actualExtension}";

                return [
                    'file_path' => $filePath,
                    'filename' => $filename,
                    'filesize' => $fileSize,
                    'mime' => $isAudio ? 'audio/mpeg' : 'video/mp4',
                    'processing_time_ms' => (int) round((microtime(true) - $startTime) * 1000),
                ];
            }
        }

        return $this->processGenericDownload($url, $formatId, 'tiktok', $reporter, $startTime, $overallDeadline, $randomHash);
    }


    /**
     * Platform-Agnostic Universal Media Codec Compatibility & Normalization Layer.
     */
    public function normalizeMediaCompatibility(
        string $inputPath,
        ?PreparationProgressReporter $reporter,
        bool $isAudio,
        string $tempDir,
        string $randomHash,
        string $platformSlug = 'media',
        string $formatId = 'best',
        ?float $overallDeadline = null
    ): string {
        $activeReporter = $this->resolveReporter($reporter);

        $deadline = $overallDeadline ?? (microtime(true) + (int) config('media.process_timeout_seconds', 1200));
        if (($deadline - microtime(true)) < $this->deadlineHeadroomSeconds) {
            throw new MediaDeadlineExceededException("Overall media processing deadline exceeded before normalization.");
        }



        clearstatcache(true, $inputPath);
        if (!file_exists($inputPath) || filesize($inputPath) < 1000) {
            throw new MediaProcessingException("Source media file was empty or could not be found.");
        }



        $ffmpegBinary = config('media.ffmpeg_binary');
        if (!$ffmpegBinary || !file_exists($ffmpegBinary)) {
            $ffmpegBinary = 'ffmpeg';
        }

        // FFprobe pre-audit
        $preProbe = $this->probeMediaStream($inputPath);
        $sourceVideoCodec = strtolower($preProbe['codec'] ?? 'unknown');
        $sourceAudioCodec = strtolower($preProbe['audio_codec'] ?? 'unknown');
        $hasAudio = (bool) ($preProbe['has_audio'] ?? false);
        $duration = (float) ($preProbe['duration'] ?? 0);
        $sourceWidth = (int) ($preProbe['width'] ?? 0);
        $sourceHeight = (int) ($preProbe['height'] ?? 0);
        $sourceFps = $preProbe['fps'] ?? null;
        $sourceSize = filesize($inputPath);

        Log::info('Media Normalization Pre-Audit', LogSanitizer::sanitizeContext([
            'platform' => $platformSlug,
            'format_id' => $formatId,
            'video_codec' => $sourceVideoCodec,
            'audio_codec' => $sourceAudioCodec,
            'has_audio' => $hasAudio,
            'resolution' => "{$sourceWidth}x{$sourceHeight}",
            'duration' => $duration,
            'size_bytes' => $sourceSize,
        ]));

        $outputExt = $isAudio ? 'mp3' : 'mp4';
        $outputPath = $tempDir . "/hzd_opt_{$randomHash}.{$outputExt}";
        $timeoutSeconds = (int) config('media.process_timeout_seconds', 1200);

        if ($isAudio) {
            $needsAudioTranscode = ($sourceAudioCodec !== 'mp3');
            if (!$needsAudioTranscode && pathinfo($inputPath, PATHINFO_EXTENSION) === 'mp3') {
                return $inputPath;
            }

            $activeReporter->report([
                'status' => 'processing',
                'stage' => 'transcoding',
                'percent' => 88,
                'message' => 'Transcoding pristine MP3 audio track (320kbps)...',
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
            $isHighResolution = ($sourceWidth > 1920 || $sourceHeight > 1920);
            $isH264Native = in_array($sourceVideoCodec, ['h264', 'avc1', 'avc'], true);
            $isVp9OrAv1 = in_array($sourceVideoCodec, ['vp9', 'vp09', 'av1', 'av01'], true);
            $isAudioCompatible = !$hasAudio || in_array($sourceAudioCodec, ['aac', 'mp4a.40.2', 'mp4a.40.5'], true);
            $sourceAudioChannels = (int) ($preProbe['audio_channels'] ?? 2);
            $needsAudioDownmix = ($hasAudio && $sourceAudioChannels > 2);

            $isVideoDirectCompatible =
                ($isH264Native && $formatId !== 'tiktok_sd')
                || ($isVp9OrAv1 && $isHighResolution && $formatId !== 'tiktok_sd');

            if ($isVideoDirectCompatible) {
                $msg = $isAudioCompatible && !$needsAudioDownmix
                    ? 'Optimizing MP4 container for universal playback (faststart)...'
                    : 'Converting audio to standard AAC stereo and optimizing MP4 container...';

                $activeReporter->report([
                    'status'  => 'processing',
                    'stage'   => 'optimizing',
                    'percent' => 92,
                    'message' => $msg,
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
                        $ffmpegCmd[] = '-ac';
                        $ffmpegCmd[] = '2';
                    }
                }

                $ffmpegCmd[] = '-movflags';
                $ffmpegCmd[] = '+faststart';
                $ffmpegCmd[] = $outputPath;
            } else {
                $isTikTokSd = ($formatId === 'tiktok_sd');
                $targetMsg = $isTikTokSd
                    ? "Scaling and optimizing video to standard definition (SD)..."
                    : "Converting {$sourceVideoCodec} video to universal H.264 (preserving {$sourceWidth}x{$sourceHeight})...";

                $activeReporter->report([
                    'status'      => 'processing',
                    'stage'       => 'transcoding_video',
                    'percent'     => 86,
                    'message'     => $targetMsg,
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
                    $ffmpegCmd[] = '-vf';
                    $ffmpegCmd[] = "scale='trunc(min(1,480/min(iw,ih))*iw/2)*2:trunc(min(1,480/min(iw,ih))*ih/2)*2'";
                }

                $ffmpegCmd = array_merge($ffmpegCmd, [
                    '-c:a', 'aac',
                    '-b:a', '192k',
                ]);

                if ($needsAudioDownmix) {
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

        $process = new Process($ffmpegCmd, $tempDir);
        $process->setTimeout(null);

        $lastProgressTime = 0.0;

        $this->runSupervisedProcess(
            $process,
            $activeReporter,
            $deadline,
            $tempDir,
            $randomHash,

            function (string $buffer) use ($activeReporter, $duration, &$lastProgressTime) {
                $now = microtime(true);
                if (($now - $lastProgressTime) < 0.20) {
                    return;
                }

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

                        $activeReporter->report([
                            'status' => 'processing',
                            'stage' => 'transcoding_video',
                            'percent' => $overallPct,
                            'message' => $msg,
                            'eta_seconds' => $etaSec,
                        ]);
                        $lastProgressTime = $now;
                    }
                }
            }
        );

        clearstatcache(true, $outputPath);

        if (!$process->isSuccessful() || !file_exists($outputPath) || filesize($outputPath) < 10000) {
            @unlink($outputPath);
            $errOutput = $process->getErrorOutput() ?: $process->getOutput();
            Log::error('FFmpeg normalization process failed', LogSanitizer::sanitizeContext([
                'exit_code' => $process->getExitCode(),
                'stderr' => $errOutput,
                'cmd' => implode(' ', $ffmpegCmd),
            ]));
            throw new MediaProcessingException("Media compatibility normalization failed to generate valid output.");
        }

        // Post-Audit FFprobe Validation
        $activeReporter->report([
            'status' => 'processing',
            'stage' => 'validating',
            'percent' => 97,
            'message' => 'Validating media stream dimensions and audio tracks...',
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

            $validOutputCodecs = ['h264', 'avc1', 'avc', 'hevc', 'h265', 'hev1', 'hvc1', 'vp9', 'vp09', 'av1', 'av01'];
            if (!in_array($finalVideoCodec, $validOutputCodecs, true)) {
                @unlink($outputPath);
                Log::error('Media Normalization failed — output video codec is unsupported', LogSanitizer::sanitizeContext([
                    'actual' => $finalVideoCodec,
                ]));
                throw new MediaProcessingException("Video normalization failed to produce compatible MP4 output ({$finalVideoCodec}).");
            }

            if ($hasAudio && (!$finalHasAudio || $finalAudioCodec === 'none')) {
                @unlink($outputPath);
                Log::error('Media Normalization failed — audio track lost during normalization', LogSanitizer::sanitizeContext([
                    'source_audio' => $sourceAudioCodec,
                    'post_has_audio' => $finalHasAudio,
                ]));
                throw new MediaProcessingException("The downloaded video audio track was lost during processing. Download aborted to protect media integrity.");
            }

            Log::info('Media Normalization Successful', LogSanitizer::sanitizeContext([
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
            Log::warning('Failed to record download log', LogSanitizer::sanitizeContext(['error' => $e->getMessage()]));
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
            Log::warning('FFprobe media stream inspection failed', LogSanitizer::sanitizeContext(['file' => $filePath, 'error' => $e->getMessage()]));
        }

        return [];
    }

    /**
     * Build an exact, quality-guaranteed stream selector for the chosen format ID.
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

    /**
     * Fallback selector for retry attempts.
     */
    public function buildFallbackFormatSelector(string $formatId): string
    {
        return match ($formatId) {
            'res_2160', 'res_4k' => 'best[height<=2160]/bestvideo[height<=2160]+bestaudio/best',
            'res_1440', 'res_2k' => 'best[height<=1440]/bestvideo[height<=1440]+bestaudio/best',
            'res_1080', 'tiktok_hd', 'fb_hd' => 'best[height<=1080]/bestvideo[height<=1080]+bestaudio/best',
            'res_720', 'best_video' => 'best[height<=720]/bestvideo[height<=720]+bestaudio/best',
            'res_480', 'tiktok_sd' => 'best[height<=480]/bestvideo[height<=480]+bestaudio/best',
            'fb_sd', 'res_360' => 'best[height<=360]/bestvideo[height<=360]+bestaudio/best',
            default => 'best',
        };
    }
}
