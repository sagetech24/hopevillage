<?php

namespace App\Services;

use App\Models\ActivityType;
use App\Models\MarketplaceOrder;
use App\Models\PointLog;
use App\Models\PointWalletResetRun;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Splits member wallets into points from before a cutoff and points after it
 * by replaying point_logs in the order they were recorded.
 */
class PointsExpiryLedger
{
    /** @var array<int, string>|null */
    private ?array $activityNames = null;

    /**
     * @param  array<int, int>  $wallets  user_id => current total_points
     * @return array<int, int> user_id => remaining pre-cutoff points
     */
    public function expiringBalances(array $wallets, CarbonInterface $cutoff): array
    {
        $result = [];
        foreach ($this->replay($wallets, $cutoff) as $userId => $state) {
            $result[$userId] = $state['old'];
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $wallets
     * @return array<int, array{old: int, new: int, splits: array<int, array{old: int, new: int}>}>
     */
    public function replay(array $wallets, CarbonInterface $cutoff, bool $trackSplits = false): array
    {
        if ($wallets === []) {
            return [];
        }

        $cutoffAt = $this->normalize($cutoff);
        $userIds = array_keys($wallets);
        $this->activityNames = null;

        $logs = DB::table('point_logs')
            ->select(['id', 'user_id', 'member_activity_id', 'activity_type_id', 'source_point_log_id', 'points', 'description', 'awarded_at', 'created_at'])
            ->whereIn('user_id', $userIds)
            ->where(function ($query) use ($cutoffAt) {
                $query->where('created_at', '>=', $cutoffAt)
                    ->orWhere(fn ($q) => $q->whereNull('created_at')->where('awarded_at', '>=', $cutoffAt));
            })
            ->where('points', '!=', 0)
            ->orderBy('user_id')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        $states = [];
        foreach ($wallets as $userId => $wallet) {
            $states[$userId] = $this->replayUser(
                (int) $wallet,
                $logs->get($userId, collect())->all(),
                $cutoffAt,
                $trackSplits,
            );
        }

        return $states;
    }

    /**
     * How many points from $source can still be returned or reversed after the latest reset.
     */
    public function refundableAmount(PointLog $source, int $amount, int $currentWallet): int
    {
        if ($amount <= 0) {
            return 0;
        }

        $reset = PointWalletResetRun::latestCompleted();
        if (! $reset) {
            return $amount;
        }

        // A recharge after a reset may be smaller than the original purchase.
        $amount = min($amount, abs((int) $source->points));

        $cutoff = $reset->cutoff();
        $recordedAt = $source->created_at ?? $source->awarded_at;

        if (! $recordedAt || $recordedAt->lt($cutoff)) {
            return 0;
        }

        if ($source->awarded_at && $source->awarded_at->lt($cutoff) && (int) $source->points > 0) {
            return 0;
        }

        $resetLogId = $this->resetLogId((int) $source->user_id, $reset);
        $startedAt = $reset->started_at ?? $reset->completed_at;
        if ($resetLogId !== null ? $source->id > $resetLogId : ($startedAt && $recordedAt->gte($startedAt))) {
            return $amount;
        }

        $state = $this->replay([(int) $source->user_id => $currentWallet], $cutoff, true)[(int) $source->user_id];
        $split = $state['splits'][$source->id] ?? null;

        if (! $split) {
            return $amount;
        }

        return max(0, min($amount, $split['new']));
    }

    public function refundableByTimestamp(?CarbonInterface $spentAt, int $amount): int
    {
        $reset = PointWalletResetRun::latestCompleted();
        if (! $reset || ! $spentAt) {
            return $amount;
        }

        $startedAt = $reset->started_at ?? $reset->completed_at;

        return $startedAt && $spentAt->lt($startedAt) ? 0 : $amount;
    }

    public function marketplaceSpendLog(MarketplaceOrder $order): ?PointLog
    {
        $typeId = ActivityType::query()->where('name', PointsService::ACTIVITY_MARKETPLACE_REDEEM)->value('id');
        if (! $typeId) {
            return null;
        }

        $rechargePrefix = 'Points re-charged - void undone';

        return PointLog::query()
            ->where('user_id', $order->user_id)
            ->where('activity_type_id', $typeId)
            ->where('points', '<', 0)
            ->where(function ($query) use ($order, $rechargePrefix) {
                $query->where('description', 'Marketplace order #'.$order->id.' — checkout')
                    ->orWhere('description', 'Marketplace counter order #'.$order->id)
                    ->orWhere(fn ($q) => $q
                        ->where('description', 'like', $rechargePrefix.'%')
                        ->where(fn ($q) => $q
                            ->where('description', 'like', '%(order #'.$order->id.')%')
                            ->orWhereHas('memberActivity', fn ($a) => $a
                                ->where(fn ($m) => $m->where('metadata->marketplace_order_id', $order->id)
                                ->orWhere('metadata->marketplace_order_id', (string) $order->id)))));
            })
            ->orderByDesc('id')
            ->first();
    }

    public function marketplaceRefundLog(MarketplaceOrder $order): ?PointLog
    {
        $typeId = ActivityType::query()->where('name', PointsService::ACTIVITY_MARKETPLACE_REFUND)->value('id');
        if (! $typeId) {
            return null;
        }

        return PointLog::query()
            ->where('user_id', $order->user_id)
            ->where('activity_type_id', $typeId)
            ->where('points', '>', 0)
            ->whereIn('description', [
                'Refund for voided marketplace order #'.$order->id,
                'Refund for cancelled marketplace order #'.$order->id,
            ])
            ->orderByDesc('id')
            ->first();
    }

    private function resetLogId(int $userId, PointWalletResetRun $reset): ?int
    {
        $typeId = ActivityType::query()->where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET)->value('id');
        if (! $typeId) {
            return null;
        }

        $startedAt = $reset->started_at ?? $reset->completed_at;
        if (! $startedAt) {
            return null;
        }

        $id = DB::table('point_logs')
            ->where('user_id', $userId)
            ->where('activity_type_id', $typeId)
            ->where('created_at', '>=', $this->normalize($startedAt))
            ->orderBy('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * @param  array<int, object>  $logs
     * @return array{old: int, new: int, splits: array<int, array{old: int, new: int}>}
     */
    private function replayUser(int $wallet, array $logs, string $cutoffAt, bool $trackSplits): array
    {
        $names = $this->activityNames();
        $net = 0;
        foreach ($logs as $log) {
            $net += (int) $log->points;
        }

        $old = $wallet - $net;
        $new = 0;
        if ($old < 0) {
            $new = $old;
            $old = 0;
        }

        $splits = [];
        $remaining = [];
        $byKey = [];
        $lastByActivity = [];

        foreach ($logs as $log) {
            $id = (int) $log->id;
            $points = (int) $log->points;
            $amount = abs($points);
            $name = $names[(int) $log->activity_type_id] ?? '';
            $description = (string) $log->description;

            if ($name === PointsService::ACTIVITY_ANNUAL_POINTS_RESET) {
                [$fromOld, $fromNew] = $this->take($amount, $old, $new);
                $splits[$id] = ['old' => $fromOld, 'new' => $fromNew];

                continue;
            }

            $isRefund = in_array($name, [PointsService::ACTIVITY_MARKETPLACE_REFUND, PointsService::ACTIVITY_ADMIN_VOUCHER_VOID], true);
            $isRestore = $points > 0 && str_starts_with($description, 'Points restored - void undone');
            $isSpend = in_array($name, [PointsService::ACTIVITY_MARKETPLACE_REDEEM, PointsService::ACTIVITY_ADMIN_VOUCHER_CLAIM], true);
            $key = $this->linkKey($name, $description);
            $activityId = $log->member_activity_id ? (int) $log->member_activity_id : null;

            $sourceId = $log->source_point_log_id ? (int) $log->source_point_log_id : null;
            if ($sourceId === null) {
                if ($isRefund && $key !== null) {
                    $sourceId = $byKey[$key] ?? null;
                } elseif ($isRestore && $activityId) {
                    $sourceId = $lastByActivity[$activityId] ?? null;
                } elseif ($points < 0 && ! $isSpend && $activityId) {
                    $sourceId = $lastByActivity[$activityId] ?? null;
                }
            }
            $source = $sourceId !== null ? ($remaining[$sourceId] ?? null) : null;

            if ($points > 0) {
                $toOld = 0;
                if ($isRefund || $isRestore) {
                    if ($source) {
                        // Current-year points are returned first.
                        $toOld = $amount - min($amount, $source['new']);
                        $remaining[$sourceId]['new'] -= $amount - $toOld;
                        $remaining[$sourceId]['old'] = max(0, $source['old'] - $toOld);
                    } else {
                        // The original movement predates the cutoff.
                        $toOld = $amount;
                    }
                } elseif ((string) $log->awarded_at < $cutoffAt) {
                    $toOld = $amount;
                }

                $old += $toOld;
                $new += $amount - $toOld;
                $splits[$id] = ['old' => $toOld, 'new' => $amount - $toOld];
            } else {
                if ($source && ! $isSpend) {
                    $fromOld = min($amount, $source['old'], max(0, $old));
                    $fromNew = min($amount - $fromOld, max(0, $new));
                    $fromOld += $amount - $fromOld - $fromNew;
                    $old -= $fromOld;
                    $new -= $fromNew;
                } else {
                    [$fromOld, $fromNew] = $this->take($amount, $old, $new);
                }
                $splits[$id] = ['old' => $fromOld, 'new' => $fromNew];
            }

            $remaining[$id] = $splits[$id];

            if ($isSpend && $points < 0) {
                if ($key !== null) {
                    $byKey[$key] = $id;
                }
                if ($activityId) {
                    $byKey['activity:'.$activityId] = $id;
                }
            }
            if ($activityId) {
                $lastByActivity[$activityId] = $id;
            }
        }

        $old = max(0, min($old, max(0, $wallet)));

        return [
            'old' => $old,
            'new' => $wallet - $old,
            'splits' => $trackSplits ? $splits : [],
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function take(int $amount, int &$old, int &$new): array
    {
        $fromOld = min($amount, max(0, $old));
        $fromNew = $amount - $fromOld;
        $old -= $fromOld;
        $new -= $fromNew;

        return [$fromOld, $fromNew];
    }

    private function linkKey(string $name, string $description): ?string
    {
        if (in_array($name, [PointsService::ACTIVITY_MARKETPLACE_REDEEM, PointsService::ACTIVITY_MARKETPLACE_REFUND], true)) {
            if (preg_match('/order #(\d+)/i', $description, $m)) {
                return 'order:'.$m[1];
            }
        }

        if (in_array($name, [PointsService::ACTIVITY_ADMIN_VOUCHER_CLAIM, PointsService::ACTIVITY_ADMIN_VOUCHER_VOID], true)) {
            if (preg_match('/voucher (\S+) - /i', $description, $m)) {
                return 'voucher:'.$m[1];
            }
        }

        if (preg_match('/Member Activity #(\d+)/i', $description, $m)) {
            return 'activity:'.$m[1];
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function activityNames(): array
    {
        return $this->activityNames ??= ActivityType::query()->pluck('name', 'id')->all();
    }

    private function normalize(CarbonInterface $time): string
    {
        return Carbon::instance($time)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
