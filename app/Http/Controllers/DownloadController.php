<?php

namespace App\Http\Controllers;

use App\Services\Media\MediaProcessor;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DownloadController extends Controller
{
    public function __construct(
        protected MediaProcessor $mediaProcessor,
    ) {}

    /**
     * Directly process and stream media file to user's browser in one step.
     */
    public function direct(Request $request): BinaryFileResponse
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        $request->validate([
            'url' => ['required', 'string', 'url'],
            'format_id' => ['required', 'string', 'max:50'],
        ]);

        $url = $request->query('url');
        $formatId = $request->query('format_id', 'res_1080');

        $result = app(\App\Services\Media\MediaService::class)->prepareDownload($url, $formatId);
        return $this->mediaProcessor->streamFile($result['ticket_id'], $request->ip());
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
