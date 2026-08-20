@extends('layouts.app')

@section('content')
<div class="py-12 sm:py-16 max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
    <div class="glass-panel rounded-3xl p-6 sm:p-10 border border-slate-200 dark:border-slate-800 space-y-6">
        
        <div>
            <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">Privacy & Security</span>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-slate-900 dark:text-white font-['Outfit'] mt-1">Privacy Policy</h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Last Updated: {{ date('F Y') }}</p>
        </div>

        <div class="space-y-5 text-xs sm:text-sm text-slate-600 dark:text-slate-300 leading-relaxed border-t border-slate-100 dark:border-slate-800 pt-6">
            <h2 class="text-base font-bold text-slate-900 dark:text-white">1. Information We Do Not Collect</h2>
            <p>
                HorizonDownload does not require user registration or accounts. We do not collect names, passwords, email addresses, billing information, or personal profiles from users who use our video utility.
            </p>

            <h2 class="text-base font-bold text-slate-900 dark:text-white">2. Temporary Media Processing</h2>
            <p>
                When a user requests a video download, our system processes the URL in temporary RAM/disk storage. Media files are assigned randomized alphanumeric identifiers and are automatically purged from our servers within 30 minutes. We never store videos permanently.
            </p>

            <h2 class="text-base font-bold text-slate-900 dark:text-white">3. IP Anonymization & Analytics</h2>
            <p>
                To prevent automated abusive scraping and DDoS attacks, we apply standard rate limiting. We do not track users across the web or sell user data to advertisers.
            </p>

            <h2 class="text-base font-bold text-slate-900 dark:text-white">4. Cookies and Local Storage</h2>
            <p>
                HorizonDownload uses only essential local storage to remember your theme preference (Dark/Light mode) and recent search state. We do not employ third-party tracking cookies or behavioral advertising trackers.
            </p>

            <h2 class="text-base font-bold text-slate-900 dark:text-white">5. Third-Party Platforms</h2>
            <p>
                When interacting with external video platforms (YouTube, TikTok, Facebook), the respective platform's terms of service and privacy policies govern the content. We only process public metadata and authorized streams.
            </p>

            <h2 class="text-base font-bold text-slate-900 dark:text-white">6. Contact & Data Inquiries</h2>
            <p>
                If you have questions, feedback, or inquiries regarding this Privacy Policy or our media utility, you may contact the website owner (Ivan Lee Dorillo) at <a href="mailto:dorilloivanlee@gmail.com" class="text-cyan-600 dark:text-cyan-400 font-semibold hover:underline">dorilloivanlee@gmail.com</a>.
            </p>
        </div>

    </div>
</div>
@endsection
