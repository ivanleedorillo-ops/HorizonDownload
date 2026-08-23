<?php

namespace App\Services\Media\Extractors;

use App\Exceptions\MediaDeadlineExceededException;
use App\Exceptions\MediaProcessingException;
use App\Exceptions\MediaUnavailableException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

abstract class BaseExtractor
{
    /**
     * Calculate bounded yt-dlp process and socket timeouts based on remaining deadline.
     *
     * @return array{process_timeout: int, socket_timeout: int}
     * @throws MediaDeadlineExceededException
     */
    public static function calculateYtDlpTimeoutBudget(?float $overallDeadline): array
    {
        if ($overallDeadline === null) {
            return [
                'process_timeout' => 30,
                'socket_timeout' => 30,
            ];
        }

        $remaining = $overallDeadline - microtime(true);
        if ($remaining < 2.0) {
            throw new MediaDeadlineExceededException('Overall media processing deadline exceeded before yt-dlp metadata extraction.');
        }

        $processTimeout = min(30, max(1, (int) floor($remaining)));
        $socketTimeout = min(30, $processTimeout);

        return [
            'process_timeout' => $processTimeout,
            'socket_timeout' => $socketTimeout,
        ];
    }

    /**
     * Safely execute yt-dlp command using Symfony Process with strict argument isolation.
     *
     * @throws MediaUnavailableException|MediaProcessingException|MediaDeadlineExceededException
     */
    protected function executeYtDlpDump(string $url, ?float $overallDeadline = null): array
    {
        $budget = self::calculateYtDlpTimeoutBudget($overallDeadline);
        $timeout = $budget['process_timeout'];
        $socketTimeout = $budget['socket_timeout'];

        $python = config('media.python_binary', 'python');
        $ffmpegBinary = config('media.ffmpeg_binary');
        $nodeBinary = config('media.node_binary', 'C:/Program Files/nodejs/node.exe');

        // Always invoke python -m yt_dlp for clean module path resolution
        $command = [$python, '-m', 'yt_dlp'];

        if ($ffmpegBinary && file_exists($ffmpegBinary)) {
            $command = array_merge($command, ['--ffmpeg-location', $ffmpegBinary]);
        }

        $jsRuntimeArg = file_exists($nodeBinary) ? "node:{$nodeBinary}" : 'node';

        $command = array_merge($command, [
            '--remote-components', 'ejs:github',
            '--js-runtimes', $jsRuntimeArg,
            '--dump-single-json',
            '--no-playlist',
            '--no-warnings',
            '--ignore-errors',
            '--no-color',
            '--format-sort', 'res,vcodec:h264,vcodec:vp9,vcodec:av1,fps',
            '--socket-timeout', (string) $socketTimeout,
        ]);

        if (str_contains(strtolower($url), 'tiktok.com')) {
            $command = array_merge($command, ['--extractor-args', 'tiktok:api_hostname=api22-core-c-useast1a.tiktokv.com;app_version=20.2.1']);
        }

        $command = array_merge($command, ['--', $url]);

        $env = array_merge($_SERVER, getenv());
        $pythonPath = config('media.python_path');
        if ($pythonPath) {
            $env['PYTHONPATH'] = $pythonPath;
        }

        $tempPath = config('media.temp_path', storage_path('app/temp_media'));
        if (!file_exists($tempPath)) {
            @mkdir($tempPath, 0755, true);
        }

        $process = new Process($command, $tempPath, $env);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (\Throwable $e) {
            if ($overallDeadline !== null && microtime(true) >= $overallDeadline) {
                throw new MediaDeadlineExceededException('Overall media processing deadline exceeded during yt-dlp metadata extraction.');
            }
            Log::error('Media extractor process failure', \App\Services\Security\LogSanitizer::sanitizeContext([
                'error' => $e->getMessage(),
                'url' => $url,
            ]));
            throw new MediaProcessingException('External media extractor encountered an execution error.');
        }

        if ($overallDeadline !== null && microtime(true) >= $overallDeadline) {
            throw new MediaDeadlineExceededException('Overall media processing deadline exceeded during yt-dlp metadata extraction.');
        }



        $output = trim($process->getOutput());
        $errorOutput = trim($process->getErrorOutput());

        if (empty($output)) {
            Log::warning('Media extraction empty output', \App\Services\Security\LogSanitizer::sanitizeContext([
                'error' => $errorOutput,
                'exit_code' => $process->getExitCode(),
                'url' => $url,
            ]));

            if (str_contains(strtolower($errorOutput), 'private') || str_contains(strtolower($errorOutput), 'login') || str_contains(strtolower($errorOutput), 'not available')) {
                throw new MediaUnavailableException('This media is unavailable, private, or restricted.');
            }

            throw new MediaUnavailableException('Unable to extract information from the provided video URL.');
        }

        $data = json_decode($output, true);
        if ($data === null || $data === [] || !is_array($data)) {
            if (preg_match('/\{[\s\S]*\}/', $output, $matches)) {
                $data = json_decode($matches[0], true);
            }
        }

        if ($data === null || $data === [] || !is_array($data)) {
            Log::warning('Invalid or null JSON returned by media extractor', \App\Services\Security\LogSanitizer::sanitizeContext([
                'url' => $url,
            ]));
            throw new MediaUnavailableException('This media is unavailable, private, or has been removed from the platform.');
        }



        return $data;
    }

    /**
     * Format seconds to HH:MM:SS or MM:SS.
     */
    protected function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '00:00';
        }

        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
        }

        return sprintf('%02d:%02d', $minutes, $secs);
    }

    /**
     * Format byte count to human-readable size string.
     */
    protected function formatBytes(?int $bytes): string
    {
        if (!$bytes || $bytes <= 0) {
            return 'Estimated';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = $bytes > 0 ? floor(log($bytes, 1024)) : 0;
        $power = min($power, count($units) - 1);

        return number_format($bytes / pow(1024, $power), 1) . ' ' . $units[$power];
    }

    /**
     * Clean and sanitize video title into a safe filename.
     */
    protected function sanitizeFilename(string $title, string $extension): string
    {
        $clean = preg_replace('/[^\w\s\-.]+/u', '', $title);
        $clean = preg_replace('/\s+/', '_', trim($clean));
        $clean = substr($clean, 0, 100);

        if (empty($clean)) {
            $clean = 'horizon_video_' . time();
        }

        return "{$clean}.{$extension}";
    }
}
