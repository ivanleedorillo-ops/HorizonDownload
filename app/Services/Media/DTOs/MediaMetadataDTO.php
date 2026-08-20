<?php

namespace App\Services\Media\DTOs;

class MediaMetadataDTO
{
    /**
     * @param MediaFormatDTO[] $formats
     */
    public function __construct(
        public readonly string $platformSlug,
        public readonly string $platformName,
        public readonly string $title,
        public readonly ?string $thumbnail,
        public readonly int $durationSeconds,
        public readonly string $durationFormatted,
        public readonly ?string $author,
        public readonly string $originalUrl,
        public readonly array $formats,
    ) {}

    public function toArray(): array
    {
        return [
            'platform' => $this->platformSlug,
            'platform_name' => $this->platformName,
            'title' => $this->title,
            'thumbnail' => $this->thumbnail,
            'duration' => $this->durationSeconds,
            'duration_formatted' => $this->durationFormatted,
            'author' => $this->author,
            'formats' => array_map(fn(MediaFormatDTO $f) => $f->toArray(), $this->formats),
        ];
    }
}
