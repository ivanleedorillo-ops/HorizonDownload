<?php

namespace App\Console\Commands;

use App\Services\Media\MediaProcessor;
use App\Services\Media\ProcessManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ExecuteMediaDownloadCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'media:prepare-download {taskId} {url} {formatId}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Executes media download and stream processing in a controlled background process.';

    /**
     * Execute the console command.
     */
    public function handle(MediaProcessor $mediaProcessor, ProcessManager $processManager, \App\Services\Media\PlatformDetector $platformDetector): int
    {
        $taskId = $this->argument('taskId');
        $url = $this->argument('url');
        if (str_starts_with($url, 'base64:')) {
            $url = base64_decode(substr($url, 7));
        }
        $formatId = $this->argument('formatId');

        $currentPid = getmypid();

        Log::info('ExecuteMediaDownloadCommand started', \App\Services\Security\LogSanitizer::sanitizeContext([
            'taskId' => $taskId,
            'pid' => $currentPid,
            'url' => $url,
            'formatId' => $formatId,
        ]));

        $task = Cache::get("download_task:{$taskId}") ?? [
            'task_id' => $taskId,
            'url' => $url,
            'format_id' => $formatId,
            'status' => 'processing',
            'stage' => 'initializing',
            'message' => 'Connecting to video source & extracting formats...',
            'percent' => 0,
            'started_at' => now()->timestamp,
            'last_heartbeat' => now()->timestamp,
        ];

        $task['pid'] = $currentPid;
        $task['status'] = 'processing';
        Cache::put("download_task:{$taskId}", $task, config('media.task_timeout_seconds', 900));

        try {
            $detection = $platformDetector->detect($url);
            $platformSlug = $detection['platform']?->slug ?? 'generic';

            // Process the download with progress callback
            $result = $mediaProcessor->processDownload($url, $formatId, $platformSlug, $taskId);

            // processDownload() has already written the correct final state
            // (status=completed, stage=ready, download_url, ticket_id, etc.)
            // Only extend the cache TTL so the state survives long enough for
            // session-restore if the user returns to the tab after an hour.
            $completedTask = Cache::get("download_task:{$taskId}");
            if ($completedTask) {
                Cache::put("download_task:{$taskId}", $completedTask, 3600);
            }

            $processManager->unregisterActiveTask($taskId);

            Log::info('ExecuteMediaDownloadCommand completed successfully', \App\Services\Security\LogSanitizer::sanitizeContext([
                'taskId' => $taskId,
                'filesize' => $result['filesize'],
            ]));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('ExecuteMediaDownloadCommand failed', \App\Services\Security\LogSanitizer::sanitizeContext([
                'taskId' => $taskId,
                'error' => $e->getMessage(),
                'url' => $url,
                'formatId' => $formatId,
            ]));



            $task = Cache::get("download_task:{$taskId}") ?? $task;
            $task['status'] = 'failed';
            $task['stage'] = 'error';
            $task['message'] = $e->getMessage();
            $task['error'] = $e->getMessage();

            Cache::put("download_task:{$taskId}", $task, 600);
            $processManager->unregisterActiveTask($taskId);

            return Command::FAILURE;
        }
    }
}
