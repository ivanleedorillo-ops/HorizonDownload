<?php

namespace App\Console\Commands;

use App\Services\Media\MediaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ExecuteDownloadJob extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'media:execute-download {url} {formatId} {progressKey}';

    /**
     * The console command description.
     */
    protected $description = 'Process and package high-definition media file in the background';

    /**
     * Execute the console command.
     */
    public function handle(MediaService $mediaService): int
    {
        $url = $this->argument('url');
        if (str_starts_with($url, 'base64:')) {
            $url = base64_decode(substr($url, 7));
        }
        $formatId = $this->argument('formatId');
        $progressKey = $this->argument('progressKey');

        Log::info('ExecuteDownloadJob started', \App\Services\Security\LogSanitizer::sanitizeContext([
            'url' => $url,
            'format_id' => $formatId,
            'progress_key' => $progressKey,
        ]));

        try {
            $result = $mediaService->prepareDownload($url, $formatId, $progressKey);

            Cache::put("download_progress_{$progressKey}", [
                'percent' => 100,
                'stage' => 'completed',
                'message' => 'Download ready! Delivering to browser...',
                'completed' => true,
                'error' => false,
                'download_url' => $result['download_url'],
                'ticket_id' => $result['ticket_id'],
                'filename' => $result['filename'],
                'filesize' => $result['filesize'],
            ], 600);

            Log::info('ExecuteDownloadJob completed successfully', \App\Services\Security\LogSanitizer::sanitizeContext([
                'progress_key' => $progressKey,
                'filesize' => $result['filesize'],
            ]));

            return Command::SUCCESS;

        } catch (\Throwable $e) {
            Log::error('ExecuteDownloadJob failed', \App\Services\Security\LogSanitizer::sanitizeContext([
                'progress_key' => $progressKey,
                'error' => $e->getMessage(),
            ]));


            Cache::put("download_progress_{$progressKey}", [
                'percent' => 0,
                'stage' => 'error',
                'message' => $e->getMessage(),
                'completed' => true,
                'error' => true,
            ], 600);

            return Command::FAILURE;
        }
    }
}
