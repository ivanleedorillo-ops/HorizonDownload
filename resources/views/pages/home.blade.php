@extends('layouts.app')

@section('content')
<div class="relative overflow-hidden" x-data="mediaDownloader()">

    <!-- Hero Background Radial Glow -->
    <div class="hero-radial-glow"></div>

    <div class="relative max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 pt-10 pb-16 sm:pt-14 sm:pb-20">

        <!-- HERO HEADER -->
        <div class="text-center space-y-3 sm:space-y-4 max-w-3xl mx-auto">
            <h1 class="text-4xl sm:text-6xl font-extrabold tracking-tight font-['Outfit'] text-slate-900 dark:text-white leading-tight">
                Download Videos.<br>
                <span class="text-transparent bg-clip-text bg-gradient-to-r from-cyan-500 via-sky-400 to-blue-600 dark:from-cyan-400 dark:via-sky-400 dark:to-blue-500">Simple and Fast.</span>
            </h1>
            <p class="text-base sm:text-lg text-slate-600 dark:text-slate-300 max-w-xl mx-auto font-normal">
                Paste a YouTube, TikTok, or Facebook link to save video and audio in seconds.
            </p>
        </div>

        <!-- MAIN URL INPUT CARD -->
        <div class="mt-8 max-w-3xl mx-auto">
            <form @submit.prevent="processUrl" class="glass-panel p-2 sm:p-2.5 rounded-2xl sm:rounded-3xl border border-slate-200 dark:border-slate-800 shadow-xl space-y-3">
                <div class="flex flex-col sm:flex-row items-center gap-2">

                    <!-- Input Field with Icon -->
                    <div class="relative flex-1 w-full">
                        <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none text-slate-400">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1" />
                            </svg>
                        </div>
                        <input
                            type="url"
                            x-ref="urlInput"
                            x-model="url"
                            @input="detectPlatformBadge"
                            required
                            placeholder="Paste YouTube, TikTok, or Facebook video link..."
                            class="w-full pl-11 pr-24 py-3.5 sm:py-4 bg-slate-50 dark:bg-slate-900/90 border border-slate-200 dark:border-slate-700/80 rounded-xl text-slate-900 dark:text-white placeholder-slate-400 dark:placeholder-slate-500 focus:outline-none focus:ring-2 focus:ring-cyan-500 text-sm sm:text-base font-medium transition"
                        >
                        <!-- Quick Paste Clipboard Button -->
                        <button
                            type="button"
                            @click="pasteClipboard"
                            class="absolute right-2.5 top-1/2 -translate-y-1/2 px-2.5 py-1 rounded-lg bg-slate-200 hover:bg-slate-300 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 text-xs font-semibold transition flex items-center gap-1 cursor-pointer"
                        >
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                            </svg>
                            <span>Paste</span>
                        </button>
                    </div>

                    <!-- Submit Download Button -->
                    <button
                        type="submit"
                        :disabled="state === 'loading'"
                        class="w-full sm:w-auto px-7 py-3.5 sm:py-4 rounded-xl bg-gradient-to-r from-cyan-500 to-blue-600 hover:from-cyan-400 hover:to-blue-500 text-white font-extrabold text-sm sm:text-base shadow-lg shadow-cyan-500/25 transition duration-200 flex items-center justify-center gap-2 shrink-0 cursor-pointer disabled:opacity-50"
                    >
                        <template x-if="state !== 'loading'">
                            <span class="flex items-center gap-2">
                                <span>Analyze</span>
                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                                </svg>
                            </span>
                        </template>
                        <template x-if="state === 'loading'">
                            <span class="flex items-center gap-2">
                                <svg class="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                <span>Inspecting...</span>
                            </span>
                        </template>
                    </button>
                </div>

                <!-- Non-blocking Paste Guidance Hint -->
                <div
                    x-show="pasteHint"
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="opacity-0 -translate-y-1"
                    x-transition:enter-end="opacity-100 translate-y-0"
                    x-transition:leave="transition ease-in duration-150"
                    x-transition:leave-start="opacity-100 translate-y-0"
                    x-transition:leave-end="opacity-0 -translate-y-1"
                    class="flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-amber-500/10 border border-amber-500/20 text-amber-600 dark:text-amber-400 text-xs font-medium"
                    style="display: none;"
                >
                    <svg class="w-4 h-4 shrink-0 text-amber-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    <span x-text="pasteHint"></span>
                </div>

                <!-- Bottom Helper & Platform Detection Pill -->
                <div class="flex items-center justify-between px-2 pt-1 text-xs text-slate-500 dark:text-slate-400">
                    <div class="flex items-center gap-2">
                        <span>Platform:</span>
                        <span
                            class="px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase tracking-wider transition"
                            :class="{
                                'bg-red-500/10 text-red-500 border border-red-500/20': platformBadge === 'YouTube',
                                'bg-cyan-500/10 text-cyan-500 border border-cyan-500/20': platformBadge === 'TikTok',
                                'bg-blue-500/10 text-blue-500 border border-blue-500/20': platformBadge === 'Facebook',
                                'bg-slate-100 dark:bg-slate-800 text-slate-500 border border-slate-200 dark:border-slate-700': platformBadge === 'Auto-Detect'
                            }"
                            x-text="platformBadge"
                        ></span>
                    </div>
                    <div class="hidden sm:flex items-center gap-3 text-slate-500 dark:text-slate-400 text-xs">
                        <span>✓ Multiple resolutions</span>
                        <span>✓ Audio extraction</span>
                        <span>✓ Free</span>
                    </div>
                </div>
            </form>
        </div>

        <!-- STATE 1: LOADING STATE -->
        <div x-show="state === 'loading'" x-transition class="mt-6">
            <div class="glass-panel rounded-3xl p-8 text-center max-w-lg mx-auto border border-cyan-500/30 relative overflow-hidden">
                <div class="w-14 h-14 mx-auto mb-4 rounded-2xl bg-cyan-500/10 border border-cyan-500/30 flex items-center justify-center text-cyan-500">
                    <svg class="animate-spin h-7 w-7 text-cyan-500" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                    </svg>
                </div>
                <h3 class="text-xl font-bold text-slate-900 dark:text-white mb-1.5 font-['Outfit']">Analyzing Video...</h3>
                <p class="text-slate-600 dark:text-slate-300 text-xs" x-text="loadingStepText || 'Inspecting available video formats...'"></p>
            </div>
        </div>

        <!-- STATE 2: SUCCESS RESULT / FORMAT SELECTION STATE -->
        <div x-show="state === 'success' && media" x-transition class="mt-6">
            <div class="glass-panel rounded-3xl p-6 sm:p-8 border border-slate-200 dark:border-cyan-500/30 shadow-2xl">
                <div class="grid grid-cols-1 md:grid-cols-12 gap-6 sm:gap-8 items-center">

                    <!-- Video Thumbnail Preview -->
                    <div class="md:col-span-5 relative group">
                        <div class="relative rounded-2xl overflow-hidden aspect-video bg-slate-100 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 shadow-md">
                            <template x-if="media?.thumbnail">
                                <img :src="media.thumbnail" :alt="media.title" class="w-full h-full object-cover group-hover:scale-105 transition duration-500">
                            </template>
                            <template x-if="!media?.thumbnail">
                                <div class="w-full h-full flex items-center justify-center text-slate-400">
                                    <svg class="w-12 h-12" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </div>
                            </template>

                            <!-- Duration Badge -->
                            <span class="absolute bottom-2 right-2 px-2 py-0.5 rounded-md bg-black/80 text-white text-xs font-semibold backdrop-blur-sm" x-text="media?.duration_formatted"></span>

                            <!-- Platform Badge -->
                            <span class="absolute top-2 left-2 px-2.5 py-0.5 rounded-md bg-slate-900/90 text-cyan-400 border border-cyan-500/30 text-xs font-bold uppercase tracking-wider" x-text="media?.platform_name"></span>
                        </div>
                    </div>

                    <!-- Video Metadata & Format Select Area -->
                    <div class="md:col-span-7 space-y-5">
                        <div>
                            <h3 class="text-lg sm:text-xl font-bold text-slate-900 dark:text-white line-clamp-2 font-['Outfit']" x-text="media?.title"></h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 flex items-center gap-2">
                                <span>By <strong class="text-slate-700 dark:text-slate-200" x-text="media?.author || 'Creator'"></strong></span>
                                <span>•</span>
                                <span x-text="media?.duration_formatted"></span>
                            </p>
                        </div>

                        <!-- Quality Dropdown -->
                        <div class="space-y-1.5">
                            <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 dark:text-slate-400">Choose Quality & Format</label>
                            <div class="relative">
                                <select
                                    x-model="selectedFormat"
                                    class="w-full px-4 py-3.5 bg-slate-50 dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl text-slate-900 dark:text-white font-medium text-sm focus:outline-none focus:ring-2 focus:ring-cyan-500 appearance-none cursor-pointer"
                                >
                                    <template x-for="fmt in media?.formats" :key="fmt.format_id">
                                        <option :value="fmt.format_id" x-text="fmt.quality_label + ' (' + fmt.extension.toUpperCase() + ')'"></option>
                                    </template>
                                </select>
                                <div class="absolute inset-y-0 right-0 flex items-center pr-3 pointer-events-none text-slate-400">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                    </svg>
                                </div>
                            </div>
                        </div>

                        <!-- Real-Time Preparation Progress Card -->
                        <div x-show="downloading" x-transition class="p-4 sm:p-5 rounded-2xl bg-slate-100 dark:bg-slate-900/90 border border-cyan-500/30 shadow-lg space-y-3">
                            <div class="flex items-center justify-between gap-3">
                                <div class="flex items-center gap-2">
                                    <span class="relative flex h-2.5 w-2.5">
                                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-cyan-400 opacity-75"></span>
                                        <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-cyan-500"></span>
                                    </span>
                                    <span class="text-xs font-bold uppercase tracking-wider text-cyan-600 dark:text-cyan-400" x-text="getFriendlyStageLabel()"></span>
                                </div>
                                <span class="font-mono text-base font-extrabold text-slate-900 dark:text-white" x-text="progressPercent + '%'"></span>
                            </div>

                            <!-- Progress Bar -->
                            <div class="w-full h-2.5 bg-slate-200 dark:bg-slate-950 rounded-full overflow-hidden p-0.5 border border-slate-300 dark:border-slate-800 shadow-inner">
                                <div
                                    class="h-full rounded-full bg-gradient-to-r from-cyan-500 via-sky-400 to-emerald-400 transition-all duration-300 ease-out"
                                    :style="'width: ' + Math.max(3, Math.min(100, progressPercent)) + '%'"
                                ></div>
                            </div>

                            <!-- Status Text & Metrics -->
                            <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-1 text-xs text-slate-600 dark:text-slate-400">
                                <div class="truncate max-w-full font-medium" x-text="progressMessage || 'Preparing video...'"></div>
                                <div class="flex items-center gap-2 shrink-0 font-mono text-[11px]">
                                    <template x-if="progressDownloadedHuman || progressTotalHuman">
                                        <span class="text-cyan-600 dark:text-cyan-400" x-text="progressDownloadedHuman + (progressTotalHuman ? ' / ' + progressTotalHuman : '')"></span>
                                    </template>
                                    <template x-if="progressSpeedHuman">
                                        <span class="text-emerald-600 dark:text-emerald-400" x-text="progressSpeedHuman"></span>
                                    </template>
                                    <template x-if="progressEtaHuman">
                                        <span class="text-amber-600 dark:text-amber-300 font-semibold" x-text="progressEtaHuman"></span>
                                    </template>
                                </div>
                            </div>
                        </div>

                        <!-- Subtle In-Progress Tab/Page Warning -->
                        <div x-show="downloading" x-transition class="flex items-center justify-center gap-2 text-xs text-amber-700 dark:text-amber-300/90 text-center px-3 py-1.5 bg-amber-500/10 rounded-xl border border-amber-500/20">
                            <span class="shrink-0 text-amber-500">⚠️</span>
                            <span class="font-medium text-[11.5px]">Download in progress — please don't refresh this page or close this tab.</span>
                        </div>

                        <!-- Completed Ready State -->
                        <div x-show="downloadStarted && !downloading" x-transition class="p-4 sm:p-5 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
                            <div class="flex items-center gap-3">
                                <div class="w-8 h-8 rounded-xl bg-emerald-500 text-white flex items-center justify-center text-sm font-bold shrink-0 shadow-md shadow-emerald-500/20">
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7" />
                                    </svg>
                                </div>
                                <div>
                                    <span class="block text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Your Media is Ready!</span>
                                    <span class="block text-xs text-slate-600 dark:text-slate-400 mt-0.5">Download starting automatically. If it didn't start:</span>
                                </div>
                            </div>
                            <div class="w-full sm:w-auto shrink-0">
                                <a
                                    :href="lastDownloadUrl"
                                    download
                                    class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-gradient-to-r from-emerald-500 to-teal-500 hover:from-emerald-400 hover:to-teal-400 text-slate-950 text-xs font-extrabold shadow-md shadow-emerald-500/20 transition cursor-pointer w-full sm:w-auto"
                                >
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                                    </svg>
                                    <span>Download Manually</span>
                                </a>
                            </div>
                        </div>

                        <!-- Action Buttons -->
                        <div class="flex flex-col sm:flex-row items-center gap-3 pt-1">
                            <template x-if="!downloading">
                                <button
                                    @click="downloadMedia"
                                    class="w-full sm:flex-1 py-3.5 px-6 rounded-xl bg-gradient-to-r from-emerald-500 to-cyan-500 hover:from-emerald-400 hover:to-cyan-400 text-slate-950 font-extrabold text-sm sm:text-base shadow-lg shadow-emerald-500/20 transition duration-200 flex items-center justify-center gap-2 cursor-pointer"
                                >
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                                    </svg>
                                    <span x-text="downloadStarted ? 'Download Again' : 'Download Now'"></span>
                                </button>
                            </template>

                            <template x-if="downloading">
                                <button
                                    @click="cancelActiveTask"
                                    class="w-full sm:flex-1 py-3.5 px-6 rounded-xl bg-rose-500/10 hover:bg-rose-500/20 border border-rose-500/30 text-rose-600 dark:text-rose-300 font-bold text-xs shadow transition flex items-center justify-center gap-2 cursor-pointer"
                                >
                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                    <span>Cancel Preparation</span>
                                </button>
                            </template>

                            <button
                                @click="resetSearch"
                                class="w-full sm:w-auto px-5 py-3.5 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 text-xs font-semibold transition cursor-pointer"
                            >
                                New Link
                            </button>
                        </div>

                        <!-- Preparation Error Message -->
                        <div x-show="downloadError" x-transition class="p-3 rounded-xl bg-rose-500/10 border border-rose-500/30 text-rose-600 dark:text-rose-400 text-xs flex items-center gap-2">
                            <span>⚠️</span>
                            <span x-text="downloadError"></span>
                        </div>

                    </div>

                </div>
            </div>
        </div>

        <!-- STATE 3: ERROR STATE -->
        <div x-show="state === 'error'" x-transition class="mt-6">
            <div class="glass-panel rounded-3xl p-6 sm:p-8 max-w-lg mx-auto border border-rose-500/30 text-center space-y-3">
                <div class="w-12 h-12 mx-auto rounded-2xl bg-rose-500/10 border border-rose-500/30 flex items-center justify-center text-rose-500">
                    <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                    </svg>
                </div>
                <h3 class="text-lg font-bold text-slate-900 dark:text-white font-['Outfit']">Video Unavailable</h3>
                <p class="text-xs text-slate-600 dark:text-slate-300 leading-relaxed" x-text="errorMessage"></p>
                <button
                    @click="resetSearch"
                    class="mt-2 px-5 py-2.5 rounded-xl bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-xs font-bold text-slate-800 dark:text-slate-200 transition cursor-pointer"
                >
                    Try Another Link
                </button>
            </div>
        </div>

        <!-- HOW HORIZONDOWNLOAD WORKS (Clean 3-Step Icon Flow - No Heavy AI Images) -->
        <div class="mt-16 sm:mt-20">
            <div class="text-center space-y-2 mb-10">
                <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">3-Step Process</span>
                <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900 dark:text-white font-['Outfit']">How HorizonDownload Works</h2>
                <p class="text-slate-600 dark:text-slate-400 max-w-lg mx-auto text-xs sm:text-sm">Save videos to your device in three simple steps</p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">

                <!-- Step 1 Card -->
                <div class="glass-panel glass-panel-hover rounded-3xl p-6 border border-slate-200 dark:border-slate-800 text-center space-y-4">
                    <div class="w-14 h-14 rounded-2xl bg-cyan-500/10 text-cyan-500 border border-cyan-500/20 flex items-center justify-center mx-auto shadow-md">
                        <!-- Link Icon -->
                        <svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1" />
                        </svg>
                    </div>
                    <div class="space-y-1.5">
                        <div class="w-6 h-6 rounded-full bg-cyan-500/20 text-cyan-600 dark:text-cyan-400 font-bold text-xs flex items-center justify-center mx-auto">1</div>
                        <h3 class="text-base font-bold text-slate-900 dark:text-white font-['Outfit']">1. Paste Your Link</h3>
                        <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed">
                            Copy the link of any public video from YouTube, TikTok, or Facebook and paste it above.
                        </p>
                    </div>
                </div>

                <!-- Step 2 Card -->
                <div class="glass-panel glass-panel-hover rounded-3xl p-6 border border-slate-200 dark:border-slate-800 text-center space-y-4">
                    <div class="w-14 h-14 rounded-2xl bg-blue-500/10 text-blue-500 border border-blue-500/20 flex items-center justify-center mx-auto shadow-md">
                        <!-- Quality / Sliders Icon -->
                        <svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4" />
                        </svg>
                    </div>
                    <div class="space-y-1.5">
                        <div class="w-6 h-6 rounded-full bg-blue-500/20 text-blue-600 dark:text-blue-400 font-bold text-xs flex items-center justify-center mx-auto">2</div>
                        <h3 class="text-base font-bold text-slate-900 dark:text-white font-['Outfit']">2. Choose Your Format</h3>
                        <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed">
                            Select the video resolution you want (1080p, 720p, 480p) or extract audio as high-quality MP3.
                        </p>
                    </div>
                </div>

                <!-- Step 3 Card -->
                <div class="glass-panel glass-panel-hover rounded-3xl p-6 border border-slate-200 dark:border-slate-800 text-center space-y-4">
                    <div class="w-14 h-14 rounded-2xl bg-emerald-500/10 text-emerald-500 border border-emerald-500/20 flex items-center justify-center mx-auto shadow-md">
                        <!-- Download Arrow Icon -->
                        <svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                        </svg>
                    </div>
                    <div class="space-y-1.5">
                        <div class="w-6 h-6 rounded-full bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 font-bold text-xs flex items-center justify-center mx-auto">3</div>
                        <h3 class="text-base font-bold text-slate-900 dark:text-white font-['Outfit']">3. Download</h3>
                        <p class="text-slate-600 dark:text-slate-400 text-xs leading-relaxed">
                            HorizonDownload prepares your file and starts the download directly to your device.
                        </p>
                    </div>
                </div>

            </div>
        </div>

        <!-- SUPPORTED PLATFORMS SECTION -->
        <div class="mt-16 sm:mt-20">
            <div class="text-center space-y-2 mb-10">
                <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">Platform Compatibility</span>
                <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900 dark:text-white font-['Outfit']">Supported Platforms</h2>
                <p class="text-slate-600 dark:text-slate-400 max-w-lg mx-auto text-xs sm:text-sm">Download high-quality media from popular video networks</p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">

                <!-- YouTube Card -->
                <div class="glass-panel glass-panel-hover rounded-3xl p-6 border border-slate-200 dark:border-slate-800 space-y-4">
                    <div class="flex items-center justify-between">
                        <div class="w-12 h-12 rounded-2xl bg-red-500/10 text-red-500 border border-red-500/20 flex items-center justify-center">
                            <svg class="w-6 h-6 fill-current" viewBox="0 0 24 24">
                                <path d="M23.498 6.186a3.016 3.016 0 0 0-2.122-2.136C19.505 3.545 12 3.545 12 3.545s-7.505 0-9.377.505A3.017 3.017 0 0 0 .502 6.186C0 8.07 0 12 0 12s0 3.93.502 5.814a3.016 3.016 0 0 0 2.122 2.136c1.871.505 9.376.505 9.376.505s7.505 0 9.377-.505a3.015 3.015 0 0 0 2.122-2.136C24 15.93 24 12 24 12s0-3.93-.502-5.814zM9.545 15.568V8.432L15.818 12l-6.273 3.568z"/>
                            </svg>
                        </div>
                        <span class="px-2.5 py-0.5 rounded-full bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 text-[11px] font-bold">Operational</span>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-slate-900 dark:text-white font-['Outfit']">YouTube</h3>
                        <p class="text-slate-600 dark:text-slate-400 text-xs mt-1">Videos • Shorts • Audio MP3</p>
                    </div>
                    <div class="flex flex-wrap gap-1.5 text-[11px] font-medium text-slate-600 dark:text-slate-300 pt-2 border-t border-slate-100 dark:border-slate-800">
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">4K / 1080p</span>
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">720p / 480p</span>
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">MP3</span>
                    </div>
                </div>

                <!-- TikTok Card -->
                <div class="glass-panel glass-panel-hover rounded-3xl p-6 border border-slate-200 dark:border-slate-800 space-y-4">
                    <div class="flex items-center justify-between">
                        <div class="w-12 h-12 rounded-2xl bg-cyan-500/10 text-cyan-500 border border-cyan-500/20 flex items-center justify-center">
                            <svg class="w-6 h-6 fill-current" viewBox="0 0 24 24">
                                <path d="M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.24 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z"/>
                            </svg>
                        </div>
                        <span class="px-2.5 py-0.5 rounded-full bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 text-[11px] font-bold">Operational</span>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-slate-900 dark:text-white font-['Outfit']">TikTok</h3>
                        <p class="text-slate-600 dark:text-slate-400 text-xs mt-1">Videos • Sounds • Audio MP3</p>
                    </div>
                    <div class="flex flex-wrap gap-1.5 text-[11px] font-medium text-slate-600 dark:text-slate-300 pt-2 border-t border-slate-100 dark:border-slate-800">
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">HD No Watermark</span>
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">Standard MP4</span>
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">MP3</span>
                    </div>
                </div>

                <!-- Facebook Card -->
                <div class="glass-panel glass-panel-hover rounded-3xl p-6 border border-slate-200 dark:border-slate-800 space-y-4">
                    <div class="flex items-center justify-between">
                        <div class="w-12 h-12 rounded-2xl bg-blue-500/10 text-blue-500 border border-blue-500/20 flex items-center justify-center">
                            <svg class="w-6 h-6 fill-current" viewBox="0 0 24 24">
                                <path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/>
                            </svg>
                        </div>
                        <span class="px-2.5 py-0.5 rounded-full bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 text-[11px] font-bold">Operational</span>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-slate-900 dark:text-white font-['Outfit']">Facebook</h3>
                        <p class="text-slate-600 dark:text-slate-400 text-xs mt-1">Public Videos • Reels</p>
                    </div>
                    <div class="flex flex-wrap gap-1.5 text-[11px] font-medium text-slate-600 dark:text-slate-300 pt-2 border-t border-slate-100 dark:border-slate-800">
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">HD 1080p</span>
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">SD 480p</span>
                        <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800">MP4</span>
                    </div>
                </div>

            </div>
        </div>

        <!-- FREQUENTLY ASKED QUESTIONS SECTION -->
        <div class="mt-16 sm:mt-20">
            <div class="text-center space-y-2 mb-10">
                <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">Common Questions</span>
                <h2 class="text-2xl sm:text-3xl font-extrabold text-slate-900 dark:text-white font-['Outfit']">Frequently Asked Questions</h2>
                <p class="text-slate-600 dark:text-slate-400 max-w-lg mx-auto text-xs sm:text-sm">Everything you need to know about using HorizonDownload</p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-6 max-w-4xl mx-auto" x-data="{ activeFaq: null }">

                <!-- FAQ 1 -->
                <div class="glass-panel rounded-2xl p-5 border border-slate-200 dark:border-slate-800 space-y-2">
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Is HorizonDownload free to use?</h3>
                    <p class="text-xs text-slate-600 dark:text-slate-400 leading-relaxed">
                        Yes, HorizonDownload is 100% free. There are no subscriptions, accounts, or daily download limits.
                    </p>
                </div>

                <!-- FAQ 2 -->
                <div class="glass-panel rounded-2xl p-5 border border-slate-200 dark:border-slate-800 space-y-2">
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">What platforms are supported?</h3>
                    <p class="text-xs text-slate-600 dark:text-slate-400 leading-relaxed">
                        We currently support public videos, shorts, and reels from YouTube, TikTok, and Facebook.
                    </p>
                </div>

                <!-- FAQ 3 -->
                <div class="glass-panel rounded-2xl p-5 border border-slate-200 dark:border-slate-800 space-y-2">
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Can I extract and download audio only?</h3>
                    <p class="text-xs text-slate-600 dark:text-slate-400 leading-relaxed">
                        Yes! Choose the "Audio Soundtrack (MP3)" option in the format selector to download a standalone 320 kbps MP3 file.
                    </p>
                </div>

                <!-- FAQ 4 -->
                <div class="glass-panel rounded-2xl p-5 border border-slate-200 dark:border-slate-800 space-y-2">
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Can I choose the video resolution?</h3>
                    <p class="text-xs text-slate-600 dark:text-slate-400 leading-relaxed">
                        Yes. After analyzing a link, you can choose from all available qualities (4K, 1080p Full HD, 720p HD, 480p, or 360p).
                    </p>
                </div>

                <!-- FAQ 5 -->
                <div class="glass-panel rounded-2xl p-5 border border-slate-200 dark:border-slate-800 space-y-2">
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Can I download private or password-protected videos?</h3>
                    <p class="text-xs text-slate-600 dark:text-slate-400 leading-relaxed">
                        No. HorizonDownload only works with publicly viewable links and respects privacy permissions set by content creators.
                    </p>
                </div>

                <!-- FAQ 6 -->
                <div class="glass-panel rounded-2xl p-5 border border-slate-200 dark:border-slate-800 space-y-2">
                    <h3 class="text-sm font-bold text-slate-900 dark:text-white font-['Outfit']">Why does media preparation take a few seconds?</h3>
                    <p class="text-xs text-slate-600 dark:text-slate-400 leading-relaxed">
                        High-definition 1080p and 4K streams often have separate video and audio tracks. HorizonDownload seamlessly combines and prepares them so your file plays perfectly anywhere.
                    </p>
                </div>

            </div>
        </div>

    </div>
</div>

<script>
function mediaDownloader() {
    return {
        url: '',
        state: 'idle',
        errorMessage: '',
        downloadError: '',
        loadingStepText: '',
        platformBadge: 'Auto-Detect',
        pasteHint: '',
        pasteHintTimer: null,
        media: null,
        analysisId: '',
        selectedFormat: '',
        lastSelectedFormat: '',
        downloading: false,
        downloadStarted: false,
        lastDownloadUrl: '',
        activeTaskId: null,
        activeTaskToken: null,
        statusPollTimer: null,
        progressPercent: 0,
        progressStage: 'initializing',
        progressMessage: '',
        progressDownloadedHuman: '',
        progressTotalHuman: '',
        progressSpeedHuman: '',
        progressEtaHuman: '',
        beforeUnloadHandler: null,

        init() {
            this.restoreSessionState();
            this.setupBeforeUnload();
        },

        setupBeforeUnload() {
            this.beforeUnloadHandler = (e) => {
                if (this.downloading) {
                    e.preventDefault();
                    e.returnValue = '';
                    return '';
                }
            };
        },

        enableLeaveWarning() {
            window.addEventListener('beforeunload', this.beforeUnloadHandler);
        },

        disableLeaveWarning() {
            window.removeEventListener('beforeunload', this.beforeUnloadHandler);
        },

        getFriendlyStageLabel() {
            const map = {
                'queued': 'Queued',
                'waiting_capacity': 'Waiting for Capacity',
                'initializing': 'Connecting',
                'downloading': 'Downloading',
                'downloading_video': 'Downloading Video',
                'downloading_audio': 'Downloading Audio',
                'merging': 'Combining Streams',
                'transcoding': 'Preparing Audio',
                'transcoding_video': 'Preparing Video',
                'optimizing': 'Optimizing',
                'validating': 'Checking File',
                'completed': 'Ready',
                'ready': 'Ready'
            };
            return map[this.progressStage] || 'Processing';
        },

        detectPlatformBadge() {
            const u = this.url.toLowerCase().trim();
            if (u.includes('youtube.com') || u.includes('youtu.be')) {
                this.platformBadge = 'YouTube';
            } else if (u.includes('tiktok.com')) {
                this.platformBadge = 'TikTok';
            } else if (u.includes('facebook.com') || u.includes('fb.watch') || u.includes('fb.com')) {
                this.platformBadge = 'Facebook';
            } else {
                this.platformBadge = 'Auto-Detect';
            }
        },

        async pasteClipboard() {
            if (this.pasteHintTimer) {
                clearTimeout(this.pasteHintTimer);
                this.pasteHintTimer = null;
            }
            this.pasteHint = '';

            const isSecure = typeof window !== 'undefined' && (window.isSecureContext === true || window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1');
            const hasClipboardApi = typeof navigator !== 'undefined' &&
                                    navigator.clipboard &&
                                    typeof navigator.clipboard.readText === 'function';

            if (hasClipboardApi) {
                try {
                    const text = await navigator.clipboard.readText();
                    if (typeof text === 'string') {
                        const cleanText = text.trim();
                        if (cleanText) {
                            this.url = cleanText;
                            this.detectPlatformBadge();
                            if (this.$refs.urlInput) {
                                this.$refs.urlInput.dispatchEvent(new Event('input', { bubbles: true }));
                            }
                            return;
                        } else {
                            if (this.$refs.urlInput) {
                                this.$refs.urlInput.focus();
                            }
                            this.showPasteHint('Clipboard is empty. Copy a video link first.');
                            return;
                        }
                    }
                } catch (err) {
                    if (this.$refs.urlInput) {
                        this.$refs.urlInput.focus();
                        if (this.url) {
                            this.$refs.urlInput.select();
                        }
                    }
                    const msg = (err && err.name === 'NotAllowedError')
                        ? 'Clipboard permission was not granted. Tap the input and use Paste.'
                        : 'Clipboard access unavailable. Tap the input and use Paste.';
                    this.showPasteHint(msg);
                    return;
                }
            }

            if (this.$refs.urlInput) {
                this.$refs.urlInput.focus();
                if (this.url) {
                    this.$refs.urlInput.select();
                }
            }

            const httpMsg = !isSecure
                ? 'Clipboard auto-read is unavailable on HTTP. Tap the input and use Paste.'
                : 'Tap the input and choose Paste.';
            this.showPasteHint(httpMsg);
        },

        showPasteHint(msg, duration = 4500) {
            if (this.pasteHintTimer) {
                clearTimeout(this.pasteHintTimer);
            }
            this.pasteHint = msg;
            this.pasteHintTimer = setTimeout(() => {
                this.pasteHint = '';
                this.pasteHintTimer = null;
            }, duration);
        },

        async processUrl() {
            if (!this.url.trim()) return;

            this.state = 'loading';
            this.errorMessage = '';
            this.downloadError = '';
            this.downloadStarted = false;
            this.lastDownloadUrl = '';
            this.media = null;
            this.loadingStepText = 'Connecting to video source & extracting available formats...';

            try {
                const response = await fetch('/api/media/process', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                    },
                    body: JSON.stringify({
                        url: this.url,
                        async: false
                    })
                });

                const data = await response.json();

                if (data.success && data.media) {
                    this.media = data.media;
                    this.analysisId = data.analysis_id || '';
                    const selections = data.selections || data.media.formats || [];
                    this.selectedFormat = selections.length > 0 ? (selections[0].selection_id || selections[0].format_id) : '';
                    this.lastSelectedFormat = this.selectedFormat;
                    this.state = 'success';
                    this.saveSessionState();
                } else {
                    this.state = 'error';
                    this.errorMessage = data.error?.message || 'This video could not be processed. It may be private or unavailable.';
                }
            } catch (error) {
                this.state = 'error';
                this.errorMessage = 'Network connection failed. Please check your internet connection and try again.';
            }
        },

        async downloadMedia() {
            if (!this.selectedFormat || !this.media || this.downloading) return;

            if (this.downloadStarted && this.lastDownloadUrl && this.selectedFormat === this.lastSelectedFormat) {
                this.triggerNativeDownload(this.lastDownloadUrl);
                return;
            }

            if (this.activeTaskId) {
                this.cancelActiveTask();
            }

            this.lastSelectedFormat = this.selectedFormat;
            this.downloading = true;
            this.downloadStarted = false;
            this.downloadError = '';
            this.progressPercent = 0;
            this.progressStage = 'initializing';
            this.progressMessage = 'Connecting to video source...';
            this.progressDownloadedHuman = '';
            this.progressTotalHuman = '';
            this.progressSpeedHuman = '';
            this.progressEtaHuman = '';
            this.enableLeaveWarning();

            try {
                const response = await fetch('/api/media/download-ticket', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                    },
                    body: JSON.stringify({
                        analysis_id: this.analysisId,
                        selection_id: this.selectedFormat
                    })
                });

                const data = await response.json();

                if (data.success && data.async && data.task_id && data.task_token) {
                    this.activeTaskId = data.task_id;
                    this.activeTaskToken = data.task_token;
                    this.saveSessionState();
                    this.pollTaskStatus(data.task_id, data.task_token);
                } else if (data.success && data.download_url) {
                    this.completeDownload(data);
                } else {
                    this.disableLeaveWarning();
                    this.downloading = false;
                    this.downloadStarted = false;
                    this.downloadError = data.error?.message || 'Media preparation failed. Please try again.';
                    this.saveSessionState();
                }
            } catch (err) {
                this.disableLeaveWarning();
                this.downloading = false;
                this.downloadStarted = false;
                this.downloadError = 'An error occurred while communicating with the media preparation server. Please try again.';
                this.saveSessionState();
            }
        },

        stopPolling() {
            if (this.statusPollTimer) {
                clearTimeout(this.statusPollTimer);
                this.statusPollTimer = null;
            }
        },

        pollTaskStatus(taskId, taskToken) {
            this.stopPolling();
            const token = taskToken || this.activeTaskToken || '';

            const pollNext = async () => {
                if (this.activeTaskId !== taskId || !this.downloading) {
                    return;
                }

                try {
                    const response = await fetch(`/api/media/download-ticket/${taskId}/status`, {
                        headers: {
                            'Accept': 'application/json',
                            'X-Preparation-Token': token,
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                        }
                    });

                    if (this.activeTaskId !== taskId || !this.downloading) {
                        return;
                    }

                    if (response.status === 404 || response.status === 410) {
                        this.stopPolling();
                        this.disableLeaveWarning();
                        this.downloading = false;
                        this.downloadStarted = false;
                        this.downloadError = 'The media download preparation task was not found or has expired. Please try again.';
                        this.activeTaskId = null;
                        this.activeTaskToken = null;
                        this.saveSessionState();
                        return;
                    }

                    if (!response.ok) {
                        this.statusPollTimer = setTimeout(pollNext, 1000);
                        return;
                    }

                    const data = await response.json();

                    if (this.activeTaskId !== taskId || !this.downloading) {
                        return;
                    }

                    if (!data.success) {
                        this.stopPolling();
                        this.disableLeaveWarning();
                        this.downloading = false;
                        this.downloadStarted = false;
                        this.downloadError = data.error?.message || data.error || data.message || 'Media preparation failed.';
                        this.activeTaskId = null;
                        this.activeTaskToken = null;
                        this.saveSessionState();
                        return;
                    }

                    this.progressPercent = (typeof data.percent === 'number') ? data.percent : (parseInt(data.percent, 10) || 0);
                    this.progressStage = data.stage || 'downloading';
                    this.progressMessage = data.message || 'Processing media...';
                    this.progressDownloadedHuman = data.downloaded_human || '';
                    this.progressTotalHuman = data.total_human || '';
                    this.progressSpeedHuman = data.speed_human || '';
                    this.progressEtaHuman = data.eta_human || '';

                    if (data.status === 'completed') {
                        this.stopPolling();
                        this.progressPercent = 100;
                        this.progressStage = 'completed';
                        this.progressMessage = 'Media preparation complete!';
                        this.completeDownload({ download_url: data.download_url });
                        return;
                    } else if (data.status === 'failed') {
                        this.stopPolling();
                        this.disableLeaveWarning();
                        this.downloading = false;
                        this.downloadStarted = false;
                        this.downloadError = data.error?.message || data.error || data.message || 'Media preparation failed on the server.';
                        this.activeTaskId = null;
                        this.activeTaskToken = null;
                        this.saveSessionState();
                        return;
                    } else if (data.status === 'cancelled') {
                        this.stopPolling();
                        this.disableLeaveWarning();
                        this.downloading = false;
                        this.downloadStarted = false;
                        this.activeTaskId = null;
                        this.activeTaskToken = null;
                        this.saveSessionState();
                        return;
                    }

                    // Still in progress: wait 750ms before initiating next sequential request
                    this.statusPollTimer = setTimeout(pollNext, 750);
                } catch (err) {
                    if (this.activeTaskId === taskId && this.downloading) {
                        this.statusPollTimer = setTimeout(pollNext, 1500);
                    }
                }
            };

            pollNext();
        },

        completeDownload(data) {
            this.stopPolling();
            this.disableLeaveWarning();
            this.downloading = false;
            this.downloadStarted = true;
            this.lastDownloadUrl = data.download_url;
            this.activeTaskId = null;
            this.activeTaskToken = null;
            this.saveSessionState();

            this.triggerNativeDownload(data.download_url);
        },

        triggerNativeDownload(downloadUrl) {
            if (!downloadUrl) return;

            try {
                const a = document.createElement('a');
                a.href = downloadUrl;
                a.download = '';
                a.rel = 'noopener';
                a.style.display = 'none';
                document.body.appendChild(a);
                a.click();
                setTimeout(() => {
                    try { document.body.removeChild(a); } catch (_) {}
                }, 300);
            } catch (e) {
                try {
                    window.location.assign(downloadUrl);
                } catch (err) {
                    window.location.href = downloadUrl;
                }
            }
        },

        async cancelActiveTask() {
            if (!this.activeTaskId) return;

            const taskIdToCancel = this.activeTaskId;
            const token = this.activeTaskToken;
            this.stopPolling();

            this.disableLeaveWarning();
            this.downloading = false;
            this.downloadStarted = false;
            this.activeTaskId = null;
            this.activeTaskToken = null;
            this.saveSessionState();

            try {
                await fetch(`/api/media/download-ticket/${taskIdToCancel}/cancel`, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-Preparation-Token': token || '',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                    }
                });
            } catch (e) {}
        },

        resetSearch() {
            if (this.downloading) {
                this.cancelActiveTask();
            }
            this.url = '';
            this.state = 'idle';
            this.errorMessage = '';
            this.downloadError = '';
            this.media = null;
            this.analysisId = '';
            this.selectedFormat = '';
            this.lastSelectedFormat = '';
            this.downloading = false;
            this.downloadStarted = false;
            this.lastDownloadUrl = '';
            this.activeTaskId = null;
            this.activeTaskToken = null;
            this.platformBadge = 'Auto-Detect';
            this.stopPolling();
            this.disableLeaveWarning();
            sessionStorage.removeItem('hzd_search_state');
        },

        saveSessionState() {
            try {
                sessionStorage.setItem('hzd_search_state', JSON.stringify({
                    url: this.url,
                    state: this.state,
                    media: this.media,
                    analysisId: this.analysisId,
                    selectedFormat: this.selectedFormat,
                    lastSelectedFormat: this.lastSelectedFormat,
                    activeTaskId: this.activeTaskId,
                    activeTaskToken: this.activeTaskToken,
                    downloadStarted: this.downloadStarted,
                    lastDownloadUrl: this.lastDownloadUrl,
                    platformBadge: this.platformBadge
                }));
            } catch (e) {}
        },

        restoreSessionState() {
            try {
                const saved = sessionStorage.getItem('hzd_search_state');
                if (saved) {
                    const data = JSON.parse(saved);
                    this.url = data.url || '';
                    this.state = data.state || 'idle';
                    this.media = data.media || null;
                    this.analysisId = data.analysisId || '';
                    this.selectedFormat = data.selectedFormat || '';
                    this.lastSelectedFormat = data.lastSelectedFormat || '';
                    this.downloadStarted = data.downloadStarted || false;
                    this.lastDownloadUrl = data.lastDownloadUrl || '';
                    this.platformBadge = data.platformBadge || 'Auto-Detect';

                    if (data.activeTaskId && data.activeTaskToken && this.state === 'success') {
                        this.activeTaskId = data.activeTaskId;
                        this.activeTaskToken = data.activeTaskToken;
                        this.downloading = true;
                        this.enableLeaveWarning();
                        this.pollTaskStatus(data.activeTaskId, data.activeTaskToken);
                    }
                }
            } catch (e) {}
        }
    };

}
</script>
@endsection
