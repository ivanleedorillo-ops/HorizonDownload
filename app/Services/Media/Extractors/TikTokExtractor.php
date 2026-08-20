<?php

namespace App\Services\Media\Extractors;

use App\Services\Media\Contracts\MediaExtractorInterface;
use App\Services\Media\DTOs\MediaFormatDTO;
use App\Services\Media\DTOs\MediaMetadataDTO;

class TikTokExtractor extends BaseExtractor implements MediaExtractorInterface
{
    protected array $supportedDomains = [
        'tiktok.com',
        'www.tiktok.com',
        'm.tiktok.com',
        'vt.tiktok.com',
        'vm.tiktok.com',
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
        return 'tiktok';
    }

    public function extractMetadata(string $url): MediaMetadataDTO
    {
        $data = null;
        try {
            $data = $this->executeYtDlpDump($url);
        } catch (\Throwable $e) {
            // yt-dlp failed (e.g. TikTok bot challenge), try direct mobile API
        }

        if (!$data || empty($data['title'])) {
            $data = $this->extractViaTikWm($url);
        }

        $title = $data['title'] ?? ($data['description'] ?? 'TikTok Video');
        $thumbnail = $data['thumbnail'] ?? null;
        $duration = (int) ($data['duration'] ?? 0);
        $uploader = $data['uploader'] ?? ($data['creator'] ?? 'TikTok Creator');

        $formats = [];

        $detectedH = (int) ($data['height'] ?? 1080);
        $detectedW = (int) ($data['width'] ?? 1920);
        $effectiveShort = min($detectedH, $detectedW);

        // 1. HD Watermark-free Video Format (1080p+ / 720p)
        $hdUrl = $data['hd_url'] ?? ($data['url'] ?? null);
        $hdLabel = ($effectiveShort >= 900) ? '1080p Full HD Video' : (($effectiveShort >= 600) ? '720p HD Video' : 'HD Video');
        $formats[] = new MediaFormatDTO(
            formatId: 'tiktok_hd',
            extension: 'mp4',
            qualityLabel: $hdLabel,
            filesize: $data['filesize'] ?? ($data['filesize_approx'] ?? null),
            filesizeHuman: $this->formatBytes($data['filesize'] ?? ($data['filesize_approx'] ?? null)) ?: 'HD Quality',
            hasVideo: true,
            hasAudio: true,
            height: $detectedH,
            width: $detectedW,
            directUrl: $hdUrl
        );

        // 2. Standard MP4 (SD / 480p / 360p)
        $sdUrl = $data['sd_url'] ?? ($data['play'] ?? $hdUrl);
        $formats[] = new MediaFormatDTO(
            formatId: 'tiktok_sd',
            extension: 'mp4',
            qualityLabel: 'Standard Video (480p / 360p)',
            filesize: null,
            filesizeHuman: 'Fast Download',
            hasVideo: true,
            hasAudio: true,
            height: (int) round($detectedH * 0.5),
            width: (int) round($detectedW * 0.5),
            directUrl: $sdUrl
        );

        // 3. Audio Track
        $audioUrl = $data['audio_url'] ?? null;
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
            directUrl: $audioUrl
        );

        return new MediaMetadataDTO(
            platformSlug: 'tiktok',
            platformName: 'TikTok',
            title: $title,
            thumbnail: $thumbnail,
            durationSeconds: $duration,
            durationFormatted: $this->formatDuration($duration),
            author: $uploader,
            originalUrl: $url,
            formats: $formats
        );
    }

    protected function extractViaTikWm(string $url): array
    {
        $ch = curl_init('https://www.tikwm.com/api/?hd=1&url=' . urlencode($url));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
        $res = curl_exec($ch);
        curl_close($ch);

        $json = json_decode($res, true);
        if (isset($json['data']) && is_array($json['data'])) {
            $item = $json['data'];
            $w = (int) ($item['width'] ?? ($item['video']['width'] ?? 1080));
            $h = (int) ($item['height'] ?? ($item['video']['height'] ?? 1920));
            return [
                'title' => $item['title'] ?? 'TikTok Video',
                'thumbnail' => $item['cover'] ?? ($item['origin_cover'] ?? null),
                'duration' => $item['duration'] ?? 0,
                'uploader' => $item['author']['nickname'] ?? ($item['author']['unique_id'] ?? 'TikTok Creator'),
                'url' => $item['hdplay'] ?? ($item['play'] ?? null),
                'hd_url' => $item['hdplay'] ?? ($item['play'] ?? null),
                'sd_url' => $item['play'] ?? ($item['hdplay'] ?? null),
                'audio_url' => $item['music'] ?? null,
                'filesize' => $item['size'] ?? null,
                'width' => $w,
                'height' => $h,
            ];
        }

        throw new \RuntimeException('Failed to extract TikTok media metadata from all sources.');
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
