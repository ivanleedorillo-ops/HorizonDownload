<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\MediaProcessingException;
use App\Exceptions\MediaUnavailableException;
use App\Exceptions\RateLimitExceededException;
use App\Exceptions\UnsupportedPlatformException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProcessMediaRequest;
use App\Models\ProcessingJob;
use App\Services\Media\AnalysisService;
use App\Services\Media\MediaService;
use App\Services\Media\PlatformDetector;
use App\Services\Security\LogSanitizer;
use App\Services\Security\RateLimitService;
use App\Services\Security\SafeRedirectResolver;
use App\Services\Security\UrlValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class MediaController extends Controller
{
    public function __construct(
        protected MediaService $mediaService,
        protected RateLimitService $rateLimitService,
        protected AnalysisService $analysisService,
        protected UrlValidator $urlValidator,
        protected PlatformDetector $platformDetector,
        protected SafeRedirectResolver $safeRedirectResolver,
    ) {}

    /**
     * Process a video URL, extract metadata, and issue an immutable analysis session with safe selection capabilities.
     */
    public function process(ProcessMediaRequest $request): JsonResponse
    {
        try {
            $this->rateLimitService->hitProcessLimit($request);
            $rawUrl = $request->input('url');

            // 1. Enforce platform allowlist syntax checks before performing any outbound HTTP request
            $host = parse_url($rawUrl, PHP_URL_HOST);
            if (empty($host) && !preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*://~', $rawUrl)) {
                $host = parse_url('https://' . $rawUrl, PHP_URL_HOST);
            }

            if (empty($host) || !$this->urlValidator->isAllowedPlatformHost($host)) {
                throw new UnsupportedPlatformException('This platform or URL is not currently supported.');
            }

            // 2. Follow and validate any redirects safely with DNS pinning and platform allowlist enforcement on every hop
            $normalizedUrl = $this->safeRedirectResolver->resolvePlatformUrl($rawUrl);
            $detection = $this->platformDetector->detect($normalizedUrl);
            $platformSlug = $detection['slug'];

            $metadata = $this->mediaService->extractMetadata($normalizedUrl);
            $analysisData = $this->analysisService->createAnalysis($metadata, $normalizedUrl, $platformSlug);

            return response()->json([
                'success' => true,
                'async' => false,
                'analysis_id' => $analysisData['analysis_id'],
                'expires_at' => $analysisData['expires_at'],
                'media' => $analysisData['media'],
                'selections' => $analysisData['selections'],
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
            Log::error('API media processing unexpected error', LogSanitizer::sanitizeContext([
                'error' => $e->getMessage(),
                'url' => (string) $request->input('url', ''),
            ]));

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
     * Create an asynchronous download preparation task using server-issued analysis and selection capabilities.
     */
    public function createDownloadTicket(Request $request): JsonResponse
    {
        $request->validate([
            'analysis_id' => ['required', 'string', 'max:80'],
            'selection_id' => ['required', 'string', 'max:80'],
            'url' => ['prohibited'],
            'format' => ['prohibited'],
            'format_id' => ['prohibited'],
            'quality' => ['prohibited'],
            'sync' => ['prohibited'],
            'output_path' => ['prohibited'],
            'ffmpeg_args' => ['prohibited'],
            'ytdlp_args' => ['prohibited'],
        ]);

        try {
            $this->rateLimitService->hitDownloadLimit($request);

            $analysisId = $request->input('analysis_id');
            $selectionId = $request->input('selection_id');

            $resolved = $this->analysisService->resolveSelection($analysisId, $selectionId);

            if ($resolved === null) {
                $analysis = $this->analysisService->getAnalysis($analysisId);
                if ($analysis === null) {
                    return response()->json([
                        'success' => false,
                        'error' => [
                            'code' => 'ANALYSIS_NOT_FOUND',
                            'message' => 'The media analysis session was not found or has expired. Please analyze the link again.',
                        ],
                    ], 404);
                }

                return response()->json([
                    'success' => false,
                    'error' => [
                        'code' => 'INVALID_SELECTION',
                        'message' => 'The requested format selection is invalid or does not belong to this analysis session.',
                    ],
                ], 422);
            }

            $sourceUrl = $resolved['analysis']['source_url'];
            $internalFormatId = $resolved['selection']['format_id'];

            // Start non-blocking background task using server-verified parameters
            $task = $this->mediaService->startAsyncPreparation($sourceUrl, $internalFormatId, $request->user()?->id);

            return response()->json([
                'success' => true,
                'async' => true,
                'task_id' => $task['task_id'],
                'task_token' => $task['task_token'],
                'status' => $task['status'],
                'stage' => $task['stage'],
                'percent' => $task['percent'],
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
            Log::error('Download ticket creation failed', LogSanitizer::sanitizeContext([
                'error' => $e->getMessage(),
                'analysis_id' => (string) $request->input('analysis_id', ''),
                'selection_id' => (string) $request->input('selection_id', ''),
            ]));

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'DOWNLOAD_PREPARATION_FAILED',
                    'message' => 'An error occurred while preparing media for download.',
                ],
            ], 500);
        }
    }

    /**
     * Poll status of an asynchronous download preparation task using capability authorization.
     */
    public function getDownloadTicketStatus(Request $request, string $taskId): JsonResponse
    {
        $token = $request->header('X-Preparation-Token') ?: $request->bearerToken();
        if (!$token) {
            return response()->json([
                'success' => false,
                'status' => 'not_found',
                'error' => [
                    'code' => 'TASK_NOT_FOUND',
                    'message' => 'The download preparation task was not found or has expired.',
                ],
            ], 404);
        }

        $task = $this->mediaService->getTaskStatus($taskId, $token);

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

        return response()->json(array_merge(['success' => true], $task));
    }

    /**
     * Cancel an ongoing download preparation task using capability authorization.
     */
    public function cancelDownloadTicket(Request $request, string $taskId): JsonResponse
    {
        $token = $request->header('X-Preparation-Token') ?: $request->bearerToken();
        if (!$token) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'TASK_NOT_FOUND',
                    'message' => 'The download preparation task was not found or has expired.',
                ],
            ], 404);
        }

        $cancelled = $this->mediaService->cancelTask($taskId, $token);

        if (!$cancelled) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'TASK_NOT_FOUND',
                    'message' => 'The download preparation task was not found or has expired.',
                ],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Download preparation task has been cancelled.',
        ]);
    }

    /**
     * Deprecated legacy progress endpoint.
     */
    public function downloadProgress(string $progressKey): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'ENDPOINT_DEPRECATED',
                'message' => 'This legacy progress polling endpoint has been deprecated. Please use durable task status endpoints.',
            ],
        ], 410);
    }
}
