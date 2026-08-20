<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProcessingJob extends Model
{
    use HasFactory;

    protected $fillable = [
        'job_id',
        'platform_id',
        'status',
        'progress',
        'error_code',
        'error_message',
        'result_payload',
    ];

    protected $casts = [
        'progress' => 'integer',
        'result_payload' => 'array',
    ];

    public function platform(): BelongsTo
    {
        return $this->belongsTo(Platform::class);
    }
}
