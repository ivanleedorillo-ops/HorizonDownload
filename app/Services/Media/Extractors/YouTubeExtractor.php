<?php

namespace App\Services\Media\Extractors;

use App\Exceptions\MediaUnavailableException;
use App\Services\Media\Contracts\MediaExtractorInterface;
use App\Services\Media\DTOs\MediaFormatDTO;
use App\Services\Media\DTOs\MediaMetadataDTO;
use Illuminate\Support\Facades\Log;

class YouTubeExtractor extends BaseExtractor implements MediaExtractorInterface
{
    protected array $supportedDomains = [
        'youtube.com',
        'www.youtube.com',
        'm.youtube.com',
        'youtu.be',
        'music.youtube.com',
        'youtube-nocookie.com',
    ];

    public function supports(string $url): bool
    {
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?? '');
        foreach ($this->supportedDomains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }
        return false;
    }

    public function getPlatformSlug(): string
    {
        return 'youtube';
    }

    public function extractMetadata(string $url, ?float $overallDeadline = null): MediaMetadataDTO
    {
        $data = $this->executeYtDlpDump($url, $overallDeadline);


        $title = $data['title'] ?? 'YouTube Video';
        $thumbnail = $data['thumbnail'] ?? null;
        $duration = (int) ($data['duration'] ?? 0);
        $uploader = $data['uploader'] ?? ($data['channel'] ?? 'YouTube Creator');

        // Check if duration exceeds maximum allowed
        $maxDuration = (int) config('media.max_duration_seconds', 14400);
        if ($duration > $maxDuration) {
            throw new MediaUnavailableException("This video exceeds the maximum allowable duration of {$this->formatDuration($maxDuration)}.");
        }

        $formats = $this->parseFormats($data['formats'] ?? [], $data['url'] ?? null);

        return new MediaMetadataDTO(
            platformSlug: 'youtube',
            platformName: 'YouTube',
            title: $title,
            thumbnail: $thumbnail,
            durationSeconds: $duration,
            durationFormatted: $this->formatDuration($duration),
            author: $uploader,
            originalUrl: $url,
            formats: $formats
        );
    }

    /**
     * Parse raw extractor formats into standardized high-quality formats.
     *
     * @return MediaFormatDTO[]
     */
    protected function parseFormats(array $rawFormats, ?string $fallbackDirectUrl): array
    {
        $parsed = [];

        // Collect all available video stream resolutions with effective dimension (handles landscape & portrait)
        $availableHeights = [];
        $maxDimension = 0;

        foreach ($rawFormats as $f) {
            $w = (int) ($f['width'] ?? 0);
            $h = (int) ($f['height'] ?? 0);
            $vcodec = $f['vcodec'] ?? '';

            if ($vcodec !== 'none' && ($h > 0 || $w > 0)) {
                // Effective short-dimension represents the video resolution tier
                $effectiveRes = ($w > 0 && $h > 0) ? min($w, $h) : max($w, $h);
                if ($effectiveRes > $maxDimension) {
                    $maxDimension = $effectiveRes;
                }

                // Categorize into standard tiers
                if ($effectiveRes >= 2000 || max($w, $h) >= 3800) {
                    $availableHeights['res_2160'] = ['label' => '4K Ultra HD (2160p)', 'h' => 2160, 'w' => 3840, 'tag' => 'Ultra HD', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 1300 || max($w, $h) >= 2400) {
                    $availableHeights['res_1440'] = ['label' => '2K Quad HD (1440p)', 'h' => 1440, 'w' => 2560, 'tag' => 'Quad HD', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 900 || max($w, $h) >= 1600) {
                    $availableHeights['res_1080'] = ['label' => '1080p Full HD Video', 'h' => 1080, 'w' => 1920, 'tag' => 'Full HD', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 600 || max($w, $h) >= 1100) {
                    $availableHeights['res_720'] = ['label' => '720p HD Video', 'h' => 720, 'w' => 1280, 'tag' => 'HD Quality', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 400 || max($w, $h) >= 700) {
                    $availableHeights['res_480'] = ['label' => 'Standard Video (480p)', 'h' => 480, 'w' => 854, 'tag' => 'Standard', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 300 || max($w, $h) >= 500) {
                    $availableHeights['res_360'] = ['label' => 'Medium Quality (360p)', 'h' => 360, 'w' => 640, 'tag' => 'Medium', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 200) {
                    $availableHeights['res_240'] = ['label' => 'Fast Download (240p)', 'h' => 240, 'w' => 426, 'tag' => 'Fast Download', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                }
            }
        }

        // Default fallback if no detailed streams could be parsed
        if (empty($availableHeights)) {
            $availableHeights['res_720'] = ['label' => '720p HD Video', 'h' => 720, 'w' => 1280, 'tag' => 'HD Quality', 'fs' => null];
            $availableHeights['res_360'] = ['label' => 'Medium Quality (360p)', 'h' => 360, 'w' => 640, 'tag' => 'Medium', 'fs' => null];
        }

        // Ordered resolution list
        $order = ['res_2160', 'res_1440', 'res_1080', 'res_720', 'res_480', 'res_360', 'res_240'];

        foreach ($order as $tierKey) {
            if (isset($availableHeights[$tierKey])) {
                $tier = $availableHeights[$tierKey];
                $parsed[] = new MediaFormatDTO(
                    formatId: $tierKey,
                    extension: 'mp4',
                    qualityLabel: $tier['label'],
                    filesize: $tier['fs'],
                    filesizeHuman: $this->formatBytes($tier['fs']) ?: $tier['tag'],
                    hasVideo: true,
                    hasAudio: true,
                    height: $tier['h'],
                    width: $tier['w'],
                    directUrl: null
                );
            }
        }

        // Audio Soundtrack (MP3)
        $parsed[] = new MediaFormatDTO(
            formatId: 'audio_mp3',
            extension: 'mp3',
            qualityLabel: 'Audio Soundtrack (MP3)',
            filesize: null,
            filesizeHuman: '320 kbps High Quality',
            hasVideo: false,
            hasAudio: true,
            height: null,
            width: null,
            directUrl: null
        );

        return $parsed;
    }

    public function resolveDownload(string $url, string $formatId): array
    {
        $metadata = $this->extractMetadata($url);
        $filename = $this->sanitizeFilename($metadata->title, 'mp4');

        // Check if format is audio
        if ($formatId === 'audio_mp3') {
            $filename = $this->sanitizeFilename($metadata->title, 'mp3');
            return [
                'type' => 'process_audio',
                'url' => $url,
                'filename' => $filename,
                'mime' => 'audio/mpeg',
            ];
        }

        return [
            'type' => 'process_video',
            'url' => $url,
            'format_id' => $formatId,
            'filename' => $filename,
            'mime' => 'video/mp4',
        ];
    }
}
