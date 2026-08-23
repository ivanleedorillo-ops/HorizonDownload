<?php

namespace App\Jobs;

use App\Models\ProcessingJob;
use App\Services\Media\MediaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessMediaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 120;

    public function __construct(
        public string $jobId,
        public string $normalizedUrl,
    ) {}

    public function handle(MediaService $mediaService): void
    {
        $record = ProcessingJob::where('job_id', $this->jobId)->first();
        if (!$record) {
            return;
        }

        $record->update([
            'status' => 'processing',
            'progress' => 45,
        ]);

        try {
            $metadata = $mediaService->extractMetadata($this->normalizedUrl);

            $record->update([
                'status' => 'completed',
                'progress' => 100,
                'result_payload' => $metadata->toArray(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('ProcessMediaJob failed', \App\Services\Security\LogSanitizer::sanitizeContext([
                'job_id' => $this->jobId,
                'error' => $e->getMessage(),
            ]));


            $record->update([
                'status' => 'failed',
                'progress' => 100,
                'error_code' => 'PROCESSING_FAILED',
                'error_message' => $e->getMessage(),
            ]);
        }
    }
}
