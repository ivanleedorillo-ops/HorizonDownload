<?php

namespace App\Http\Controllers;

use App\Models\Platform;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PageController extends Controller
{
    public function howItWorks(): View
    {
        return view('pages.how-it-works', [
            'title' => 'How HorizonDownload Works — 3 Simple Steps',
            'description' => 'Learn how HorizonDownload processes and delivers your favorite public media from YouTube, TikTok, and Facebook in seconds.',
        ]);
    }

    public function supportedPlatforms(): View
    {
        $platforms = Platform::where('enabled', true)->get();

        return view('pages.supported-platforms', [
            'platforms' => $platforms,
            'title' => 'Supported Platforms & Formats — HorizonDownload',
            'description' => 'Explore supported video sharing networks, resolutions (1080p, 720p, 480p, MP3), and technical details.',
        ]);
    }

    public function privacy(): View
    {
        return view('pages.privacy', [
            'title' => 'Privacy Policy — HorizonDownload',
            'description' => 'HorizonDownload values your privacy. We do not track personal identities or store downloaded media files permanently.',
        ]);
    }

    public function terms(): View
    {
        return view('pages.terms', [
            'title' => 'Terms of Service & Responsible Use — HorizonDownload',
            'description' => 'Terms of service, fair use policy, and copyright compliance guidelines for using HorizonDownload.',
        ]);
    }

    public function contact(): View
    {
        return view('pages.contact', [
            'title' => 'Contact Support — HorizonDownload',
            'description' => 'Get in touch with the HorizonDownload team for inquiries, bug reports, and technical questions.',
        ]);
    }
}
