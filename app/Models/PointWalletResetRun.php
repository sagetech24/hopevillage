<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class PointWalletResetRun extends Model
{
    use HasFactory;

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const TRIGGER_SCHEDULE = 'schedule';

    public const TRIGGER_MANUAL = 'manual';

    protected $fillable = [
        'reset_year',
        'status',
        'cutoff_at',
        'scheduled_at',
        'is_extended',
        'triggered_by',
        'triggered_by_user_id',
        'members_reset_count',
        'total_points_expired',
        'started_at',
        'completed_at',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'reset_year' => 'integer',
            'cutoff_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'is_extended' => 'boolean',
            'members_reset_count' => 'integer',
            'total_points_expired' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function triggeredByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    public function extension(): HasOne
    {
        return $this->hasOne(PointWalletResetExtension::class, 'reset_year', 'reset_year');
    }

    /**
     * Boundary between expiring points and points kept by this reset.
     */
    public function cutoff(): Carbon
    {
        if ($this->cutoff_at) {
            return $this->cutoff_at->copy();
        }

        return Carbon::create((int) $this->reset_year, 1, 1, 0, 0, 0, (string) config('points.annual_reset_timezone', 'Asia/Singapore'))
            ->setTimezone(config('app.timezone'));
    }

    public static function latestCompleted(): ?self
    {
        return static::query()
            ->where('status', self::STATUS_COMPLETED)
            ->orderByDesc('reset_year')
            ->first();
    }

    public static function latestCompletedStartedAt(): ?Carbon
    {
        $run = static::latestCompleted();

        return $run?->started_at ?? $run?->completed_at;
    }
}
