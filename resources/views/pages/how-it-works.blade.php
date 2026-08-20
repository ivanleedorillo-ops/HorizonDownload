@extends('layouts.app')

@section('content')
<div class="py-12 sm:py-16 max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
    
    <!-- Page Header -->
    <div class="text-center space-y-3 mb-12 sm:mb-16">
        <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">Simple & Transparent</span>
        <h1 class="text-3xl sm:text-5xl font-extrabold text-slate-900 dark:text-white font-['Outfit']">How HorizonDownload Works</h1>
        <p class="text-slate-600 dark:text-slate-300 max-w-2xl mx-auto text-sm sm:text-base">
            HorizonDownload is built to make saving public videos and audio effortless, fast, and secure.
        </p>
    </div>

    <!-- 3 Core Steps -->
    <div class="space-y-8 sm:space-y-12">
        
        <!-- Step 1 Detail: Secure Link Check -->
        <div class="glass-panel glass-panel-hover rounded-3xl p-6 sm:p-8 border border-slate-200 dark:border-slate-800 grid grid-cols-1 md:grid-cols-12 gap-6 sm:gap-8 items-center">
            <div class="md:col-span-8 space-y-3.5">
                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-lg bg-cyan-500/10 text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-wider">
                    Step 1 • Input
                </div>
                <h2 class="text-xl sm:text-2xl font-bold text-slate-900 dark:text-white font-['Outfit']">1. Secure Link Check</h2>
                <p class="text-slate-600 dark:text-slate-300 text-xs sm:text-sm leading-relaxed">
                    When you paste a link, our system validates the URL format and verifies that it is a safe, publicly accessible video from a supported platform (YouTube, TikTok, or Facebook).
                </p>
                <div class="flex flex-wrap gap-2 text-xs text-slate-500 dark:text-slate-400 pt-1">
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ Safe HTTPS check</span>
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ Public media only</span>
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ Strips tracking tags</span>
                </div>
            </div>
            <div class="md:col-span-4 flex items-center justify-center">
                <div class="w-24 h-24 sm:w-28 sm:h-28 rounded-3xl bg-cyan-500/10 text-cyan-500 border border-cyan-500/20 flex items-center justify-center shadow-lg">
                    <svg class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1" />
                    </svg>
                </div>
            </div>
        </div>

        <!-- Step 2 Detail: Find Available Formats -->
        <div class="glass-panel glass-panel-hover rounded-3xl p-6 sm:p-8 border border-slate-200 dark:border-slate-800 grid grid-cols-1 md:grid-cols-12 gap-6 sm:gap-8 items-center">
            <div class="md:col-span-4 order-2 md:order-1 flex items-center justify-center">
                <div class="w-24 h-24 sm:w-28 sm:h-28 rounded-3xl bg-blue-500/10 text-blue-500 border border-blue-500/20 flex items-center justify-center shadow-lg">
                    <svg class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4" />
                    </svg>
                </div>
            </div>
            <div class="md:col-span-8 order-1 md:order-2 space-y-3.5">
                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-lg bg-blue-500/10 text-blue-600 dark:text-blue-400 text-xs font-bold uppercase tracking-wider">
                    Step 2 • Quality Selection
                </div>
                <h2 class="text-xl sm:text-2xl font-bold text-slate-900 dark:text-white font-['Outfit']">2. Find Available Formats</h2>
                <p class="text-slate-600 dark:text-slate-300 text-xs sm:text-sm leading-relaxed">
                    Our platform analyzer inspects the video to discover all available video resolutions (4K, 1080p, 720p, 480p) and audio streams, letting you choose the exact quality you need.
                </p>
                <div class="flex flex-wrap gap-2 text-xs text-slate-500 dark:text-slate-400 pt-1">
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ 4K & 1080p Full HD</span>
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ Standalone 320kbps MP3</span>
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ Universal MP4 format</span>
                </div>
            </div>
        </div>

        <!-- Step 3 Detail: Prepare & Download -->
        <div class="glass-panel glass-panel-hover rounded-3xl p-6 sm:p-8 border border-slate-200 dark:border-slate-800 grid grid-cols-1 md:grid-cols-12 gap-6 sm:gap-8 items-center">
            <div class="md:col-span-8 space-y-3.5">
                <div class="inline-flex items-center gap-2 px-3 py-1 rounded-lg bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 text-xs font-bold uppercase tracking-wider">
                    Step 3 • Fast Delivery
                </div>
                <h2 class="text-xl sm:text-2xl font-bold text-slate-900 dark:text-white font-['Outfit']">3. Prepare & Download</h2>
                <p class="text-slate-600 dark:text-slate-300 text-xs sm:text-sm leading-relaxed">
                    Once selected, HorizonDownload prepares your video with universal compatibility so it plays smoothly on all phones, tablets, PCs, and video editors without third-party popups.
                </p>
                <div class="flex flex-wrap gap-2 text-xs text-slate-500 dark:text-slate-400 pt-1">
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ Direct browser download</span>
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ No third-party popups</span>
                    <span class="px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-800 font-medium">✓ Auto-cleaned temporary files</span>
                </div>
            </div>
            <div class="md:col-span-4 flex items-center justify-center">
                <div class="w-24 h-24 sm:w-28 sm:h-28 rounded-3xl bg-emerald-500/10 text-emerald-500 border border-emerald-500/20 flex items-center justify-center shadow-lg">
                    <svg class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                    </svg>
                </div>
            </div>
        </div>

    </div>

    <!-- Step-by-Step Guide for Desktop & Mobile -->
    <div class="mt-16 sm:mt-20" x-data="{ device: 'desktop', platform: 'youtube' }">
        <div class="text-center space-y-2 mb-8 sm:mb-10">
            <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">Tutorial</span>
            <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900 dark:text-white font-['Outfit']">Step-by-Step Guide: Desktop & Mobile</h2>
            <p class="text-slate-600 dark:text-slate-400 max-w-xl mx-auto text-xs sm:text-sm">
                Follow these simple steps on your computer or phone to save any video.
            </p>
        </div>

        <!-- Device Selector Switcher -->
        <div class="flex justify-center mb-8">
            <div class="inline-flex p-1 rounded-2xl bg-slate-100 dark:bg-slate-900 border border-slate-200 dark:border-slate-800">
                <button 
                    @click="device = 'desktop'" 
                    :class="device === 'desktop' ? 'bg-gradient-to-r from-cyan-500 to-blue-600 text-white font-bold shadow-md' : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white font-semibold'"
                    class="flex items-center gap-2 px-5 py-2 rounded-xl text-xs sm:text-sm transition cursor-pointer"
                >
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                    </svg>
                    <span>Desktop / PC / Mac</span>
                </button>
                <button 
                    @click="device = 'mobile'" 
                    :class="device === 'mobile' ? 'bg-gradient-to-r from-cyan-500 to-blue-600 text-white font-bold shadow-md' : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white font-semibold'"
                    class="flex items-center gap-2 px-5 py-2 rounded-xl text-xs sm:text-sm transition cursor-pointer"
                >
                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z" />
                    </svg>
                    <span>Mobile (iOS / Android)</span>
                </button>
            </div>
        </div>

        <!-- Platform Tabs -->
        <div class="flex justify-center gap-2.5 mb-8">
            <button 
                @click="platform = 'youtube'"
                :class="platform === 'youtube' ? 'bg-red-500/10 text-red-600 dark:text-red-400 border-red-500/30' : 'bg-slate-100 dark:bg-slate-900 text-slate-600 dark:text-slate-400 border-slate-200 dark:border-slate-800'"
                class="flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold border transition cursor-pointer"
            >
                <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24">
                    <path d="M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814zM9.545 15.568V8.432L15.818 12l-6.273 3.568z"/>
                </svg>
                <span>YouTube</span>
            </button>

            <button 
                @click="platform = 'tiktok'"
                :class="platform === 'tiktok' ? 'bg-cyan-500/10 text-cyan-600 dark:text-cyan-400 border-cyan-500/30' : 'bg-slate-100 dark:bg-slate-900 text-slate-600 dark:text-slate-400 border-slate-200 dark:border-slate-800'"
                class="flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold border transition cursor-pointer"
            >
                <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24">
                    <path d="M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.24 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z"/>
                </svg>
                <span>TikTok</span>
            </button>

            <button 
                @click="platform = 'facebook'"
                :class="platform === 'facebook' ? 'bg-blue-500/10 text-blue-600 dark:text-blue-400 border-blue-500/30' : 'bg-slate-100 dark:bg-slate-900 text-slate-600 dark:text-slate-400 border-slate-200 dark:border-slate-800'"
                class="flex items-center gap-2 px-4 py-2 rounded-xl text-xs font-bold border transition cursor-pointer"
            >
                <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24">
                    <path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/>
                </svg>
                <span>Facebook</span>
            </button>
        </div>

        <!-- 4-Step Instructions Grid -->
        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-5">
            
            <!-- Step 1 Card -->
            <div class="glass-panel rounded-3xl p-5 border border-slate-200 dark:border-slate-800 space-y-3">
                <div class="w-8 h-8 rounded-xl bg-cyan-500/10 text-cyan-600 dark:text-cyan-400 font-bold text-xs flex items-center justify-center">
                    1
                </div>
                <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Find Your Video</h3>
                <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed" x-show="device === 'desktop'">
                    Open your web browser and open the video, short, or reel you want to download.
                </p>
                <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed" x-show="device === 'mobile'">
                    Open the <span class="capitalize font-semibold text-slate-800 dark:text-slate-200" x-text="platform"></span> app or mobile browser on your device.
                </p>
            </div>

            <!-- Step 2 Card -->
            <div class="glass-panel rounded-3xl p-5 border border-slate-200 dark:border-slate-800 space-y-3">
                <div class="w-8 h-8 rounded-xl bg-cyan-500/10 text-cyan-600 dark:text-cyan-400 font-bold text-xs flex items-center justify-center">
                    2
                </div>
                <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Copy the Link</h3>
                <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed" x-show="device === 'desktop'">
                    Click <strong>Share</strong> and choose <strong>Copy Link</strong>, or copy the URL from your browser address bar.
                </p>
                <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed" x-show="device === 'mobile'">
                    Tap <strong>Share</strong> and select <strong>Copy Link</strong> to save the URL to your clipboard.
                </p>
            </div>

            <!-- Step 3 Card -->
            <div class="glass-panel rounded-3xl p-5 border border-slate-200 dark:border-slate-800 space-y-3">
                <div class="w-8 h-8 rounded-xl bg-cyan-500/10 text-cyan-600 dark:text-cyan-400 font-bold text-xs flex items-center justify-center">
                    3
                </div>
                <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Paste & Select Quality</h3>
                <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed">
                    Paste the link into HorizonDownload and select your preferred video quality or audio option.
                </p>
            </div>

            <!-- Step 4 Card -->
            <div class="glass-panel rounded-3xl p-5 border border-slate-200 dark:border-slate-800 space-y-3">
                <div class="w-8 h-8 rounded-xl bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 font-bold text-xs flex items-center justify-center">
                    4
                </div>
                <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Download & Save</h3>
                <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed">
                    Click <strong>Download</strong>. Your file will be saved directly to your Downloads folder or Photos app!
                </p>
            </div>

        </div>
    </div>

    <!-- CTA Box -->
    <div class="mt-16 text-center">
        <a href="{{ route('home') }}" class="inline-flex items-center gap-2 px-8 py-4 rounded-2xl bg-gradient-to-r from-cyan-500 to-blue-600 hover:from-cyan-400 hover:to-blue-500 text-white font-bold text-sm sm:text-base shadow-lg shadow-cyan-500/25 transition">
            <span>Go to Downloader</span>
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3" />
            </svg>
        </a>
    </div>

</div>
@endsection
