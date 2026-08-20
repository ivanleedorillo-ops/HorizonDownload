@extends('layouts.app')

@section('content')
<div class="py-12 sm:py-16 max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
    
    <!-- Page Header -->
    <div class="text-center space-y-3 mb-12 sm:mb-16">
        <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">Supported Formats</span>
        <h1 class="text-3xl sm:text-5xl font-extrabold text-slate-900 dark:text-white font-['Outfit']">Supported Platforms & Formats</h1>
        <p class="text-slate-600 dark:text-slate-300 max-w-2xl mx-auto text-sm sm:text-base">
            HorizonDownload supports high-quality video and audio downloads from the web's top media platforms.
        </p>
    </div>

    <div class="space-y-8 sm:space-y-10">
        
        <!-- Platform 1: YouTube -->
        <div class="glass-panel rounded-3xl p-6 sm:p-8 border border-slate-200 dark:border-slate-800 space-y-5">
            <div class="flex items-center justify-between border-b border-slate-100 dark:border-slate-800 pb-4">
                <div class="flex items-center gap-3">
                    <div class="w-11 h-11 rounded-2xl bg-red-500/10 border border-red-500/20 flex items-center justify-center text-red-500 font-bold">
                        <svg class="w-6 h-6 fill-current" viewBox="0 0 24 24">
                            <path d="M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814zM9.545 15.568V8.432L15.818 12l-6.273 3.568z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-lg sm:text-xl font-bold text-slate-900 dark:text-white font-['Outfit']">YouTube</h2>
                        <span class="text-xs text-slate-500 dark:text-slate-400">Regular Videos • Shorts • Music</span>
                    </div>
                </div>
                <span class="px-3 py-1 rounded-full bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 text-xs font-bold">Operational</span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5 text-xs">
                <div>
                    <h3 class="text-slate-900 dark:text-white font-bold mb-2">Available Video Resolutions</h3>
                    <div class="flex flex-wrap gap-1.5">
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-cyan-700 dark:text-cyan-400 font-semibold">4K (2160p)</span>
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-cyan-700 dark:text-cyan-400 font-semibold">2K (1440p)</span>
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-cyan-700 dark:text-cyan-400 font-semibold">1080p Full HD</span>
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 font-medium">720p HD</span>
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 font-medium">480p / 360p</span>
                    </div>
                </div>
                <div>
                    <h3 class="text-slate-900 dark:text-white font-bold mb-2">Audio Extraction</h3>
                    <div class="flex flex-wrap gap-1.5">
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-emerald-700 dark:text-emerald-400 font-semibold">MP3 (320 kbps High Quality)</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Platform 2: TikTok -->
        <div class="glass-panel rounded-3xl p-6 sm:p-8 border border-slate-200 dark:border-slate-800 space-y-5">
            <div class="flex items-center justify-between border-b border-slate-100 dark:border-slate-800 pb-4">
                <div class="flex items-center gap-3">
                    <div class="w-11 h-11 rounded-2xl bg-cyan-500/10 border border-cyan-500/20 flex items-center justify-center text-cyan-500 font-bold">
                        <svg class="w-6 h-6 fill-current" viewBox="0 0 24 24">
                            <path d="M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.24 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-lg sm:text-xl font-bold text-slate-900 dark:text-white font-['Outfit']">TikTok</h2>
                        <span class="text-xs text-slate-500 dark:text-slate-400">Videos • Original Sounds</span>
                    </div>
                </div>
                <span class="px-3 py-1 rounded-full bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 text-xs font-bold">Operational</span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5 text-xs">
                <div>
                    <h3 class="text-slate-900 dark:text-white font-bold mb-2">Video Options</h3>
                    <div class="flex flex-wrap gap-1.5">
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-cyan-700 dark:text-cyan-400 font-semibold">1080p HD (No Watermark)</span>
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 font-medium">Standard Video (Fast Download)</span>
                    </div>
                </div>
                <div>
                    <h3 class="text-slate-900 dark:text-white font-bold mb-2">Audio Tracks</h3>
                    <div class="flex flex-wrap gap-1.5">
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-emerald-700 dark:text-emerald-400 font-semibold">Original TikTok Sound (MP3)</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Platform 3: Facebook -->
        <div class="glass-panel rounded-3xl p-6 sm:p-8 border border-slate-200 dark:border-slate-800 space-y-5">
            <div class="flex items-center justify-between border-b border-slate-100 dark:border-slate-800 pb-4">
                <div class="flex items-center gap-3">
                    <div class="w-11 h-11 rounded-2xl bg-blue-500/10 border border-blue-500/20 flex items-center justify-center text-blue-500 font-bold">
                        <svg class="w-6 h-6 fill-current" viewBox="0 0 24 24">
                            <path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/>
                        </svg>
                    </div>
                    <div>
                        <h2 class="text-lg sm:text-xl font-bold text-slate-900 dark:text-white font-['Outfit']">Facebook</h2>
                        <span class="text-xs text-slate-500 dark:text-slate-400">Public Video Posts • Reels • Watch</span>
                    </div>
                </div>
                <span class="px-3 py-1 rounded-full bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 text-xs font-bold">Operational</span>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-5 text-xs">
                <div>
                    <h3 class="text-slate-900 dark:text-white font-bold mb-2">Video Options</h3>
                    <div class="flex flex-wrap gap-1.5">
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-cyan-700 dark:text-cyan-400 font-semibold">HD 1080p / 720p</span>
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 font-medium">SD 480p / 360p</span>
                    </div>
                </div>
                <div>
                    <h3 class="text-slate-900 dark:text-white font-bold mb-2">Audio Formats</h3>
                    <div class="flex flex-wrap gap-1.5">
                        <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 text-emerald-700 dark:text-emerald-400 font-semibold">Audio Track (MP3)</span>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- CTA Box -->
    <div class="mt-16 text-center">
        <a href="{{ route('home') }}" class="inline-flex items-center gap-2 px-8 py-4 rounded-2xl bg-gradient-to-r from-cyan-500 to-blue-600 hover:from-cyan-400 hover:to-blue-500 text-white font-bold text-sm sm:text-base shadow-lg shadow-cyan-500/25 transition">
            <span>Start Downloading</span>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3" />
            </svg>
        </a>
    </div>

</div>
@endsection
