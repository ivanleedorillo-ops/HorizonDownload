<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DownloadLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'platform_id',
        'url_hash',
        'status',
        'format',
        'quality',
        'file_size',
        'processing_time_ms',
        'ip_hash',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'processing_time_ms' => 'integer',
    ];

    public function platform(): BelongsTo
    {
        return $this->belongsTo(Platform::class);
    }
}
