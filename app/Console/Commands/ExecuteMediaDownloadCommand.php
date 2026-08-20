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

        Log::info('ExecuteMediaDownloadCommand started', [
            'taskId' => $taskId,
            'pid' => $currentPid,
            'url' => $url,
            'formatId' => $formatId,
        ]);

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

            // Fetch the updated task state
            $task = Cache::get("download_task:{$taskId}") ?? $task;
            $task['status'] = 'completed';
            $task['stage'] = 'ready';
            $task['percent'] = 100;
            $task['message'] = 'Media is ready for download.';
            $task['download_url'] = $result['download_url'];
            $task['filename'] = $result['filename'];
            $task['filesize'] = $result['filesize'];
            $task['ticket_id'] = $result['ticket_id'];

            Cache::put("download_task:{$taskId}", $task, 3600);
            $processManager->unregisterActiveTask($taskId);

            Log::info('ExecuteMediaDownloadCommand completed successfully', [
                'taskId' => $taskId,
                'ticketId' => $result['ticket_id'],
                'filesize' => $result['filesize'],
            ]);

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('ExecuteMediaDownloadCommand failed', [
                'taskId' => $taskId,
                'error' => $e->getMessage(),
                'url' => $url,
                'formatId' => $formatId,
            ]);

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
