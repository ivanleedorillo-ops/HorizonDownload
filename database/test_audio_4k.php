<?php

require __DIR__ . '/../vendor/autoload.php';
$app = require_once __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Services\Media\MediaProcessor;

$processor = app(MediaProcessor::class);

echo "Testing 4K (2160p) with Guaranteed AAC Audio...\n";
$url = 'https://www.youtube.com/watch?v=LXb3EKWsInQ';

$res = $processor->processDownload($url, 'res_2160', 'youtube');
echo "Filename: " . $res['filename'] . "\n";
echo "Filesize: " . $res['filesize'] . " bytes\n";
