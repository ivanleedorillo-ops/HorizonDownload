<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class ProcessManager
{
    private const ACTIVE_TASKS_KEY = 'active_media_download_tasks';

    /**
     * Check if a new media task can be started based on global concurrency limits.
     */
    public function canStartTask(): bool
    {
        $this->pruneDeadTasks();
        $activeTasks = $this->getActiveTaskIds();
        $maxConcurrent = config('media.max_concurrent_downloads', 3);

        return count($activeTasks) < $maxConcurrent;
    }

    /**
     * Register a new task into the active task tracking list.
     */
    public function registerActiveTask(string $taskId, ?int $pid = null): void
    {
        $activeTasks = $this->getActiveTaskIds();
        if (!in_array($taskId, $activeTasks, true)) {
            $activeTasks[] = $taskId;
            Cache::put(self::ACTIVE_TASKS_KEY, $activeTasks, 3600);
        }

        if ($pid) {
            Cache::put("download_task_pid:{$taskId}", $pid, 1800);
        }
    }

    /**
     * Unregister a task from active tracking.
     */
    public function unregisterActiveTask(string $taskId): void
    {
        $activeTasks = $this->getActiveTaskIds();
        $activeTasks = array_values(array_filter($activeTasks, fn($id) => $id !== $taskId));
        Cache::put(self::ACTIVE_TASKS_KEY, $activeTasks, 3600);
        Cache::forget("download_task_pid:{$taskId}");
    }

    /**
     * Get all active task IDs.
     *
     * @return array<string>
     */
    public function getActiveTaskIds(): array
    {
        return Cache::get(self::ACTIVE_TASKS_KEY, []);
    }

    /**
     * Launch the background media preparation task.
     */
    public function launchBackgroundTask(string $taskId, string $url, string $formatId): array
    {
        $tempDir = config('media.temp_path', storage_path('app/temp_media'));
        if (!is_dir($tempDir)) {
            @mkdir($tempDir, 0777, true);
        }

        $logPath = $tempDir . "/task_{$taskId}.log";
        $phpBinary = PHP_BINARY;
        $artisanPath = base_path('artisan');

        $initialTaskState = [
            'task_id' => $taskId,
            'url' => $url,
            'format_id' => $formatId,
            'status' => 'processing',
            'stage' => 'initializing',
            'message' => 'Connecting to video source & extracting formats...',
            'percent' => 0,
            'downloaded_bytes' => null,
            'total_bytes' => null,
            'downloaded_human' => null,
            'total_human' => null,
            'speed' => null,
            'speed_human' => null,
            'eta' => null,
            'eta_human' => null,
            'stream' => null,
            'pid' => null,
            'started_at' => now()->timestamp,
            'last_heartbeat' => now()->timestamp,
            'download_url' => null,
            'filename' => null,
            'filesize' => null,
            'ticket_id' => null,
            'error' => null,
        ];
        Cache::put("download_task:{$taskId}", $initialTaskState, config('media.task_timeout_seconds', 900));

        // Command to execute in background
        $escapedTaskId = escapeshellarg($taskId);
        $escapedUrl = escapeshellarg('base64:' . base64_encode($url));
        $escapedFormat = escapeshellarg($formatId);

        $pid = null;

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            // Windows background execution via WScript / popen with captured PID
            $cmd = "php \"{$artisanPath}\" media:prepare-download {$escapedTaskId} {$escapedUrl} {$escapedFormat}";
            
            // Use proc_open to launch asynchronously without blocking
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $logPath, 'a'],
                2 => ['file', $logPath, 'a'],
            ];
            
            $rawEnv = array_merge($_SERVER, getenv());
            $env = [];
            foreach ($rawEnv as $k => $v) {
                if (is_scalar($v)) {
                    $env[(string) $k] = (string) $v;
                }
            }
            $env['PYTHONUNBUFFERED'] = '1';
            
            $processHandle = proc_open($cmd, $descriptors, $pipes, base_path(), $env);
            if (is_resource($processHandle)) {
                $status = proc_get_status($processHandle);
                $pid = $status['pid'] ?? null;
                // Close the stdin pipe so the child process doesn't wait for input
                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }
            }
        } else {
            // Unix background execution
            $cmd = "{$phpBinary} \"{$artisanPath}\" media:prepare-download {$escapedTaskId} {$escapedUrl} {$escapedFormat} > \"{$logPath}\" 2>&1 & echo $!";
            $output = [];
            exec($cmd, $output);
            $pid = isset($output[0]) ? (int) trim($output[0]) : null;
        }

        if ($pid) {
            $initialTaskState['pid'] = $pid;
            Cache::put("download_task:{$taskId}", $initialTaskState, config('media.task_timeout_seconds', 900));
            $this->registerActiveTask($taskId, $pid);
        } else {
            $this->registerActiveTask($taskId);
        }

        Log::info('Media preparation background task launched', \App\Services\Security\LogSanitizer::sanitizeContext([
            'taskId' => $taskId,
            'pid' => $pid,
            'url' => $url,
            'formatId' => $formatId,
        ]));

        return $initialTaskState;
    }

    /**
     * Safely terminate a process and its entire child process tree (including python, node, ffmpeg).
     */
    public function terminateProcessTree(?int $pid): bool
    {
        if (!$pid || $pid <= 0) {
            return false;
        }

        try {
            if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                // /F = Forcefully terminate, /T = Terminate tree (all child processes)
                $killCmd = "taskkill /F /T /PID {$pid}";
                $process = Process::fromShellCommandline($killCmd);
                $process->run();
                return $process->isSuccessful();
            }

            // Unix: kill process group or child processes
            $killCmd = "kill -TERM -{$pid} 2>/dev/null || kill -9 -{$pid} 2>/dev/null || pkill -P {$pid} 2>/dev/null || kill -9 {$pid} 2>/dev/null";
            $process = Process::fromShellCommandline($killCmd);
            $process->run();
            return true;
        } catch (\Throwable $e) {
            Log::warning('Failed to terminate process tree', \App\Services\Security\LogSanitizer::sanitizeContext([
                'pid' => $pid,
                'error' => $e->getMessage(),
            ]));
            return false;
        }
    }

    /**
     * Cancel an active task, kill its process tree, and clean up temporary state.
     */
    public function cancelTask(string $taskId): bool
    {
        $task = Cache::get("download_task:{$taskId}");
        $pid = Cache::get("download_task_pid:{$taskId}") ?? ($task['pid'] ?? null);

        if ($pid) {
            $this->terminateProcessTree((int) $pid);
        }

        if ($task) {
            $task['status'] = 'cancelled';
            $task['stage'] = 'cancelled';
            $task['message'] = 'Download preparation was cancelled.';
            Cache::put("download_task:{$taskId}", $task, 120);
        }

        $this->unregisterActiveTask($taskId);

        Log::info('Media preparation task cancelled', \App\Services\Security\LogSanitizer::sanitizeContext([
            'taskId' => $taskId,
            'pid' => $pid,
        ]));

        return true;
    }

    /**
     * Prune dead, completed, or timed out tasks from tracking.
     */
    public function pruneDeadTasks(): void
    {
        $activeTasks = $this->getActiveTaskIds();
        $updatedTasks = [];
        $now = now()->timestamp;
        $heartbeatLimit = config('media.task_heartbeat_timeout_seconds', 45);
        $taskTimeout = config('media.task_timeout_seconds', 900);

        foreach ($activeTasks as $taskId) {
            $task = Cache::get("download_task:{$taskId}");
            if (!$task) {
                continue;
            }

            $status = $task['status'] ?? 'unknown';
            if (in_array($status, ['completed', 'failed', 'cancelled'], true)) {
                continue;
            }

            $startedAt = $task['started_at'] ?? $now;
            $lastHeartbeat = $task['last_heartbeat'] ?? $startedAt;

            // If task exceeded absolute timeout, kill it
            if (($now - $startedAt) > $taskTimeout) {
                $pid = $task['pid'] ?? Cache::get("download_task_pid:{$taskId}");
                if ($pid) {
                    $this->terminateProcessTree((int) $pid);
                }
                $task['status'] = 'failed';
                $task['error'] = 'Task timed out.';
                Cache::put("download_task:{$taskId}", $task, 120);
                continue;
            }

            // If task had no status check for over 45s (client tab closed/refreshed), cancel and kill
            if (($now - $lastHeartbeat) > $heartbeatLimit) {
                $pid = $task['pid'] ?? Cache::get("download_task_pid:{$taskId}");
                if ($pid) {
                    $this->terminateProcessTree((int) $pid);
                }
                $task['status'] = 'cancelled';
                $task['error'] = 'Task was abandoned by client.';
                Cache::put("download_task:{$taskId}", $task, 60);
                Log::info('Pruned abandoned media task', \App\Services\Security\LogSanitizer::sanitizeContext([
                    'taskId' => $taskId,
                    'pid' => $pid,
                ]));
                continue;
            }

            $updatedTasks[] = $taskId;
        }

        Cache::put(self::ACTIVE_TASKS_KEY, $updatedTasks, 3600);
    }

}
