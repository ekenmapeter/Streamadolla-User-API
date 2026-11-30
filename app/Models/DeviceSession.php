<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceSession extends Model
{
    use HasFactory;

    public const STATUS_OPEN = 'open';
    public const STATUS_REWARDED = 'rewarded';
    public const STATUS_ABANDONED = 'abandoned';
    public const STATUS_FRAUD = 'fraud';
    public const STATUS_UNVERIFIED = 'unverified';

    public const PLAYBACK_VERIFIED = 'verified';
    public const PLAYBACK_MISMATCH = 'mismatch';
    public const PLAYBACK_NOT_PLAYING = 'not_playing';
    public const PLAYBACK_ADS = 'ads';
    public const PLAYBACK_UNKNOWN = 'unknown';

    public const ACCOUNT_PREMIUM = 'premium';
    public const ACCOUNT_FREE_OR_ADS = 'free_or_ads';
    public const ACCOUNT_UNKNOWN = 'unknown';

    protected $fillable = [
        'vendor_id',
        'device_id',
        'device_assignment_id',
        'min_duration_seconds',
        'elapsed_seconds',
        'verified_seconds',
        'playback_status',
        'account_hint',
        'last_now_playing',
        'checkpoints',
        'status',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'checkpoints' => 'array',
            'last_now_playing' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vendor_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(DeviceAssignment::class, 'device_assignment_id');
    }

    public function hasMetDuration(): bool
    {
        return $this->elapsed_seconds >= $this->min_duration_seconds;
    }

    /**
     * A session only pays when the vendor app proved the assigned track was
     * actually playing for the required time. Free/ad-interrupted playback
     * never qualifies.
     */
    public function hasVerifiedPlayback(): bool
    {
        return (int) $this->verified_seconds >= (int) $this->min_duration_seconds
            && $this->account_hint !== self::ACCOUNT_FREE_OR_ADS;
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }
}