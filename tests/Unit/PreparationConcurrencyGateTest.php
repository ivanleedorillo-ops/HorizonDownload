<?php

namespace Tests\Unit;

use App\Models\MediaPreparation;
use App\Models\MediaPreparationLease;
use App\Services\Media\PreparationConcurrencyGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PreparationConcurrencyGateTest extends TestCase
{
    use RefreshDatabase;

    protected PreparationConcurrencyGate $concurrencyGate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->concurrencyGate = app(PreparationConcurrencyGate::class);
        config(['media.max_concurrent_downloads' => 2]);
    }

    protected function createDummyPrep(string $publicId): MediaPreparation
    {
        return MediaPreparation::create([
            'public_id' => $publicId,
            'access_token_hash' => hash('sha256', 'token'),
            'source_url' => 'https://example.com/video',
            'platform_slug' => 'generic',
            'internal_format_id' => 'best',
            'status' => MediaPreparation::STATUS_QUEUED,
        ]);
    }

    public function test_concurrency_gate_enforces_capacity_limit_under_mutex(): void
    {
        $prep1 = $this->createDummyPrep('prep_1');
        $prep2 = $this->createDummyPrep('prep_2');
        $prep3 = $this->createDummyPrep('prep_3');

        $lease1 = $this->concurrencyGate->acquire($prep1, 'attempt_1', 60);
        $this->assertNotNull($lease1);
        $this->assertEquals(1, $this->concurrencyGate->getActiveCount());

        $lease2 = $this->concurrencyGate->acquire($prep2, 'attempt_2', 60);
        $this->assertNotNull($lease2);
        $this->assertEquals(2, $this->concurrencyGate->getActiveCount());

        // Capacity is 2: third acquisition must be denied under mutex
        $lease3 = $this->concurrencyGate->acquire($prep3, 'attempt_3', 60);
        $this->assertNull($lease3);
        $this->assertEquals(2, $this->concurrencyGate->getActiveCount());

        // Release first lease
        $this->concurrencyGate->release($lease1);
        $this->assertEquals(1, $this->concurrencyGate->getActiveCount());

        // Third can now acquire
        $lease3Retry = $this->concurrencyGate->acquire($prep3, 'attempt_3', 60);
        $this->assertNotNull($lease3Retry);
        $this->assertEquals(2, $this->concurrencyGate->getActiveCount());
    }

    public function test_live_lease_cannot_be_stolen_by_another_attempt(): void
    {
        $prep = $this->createDummyPrep('prep_live_protection');
        $leaseWorker1 = $this->concurrencyGate->acquire($prep, 'attempt_worker_1', 60);
        $this->assertNotNull($leaseWorker1);

        // Worker 2 attempts to acquire the same preparation while Worker 1's lease is live
        $leaseWorker2 = $this->concurrencyGate->acquire($prep, 'attempt_worker_2', 60);
        $this->assertNull($leaseWorker2, 'A live lease must never be stolen or duplicated by another attempt.');

        // Verify Worker 1 still owns the lease
        $freshLease = MediaPreparationLease::where('preparation_id', $prep->id)->first();
        $this->assertEquals('attempt_worker_1', $freshLease->attempt_token);
    }

    public function test_same_attempt_acquisition_is_idempotent(): void
    {
        $prep = $this->createDummyPrep('prep_idempotent');
        $lease1 = $this->concurrencyGate->acquire($prep, 'attempt_idempotent_1', 30);
        $this->assertNotNull($lease1);

        $initialExpiry = $lease1->expires_at;
        $this->travel(5)->seconds();

        // Same attempt acquiring again returns updated lease without creating duplicates
        $lease2 = $this->concurrencyGate->acquire($prep, 'attempt_idempotent_1', 60);
        $this->assertNotNull($lease2);
        $this->assertEquals($lease1->id, $lease2->id);
        $this->assertEquals(1, MediaPreparationLease::where('preparation_id', $prep->id)->count());
        $this->assertTrue($lease2->expires_at->greaterThan($initialExpiry));
    }

    public function test_expired_lease_is_automatically_reclaimed(): void
    {
        $prep1 = $this->createDummyPrep('prep_expired_1');
        $prep2 = $this->createDummyPrep('prep_expired_2');
        $prep3 = $this->createDummyPrep('prep_new_3');

        // Create expired leases directly
        MediaPreparationLease::create([
            'preparation_id' => $prep1->id,
            'attempt_token' => 'expired_attempt_1',
            'acquired_at' => now()->subMinutes(10),
            'heartbeat_at' => now()->subMinutes(10),
            'expires_at' => now()->subMinutes(5),
        ]);

        MediaPreparationLease::create([
            'preparation_id' => $prep2->id,
            'attempt_token' => 'expired_attempt_2',
            'acquired_at' => now()->subMinutes(10),
            'heartbeat_at' => now()->subMinutes(10),
            'expires_at' => now()->subMinutes(5),
        ]);

        // Attempting to acquire when old leases expired must reclaim capacity
        $lease3 = $this->concurrencyGate->acquire($prep3, 'fresh_attempt', 60);
        $this->assertNotNull($lease3);
        $this->assertEquals(1, $this->concurrencyGate->getActiveCount());
    }

    public function test_renew_fails_if_lease_expired_or_lost(): void
    {
        $prep = $this->createDummyPrep('prep_renew_fail');
        $lease = $this->concurrencyGate->acquire($prep, 'attempt_renew_lost', 10);
        $this->assertNotNull($lease);

        // Travel beyond expiration so lease is expired
        $this->travel(15)->seconds();

        $renewed = $this->concurrencyGate->renew($lease, 60);
        $this->assertFalse($renewed, 'Renewing an expired lease must fail closed.');
    }

    public function test_real_multi_process_concurrency_contention_with_real_gate_and_ready_go_barrier(): void
    {
        $uid = uniqid('gate_', true);
        $tempDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "test_concurrency_{$uid}.sqlite";
        $workerScript = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "worker_gate_{$uid}.php";
        $ready1 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "ready1_{$uid}.txt";
        $ready2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "ready2_{$uid}.txt";
        $goFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "go_{$uid}.txt";

        $pdo = null;
        $proc1 = null;
        $proc2 = null;

        try {
            touch($tempDb);

            // Initialize isolated SQLite schema using PDO
            $pdo = new \PDO("sqlite:{$tempDb}");
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $pdo->exec("
                CREATE TABLE media_preparations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    public_id VARCHAR(64) UNIQUE,
                    access_token_hash VARCHAR(64),
                    current_attempt_token VARCHAR(64),
                    user_id INTEGER,
                    source_url TEXT,
                    platform_slug VARCHAR(64),
                    internal_format_id VARCHAR(64),
                    status VARCHAR(32),
                    stage VARCHAR(64),
                    percent INTEGER,
                    message VARCHAR(255),
                    downloaded_bytes INTEGER,
                    total_bytes INTEGER,
                    speed_bytes_per_second INTEGER,
                    eta_seconds INTEGER,
                    output_filename VARCHAR(255),
                    output_filesize INTEGER,
                    download_ticket_id VARCHAR(64),
                    error_code VARCHAR(64),
                    error_message TEXT,
                    attempt_count INTEGER DEFAULT 0,
                    version INTEGER DEFAULT 1,
                    cancel_requested_at DATETIME,
                    queued_at DATETIME,
                    started_at DATETIME,
                    last_progress_at DATETIME,
                    completed_at DATETIME,
                    failed_at DATETIME,
                    cancelled_at DATETIME,
                    expires_at DATETIME,
                    created_at DATETIME,
                    updated_at DATETIME
                );
                CREATE TABLE media_preparation_mutexes (
                    id INTEGER PRIMARY KEY,
                    name VARCHAR(64) UNIQUE,
                    created_at DATETIME,
                    updated_at DATETIME
                );
                CREATE TABLE media_preparation_leases (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    preparation_id INTEGER UNIQUE,
                    attempt_token VARCHAR(64) UNIQUE,
                    worker_pid INTEGER,
                    acquired_at DATETIME,
                    heartbeat_at DATETIME,
                    expires_at DATETIME,
                    created_at DATETIME,
                    updated_at DATETIME
                );
                INSERT INTO media_preparation_mutexes (id, name, created_at, updated_at)
                VALUES (1, 'global_concurrency_gate', datetime('now'), datetime('now'));

                INSERT INTO media_preparations (id, public_id, access_token_hash, source_url, platform_slug, internal_format_id, status, stage, percent, expires_at, created_at, updated_at)
                VALUES (1, 'prep_barrier_1', 'hash1', 'https://example.com/1', 'youtube', 'res_720', 'queued', 'queued', 0, datetime('now', '+1 hour'), datetime('now'), datetime('now')),
                       (2, 'prep_barrier_2', 'hash2', 'https://example.com/2', 'youtube', 'res_720', 'queued', 'queued', 0, datetime('now', '+1 hour'), datetime('now'), datetime('now'));
            ");

            // Write worker script that bootstraps Laravel and calls real PreparationConcurrencyGate::acquire()
            $basePath = base_path();
            file_put_contents($workerScript, "<?php
                require '{$basePath}/vendor/autoload.php';
                \$app = require '{$basePath}/bootstrap/app.php';
                \$kernel = \$app->make(Illuminate\Contracts\Console\Kernel::class);
                \$kernel->bootstrap();

                \$dbPath = \$argv[1];
                \$prepPublicId = \$argv[2];
                \$attemptToken = \$argv[3];
                \$readyFile = \$argv[4];
                \$goFile = \$argv[5];
                \$maxCapacity = (int) \$argv[6];

                config([
                    'database.default' => 'sqlite',
                    'database.connections.sqlite.database' => \$dbPath,
                    'media.max_concurrent_downloads' => \$maxCapacity,
                ]);

                // Signal READY to barrier
                file_put_contents(\$readyFile, 'READY');

                // Spin-wait for GO signal
                \$start = microtime(true);
                while (!file_exists(\$goFile)) {
                    usleep(1000); // 1ms
                    if ((microtime(true) - \$start) > 10.0) {
                        echo 'TIMEOUT';
                        exit(1);
                    }
                }

                // Call the REAL PreparationConcurrencyGate
                \$gate = app(App\Services\Media\PreparationConcurrencyGate::class);
                \$prep = App\Models\MediaPreparation::where('public_id', \$prepPublicId)->first();
                \$lease = \$gate->acquire(\$prep, \$attemptToken, 60);

                // Disconnect DB before output
                \Illuminate\Support\Facades\DB::disconnect();
                \$kernel = null;
                \$app = null;
                gc_collect_cycles();

                echo \$lease ? 'ACQUIRED' : 'DENIED';
            ");


            $proc1 = new Process([PHP_BINARY, $workerScript, $tempDb, 'prep_barrier_1', 'attempt_bar_1', $ready1, $goFile, '1']);
            $proc2 = new Process([PHP_BINARY, $workerScript, $tempDb, 'prep_barrier_2', 'attempt_bar_2', $ready2, $goFile, '1']);

            $proc1->start();
            $proc2->start();

            // Wait for both workers to signal READY
            $waitStart = microtime(true);
            while ((!file_exists($ready1) || !file_exists($ready2)) && (microtime(true) - $waitStart) < 5.0) {
                usleep(5000);
            }

            $this->assertFileExists($ready1);
            $this->assertFileExists($ready2);

            // Trigger concurrent GO
            file_put_contents($goFile, 'GO');

            $proc1->wait();
            $proc2->wait();

            $out1 = trim($proc1->getOutput());
            $out2 = trim($proc2->getOutput());

            $results = [$out1, $out2];
            sort($results);

            // Assert exactly one acquired and one was denied with capacity=1
            $this->assertEquals(['ACQUIRED', 'DENIED'], $results, "Under real concurrency with capacity=1, exactly one worker must acquire and one must be denied. Outputs: 1={$out1}, 2={$out2}");

            // Verify database state: exactly 1 active lease exists
            $stmt = $pdo->query("SELECT COUNT(*) FROM media_preparation_leases WHERE expires_at >= datetime('now')");
            $this->assertEquals(1, (int) $stmt->fetchColumn());
            $stmt = null;

        } finally {
            $stmt = null;
            $pdo = null;

            if ($proc1 && $proc1->isRunning()) {
                $proc1->stop(0);
            }
            if ($proc2 && $proc2->isRunning()) {
                $proc2->stop(0);
            }
            $proc1 = null;
            $proc2 = null;
            gc_collect_cycles();

            // Clean up all temporary files and ensure zero residue
            @unlink($tempDb);
            @unlink($workerScript);
            @unlink($ready1);
            @unlink($ready2);
            @unlink($goFile);
        }
    }


}
