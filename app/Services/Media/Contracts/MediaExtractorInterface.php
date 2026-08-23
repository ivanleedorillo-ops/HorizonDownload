<?php

namespace App\Services\Media\Contracts;

use App\Services\Media\DTOs\MediaMetadataDTO;

interface MediaExtractorInterface
{
    /**
     * Check if this extractor supports the given normalized URL.
     */
    public function supports(string $url): bool;

    /**
     * Return the unique platform slug (e.g., 'youtube', 'tiktok', 'facebook').
     */
    public function getPlatformSlug(): string;

    /**
     * Extract full video metadata and available formats for the given URL.
     */
    public function extractMetadata(string $url, ?float $overallDeadline = null): MediaMetadataDTO;


    /**
     * Resolve a direct download URL or generate a streamable temporary file path for the given format ID.
     *
     * @return array{type: 'url'|'file', target: string, filename: string, mime: string}
     */
    public function resolveDownload(string $url, string $formatId): array;
}
