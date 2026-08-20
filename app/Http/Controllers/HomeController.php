<?php

namespace App\Http\Controllers;

use App\Models\Platform;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HomeController extends Controller
{
    /**
     * Display the HorizonDownload homepage.
     */
    public function index(): View
    {
        $platforms = Platform::where('enabled', true)->get();

        return view('pages.home', [
            'platforms' => $platforms,
            'title' => 'HorizonDownload — Download Videos Simply and Fast',
            'description' => 'HorizonDownload is a high-speed, secure video utility for processing supported YouTube, TikTok, and Facebook URLs. Simple, fast, and free of malicious clutter.',
        ]);
    }
}
