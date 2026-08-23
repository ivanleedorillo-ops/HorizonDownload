<?php

namespace App\Services\Media;

use App\Services\Media\DTOs\MediaMetadataDTO;
use Illuminate\Support\Facades\Cache;

class AnalysisService
{
    private const CACHE_PREFIX = 'media_analysis:';

    /**
     * Create an immutable server-side analysis session record and issue safe capabilities.
     *
     * @param MediaMetadataDTO $metadata
     * @param string $normalizedUrl
     * @param string $platformSlug
     * @return array Public response payload
     */
    public function createAnalysis(MediaMetadataDTO $metadata, string $normalizedUrl, string $platformSlug): array
    {
        $analysisId = 'an_' . bin2hex(random_bytes(16));
        $rawTtl = (int) config('media.analysis_ttl_seconds', config('media.cache_ttl_seconds', 1800));
        $ttlSeconds = max(60, min(86400, $rawTtl)); // Bound between 60s and 24h
        $expiresAt = now()->addSeconds($ttlSeconds)->timestamp;
        
        $rawMaxSelections = (int) config('media.max_selections_per_analysis', 50);
        $maxSelections = max(1, min(100, $rawMaxSelections)); // Bound between 1 and 100

        $internalSelections = [];
        $publicSelections = [];

        $rawFormats = array_slice($metadata->formats, 0, $maxSelections);

        foreach ($rawFormats as $fmt) {
            $selectionId = 'sel_' . bin2hex(random_bytes(12));

            // Internal verified definition
            $internalSelections[$selectionId] = [
                'selection_id' => $selectionId,
                'format_id' => $fmt->formatId,
                'extension' => $fmt->extension,
                'quality_label' => $fmt->qualityLabel,
                'label' => $fmt->qualityLabel,
                'resolution' => $fmt->height ? "{$fmt->height}p" : ($fmt->hasVideo ? 'SD' : 'Audio'),
                'width' => $fmt->width,
                'height' => $fmt->height,
                'filesize' => $fmt->filesize,
                'estimated_size' => $fmt->filesize,
                'filesize_human' => $fmt->filesizeHuman,
                'has_video' => $fmt->hasVideo,
                'has_audio' => $fmt->hasAudio,
                'direct_url' => $fmt->directUrl,
            ];

            // Public sanitized payload
            $publicSelections[] = [
                'selection_id' => $selectionId,
                'format_id' => $selectionId, // Populated for backward compatibility with existing dropdown bindings
                'label' => $fmt->qualityLabel,
                'quality_label' => $fmt->qualityLabel,
                'resolution' => $fmt->height ? "{$fmt->height}p" : ($fmt->hasVideo ? 'SD' : 'Audio'),
                'extension' => $fmt->extension,
                'estimated_size' => $fmt->filesize,
                'filesize' => $fmt->filesize,
                'filesize_human' => $fmt->filesizeHuman,
                'has_video' => $fmt->hasVideo,
                'has_audio' => $fmt->hasAudio,
                'width' => $fmt->width,
                'height' => $fmt->height,
            ];
        }

        $record = [
            'analysis_id' => $analysisId,
            'source_url' => $normalizedUrl,
            'platform' => $platformSlug,
            'created_at' => now()->timestamp,
            'expires_at' => $expiresAt,
            'schema_version' => 2,
            'media' => [
                'platform' => $platformSlug,
                'platform_name' => $metadata->platformName,
                'title' => $metadata->title,
                'author' => $metadata->author,
                'thumbnail' => $metadata->thumbnail,
                'duration' => $metadata->durationSeconds,
                'duration_formatted' => $metadata->durationFormatted,
                'formats' => $publicSelections,
            ],
            'selections' => $internalSelections,
        ];

        Cache::put(self::CACHE_PREFIX . $analysisId, $record, $ttlSeconds);

        return [
            'analysis_id' => $analysisId,
            'expires_at' => $expiresAt,
            'media' => $record['media'],
            'selections' => $publicSelections,
        ];
    }

    /**
     * Retrieve an active analysis session record.
     */
    public function getAnalysis(string $analysisId): ?array
    {
        if (empty($analysisId) || !preg_match('/^an_[a-f0-9]{32}$/', $analysisId)) {
            return null;
        }

        $record = Cache::get(self::CACHE_PREFIX . $analysisId);
        if (!$record || !is_array($record)) {
            return null;
        }

        // Validate expiration
        if (isset($record['expires_at']) && $record['expires_at'] < now()->timestamp) {
            Cache::forget(self::CACHE_PREFIX . $analysisId);
            return null;
        }

        return $record;
    }

    /**
     * Resolve a selection capability within an analysis session.
     *
     * @return array{analysis: array, selection: array}|null
     */
    public function resolveSelection(string $analysisId, string $selectionId): ?array
    {
        $analysis = $this->getAnalysis($analysisId);
        if (!$analysis) {
            return null;
        }

        if (empty($selectionId) || !isset($analysis['selections'][$selectionId])) {
            return null;
        }

        return [
            'analysis' => $analysis,
            'selection' => $analysis['selections'][$selectionId],
        ];
    }
}
