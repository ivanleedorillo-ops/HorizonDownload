<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DownloadTicketSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected string $isolatedTempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedTempDir = storage_path('framework/testing/test_media_' . uniqid());
        if (!is_dir($this->isolatedTempDir)) {
            File::makeDirectory($this->isolatedTempDir, 0755, true);
        }
        config(['media.temp_path' => $this->isolatedTempDir]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->isolatedTempDir)) {
            File::deleteDirectory($this->isolatedTempDir);
        }
        parent::tearDown();
    }

    public function test_non_existent_ticket_returns_404(): void
    {
        $response = $this->get('/download/unknown-random-uuid-999');
        $response->assertStatus(404);
    }

    public function test_expired_ticket_returns_404_when_test_clock_advances(): void
    {
        $testFile = $this->isolatedTempDir . '/test_expiring_file_' . time() . '.mp4';
        file_put_contents($testFile, 'dummy video binary for expiration testing');

        $ticketId = 'short-lived-ticket-' . uniqid();
        // Ticket with 10-second TTL
        Cache::put("download_ticket:{$ticketId}", [
            'file_path' => $testFile,
            'filename' => 'expiring_sample.mp4',
            'mime' => 'video/mp4',
            'file_size' => filesize($testFile),
            'created_at' => now()->timestamp,
        ], 10);

        // Verify ticket exists initially
        $initialCheck = Cache::get("download_ticket:{$ticketId}");
        $this->assertNotNull($initialCheck);

        // Advance test clock beyond ticket expiration (15 seconds forward)
        $this->travel(15)->seconds();

        // Expired ticket in cache should now resolve to null / 404
        $response = $this->get("/download/{$ticketId}");
        $response->assertStatus(404);
    }

    public function test_ticket_with_missing_underlying_file_returns_404(): void
    {
        $ticketId = 'ticket-with-ghost-file-' . uniqid();
        Cache::put("download_ticket:{$ticketId}", [
            'file_path' => $this->isolatedTempDir . '/non_existent_media_file.mp4',
            'filename' => 'ghost.mp4',
            'mime' => 'video/mp4',
            'file_size' => 1024,
            'created_at' => time(),
        ], 300);

        $response = $this->get("/download/{$ticketId}");
        $response->assertStatus(404);
    }

    public function test_valid_ticket_streams_with_attachment_disposition(): void
    {
        $testFile = $this->isolatedTempDir . '/test_download_security_' . uniqid() . '.mp4';
        file_put_contents($testFile, 'dummy video binary content');

        $ticketId = 'secure-ticket-' . uniqid();
        Cache::put("download_ticket:{$ticketId}", [
            'file_path' => $testFile,
            'filename' => 'Horizon_Safe_Video.mp4',
            'mime' => 'video/mp4',
            'file_size' => filesize($testFile),
            'created_at' => time(),
        ], 300);

        $response = $this->get("/download/{$ticketId}");
        $response->assertStatus(200);
        $response->assertHeader('Content-Disposition', 'attachment; filename=Horizon_Safe_Video.mp4');
        $response->assertHeader('Content-Type', 'video/mp4');
        $response->assertHeader('Content-Length', (string) filesize($testFile));
    }
}
