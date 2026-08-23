<?php

namespace App\Services\Media;

use App\Exceptions\MediaProcessingException;
use App\Exceptions\MediaUnavailableException;
use App\Exceptions\UnsupportedPlatformException;
use App\Jobs\PrepareMediaDownloadJob;
use App\Models\MediaPreparation;
use App\Services\Media\DTOs\MediaMetadataDTO;
use App\Services\Security\UrlValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MediaService
{
    public function __construct(
        protected UrlValidator $urlValidator,
        protected PlatformDetector $platformDetector,
        protected MediaProcessor $mediaProcessor,
        protected PreparationStateService $stateService,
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
     * Start a durable, supervised asynchronous media preparation queue job.
     *
     * @throws MediaProcessingException
     */
    public function startAsyncPreparation(string $rawUrl, string $formatId, ?int $userId = null): array
    {
        $normalizedUrl = $this->urlValidator->validateAndNormalize($rawUrl);
        $detection = $this->platformDetector->detect($normalizedUrl);
        $platformSlug = $detection['platform']?->slug ?? 'generic';

        return DB::transaction(function () use ($normalizedUrl, $formatId, $platformSlug, $userId) {
            $created = $this->stateService->createPreparation(
                $normalizedUrl,
                $formatId,
                $platformSlug,
                $userId
            );

            // Dispatch to dedicated media queue after transaction commits
            PrepareMediaDownloadJob::dispatch($created['task_id'])->afterCommit();

            return [
                'task_id' => $created['task_id'],
                'task_token' => $created['task_token'],
                'status' => MediaPreparation::STATUS_QUEUED,
                'stage' => MediaPreparation::STAGE_QUEUED,
                'percent' => 0,
                'message' => 'Queued for media preparation...',
            ];
        });
    }

    /**
     * Get current status of a preparation task, requiring capability authorization.
     */
    public function getTaskStatus(string $taskId, ?string $rawToken = null): ?array
    {
        $prep = $this->stateService->findAuthorized($taskId, $rawToken);
        if (!$prep) {
            return null;
        }

        $downloadUrl = null;
        if ($prep->status === MediaPreparation::STATUS_COMPLETED && $prep->download_ticket_id) {
            $downloadUrl = route('media.download.stream', ['ticket' => $prep->download_ticket_id], false);
        }

        return [
            'task_id' => $prep->public_id,
            'status' => $prep->status,
            'stage' => $prep->stage,
            'percent' => (int) $prep->percent,
            'message' => $prep->message,
            'downloaded_bytes' => $prep->downloaded_bytes,
            'total_bytes' => $prep->total_bytes,
            'downloaded_human' => $prep->downloaded_bytes ? MediaProcessor::formatBytes($prep->downloaded_bytes) : null,
            'total_human' => $prep->total_bytes ? MediaProcessor::formatBytes($prep->total_bytes) : null,
            'speed' => $prep->speed_bytes_per_second,
            'speed_human' => $prep->speed_bytes_per_second ? MediaProcessor::formatSpeed($prep->speed_bytes_per_second) : null,
            'eta' => $prep->eta_seconds,
            'eta_human' => $prep->eta_seconds ? MediaProcessor::formatEta($prep->eta_seconds) : null,
            'download_url' => $downloadUrl,
            'filename' => $prep->output_filename,
            'filesize' => $prep->output_filesize,
            'ticket_id' => $prep->download_ticket_id,
            'error' => $prep->error_message,
        ];
    }

    /**
     * Cancel an active task, requiring capability authorization.
     */
    public function cancelTask(string $taskId, ?string $rawToken = null): bool
    {
        $prep = $this->stateService->findAuthorized($taskId, $rawToken);
        if (!$prep) {
            return false;
        }

        return $this->stateService->requestCancellation($prep);
    }
}
