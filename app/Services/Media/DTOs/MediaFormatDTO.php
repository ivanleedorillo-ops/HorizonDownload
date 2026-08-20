<?php

namespace App\Services\Media\DTOs;

class MediaFormatDTO
{
    public function __construct(
        public readonly string $formatId,
        public readonly string $extension,     // e.g. 'mp4', 'mp3', 'webm'
        public readonly string $qualityLabel,  // e.g. '1080p60', '720p', '480p', 'Audio (MP3)'
        public readonly ?int $filesize,        // in bytes (nullable if unknown)
        public readonly string $filesizeHuman, // e.g. '42.5 MB'
        public readonly bool $hasVideo,
        public readonly bool $hasAudio,
        public readonly ?int $height = null,
        public readonly ?int $width = null,
        public readonly ?string $directUrl = null,
    ) {}

    public function toArray(): array
    {
        return [
            'format_id' => $this->formatId,
            'extension' => $this->extension,
            'quality_label' => $this->qualityLabel,
            'filesize' => $this->filesize,
            'filesize_human' => $this->filesizeHuman,
            'has_video' => $this->hasVideo,
            'has_audio' => $this->hasAudio,
            'height' => $this->height,
            'width' => $this->width,
        ];
    }
}
