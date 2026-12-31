<?php

namespace App\Services;

use App\Models\ActivityType;
use App\Models\PointSystemConfig;
use App\Models\PointWalletResetExtension;
use App\Models\PointWalletResetRun;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AnnualPointsResetService
{
    public const SETTING_ENABLED_KEY = 'annual_points_reset_enabled';

    /** @var array<int, ?PointWalletResetExtension> */
    private array $extensions = [];

    public function __construct(
        private PointsService $pointsService,
        private PointsExpiryLedger $ledger,
    ) {}

    public function isEnabled(): bool
    {
        return filter_var(
            Setting::get(self::SETTING_ENABLED_KEY, true),
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    public function timezone(): string
    {
        return (string) config('points.annual_reset_timezone', 'Asia/Singapore');
    }

    public function firstYear(): int
    {
        return (int) config('points.annual_reset_first_year', 2027);
    }

    public function extensionFor(int $resetYear): ?PointWalletResetExtension
    {
        if (! array_key_exists($resetYear, $this->extensions)) {
            $this->extensions[$resetYear] = PointWalletResetExtension::query()
                ->where('reset_year', $resetYear)
                ->first();
        }

        return $this->extensions[$resetYear];
    }

    /**
     * January 1 of the reset year: the boundary between expiring and kept points.
     */
    public function cutoffAt(int $resetYear): Carbon
    {
        return Carbon::create($resetYear, 1, 1, 0, 0, 0, $this->timezone());
    }

    public function effectiveResetAt(int $resetYear): Carbon
    {
        return $this->extensionFor($resetYear)?->resetAt() ?? $this->cutoffAt($resetYear);
    }

    /**
     * The reset that is currently pending or next in line.
     */
    public function pendingResetYear(?Carbon $now = null): int
    {
        $current = $this->inTimezone($now);
        $year = max($this->firstYear(), (int) $current->year);

        if ($this->isCompleted($year)) {
            return $year + 1;
        }

        return $year;
    }

    /**
     * Year an admin can still extend: the pending one, or next year once it is overdue or started.
     */
    public function extendableResetYear(?Carbon $now = null): int
    {
        $year = $this->pendingResetYear($now);

        return $this->isStarted($year) || $this->isOverdue($year, $now) ? $year + 1 : $year;
    }

    public function nextScheduledResetAt(?Carbon $now = null): Carbon
    {
        return $this->effectiveResetAt($this->pendingResetYear($now));
    }

    public function dueResetYear(?Carbon $now = null): ?int
    {
        $current = $this->inTimezone($now);
        $year = (int) $current->year;

        if ($year < $this->firstYear() || $this->isCompleted($year)) {
            return null;
        }

        $effective = $this->effectiveResetAt($year);
        if ($current->lt($effective) || $current->gte($this->catchUpEndsAt($year))) {
            return null;
        }

        return $year;
    }

    public function isOverdue(int $resetYear, ?Carbon $now = null): bool
    {
        return $resetYear >= $this->firstYear()
            && ! $this->isCompleted($resetYear)
            && $this->inTimezone($now)->gte($this->catchUpEndsAt($resetYear));
    }

    private function catchUpEndsAt(int $resetYear): Carbon
    {
        $days = max(1, (int) config('points.annual_reset_catch_up_days', 3));

        return $this->effectiveResetAt($resetYear)->addDays($days);
    }

    public function isStarted(int $resetYear): bool
    {
        return PointWalletResetRun::query()->where('reset_year', $resetYear)->exists();
    }

    private function isCompleted(int $resetYear): bool
    {
        return PointWalletResetRun::query()
            ->where('reset_year', $resetYear)
            ->where('status', PointWalletResetRun::STATUS_COMPLETED)
            ->exists();
    }

    public function assertExtensionCanBeSaved(int $resetYear, string $lastUsableDay, string $reason): void
    {
        $tz = $this->timezone();
        $day = Carbon::createFromFormat('!Y-m-d', $lastUsableDay, $tz);
        if (! $day || $day->format('Y-m-d') !== $lastUsableDay) {
            throw new InvalidArgumentException('Enter a valid date.');
        }

        $earliest = $this->cutoffAt($resetYear);
        $latest = Carbon::create($resetYear, 12, 30, 0, 0, 0, $tz);
        if ($day->lt($earliest) || $day->gt($latest)) {
            throw new InvalidArgumentException("Choose a date from {$earliest->format('M j, Y')} to {$latest->format('M j, Y')}.");
        }

        if ($day->lt($this->inTimezone()->startOfDay())) {
            throw new InvalidArgumentException('The extension date cannot be in the past.');
        }

        if (trim($reason) === '') {
            throw new InvalidArgumentException('Enter a reason for the extension.');
        }

        if ($this->isStarted($resetYear)) {
            throw new InvalidArgumentException("The {$resetYear} reset has already started and cannot be extended.");
        }
    }

    public function saveExtension(int $resetYear, string $lastUsableDay, string $reason, User $admin): PointWalletResetExtension
    {
        $this->assertExtensionCanBeSaved($resetYear, $lastUsableDay, $reason);
        $reason = trim($reason);

        $extension = DB::transaction(function () use ($resetYear, $lastUsableDay, $reason, $admin) {
            if (PointWalletResetRun::query()->where('reset_year', $resetYear)->lockForUpdate()->exists()) {
                throw new InvalidArgumentException("The {$resetYear} reset has already started and cannot be extended.");
            }

            $extension = PointWalletResetExtension::query()->where('reset_year', $resetYear)->lockForUpdate()->first()
                ?? new PointWalletResetExtension(['reset_year' => $resetYear, 'created_by' => $admin->id]);

            $extension->fill([
                'extended_until' => $lastUsableDay,
                'reason' => $reason,
                'updated_by' => $admin->id,
            ])->save();

            return $extension;
        });

        unset($this->extensions[$resetYear]);

        Log::info('Annual reset extension saved.', [
            'reset_year' => $resetYear,
            'extended_until' => $lastUsableDay,
            'reason' => $reason,
            'admin_id' => $admin->id,
        ]);

        return $extension;
    }

    public function removeExtension(int $resetYear, User $admin): void
    {
        DB::transaction(function () use ($resetYear) {
            if (PointWalletResetRun::query()->where('reset_year', $resetYear)->lockForUpdate()->exists()) {
                throw new InvalidArgumentException("The {$resetYear} reset has already started.");
            }

            if ($this->inTimezone()->gte($this->cutoffAt($resetYear))) {
                throw new InvalidArgumentException('The original reset date has passed. Change the extension date instead.');
            }

            PointWalletResetExtension::query()->where('reset_year', $resetYear)->delete();
        });

        unset($this->extensions[$resetYear]);

        Log::info('Annual reset extension removed.', ['reset_year' => $resetYear, 'admin_id' => $admin->id]);
    }

    /**
     * Expiring prior-year points for a member during an active extension.
     *
     * @return array{points: int, last_usable_day: Carbon, reset_year: int}|null
     */
    public function expiringPointsFor(User $member): ?array
    {
        if (! $member->isMember() || (int) $member->total_points <= 0) {
            return null;
        }

        $now = $this->inTimezone();
        $year = (int) $now->year;
        if ($year < $this->firstYear()) {
            return null;
        }

        $extension = $this->extensionFor($year);
        if (! $extension || ! $this->isEnabled() || $this->isCompleted($year)) {
            return null;
        }

        if ($this->isOverdue($year, $now)) {
            return null;
        }

        $points = $this->cachedExpiringPoints($member, $year);
        if ($points <= 0) {
            return null;
        }

        return [
            'points' => $points,
            'last_usable_day' => Carbon::parse($extension->extended_until->toDateString(), $this->timezone()),
            'reset_year' => $year,
        ];
    }

    /**
     * Reminder shown before a reset and throughout an extension.
     *
     * @return array{points: int, reset_at: Carbon, extended: bool}|null
     */
    public function reminderFor(User $member): ?array
    {
        if (! $member->isMember() || (int) $member->total_points <= 0) {
            return null;
        }

        $now = $this->inTimezone();
        $year = max($this->firstYear(), (int) $now->year);
        if ($year === (int) $now->year && ! ($this->extensionFor($year) && $now->lt($this->effectiveResetAt($year)) && ! $this->isCompleted($year))) {
            $year++;
        }

        $cutoff = $this->cutoffAt($year);
        $resetAt = $this->effectiveResetAt($year);
        $extended = $this->extensionFor($year) !== null;

        $windowStart = $cutoff->copy()->subDays(31);
        if ($now->lt($windowStart) || $now->gte($resetAt) || ! $this->isEnabled()) {
            return null;
        }

        $points = $now->gte($cutoff) ? $this->cachedExpiringPoints($member, $year) : (int) $member->total_points;
        if ($points <= 0) {
            return null;
        }

        return ['points' => $points, 'reset_at' => $resetAt, 'extended' => $extended];
    }

    private function cachedExpiringPoints(User $member, int $year): int
    {
        $lastLogId = (int) DB::table('point_logs')->where('user_id', $member->id)->max('id');
        $wallet = (int) $member->total_points;
        $key = "points-expiry:{$year}:{$member->id}:{$wallet}:{$lastLogId}";

        return (int) Cache::remember($key, now()->addHours(6), fn () => $this->ledger
            ->expiringBalances([(int) $member->id => $wallet], $this->cutoffAt($year))[(int) $member->id]);
    }

    public function resetDescription(int $resetYear, bool $extended = false): string
    {
        $previousYear = $resetYear - 1;

        return $extended
            ? "Annual wallet points reset (unused {$previousYear} points expired)"
            : "Annual wallet points reset ({$previousYear} balance expired)";
    }

    private function inTimezone(?Carbon $now = null): Carbon
    {
        return ($now ? $now->copy() : now())->setTimezone($this->timezone());
    }

    private function toStorage(Carbon $time): Carbon
    {
        return $time->copy()->setTimezone(config('app.timezone'));
    }

    /**
     * Preview affected members and points without mutating any data.
     *
     * @return array{status: string, reset_year: int, members_reset: int, total_points_expired: int, run_id: ?int, message: string}
     */
    public function preview(int $resetYear): array
    {
        return $this->run(
            resetYear: $resetYear,
            triggeredBy: PointWalletResetRun::TRIGGER_MANUAL,
            triggeredByUserId: null,
            dryRun: true,
            force: true,
        );
    }

    /**
     * Execute (or dry-run) the annual wallet reset. Only points from before the
     * reset year's January 1 cutoff expire; lifetime_points and history are preserved.
     *
     * @return array{status: string, reset_year: int, members_reset: int, total_points_expired: int, run_id: ?int, message: string}
     */
    public function run(
        int $resetYear,
        string $triggeredBy = PointWalletResetRun::TRIGGER_SCHEDULE,
        ?int $triggeredByUserId = null,
        bool $dryRun = false,
        bool $force = false,
    ): array {
        if (! $dryRun && ! $force && ! $this->isEnabled()) {
            Log::info('Annual wallet points reset skipped because setting is disabled.', [
                'reset_year' => $resetYear,
                'triggered_by' => $triggeredBy,
            ]);

            return $this->result('disabled', $resetYear, 0, 0, null, 'Annual wallet points reset is currently disabled in settings.');
        }

        if ($dryRun) {
            return $this->buildDryRunSummary($resetYear);
        }

        $acquired = $this->acquireRun($resetYear, $triggeredBy, $triggeredByUserId);

        if ($acquired['run'] === null) {
            return $acquired['result'];
        }

        /** @var PointWalletResetRun $run */
        $run = $acquired['run'];
        $description = $this->resetDescription($resetYear, (bool) $run->is_extended);

        try {
            $activityType = $this->pointsService->activityTypeForPointMovement(
                PointsService::ACTIVITY_ANNUAL_POINTS_RESET,
            );

            $config = PointSystemConfig::query()->firstOrCreate(
                [
                    'activity_type_id' => $activityType->id,
                    'location_id' => null,
                    'amenity_id' => null,
                ],
                [
                    'points' => 0,
                    'description' => 'Annual wallet points reset',
                    'is_active' => true,
                ],
            );

            $this->membersWithBalance()
                ->select(['id'])
                ->chunkById($this->chunkSize(), function ($candidates) use ($run, $activityType, $config, $description): void {
                    $candidateIds = $candidates->pluck('id')->map(fn ($id) => (int) $id)->all();
                    $this->processChunk($candidateIds, $run, $activityType, $config, $description);
                }, 'id');

            $run->refresh();
            $run->update([
                'status' => PointWalletResetRun::STATUS_COMPLETED,
                'completed_at' => now(),
                'error_message' => null,
            ]);

            Log::info('Annual wallet points reset completed.', [
                'reset_year' => $resetYear,
                'run_id' => $run->id,
                'triggered_by' => $triggeredBy,
                'triggered_by_user_id' => $triggeredByUserId,
                'members_reset_count' => $run->members_reset_count,
                'total_points_expired' => $run->total_points_expired,
                'is_extended' => $run->is_extended,
            ]);

            return $this->result(
                'completed',
                $resetYear,
                (int) $run->members_reset_count,
                (int) $run->total_points_expired,
                $run->id,
                sprintf(
                    'Reset %d member wallet(s) totaling %s expired point(s) for %d.',
                    $run->members_reset_count,
                    number_format((int) $run->total_points_expired),
                    $resetYear,
                ),
            );
        } catch (\Throwable $e) {
            $run->refresh();
            $run->update([
                'status' => PointWalletResetRun::STATUS_FAILED,
                'error_message' => Str::limit($e->getMessage(), 2000),
            ]);

            Log::error('Annual wallet points reset failed.', [
                'reset_year' => $resetYear,
                'run_id' => $run->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    private function result(string $status, int $year, int $members, int $expired, ?int $runId, string $message): array
    {
        return [
            'status' => $status,
            'reset_year' => $year,
            'members_reset' => $members,
            'total_points_expired' => $expired,
            'run_id' => $runId,
            'message' => $message,
        ];
    }

    private function chunkSize(): int
    {
        return max(1, (int) config('points.annual_reset_chunk_size', 500));
    }

    private function membersWithBalance(): \Illuminate\Database\Query\Builder
    {
        return DB::table('users')
            ->where('user_type', 'member')
            ->whereNull('deleted_at')
            ->where('total_points', '>', 0);
    }

    private function buildDryRunSummary(int $resetYear): array
    {
        $existingRun = PointWalletResetRun::query()
            ->where('reset_year', $resetYear)
            ->first();

        if ($existingRun && $existingRun->status === PointWalletResetRun::STATUS_COMPLETED) {
            return $this->result(
                'already_completed',
                $resetYear,
                (int) $existingRun->members_reset_count,
                (int) $existingRun->total_points_expired,
                $existingRun->id,
                "Annual wallet points reset for {$resetYear} has already completed.",
            );
        }

        $activityTypeId = ActivityType::query()
            ->where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET)
            ->value('id');
        $cutoff = $existingRun?->cutoff() ?? $this->cutoffAt($resetYear);

        $membersCount = 0;
        $pointsTotal = 0;
        $pointsKept = 0;

        $this->membersWithBalance()
            ->select(['id', 'total_points'])
            ->chunkById($this->chunkSize(), function ($members) use ($cutoff, $activityTypeId, $resetYear, &$membersCount, &$pointsTotal, &$pointsKept): void {
                $wallets = $members->pluck('total_points', 'id')->map(fn ($v) => (int) $v)->all();
                if ($activityTypeId) {
                    $wallets = array_diff_key($wallets, $this->alreadyResetUserIds((int) $activityTypeId, array_keys($wallets), $resetYear));
                }

                foreach ($this->ledger->expiringBalances($wallets, $cutoff) as $userId => $expiring) {
                    if ($expiring > 0) {
                        $membersCount++;
                        $pointsTotal += $expiring;
                    }
                    $pointsKept += $wallets[$userId] - $expiring;
                }
            }, 'id');

        $summary = $this->result(
            'dry_run',
            $resetYear,
            $membersCount,
            $pointsTotal,
            $existingRun?->id,
            sprintf(
                '[Dry run] Would reset %d member wallet(s) totaling %s point(s) for %d. %s point(s) earned in %d would be kept.',
                $membersCount,
                number_format($pointsTotal),
                $resetYear,
                number_format($pointsKept),
                $resetYear,
            ),
        );
        $summary['total_points_kept'] = $pointsKept;

        return $summary;
    }

    /**
     * Atomically claim or resume the run row for the given reset year.
     *
     * @return array{run: ?PointWalletResetRun, result?: array<string, mixed>}
     */
    private function acquireRun(
        int $resetYear,
        string $triggeredBy,
        ?int $triggeredByUserId,
    ): array {
        try {
            return DB::transaction(function () use ($resetYear, $triggeredBy, $triggeredByUserId): array {
                $existing = PointWalletResetRun::query()
                    ->where('reset_year', $resetYear)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    if ($existing->status === PointWalletResetRun::STATUS_COMPLETED) {
                        return ['run' => null, 'result' => $this->result(
                            'already_completed', $resetYear, (int) $existing->members_reset_count, (int) $existing->total_points_expired, $existing->id,
                            "Annual wallet points reset for {$resetYear} has already completed.",
                        )];
                    }

                    if ($existing->status === PointWalletResetRun::STATUS_RUNNING) {
                        return ['run' => null, 'result' => $this->result(
                            'already_running', $resetYear, (int) $existing->members_reset_count, (int) $existing->total_points_expired, $existing->id,
                            "Annual wallet points reset for {$resetYear} is already in progress.",
                        )];
                    }

                    // Resume a previously failed run without losing accumulated progress.
                    $existing->update([
                        'status' => PointWalletResetRun::STATUS_RUNNING,
                        'triggered_by' => $triggeredBy,
                        'triggered_by_user_id' => $triggeredByUserId,
                        'started_at' => $existing->started_at ?? now(),
                        'cutoff_at' => $existing->cutoff_at ?? $this->toStorage($this->cutoffAt($resetYear)),
                        'error_message' => null,
                    ]);

                    return ['run' => $existing];
                }

                $extension = PointWalletResetExtension::query()->where('reset_year', $resetYear)->lockForUpdate()->first();
                $cutoff = $this->cutoffAt($resetYear);

                $run = PointWalletResetRun::query()->create([
                    'reset_year' => $resetYear,
                    'status' => PointWalletResetRun::STATUS_RUNNING,
                    'cutoff_at' => $this->toStorage($cutoff),
                    'scheduled_at' => $this->toStorage($extension?->resetAt() ?? $cutoff),
                    'is_extended' => $extension !== null,
                    'triggered_by' => $triggeredBy,
                    'triggered_by_user_id' => $triggeredByUserId,
                    'members_reset_count' => 0,
                    'total_points_expired' => 0,
                    'started_at' => now(),
                ]);

                return ['run' => $run];
            });
        } catch (QueryException $e) {
            // Concurrent process won the unique(reset_year) insert race.
            $existing = PointWalletResetRun::query()
                ->where('reset_year', $resetYear)
                ->first();

            if (! $existing) {
                throw $e;
            }

            return ['run' => null, 'result' => $this->result(
                $existing->status === PointWalletResetRun::STATUS_COMPLETED ? 'already_completed' : 'already_running',
                $resetYear,
                (int) $existing->members_reset_count,
                (int) $existing->total_points_expired,
                $existing->id,
                "Annual wallet points reset for {$resetYear} is already claimed by another process.",
            )];
        }
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    private function alreadyResetUserIds(int $activityTypeId, array $userIds, int $resetYear): array
    {
        if ($userIds === []) {
            return [];
        }

        return DB::table('member_activities')
            ->where('activity_type_id', $activityTypeId)
            ->whereIn('user_id', $userIds)
            ->where('metadata->reset_year', $resetYear)
            ->pluck('user_id')
            ->mapWithKeys(fn ($id) => [(int) $id => 1])
            ->all();
    }

    /**
     * Lock a chunk of members, write bulk MemberActivity + PointLog rows, and remove expiring points.
     *
     * @param  list<int>  $candidateIds
     */
    private function processChunk(
        array $candidateIds,
        PointWalletResetRun $run,
        ActivityType $activityType,
        PointSystemConfig $config,
        string $description,
    ): void {
        DB::transaction(function () use ($candidateIds, $run, $activityType, $config, $description): void {
            $wallets = $this->membersWithBalance()
                ->whereIn('id', $candidateIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('total_points', 'id')
                ->map(fn ($v) => (int) $v)
                ->all();

            $resetYear = (int) $run->reset_year;
            // Never apply the same year's reset twice to one member on resume.
            $wallets = array_diff_key($wallets, $this->alreadyResetUserIds($activityType->id, array_keys($wallets), $resetYear));

            $expiring = array_filter(
                $this->ledger->expiringBalances($wallets, $run->cutoff()),
                fn (int $points) => $points > 0,
            );

            if ($expiring === []) {
                return;
            }

            $now = now()->format('Y-m-d H:i:s');
            $eligibleIds = array_keys($expiring);
            $chunkPointsExpired = array_sum($expiring);

            $activityRows = [];
            foreach ($expiring as $userId => $points) {
                $activityRows[] = [
                    'user_id' => $userId,
                    'activity_type_id' => $activityType->id,
                    'location_id' => null,
                    'amenity_id' => null,
                    'event_id' => null,
                    'activity_time' => $now,
                    'description' => $description,
                    'metadata' => json_encode([
                        'reset_year' => $resetYear,
                        'reset_run_id' => $run->id,
                        'previous_balance' => $wallets[$userId],
                        'expired_points' => $points,
                        'carried_over_points' => $wallets[$userId] - $points,
                        'is_extended' => (bool) $run->is_extended,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('member_activities')->insert($activityRows);

            $activityIdByUser = DB::table('member_activities')
                ->where('activity_type_id', $activityType->id)
                ->whereIn('user_id', $eligibleIds)
                ->where('metadata->reset_run_id', $run->id)
                ->pluck('id', 'user_id');

            $pointLogRows = [];
            $cases = '';
            foreach ($expiring as $userId => $points) {
                $pointLogRows[] = [
                    'user_id' => $userId,
                    'member_activity_id' => isset($activityIdByUser[$userId]) ? (int) $activityIdByUser[$userId] : null,
                    'point_system_config_id' => $config->id,
                    'activity_type_id' => $activityType->id,
                    'location_id' => null,
                    'amenity_id' => null,
                    'points' => -$points,
                    'description' => $description,
                    'awarded_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $cases .= sprintf(' WHEN %d THEN %d', $userId, $points);
            }

            // Bulk insert bypasses the Eloquent hook, so lifetime_points stays untouched.
            DB::table('point_logs')->insert($pointLogRows);

            DB::table('users')
                ->whereIn('id', $eligibleIds)
                ->update([
                    'total_points' => DB::raw("total_points - (CASE id{$cases} ELSE 0 END)"),
                    'updated_at' => $now,
                ]);

            DB::table('point_wallet_reset_runs')
                ->where('id', $run->id)
                ->update([
                    'members_reset_count' => DB::raw('members_reset_count + '.count($eligibleIds)),
                    'total_points_expired' => DB::raw('total_points_expired + '.$chunkPointsExpired),
                    'updated_at' => $now,
                ]);
        });
    }
}
