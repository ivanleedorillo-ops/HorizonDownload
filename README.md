# HorizonDownload

<p align="center">
  <img src="./public/assets/images/hero_visual.jpg" alt="HorizonDownload media preparation artwork" width="900">
</p>

<p align="center">
  A secure, queue-powered media preparation and delivery application built with Laravel 12.
</p>

<p align="center">
  <img alt="Laravel 12" src="https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white">
  <img alt="PHP 8.2 or newer" src="https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white">
  <img alt="PHPUnit tests" src="https://img.shields.io/badge/PHPUnit-222%20tests-22C55E">
  <img alt="Browser tests" src="https://img.shields.io/badge/Playwright-90%20browser%20runs-2EAD33?logo=playwright&logoColor=white">
</p>

## About the project

HorizonDownload analyzes authorized public media URLs, presents server-issued
format choices, prepares the selected video or audio in a supervised Laravel
queue, and delivers the completed artifact through a short-lived download
ticket.

The project currently supports YouTube, TikTok, and Facebook extraction
contracts. High-resolution adaptive sources can be merged into a single file,
audio can be prepared as MP3, and incompatible media can be normalized with
FFmpeg before delivery.

The [GitHub Pages site](https://ivanleedorillo-ops.github.io/HorizonDownload/)
is a static project showcase. It does not run the Laravel backend or process
media.

## Highlights

- Cryptographically issued analysis and format-selection capabilities.
- Strict URL validation, platform allowlists, redirect-aware SSRF protection,
  TLS verification, and sanitized logging.
- Durable database-backed preparation state with capability-protected polling
  and cancellation.
- Supervised `media` queue, atomic concurrency leases, worker health checks,
  cancellation heartbeats, and aligned timeouts.
- FFmpeg/FFprobe compatibility validation, adaptive stream merging, audio
  extraction, and codec normalization.
- Short-lived download tickets with path-containment, MIME, filename, range,
  and file-existence checks.
- Manual browser download handoff with repeatable tickets and no popups,
  helper pages, or automatic download triggers.
- Recorded extractor fixtures and deterministic tests with no external network
  requests.

## Architecture

```text
Public media URL
      │
      ▼
Secure analysis ──► server-issued format selection
      │
      ▼
Database preparation record ──► Laravel media queue
      │
      ▼
yt-dlp / FFmpeg / FFprobe ──► validated temporary artifact
      │
      ▼
Short-lived ticket ──► native browser download
```

The backend preparation stage is necessary for adaptive high-quality formats:
4K and HD sources frequently provide video and audio as separate streams. The
server downloads, merges, normalizes, and validates those streams before the
browser receives the final file.

## Technology

- Laravel 12 and PHP 8.2+
- Alpine.js and Vite
- MySQL or SQLite
- Laravel database queues
- yt-dlp
- FFmpeg and FFprobe
- PHPUnit 11 and Playwright
- Apache or another concurrent production-style web server for large files

## Local setup

### Requirements

- PHP 8.2 or newer with the extensions required by Laravel
- Composer
- Node.js and npm
- MySQL or SQLite
- FFmpeg and FFprobe available on `PATH`
- yt-dlp available on `PATH`

### Installation

```powershell
git clone https://github.com/ivanleedorillo-ops/HorizonDownload.git
cd HorizonDownload
composer install
Copy-Item .env.example .env
php artisan key:generate
```

Configure the database and media tool paths in `.env`, then run:

```powershell
php artisan migrate
npm ci
npm.cmd run build
```

For ordinary application development and mocked browser tests:

```powershell
composer dev
```

`composer dev` launches Laravel's development server, the queue worker,
scheduler, log viewer, and Vite. The PHP development server is not suitable for
physical large-file or repeated-download acceptance testing on Windows.

## Large-file testing

Use XAMPP Apache or another concurrent web server with its document root pointed
directly at `HorizonDownload/public`. Keep these background processes running:

```powershell
php artisan queue:work database --queue=media,default --sleep=1 --timeout=1260 --tries=0
php artisan schedule:work
```

See [Media worker operations](./docs/media-worker-operations.md) for the Apache
port `8080` configuration, LAN/mobile testing, deployment guidance, worker
health diagnostics, and redacted delivery logging.

## Tests

```powershell
php vendor/bin/phpunit --do-not-cache-result
npm.cmd run build
npm.cmd exec playwright test -- --reporter=line
git diff --check
```

Current verified baseline:

- 222 PHPUnit tests and 1,188 assertions.
- 90 Playwright runs across Chromium, Firefox, WebKit, Mobile Chrome, and
  Mobile Safari.
- One Windows symlink-security test may be skipped without elevated symlink
  privileges.
- Automated extractor tests perform zero external network requests.

## Responsible use

HorizonDownload is intended only for media that is public and that the user has
the right or explicit permission to save. It must not be used to bypass DRM,
access controls, private content, copyright restrictions, or platform terms.
Users are responsible for complying with applicable laws and content licenses.

Never commit `.env`, cookies, authentication headers, signed upstream URLs,
download tickets, or other credentials.

## License

This repository does not currently include a project-level `LICENSE` file. No
license to copy, modify, or redistribute the project is granted unless the
owner adds one.
