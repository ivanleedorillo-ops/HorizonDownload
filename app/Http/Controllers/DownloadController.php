<?php

namespace App\Http\Controllers;

use App\Services\Media\MediaProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DownloadController extends Controller
{
    public function __construct(
        protected MediaProcessor $mediaProcessor,
    ) {}

    /**
     * Deprecated synchronous direct download endpoint.
     * Fails closed with 410 Gone to enforce asynchronous capability-based downloads.
     */
    public function direct(Request $request): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => [
                'code' => 'ENDPOINT_DEPRECATED',
                'message' => 'Direct synchronous media streaming is deprecated and disabled. Please use standard media analysis and asynchronous download preparation.',
            ],
        ], 410);
    }

    /**
     * Safely stream temporary media file to user's browser with the ticket token.
     */
    public function stream(Request $request, string $ticket): BinaryFileResponse
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        return $this->mediaProcessor->streamFile($ticket, $request->ip());
    }
}
