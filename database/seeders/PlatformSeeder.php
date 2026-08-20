<?php

namespace Database\Seeders;

use App\Models\Platform;
use Illuminate\Database\Seeder;

class PlatformSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $platforms = [
            [
                'name' => 'YouTube',
                'slug' => 'youtube',
                'domain_patterns' => [
                    'youtube.com',
                    'www.youtube.com',
                    'm.youtube.com',
                    'youtu.be',
                    'youtube-nocookie.com',
                ],
                'enabled' => true,
                'icon' => 'youtube',
                'max_duration' => 14400,
            ],
            [
                'name' => 'TikTok',
                'slug' => 'tiktok',
                'domain_patterns' => [
                    'tiktok.com',
                    'www.tiktok.com',
                    'm.tiktok.com',
                    'vt.tiktok.com',
                    'vm.tiktok.com',
                ],
                'enabled' => true,
                'icon' => 'tiktok',
                'max_duration' => 3600,
            ],
            [
                'name' => 'Facebook',
                'slug' => 'facebook',
                'domain_patterns' => [
                    'facebook.com',
                    'www.facebook.com',
                    'm.facebook.com',
                    'web.facebook.com',
                    'fb.watch',
                    'fb.com',
                ],
                'enabled' => true,
                'icon' => 'facebook',
                'max_duration' => 7200,
            ],
        ];

        foreach ($platforms as $platform) {
            Platform::updateOrCreate(
                ['slug' => $platform['slug']],
                $platform
            );
        }
    }
}
