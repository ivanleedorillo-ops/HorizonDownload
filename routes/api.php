<?php

use App\Http\Controllers\Api\MediaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::prefix('media')->group(function () {
    Route::post('/process', [MediaController::class, 'process'])->name('api.media.process');
    Route::get('/jobs/{id}', [MediaController::class, 'getJobStatus'])->name('api.media.job_status');
    Route::post('/download-ticket', [MediaController::class, 'createDownloadTicket'])->name('api.media.download_ticket');
    Route::get('/download-ticket/{taskId}/status', [MediaController::class, 'getDownloadTicketStatus'])->name('api.media.download_ticket.status');
    Route::post('/download-ticket/{taskId}/cancel', [MediaController::class, 'cancelDownloadTicket'])->name('api.media.download_ticket.cancel');
    Route::get('/download-progress/{progressKey}', [MediaController::class, 'downloadProgress'])->name('api.media.download_progress');
});
