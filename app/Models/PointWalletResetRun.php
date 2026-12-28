<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
