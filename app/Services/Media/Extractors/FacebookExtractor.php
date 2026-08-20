<?php

namespace App\Services\Media\Extractors;

use App\Services\Media\Contracts\MediaExtractorInterface;
use App\Services\Media\DTOs\MediaFormatDTO;
use App\Services\Media\DTOs\MediaMetadataDTO;

class FacebookExtractor extends BaseExtractor implements MediaExtractorInterface
{
    protected array $supportedDomains = [
        'facebook.com',
        'www.facebook.com',
        'm.facebook.com',
        'web.facebook.com',
        'fb.watch',
        'fb.com',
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
        return 'facebook';
    }

    public function extractMetadata(string $url): MediaMetadataDTO
    {
        $data = $this->executeYtDlpDump($url);

        $title = $data['title'] ?? ($data['description'] ?? 'Facebook Video');
        $thumbnail = $data['thumbnail'] ?? null;
        $duration = (int) ($data['duration'] ?? 0);
        $uploader = $data['uploader'] ?? ($data['channel'] ?? 'Facebook User');

        $formats = [];
        $rawFormats = $data['formats'] ?? [];
        $availableHeights = [];

        foreach ($rawFormats as $f) {
            $w = (int) ($f['width'] ?? 0);
            $h = (int) ($f['height'] ?? 0);
            $vcodec = $f['vcodec'] ?? '';

            if ($vcodec !== 'none' && ($h > 0 || $w > 0)) {
                $effectiveRes = ($w > 0 && $h > 0) ? min($w, $h) : max($w, $h);
                if ($effectiveRes >= 900 || max($w, $h) >= 1600) {
                    $availableHeights['res_1080'] = ['label' => '1080p Full HD Video', 'h' => $h ?: 1080, 'w' => $w ?: 1920, 'tag' => 'Full HD', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 600 || max($w, $h) >= 1100) {
                    $availableHeights['res_720'] = ['label' => '720p HD Video', 'h' => $h ?: 720, 'w' => $w ?: 1280, 'tag' => 'HD Quality', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 400 || max($w, $h) >= 700) {
                    $availableHeights['res_480'] = ['label' => 'Standard Video (480p)', 'h' => $h ?: 480, 'w' => $w ?: 854, 'tag' => 'Standard', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                } elseif ($effectiveRes >= 300) {
                    $availableHeights['res_360'] = ['label' => 'Medium Quality (360p)', 'h' => $h ?: 360, 'w' => $w ?: 640, 'tag' => 'Medium', 'fs' => $f['filesize'] ?? ($f['filesize_approx'] ?? null)];
                }
            }
        }

        // If specific tiers were extracted, add them; otherwise fallback to detected HD/SD
        if (!empty($availableHeights)) {
            $order = ['res_1080', 'res_720', 'res_480', 'res_360'];
            foreach ($order as $tierKey) {
                if (isset($availableHeights[$tierKey])) {
                    $tier = $availableHeights[$tierKey];
                    $formats[] = new MediaFormatDTO(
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
        } else {
            $detectedH = (int) ($data['height'] ?? 1080);
            $detectedW = (int) ($data['width'] ?? 1920);
            $formats[] = new MediaFormatDTO(
                formatId: 'fb_hd',
                extension: 'mp4',
                qualityLabel: ($detectedH >= 1000 || $detectedW >= 1900) ? '1080p Full HD Video' : '720p HD Video',
                filesize: $data['filesize'] ?? ($data['filesize_approx'] ?? null),
                filesizeHuman: $this->formatBytes($data['filesize'] ?? ($data['filesize_approx'] ?? null)) ?: 'HD Quality',
                hasVideo: true,
                hasAudio: true,
                height: $detectedH,
                width: $detectedW,
                directUrl: null
            );

            $formats[] = new MediaFormatDTO(
                formatId: 'fb_sd',
                extension: 'mp4',
                qualityLabel: 'Standard Video (480p / 360p)',
                filesize: null,
                filesizeHuman: 'Fast Download',
                hasVideo: true,
                hasAudio: true,
                height: 480,
                width: 854,
                directUrl: null
            );
        }

        // Audio Track
        $formats[] = new MediaFormatDTO(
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

        return new MediaMetadataDTO(
            platformSlug: 'facebook',
            platformName: 'Facebook',
            title: $title,
            thumbnail: $thumbnail,
            durationSeconds: $duration,
            durationFormatted: $this->formatDuration($duration),
            author: $uploader,
            originalUrl: $url,
            formats: $formats
        );
    }

    public function resolveDownload(string $url, string $formatId): array
    {
        $metadata = $this->extractMetadata($url);
        $filename = $this->sanitizeFilename($metadata->title, 'mp4');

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
