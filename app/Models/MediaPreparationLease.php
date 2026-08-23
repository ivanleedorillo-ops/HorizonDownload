<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $preparation_id
 * @property string $attempt_token
 * @property int|null $worker_pid
 * @property \Illuminate\Support\Carbon $acquired_at
 * @property \Illuminate\Support\Carbon $heartbeat_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class MediaPreparationLease extends Model
{
    use HasFactory;

    protected $table = 'media_preparation_leases';

    protected $guarded = ['id'];

    protected $casts = [
        'worker_pid' => 'integer',
        'acquired_at' => 'datetime',
        'heartbeat_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function preparation(): BelongsTo
    {
        return $this->belongsTo(MediaPreparation::class, 'preparation_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
