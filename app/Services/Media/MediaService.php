<?php

namespace App\Services\Media;

use App\Exceptions\MediaProcessingException;
use App\Exceptions\MediaUnavailableException;
use App\Exceptions\UnsupportedPlatformException;
use App\Jobs\ProcessMediaJob;
use App\Models\ProcessingJob;
use App\Services\Media\DTOs\MediaMetadataDTO;
use App\Services\Security\UrlValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MediaService
{
    public function __construct(
        protected UrlValidator $urlValidator,
        protected PlatformDetector $platformDetector,
        protected MediaProcessor $mediaProcessor,
        protected ProcessManager $processManager,
    ) {}

    /**
     * Process URL and extract media metadata with caching.
     *
     * @throws UnsupportedPlatformException|MediaUnavailableException|MediaProcessingException
     */
    public function extractMetadata(string $rawUrl): MediaMetadataDTO
    {
        $normalizedUrl = $this->urlValidator->validateAndNormalize($rawUrl);
        $detection = $this->platformDetector->detect($normalizedUrl);
        $extractor = $detection['extractor'];

        $cacheKey = 'media_meta:' . hash('sha256', $normalizedUrl);
        $cacheTtl = (int) config('media.cache_ttl_seconds', 1800);

        return Cache::remember($cacheKey, $cacheTtl, function () use ($extractor, $normalizedUrl) {
            return $extractor->extractMetadata($normalizedUrl);
        });
    }

    /**
     * Start a non-blocking asynchronous media preparation task.
     *
     * @throws MediaProcessingException
     */
    public function startAsyncPreparation(string $rawUrl, string $formatId): array
    {
        $normalizedUrl = $this->urlValidator->validateAndNormalize($rawUrl);
        $this->platformDetector->detect($normalizedUrl);

        if (!$this->processManager->canStartTask()) {
            throw new MediaProcessingException('The server is currently at maximum media processing capacity. Please wait a moment and try again.');
        }

        $taskId = 'task_' . Str::random(24);

        return $this->processManager->launchBackgroundTask($taskId, $normalizedUrl, $formatId);
    }

    /**
     * Get the current status of an asynchronous preparation task and refresh heartbeat.
     */
    public function getTaskStatus(string $taskId): ?array
    {
        $task = Cache::get("download_task:{$taskId}");
        if (!$task) {
            return null;
        }

        // Update heartbeat timestamp to prove the client is still active
        if ($task['status'] === 'processing') {
            $task['last_heartbeat'] = now()->timestamp;
            Cache::put("download_task:{$taskId}", $task, config('media.task_timeout_seconds', 900));
        }

        return $task;
    }

    /**
     * Cancel an active task and terminate its process tree.
     */
    public function cancelTask(string $taskId): bool
    {
        return $this->processManager->cancelTask($taskId);
    }

    /**
     * Prepare a secure download ticket synchronously (for testing and direct CLI invocation).
     */
    public function prepareDownload(string $rawUrl, string $formatId, ?string $progressKey = null): array
    {
        $normalizedUrl = $this->urlValidator->validateAndNormalize($rawUrl);
        $detection = $this->platformDetector->detect($normalizedUrl);

        return $this->mediaProcessor->processDownload(
            $normalizedUrl,
            $formatId,
            $detection['slug'],
            $progressKey
        );
    }
}
