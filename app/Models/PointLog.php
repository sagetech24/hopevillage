<?php

namespace App\Models;

use App\Services\PointsService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class PointLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'member_activity_id',
        'point_system_config_id',
        'activity_type_id',
        'location_id',
        'amenity_id',
        'points',
        'description',
        'awarded_at',
    ];

    protected static function booted(): void
    {
        // Keep users.lifetime_points (ranking) in sync: every point movement counts
        // except wallet spend/refunds from redemptions (marketplace, admin vouchers).
        static::created(function (PointLog $log) {
            if ((int) $log->points === 0 || ! $log->user_id) {
                return;
            }

            $activityName = ActivityType::query()
                ->whereKey($log->activity_type_id)
                ->value('name');

            if (in_array($activityName, PointsService::REDEMPTION_ACTIVITY_TYPES, true)) {
                return;
            }

            DB::table('users')
                ->where('id', $log->user_id)
                ->increment('lifetime_points', (int) $log->points);
        });
    }

    protected function casts(): array
    {
        return [
            'awarded_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function memberActivity(): BelongsTo
    {
        return $this->belongsTo(MemberActivity::class);
    }

    public function pointSystemConfig(): BelongsTo
    {
        return $this->belongsTo(PointSystemConfig::class);
    }

    public function activityType(): BelongsTo
    {
        return $this->belongsTo(ActivityType::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function amenity(): BelongsTo
    {
        return $this->belongsTo(Amenity::class);
    }
}
