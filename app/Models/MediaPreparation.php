<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property string $public_id
 * @property string $access_token_hash
 * @property string|null $current_attempt_token
 * @property int|null $user_id
 * @property string $source_url
 * @property string $platform_slug
 * @property string $internal_format_id
 * @property string $status
 * @property string $stage
 * @property int $percent
 * @property string|null $message
 * @property int|null $downloaded_bytes
 * @property int|null $total_bytes
 * @property int|null $speed_bytes_per_second
 * @property int|null $eta_seconds
 * @property string|null $output_filename
 * @property int|null $output_filesize
 * @property string|null $download_ticket_id
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int $attempt_count
 * @property int $version
 * @property \Illuminate\Support\Carbon|null $cancel_requested_at
 * @property \Illuminate\Support\Carbon|null $queued_at
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $last_progress_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $failed_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class MediaPreparation extends Model
{
    use HasFactory;

    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    public const STAGE_QUEUED = 'queued';
    public const STAGE_WAITING_CAPACITY = 'waiting_capacity';
    public const STAGE_INITIALIZING = 'initializing';
    public const STAGE_EXTRACTING = 'extracting';
    public const STAGE_DOWNLOADING = 'downloading';
    public const STAGE_DOWNLOADING_VIDEO = 'downloading_video';
    public const STAGE_DOWNLOADING_AUDIO = 'downloading_audio';
    public const STAGE_MERGING = 'merging';
    public const STAGE_TRANSCODING = 'transcoding';
    public const STAGE_TRANSCODING_VIDEO = 'transcoding_video';
    public const STAGE_OPTIMIZING = 'optimizing';
    public const STAGE_VALIDATING = 'validating';
    public const STAGE_READY = 'ready';
    public const STAGE_FAILED = 'failed';
    public const STAGE_CANCELLED = 'cancelled';
    public const STAGE_EXPIRED = 'expired';

    protected $table = 'media_preparations';

    protected $guarded = ['id'];

    protected $casts = [
        'source_url' => 'encrypted',
        'percent' => 'integer',
        'downloaded_bytes' => 'integer',
        'total_bytes' => 'integer',
        'speed_bytes_per_second' => 'integer',
        'eta_seconds' => 'integer',
        'output_filesize' => 'integer',
        'attempt_count' => 'integer',
        'version' => 'integer',
        'cancel_requested_at' => 'datetime',
        'queued_at' => 'datetime',
        'started_at' => 'datetime',
        'last_progress_at' => 'datetime',
        'completed_at' => 'datetime',
        'failed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lease(): HasOne
    {
        return $this->hasOne(MediaPreparationLease::class, 'preparation_id');
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [
            self::STATUS_COMPLETED,
            self::STATUS_FAILED,
            self::STATUS_CANCELLED,
            self::STATUS_EXPIRED,
        ], true);
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED || $this->cancel_requested_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED || ($this->expires_at !== null && $this->expires_at->isPast());
    }
}
