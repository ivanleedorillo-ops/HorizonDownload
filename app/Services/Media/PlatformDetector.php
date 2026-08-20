<?php

namespace App\Services\Media;

use App\Exceptions\UnsupportedPlatformException;
use App\Models\Platform;
use App\Services\Media\Contracts\MediaExtractorInterface;
use App\Services\Media\Extractors\FacebookExtractor;
use App\Services\Media\Extractors\TikTokExtractor;
use App\Services\Media\Extractors\YouTubeExtractor;

class PlatformDetector
{
    /**
     * @var array<class-string<MediaExtractorInterface>>
     */
    protected array $extractors = [
        YouTubeExtractor::class,
        TikTokExtractor::class,
        FacebookExtractor::class,
    ];

    /**
     * Detect matching extractor and platform model for the provided URL.
     *
     * @throws UnsupportedPlatformException
     */
    public function detect(string $url): array
    {
        $matchingExtractor = null;

        foreach ($this->extractors as $extractorClass) {
            /** @var MediaExtractorInterface $instance */
            $instance = app($extractorClass);
            if ($instance->supports($url)) {
                $matchingExtractor = $instance;
                break;
            }
        }

        if (!$matchingExtractor) {
            throw new UnsupportedPlatformException('The provided URL does not match any supported video platform (YouTube, TikTok, Facebook).');
        }

        $platform = Platform::where('slug', $matchingExtractor->getPlatformSlug())->first();

        if ($platform && !$platform->enabled) {
            throw new UnsupportedPlatformException("Processing for {$platform->name} is currently disabled.");
        }

        return [
            'extractor' => $matchingExtractor,
            'platform' => $platform,
            'slug' => $matchingExtractor->getPlatformSlug(),
        ];
    }

    /**
     * Return all supported platform information.
     */
    public function getSupportedPlatforms(): array
    {
        return Platform::where('enabled', true)->get()->toArray();
    }
}
