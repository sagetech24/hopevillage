<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointWalletResetExtension extends Model
{
    protected $fillable = [
        'reset_year',
        'extended_until',
        'reason',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'reset_year' => 'integer',
            'extended_until' => 'date',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Midnight after the last usable day, in the reset timezone.
     */
    public function resetAt(): Carbon
    {
        $timezone = (string) config('points.annual_reset_timezone', 'Asia/Singapore');

        return Carbon::parse($this->extended_until->toDateString(), $timezone)
            ->addDay()
            ->startOfDay();
    }
}
