<?php

namespace Tests\Unit;

use Tests\TestCase;

class LegacyRetirementTest extends TestCase
{
    public function test_forbidden_legacy_patterns_are_completely_absent(): void
    {
        $forbiddenLiteralPatterns = [
            'proc_open',
            'popen',
            'WScript',
            'Start-Process',
            'download_task:',
            'download_progress_',
            'active_media_download_tasks',
            'media:prepare-download',
            'media:execute-download',
        ];

        $scanDirectories = [
            app_path(),
            base_path('routes'),
            resource_path('views'),
        ];

        $violations = [];

        foreach ($scanDirectories as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if ($file->isFile() && in_array($file->getExtension(), ['php', 'blade.php'])) {
                    $content = file_get_contents($file->getRealPath());
                    $filePath = $file->getRealPath();

                    // Check for standalone shell exec(...)
                    if (preg_match('/(?<!curl_)(?<!->)\bexec\s*\(/i', $content)) {
                        $violations[] = "File [{$filePath}] contains forbidden shell [exec(].";
                    }

                    foreach ($forbiddenLiteralPatterns as $pattern) {
                        // Allow intentional 410 route definition name in routes/api.php
                        if ($pattern === 'download_progress_' && str_contains($filePath, 'routes\api.php')) {
                            continue;
                        }

                        if (str_contains($content, $pattern)) {
                            $violations[] = "File [{$filePath}] contains forbidden legacy pattern [{$pattern}].";
                        }
                    }
                }
            }
        }

        $this->assertEmpty(
            $violations,
            "Legacy retirement check failed:\n" . implode("\n", $violations)
        );
    }
}
