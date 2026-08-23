<?php

namespace App\Services\Media\Extractors;

use App\Exceptions\MediaDeadlineExceededException;
use App\Exceptions\MediaProcessingException;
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

    /**
     * Calculate bounded TikWM transfer and connect timeouts based on remaining deadline.
     *
     * @return array{transfer_timeout: int, connect_timeout: int}
     * @throws MediaDeadlineExceededException
     */
    public static function calculateTikWmTimeoutBudget(?float $overallDeadline): array
    {
        if ($overallDeadline === null) {
            return [
                'transfer_timeout' => 10,
                'connect_timeout' => 5,
            ];
        }

        $remaining = $overallDeadline - microtime(true);
        if ($remaining < 1.0) {
            throw new MediaDeadlineExceededException('Overall media processing deadline exceeded before TikWM metadata extraction.');
        }

        $transferTimeout = min(10, max(1, (int) floor($remaining)));
        $connectTimeout = min(5, $transferTimeout);

        return [
            'transfer_timeout' => $transferTimeout,
            'connect_timeout' => $connectTimeout,
        ];
    }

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

    public function extractMetadata(string $url, ?float $overallDeadline = null): MediaMetadataDTO
    {
        $data = null;
        try {
            $data = $this->executeYtDlpDump($url, $overallDeadline);
        } catch (MediaDeadlineExceededException $e) {
            // Deadline exhaustion must immediately re-throw; NEVER attempt TikWM
            throw $e;
        } catch (\Throwable $e) {
            // Ordinary process failure, MediaUnavailableException, etc.
            // Allow TikWM fallback when time permits
        }

        if (!$data || empty($data['title'])) {
            if ($overallDeadline !== null) {
                $remaining = $overallDeadline - microtime(true);
                if ($remaining < 2.0) {
                    throw new MediaDeadlineExceededException('Overall media processing deadline exceeded before TikWM metadata extraction.');
                }
            }
            $data = $this->extractViaTikWm($url, $overallDeadline);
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

    protected function extractViaTikWm(string $url, ?float $overallDeadline = null): array
    {
        // 1. Resolve DNS first
        $validator = app(\App\Services\Security\UrlValidator::class);
        $publicIps = $validator->resolvePublicIpAddresses('www.tikwm.com');
        $pinnedIp = $publicIps[0];

        // 2. Recalculate remaining time budget AFTER DNS resolution and BEFORE initializing cURL
        $budget = self::calculateTikWmTimeoutBudget($overallDeadline);
        $timeout = $budget['transfer_timeout'];
        $connectTimeout = $budget['connect_timeout'];

        // 3. Initialize and configure cURL
        $apiUrl = 'https://www.tikwm.com/api/?hd=1&url=' . urlencode($url);
        $ch = curl_init($apiUrl);
        if ($ch === false) {
            throw new \RuntimeException('Failed to initialize cURL for TikTok extraction.');
        }

        $resolveEntry = \App\Services\Security\CurlResolveHelper::formatResolveEntry('www.tikwm.com', 443, $pinnedIp);
        curl_setopt($ch, CURLOPT_RESOLVE, [$resolveEntry]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        curl_setopt($ch, CURLOPT_USERAGENT, 'HorizonDownload/2.0');
        $res = curl_exec($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($overallDeadline !== null && microtime(true) >= $overallDeadline) {
            throw new MediaDeadlineExceededException('Overall media processing deadline exceeded during TikWM metadata extraction.');
        }

        if ($res === false || $errno !== 0) {
            throw new \RuntimeException('Failed to connect to TikTok extraction API.');
        }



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
