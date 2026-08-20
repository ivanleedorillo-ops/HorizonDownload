@extends('layouts.app')

@section('content')
<div class="py-12 sm:py-16 max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
    <div class="glass-panel rounded-3xl p-6 sm:p-10 border border-slate-200 dark:border-slate-800 space-y-6">
        
        <div>
            <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">Compliance & Terms</span>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 dark:text-white font-['Outfit'] mt-1">Terms of Service</h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Effective Date: {{ date('F Y') }}</p>
        </div>

        <div class="space-y-5 text-xs sm:text-sm text-slate-600 dark:text-slate-300 leading-relaxed border-t border-slate-100 dark:border-slate-800 pt-6">
            <h2 class="text-base font-bold text-slate-900 dark:text-white">1. Acceptance of Terms</h2>
            <p>
                By accessing and using HorizonDownload, you agree to comply with these terms. If you do not agree with any part of these terms, please discontinue using the service immediately.
            </p>

            <h2 class="text-base font-bold text-slate-900 dark:text-white">2. Permitted & Authorized Use</h2>
            <p>
                HorizonDownload is designed strictly as a personal utility for downloading and backing up publicly accessible media for personal, non-commercial, fair-use purposes. You represent and warrant that you have the right or explicit authorization to download and view any media requested.
            </p>

            <h2 class="text-base font-bold text-slate-900 dark:text-white">3. Prohibited Activities</h2>
            <p>Users must not use HorizonDownload to:</p>
            <ul class="list-disc list-inside space-y-1 text-slate-500 dark:text-slate-400 text-xs">
                <li>Circumvent or attempt to bypass Digital Rights Management (DRM) or encryption controls.</li>
                <li>Access private, restricted, unlisted, or paywalled media without authorization.</li>
                <li>Infringe upon the intellectual property or copyrights of creators and third parties.</li>
                <li>Conduct automated scraping or denial of service against external networks.</li>
            </ul>

            <h2 id="dmca" class="text-base font-bold text-slate-900 dark:text-white">4. DMCA & Copyright Infringement Notice</h2>
            <p>
                HorizonDownload respects copyright laws and intellectual property rights. If you believe your copyrighted work is being accessed through our tool in violation of copyright, please submit a formal takedown request to our legal/DMCA contact at <a href="mailto:dorilloivanlee@gmail.com" class="text-cyan-600 dark:text-cyan-400 font-semibold hover:underline">dorilloivanlee@gmail.com</a> with proof of ownership and identification of the material to be removed.
            </p>

            <h2 class="text-base font-bold text-slate-900 dark:text-white">5. Disclaimer of Warranties</h2>
            <p>
                The service is provided on an "AS IS" and "AS AVAILABLE" basis without warranties of any kind. HorizonDownload assumes no liability for user misuse or changes in external platform availability.
            </p>
        </div>

    </div>
</div>
@endsection
