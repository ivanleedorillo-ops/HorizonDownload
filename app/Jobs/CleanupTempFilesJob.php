<?php

namespace App\Jobs;

use App\Services\Media\MediaProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CleanupTempFilesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle(MediaProcessor $mediaProcessor): void
    {
        $deleted = $mediaProcessor->cleanupOldTempFiles();
        if ($deleted > 0) {
            Log::info("Cleaned up {$deleted} expired temporary media files.");
        }
    }
}
