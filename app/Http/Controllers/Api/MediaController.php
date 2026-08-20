<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\MediaProcessingException;
use App\Exceptions\MediaUnavailableException;
use App\Exceptions\RateLimitExceededException;
use App\Exceptions\UnsupportedPlatformException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProcessMediaRequest;
use App\Models\ProcessingJob;
use App\Services\Media\MediaService;
use App\Services\Security\RateLimitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class MediaController extends Controller
{
    public function __construct(
        protected MediaService $mediaService,
        protected RateLimitService $rateLimitService,
    ) {}

    /**
     * Process a video URL and return immediate metadata or an async job reference.
     */
    public function process(ProcessMediaRequest $request): JsonResponse
    {
        try {
            $this->rateLimitService->hitProcessLimit($request);
            $url = $request->input('url');

            if ($request->boolean('async')) {
                $job = $this->mediaService->dispatchAsyncProcess($url);
                return response()->json([
                    'success' => true,
                    'async' => true,
                    'job_id' => $job->job_id,
                    'status' => $job->status,
                ]);
            }

            $metadata = $this->mediaService->extractMetadata($url);

            return response()->json([
                'success' => true,
                'async' => false,
                'media' => $metadata->toArray(),
            ]);

        } catch (RateLimitExceededException $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'RATE_LIMIT_EXCEEDED',
                    'message' => $e->getMessage(),
                ],
            ], 429);

        } catch (UnsupportedPlatformException $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'UNSUPPORTED_PLATFORM',
                    'message' => $e->getMessage(),
                ],
            ], 422);

        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'INVALID_URL',
                    'message' => $e->getMessage(),
                ],
            ], 422);

        } catch (MediaUnavailableException $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'MEDIA_UNAVAILABLE',
                    'message' => $e->getMessage(),
                ],
            ], 404);

        } catch (\Throwable $e) {
            Log::error('API media processing unexpected error', [
                'error' => $e->getMessage(),
                'url' => $request->input('url'),
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'PROCESSING_ERROR',
                    'message' => 'An error occurred while processing this media. The video may be private, geo-restricted, or unsupported.',
                ],
            ], 500);
        }
    }

    /**
     * Poll status of an asynchronous processing job.
     */
    public function getJobStatus(string $id): JsonResponse
    {
        $job = ProcessingJob::where('job_id', $id)->first();

        if (!$job) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'JOB_NOT_FOUND',
                    'message' => 'The requested processing job was not found or has expired.',
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'job_id' => $job->job_id,
            'status' => $job->status,
            'progress' => $job->progress,
            'media' => $job->result_payload,
            'error' => $job->status === 'failed' ? [
                'code' => $job->error_code ?? 'PROCESSING_FAILED',
                'message' => $job->error_message ?? 'Failed to process media.',
            ] : null,
        ]);
    }

    /**
     * Create an asynchronous download preparation task.
     */
    public function createDownloadTicket(Request $request): JsonResponse
    {
        $request->validate([
            'url' => ['required', 'string', 'url'],
            'format_id' => ['required', 'string', 'max:50'],
            'sync' => ['nullable', 'boolean'],
        ]);

        try {
            $this->rateLimitService->hitDownloadLimit($request);

            // If sync is requested (e.g. CLI or internal test), prepare synchronously
            if ($request->boolean('sync')) {
                @set_time_limit(0);
                @ini_set('memory_limit', '512M');

                $result = $this->mediaService->prepareDownload(
                    $request->input('url'),
                    $request->input('format_id')
                );

                return response()->json([
                    'success' => true,
                    'async' => false,
                    'status' => 'completed',
                    'download_url' => $result['download_url'],
                    'ticket_id' => $result['ticket_id'] ?? null,
                    'filename' => $result['filename'],
                    'filesize' => $result['filesize'],
                ]);
            }

            // Start non-blocking background task (returns in ~15ms)
            $task = $this->mediaService->startAsyncPreparation(
                $request->input('url'),
                $request->input('format_id')
            );

            return response()->json([
                'success' => true,
                'async' => true,
                'task_id' => $task['task_id'],
                'status' => $task['status'],
                'message' => 'Preparing media download...',
            ]);

        } catch (RateLimitExceededException $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'RATE_LIMIT_EXCEEDED',
                    'message' => $e->getMessage(),
                ],
            ], 429);

        } catch (MediaUnavailableException $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'MEDIA_UNAVAILABLE',
                    'message' => $e->getMessage(),
                ],
            ], 404);

        } catch (MediaProcessingException $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'PROCESSING_FAILED',
                    'message' => $e->getMessage(),
                ],
            ], 422);

        } catch (\Throwable $e) {
            Log::error('Download ticket creation failed', [
                'error' => $e->getMessage(),
                'url' => $request->input('url'),
                'format' => $request->input('format_id'),
            ]);

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'DOWNLOAD_PREPARATION_FAILED',
                    'message' => $e->getMessage() ?: 'An error occurred while preparing media for download.',
                ],
            ], 500);
        }
    }

    /**
     * Poll status of an asynchronous download preparation task.
     */
    public function getDownloadTicketStatus(string $taskId): JsonResponse
    {
        $task = $this->mediaService->getTaskStatus($taskId);

        if (!$task) {
            return response()->json([
                'success' => false,
                'status' => 'not_found',
                'error' => [
                    'code' => 'TASK_NOT_FOUND',
                    'message' => 'The download preparation task was not found or has expired.',
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'task_id' => $task['task_id'] ?? $taskId,
            'status' => $task['status'] ?? 'processing',
            'stage' => $task['stage'] ?? 'initializing',
            'percent' => (int) ($task['percent'] ?? 0),
            'message' => $task['message'] ?? 'Preparing media download...',
            'downloaded_bytes' => $task['downloaded_bytes'] ?? null,
            'total_bytes' => $task['total_bytes'] ?? null,
            'downloaded_human' => $task['downloaded_human'] ?? null,
            'total_human' => $task['total_human'] ?? null,
            'speed' => $task['speed'] ?? null,
            'speed_human' => $task['speed_human'] ?? null,
            'eta' => $task['eta'] ?? null,
            'eta_human' => $task['eta_human'] ?? null,
            'stream' => $task['stream'] ?? null,
            'download_url' => $task['download_url'] ?? null,
            'filename' => $task['filename'] ?? null,
            'filesize' => $task['filesize'] ?? null,
            'ticket_id' => $task['ticket_id'] ?? null,
            'error' => $task['error'] ?? null,
        ]);
    }

    /**
     * Cancel an ongoing download preparation task.
     */
    public function cancelDownloadTicket(string $taskId): JsonResponse
    {
        $this->mediaService->cancelTask($taskId);

        return response()->json([
            'success' => true,
            'message' => 'Download preparation task has been cancelled.',
        ]);
    }

    /**
     * Get real-time download progress for a given progress key.
     */
    public function downloadProgress(string $progressKey): JsonResponse
    {
        $data = \Illuminate\Support\Facades\Cache::get("download_progress_{$progressKey}");

        if (!$data) {
            return response()->json([
                'success' => false,
                'completed' => true,
                'error' => true,
                'message' => 'The download preparation task was not found or has expired. Please try again.',
                'data' => [
                    'stage' => 'error',
                    'message' => 'The download preparation task was not found or has expired.',
                    'completed' => true,
                    'error' => true,
                ],
                'progress' => [
                    'stage' => 'error',
                    'message' => 'The download preparation task was not found or has expired.',
                    'completed' => true,
                    'error' => true,
                ]
            ]);
        }

        return response()->json([
            'success' => !($data['error'] ?? false),
            'completed' => $data['completed'] ?? false,
            'error' => $data['error'] ?? false,
            'data' => $data,
            'progress' => $data,
        ]);
    }
}
