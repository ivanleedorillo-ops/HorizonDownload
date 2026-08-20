<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $title ?? 'HorizonDownload — Download Videos Simply and Fast' }}</title>
    <meta name="description" content="{{ $description ?? 'HorizonDownload is a fast, clean media utility for saving public YouTube, TikTok, and Facebook videos and audio.' }}">
    
    <!-- Open Graph / Facebook -->
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:title" content="{{ $title ?? 'HorizonDownload — Download Videos Simply and Fast' }}">
    <meta property="og:description" content="{{ $description ?? 'Download videos simply and fast from YouTube, TikTok, and Facebook.' }}">
    <meta property="og:image" content="{{ asset('assets/images/hero_visual.jpg') }}">

    <!-- Twitter -->
    <meta property="twitter:card" content="summary_large_image">
    <meta property="twitter:url" content="{{ url()->current() }}">
    <meta property="twitter:title" content="{{ $title ?? 'HorizonDownload' }}">
    <meta property="twitter:description" content="{{ $description ?? 'Download videos simply and fast from YouTube, TikTok, and Facebook.' }}">
    <meta property="twitter:image" content="{{ asset('assets/images/hero_visual.jpg') }}">

    <link rel="canonical" href="{{ url()->current() }}">

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

    <!-- Flash-Free Dark/Light Theme Script -->
    <script>
        (function() {
            try {
                const storedTheme = localStorage.getItem('hzd_theme');
                const systemPrefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                if (storedTheme === 'light') {
                    document.documentElement.classList.remove('dark');
                    document.documentElement.classList.add('light');
                } else if (storedTheme === 'dark') {
                    document.documentElement.classList.remove('light');
                    document.documentElement.classList.add('dark');
                } else if (!systemPrefersDark) {
                    document.documentElement.classList.remove('dark');
                    document.documentElement.classList.add('light');
                } else {
                    document.documentElement.classList.remove('light');
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>

    <!-- Styles & Scripts via Vite -->
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen flex flex-col selection:bg-cyan-500 selection:text-white transition-colors duration-200">

    <!-- Top Glow Line -->
    <div class="h-1 w-full bg-gradient-to-r from-blue-600 via-cyan-400 to-indigo-500"></div>

    <!-- Navigation Header -->
    <header class="sticky top-0 z-50 glass-panel border-b">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-20">
                
                <!-- Logo -->
                <a href="{{ route('home') }}" class="flex items-center space-x-3 group">
                    <div class="w-10 h-10 rounded-xl bg-gradient-to-tr from-blue-600 to-cyan-400 flex items-center justify-center shadow-lg shadow-cyan-500/20 group-hover:shadow-cyan-400/40 transition duration-300">
                        <svg class="w-5 h-5 text-white transform group-hover:translate-y-0.5 transition" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 14l-7 7m0 0l-7-7m7 7V3" />
                        </svg>
                    </div>
                    <div>
                        <span class="font-['Outfit'] text-2xl font-extrabold tracking-tight flex items-center gap-1 text-slate-900 dark:text-white">
                            Horizon<span class="text-transparent bg-clip-text bg-gradient-to-r from-cyan-500 to-blue-600 dark:from-cyan-400 dark:to-blue-500">Download</span>
                        </span>
                        <span class="block text-[10px] text-cyan-600 dark:text-cyan-400 uppercase tracking-widest font-bold">Simple • Fast • Free</span>
                    </div>
                </a>

                <!-- Desktop Navigation Links -->
                <nav class="hidden md:flex items-center space-x-8 text-sm font-semibold">
                    <a href="{{ route('home') }}" class="transition {{ request()->routeIs('home') ? 'text-cyan-600 dark:text-cyan-400 font-bold' : 'text-slate-600 dark:text-slate-300 hover:text-cyan-600 dark:hover:text-cyan-400' }}">Home</a>
                    <a href="{{ route('how-it-works') }}" class="transition {{ request()->routeIs('how-it-works') ? 'text-cyan-600 dark:text-cyan-400 font-bold' : 'text-slate-600 dark:text-slate-300 hover:text-cyan-600 dark:hover:text-cyan-400' }}">How It Works</a>
                    <a href="{{ route('supported-platforms') }}" class="transition {{ request()->routeIs('supported-platforms') ? 'text-cyan-600 dark:text-cyan-400 font-bold' : 'text-slate-600 dark:text-slate-300 hover:text-cyan-600 dark:hover:text-cyan-400' }}">Supported Platforms</a>
                    <a href="{{ route('contact') }}" class="transition {{ request()->routeIs('contact') ? 'text-cyan-600 dark:text-cyan-400 font-bold' : 'text-slate-600 dark:text-slate-300 hover:text-cyan-600 dark:hover:text-cyan-400' }}">Contact</a>
                </nav>

                <!-- Right Action Bar: Status & Theme Toggle -->
                <div class="flex items-center space-x-3">
                    
                    <!-- Service Status Indicator -->
                    <div class="hidden sm:flex items-center space-x-2 px-3 py-1.5 rounded-full bg-slate-100 dark:bg-slate-900/80 border border-slate-200 dark:border-slate-800 text-xs text-slate-700 dark:text-slate-300">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 dark:bg-emerald-400 animate-pulse"></span>
                        <span class="font-medium">Operational</span>
                    </div>

                    <!-- Theme Switcher Button (Alpine.js) -->
                    <div x-data="{
                        isDark: document.documentElement.classList.contains('dark'),
                        toggleTheme() {
                            this.isDark = !this.isDark;
                            if (this.isDark) {
                                document.documentElement.classList.remove('light');
                                document.documentElement.classList.add('dark');
                                localStorage.setItem('hzd_theme', 'dark');
                            } else {
                                document.documentElement.classList.remove('dark');
                                document.documentElement.classList.add('light');
                                localStorage.setItem('hzd_theme', 'light');
                            }
                        }
                    }">
                        <button 
                            @click="toggleTheme()" 
                            class="p-2.5 rounded-xl border bg-slate-100 hover:bg-slate-200 dark:bg-slate-900/90 dark:hover:bg-slate-800 border-slate-200 dark:border-slate-800 text-slate-700 dark:text-slate-300 transition duration-200 flex items-center justify-center focus:outline-none focus:ring-2 focus:ring-cyan-500"
                            :title="isDark ? 'Switch to Light Theme' : 'Switch to Dark Theme'"
                            aria-label="Toggle Theme"
                        >
                            <!-- Sun Icon (shown in dark mode) -->
                            <svg x-show="isDark" class="w-4 h-4 text-amber-300" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z" />
                            </svg>
                            <!-- Moon Icon (shown in light mode) -->
                            <svg x-show="!isDark" class="w-4 h-4 text-slate-700" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z" />
                            </svg>
                        </button>
                    </div>

                    <!-- Mobile Menu Button (Alpine.js) -->
                    <div x-data="{ open: false }" class="md:hidden">
                        <button @click="open = !open" class="p-2.5 rounded-xl bg-slate-100 dark:bg-slate-900 border border-slate-200 dark:border-slate-800 text-slate-700 dark:text-slate-300 hover:text-cyan-500 focus:outline-none" aria-label="Toggle Navigation">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                            </svg>
                        </button>

                        <div x-show="open" @click.away="open = false" x-transition class="absolute top-20 left-0 w-full glass-panel border-b border-slate-200 dark:border-slate-800 py-4 px-6 space-y-3 z-50 shadow-2xl">
                            <a href="{{ route('home') }}" class="block text-slate-800 dark:text-slate-200 hover:text-cyan-600 dark:hover:text-cyan-400 font-semibold py-2">Home</a>
                            <a href="{{ route('how-it-works') }}" class="block text-slate-800 dark:text-slate-200 hover:text-cyan-600 dark:hover:text-cyan-400 font-semibold py-2">How It Works</a>
                            <a href="{{ route('supported-platforms') }}" class="block text-slate-800 dark:text-slate-200 hover:text-cyan-600 dark:hover:text-cyan-400 font-semibold py-2">Supported Platforms</a>
                            <a href="{{ route('privacy') }}" class="block text-slate-800 dark:text-slate-200 hover:text-cyan-600 dark:hover:text-cyan-400 font-semibold py-2">Privacy Policy</a>
                            <a href="{{ route('terms') }}" class="block text-slate-800 dark:text-slate-200 hover:text-cyan-600 dark:hover:text-cyan-400 font-semibold py-2">Terms of Service</a>
                            <a href="{{ route('contact') }}" class="block text-slate-800 dark:text-slate-200 hover:text-cyan-600 dark:hover:text-cyan-400 font-semibold py-2">Contact</a>
                        </div>
                    </div>

                </div>

            </div>
        </div>
    </header>

    <!-- Main Content Slot -->
    <main class="flex-grow">
        @yield('content')
    </main>

    <!-- Footer -->
    <footer class="glass-panel border-t border-slate-200 dark:border-slate-800/80 mt-16 pt-12 pb-10">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 md:grid-cols-4 gap-8 mb-10">
                
                <!-- Col 1: Brand -->
                <div class="space-y-3 md:col-span-1">
                    <div class="flex items-center space-x-2">
                        <div class="w-8 h-8 rounded-lg bg-gradient-to-tr from-blue-600 to-cyan-400 flex items-center justify-center text-white">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 14l-7 7m0 0l-7-7m7 7V3" />
                            </svg>
                        </div>
                        <span class="font-['Outfit'] text-xl font-bold text-slate-900 dark:text-white">HorizonDownload</span>
                    </div>
                    <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed">
                        A fast, clean video utility for downloading authorized public videos and audio. Simple, secure, and free.
                    </p>
                </div>

                <!-- Col 2: Navigation -->
                <div>
                    <h4 class="text-slate-900 dark:text-white font-bold text-xs uppercase tracking-wider mb-3.5">Quick Links</h4>
                    <ul class="space-y-2 text-xs text-slate-600 dark:text-slate-400 font-medium">
                        <li><a href="{{ route('home') }}" class="hover:text-cyan-600 dark:hover:text-cyan-400 transition">Video Downloader</a></li>
                        <li><a href="{{ route('how-it-works') }}" class="hover:text-cyan-600 dark:hover:text-cyan-400 transition">How It Works</a></li>
                        <li><a href="{{ route('supported-platforms') }}" class="hover:text-cyan-600 dark:hover:text-cyan-400 transition">Supported Formats</a></li>
                        <li><a href="{{ route('contact') }}" class="hover:text-cyan-600 dark:hover:text-cyan-400 transition">Contact & Support</a></li>
                    </ul>
                </div>

                <!-- Col 3: Supported Platforms -->
                <div>
                    <h4 class="text-slate-900 dark:text-white font-bold text-xs uppercase tracking-wider mb-3.5">Supported</h4>
                    <ul class="space-y-2 text-xs text-slate-600 dark:text-slate-400 font-medium">
                        <li class="flex items-center gap-2">
                            <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span> YouTube Videos & Shorts
                        </li>
                        <li class="flex items-center gap-2">
                            <span class="w-1.5 h-1.5 rounded-full bg-cyan-400"></span> TikTok Videos & Sounds
                        </li>
                        <li class="flex items-center gap-2">
                            <span class="w-1.5 h-1.5 rounded-full bg-blue-500"></span> Facebook Public Videos
                        </li>
                    </ul>
                </div>

                <!-- Col 4: Legal & Security -->
                <div>
                    <h4 class="text-slate-900 dark:text-white font-bold text-xs uppercase tracking-wider mb-3.5">Legal</h4>
                    <ul class="space-y-2 text-xs text-slate-600 dark:text-slate-400 font-medium">
                        <li><a href="{{ route('privacy') }}" class="hover:text-cyan-600 dark:hover:text-cyan-400 transition">Privacy Policy</a></li>
                        <li><a href="{{ route('terms') }}" class="hover:text-cyan-600 dark:hover:text-cyan-400 transition">Terms of Service</a></li>
                        <li><a href="{{ route('terms') }}#dmca" class="hover:text-cyan-600 dark:hover:text-cyan-400 transition">Copyright & DMCA</a></li>
                    </ul>
                </div>

            </div>

            <!-- Bottom Disclaimer & Copyright -->
            <div class="border-t border-slate-200 dark:border-slate-800/80 pt-6 flex flex-col sm:flex-row items-center justify-between text-[11px] text-slate-500 space-y-3 sm:space-y-0">
                <p>© {{ date('Y') }} HorizonDownload. All rights reserved. Built for legitimate and authorized media utilities only.</p>
                <div class="flex items-center space-x-4">
                    @if(request()->isSecure())
                        <span class="inline-flex items-center gap-1.5 text-emerald-600 dark:text-emerald-400 font-medium">
                            <span class="w-2 h-2 rounded-full bg-emerald-500"></span> Secure 256-Bit Connection
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1.5 text-cyan-600 dark:text-cyan-400 font-medium">
                            <span class="w-2 h-2 rounded-full bg-cyan-500"></span> Direct High-Speed Download
                        </span>
                    @endif
                </div>
            </div>
        </div>
    </footer>

</body>
</html>
