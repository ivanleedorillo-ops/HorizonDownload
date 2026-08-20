@extends('layouts.app')

@section('content')
<div class="py-12 sm:py-16 max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
    <div class="glass-panel rounded-3xl p-6 sm:p-10 border border-slate-200 dark:border-slate-800 space-y-6 sm:space-y-8">
        
        <div class="text-center space-y-2">
            <span class="text-cyan-600 dark:text-cyan-400 text-xs font-bold uppercase tracking-widest">Support & Inquiries</span>
            <h1 class="text-2xl sm:text-4xl font-extrabold text-slate-900 dark:text-white font-['Outfit']">Contact Support</h1>
            <p class="text-slate-600 dark:text-slate-300 text-xs sm:text-sm max-w-md mx-auto">
                Need help with a download or have feedback? Send us a message below or email us directly at <a href="mailto:ivanleedorillo@gmail.com" class="text-cyan-600 dark:text-cyan-400 font-semibold hover:underline">ivanleedorillo@gmail.com</a>.
            </p>
        </div>

        <div class="border-t border-slate-100 dark:border-slate-800 pt-6">
            @if (session('success'))
                <div class="p-6 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 text-center space-y-3 animate-fade-in">
                    <div class="w-12 h-12 rounded-full bg-emerald-500/20 text-emerald-600 dark:text-emerald-400 flex items-center justify-center mx-auto">
                        <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                    </div>
                    <h3 class="text-base font-bold text-slate-900 dark:text-white">Message Received!</h3>
                    <p class="text-xs text-slate-600 dark:text-slate-300">{{ session('success') }}</p>
                    <div class="pt-2">
                        <a href="{{ route('contact') }}" class="inline-block text-xs font-semibold text-cyan-600 dark:text-cyan-400 hover:underline">
                            Send another message &rarr;
                        </a>
                    </div>
                </div>
            @else
                <form method="POST" action="{{ route('contact.submit') }}" class="space-y-4 sm:space-y-5">
                    @csrf

                    <div>
                        <label for="contact_name" class="block text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-300 mb-1.5">Your Name</label>
                        <input id="contact_name" name="name" type="text" value="{{ old('name') }}" required placeholder="John Doe" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-900 border @error('name') border-rose-500 focus:ring-rose-500 @else border-slate-200 dark:border-slate-700/80 focus:ring-cyan-500 @enderror rounded-xl text-slate-900 dark:text-white placeholder-slate-400 dark:placeholder-slate-500 focus:outline-none focus:ring-2 text-sm font-medium transition">
                        @error('name')
                            <p class="text-xs text-rose-500 mt-1 font-medium">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="contact_email" class="block text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-300 mb-1.5">Email Address</label>
                        <input id="contact_email" name="email" type="email" value="{{ old('email') }}" required placeholder="user@example.com" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-900 border @error('email') border-rose-500 focus:ring-rose-500 @else border-slate-200 dark:border-slate-700/80 focus:ring-cyan-500 @enderror rounded-xl text-slate-900 dark:text-white placeholder-slate-400 dark:placeholder-slate-500 focus:outline-none focus:ring-2 text-sm font-medium transition">
                        @error('email')
                            <p class="text-xs text-rose-500 mt-1 font-medium">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="contact_subject" class="block text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-300 mb-1.5">Topic</label>
                        <select id="contact_subject" name="subject" class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-900 border @error('subject') border-rose-500 focus:ring-rose-500 @else border-slate-200 dark:border-slate-700/80 focus:ring-cyan-500 @enderror rounded-xl text-slate-900 dark:text-white focus:outline-none focus:ring-2 text-sm font-medium cursor-pointer transition">
                            <option value="YouTube Download Issue" {{ old('subject') === 'YouTube Download Issue' ? 'selected' : '' }}>YouTube Download Issue</option>
                            <option value="TikTok Download Issue" {{ old('subject') === 'TikTok Download Issue' ? 'selected' : '' }}>TikTok Download Issue</option>
                            <option value="Facebook Download Issue" {{ old('subject') === 'Facebook Download Issue' ? 'selected' : '' }}>Facebook Download Issue</option>
                            <option value="DMCA / Copyright Notice" {{ old('subject') === 'DMCA / Copyright Notice' ? 'selected' : '' }}>DMCA / Copyright Notice</option>
                            <option value="General Feedback / Suggestion" {{ old('subject', 'General Feedback / Suggestion') === 'General Feedback / Suggestion' ? 'selected' : '' }}>General Feedback / Suggestion</option>
                        </select>
                        @error('subject')
                            <p class="text-xs text-rose-500 mt-1 font-medium">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="contact_message" class="block text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-300 mb-1.5">Message</label>
                        <textarea id="contact_message" name="message" rows="4" required placeholder="Describe what happened or include the video link..." class="w-full px-4 py-3 bg-slate-50 dark:bg-slate-900 border @error('message') border-rose-500 focus:ring-rose-500 @else border-slate-200 dark:border-slate-700/80 focus:ring-cyan-500 @enderror rounded-xl text-slate-900 dark:text-white placeholder-slate-400 dark:placeholder-slate-500 focus:outline-none focus:ring-2 text-sm font-medium transition">{{ old('message') }}</textarea>
                        @error('message')
                            <p class="text-xs text-rose-500 mt-1 font-medium">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="flex items-center justify-between pt-2">
                        <span class="text-[11px] text-slate-500">We usually respond within 1–2 business days.</span>
                        <button type="submit" class="py-3 px-6 rounded-xl bg-gradient-to-r from-cyan-500 to-blue-600 hover:from-cyan-400 hover:to-blue-500 text-white font-bold text-xs sm:text-sm shadow-lg shadow-cyan-500/25 transition cursor-pointer">
                            Send Message
                        </button>
                    </div>
                </form>
            @endif
        </div>

    </div>
</div>
@endsection
