<?php

namespace Tests\Unit;

use App\Models\MediaPreparation;
use App\Models\MediaPreparationLease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MediaPreparationTest extends TestCase
{
    use RefreshDatabase;

    public function test_media_preparation_encrypts_source_url(): void
    {
        $rawUrl = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
        $prep = MediaPreparation::create([
            'public_id' => 'prep_test_123',
            'access_token_hash' => hash('sha256', 'secret_token_123'),
            'source_url' => $rawUrl,
            'platform_slug' => 'youtube',
            'internal_format_id' => 'res_1080',
            'status' => MediaPreparation::STATUS_QUEUED,
            'stage' => MediaPreparation::STAGE_QUEUED,
            'percent' => 0,
            'queued_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        $this->assertEquals($rawUrl, $prep->source_url);

        // Verify raw database record does not contain the plaintext URL
        $rawDb = \Illuminate\Support\Facades\DB::table('media_preparations')->where('id', $prep->id)->first();
        $this->assertNotEquals($rawUrl, $rawDb->source_url);
    }

    public function test_media_preparation_terminal_and_cancelled_states(): void
    {
        $prep = new MediaPreparation(['status' => MediaPreparation::STATUS_QUEUED]);
        $this->assertFalse($prep->isTerminal());
        $this->assertFalse($prep->isCancelled());

        $prep->status = MediaPreparation::STATUS_RUNNING;
        $this->assertFalse($prep->isTerminal());
        $this->assertFalse($prep->isCancelled());

        $prep->cancel_requested_at = now();
        $this->assertTrue($prep->isCancelled());

        $prep->status = MediaPreparation::STATUS_COMPLETED;
        $this->assertTrue($prep->isTerminal());

        $prep->status = MediaPreparation::STATUS_FAILED;
        $this->assertTrue($prep->isTerminal());

        $prep->status = MediaPreparation::STATUS_CANCELLED;
        $this->assertTrue($prep->isTerminal());
        $this->assertTrue($prep->isCancelled());
    }

    public function test_media_preparation_lease_relationship(): void
    {
        $prep = MediaPreparation::create([
            'public_id' => 'prep_with_lease_123',
            'access_token_hash' => hash('sha256', 'token'),
            'source_url' => 'https://www.youtube.com/watch?v=12345',
            'platform_slug' => 'youtube',
            'internal_format_id' => 'res_720',
            'status' => MediaPreparation::STATUS_RUNNING,
            'stage' => MediaPreparation::STAGE_INITIALIZING,
        ]);

        $lease = MediaPreparationLease::create([
            'preparation_id' => $prep->id,
            'attempt_token' => 'attempt_token_123',
            'worker_pid' => 1234,
            'acquired_at' => now(),
            'heartbeat_at' => now(),
            'expires_at' => now()->addMinutes(2),
        ]);

        $this->assertNotNull($prep->lease);
        $this->assertEquals('attempt_token_123', $prep->lease->attempt_token);
        $this->assertFalse($lease->isExpired());
    }
}
