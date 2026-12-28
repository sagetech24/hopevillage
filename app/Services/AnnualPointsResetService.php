<?php

namespace App\Services;

use App\Models\ActivityType;
use App\Models\PointSystemConfig;
use App\Models\PointWalletResetRun;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AnnualPointsResetService
{
    public const SETTING_ENABLED_KEY = 'annual_points_reset_enabled';

    public function __construct(
        private PointsService $pointsService,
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

    public function nextScheduledResetAt(?Carbon $now = null): Carbon
    {
        $tz = $this->timezone();
        $current = ($now ? $now->copy() : now())->timezone($tz);
        $nextYear = $current->year + 1;

        return Carbon::create($nextYear, 1, 1, 0, 0, 0, $tz);
    }

    public function resetDescription(int $resetYear): string
    {
        $previousYear = $resetYear - 1;

        return "Annual wallet points reset ({$previousYear} balance expired)";
    }

    /**
     * Preview affected members and points without mutating any data.
     *
     * @return array{
     *     status: string,
     *     reset_year: int,
     *     members_reset: int,
     *     total_points_expired: int,
     *     run_id: ?int,
     *     message: string
     * }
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
     * Execute (or dry-run) the annual spendable wallet reset for all members with total_points > 0.
     * Preserves `users.lifetime_points` and all historical records across all portals.
     *
     * @return array{
     *     status: string,
     *     reset_year: int,
     *     members_reset: int,
     *     total_points_expired: int,
     *     run_id: ?int,
     *     message: string
     * }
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

            return [
                'status' => 'disabled',
                'reset_year' => $resetYear,
                'members_reset' => 0,
                'total_points_expired' => 0,
                'run_id' => null,
                'message' => 'Annual wallet points reset is currently disabled in settings.',
            ];
        }

        $description = $this->resetDescription($resetYear);

        if ($dryRun) {
            return $this->buildDryRunSummary($resetYear, $description);
        }

        $acquired = $this->acquireRun($resetYear, $triggeredBy, $triggeredByUserId);

        if ($acquired['run'] === null) {
            return $acquired['result'];
        }

        /** @var PointWalletResetRun $run */
        $run = $acquired['run'];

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

            $chunkSize = max(1, (int) config('points.annual_reset_chunk_size', 500));

            DB::table('users')
                ->select(['id'])
                ->where('user_type', 'member')
                ->whereNull('deleted_at')
                ->where('total_points', '>', 0)
                ->orderBy('id')
                ->chunkById($chunkSize, function ($candidates) use ($run, $activityType, $config, $resetYear, $description): void {
                    $candidateIds = $candidates->pluck('id')->map(fn ($id) => (int) $id)->all();
                    if ($candidateIds === []) {
                        return;
                    }

                    $this->processChunk(
                        candidateIds: $candidateIds,
                        run: $run,
                        activityType: $activityType,
                        config: $config,
                        resetYear: $resetYear,
                        description: $description,
                    );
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
            ]);

            return [
                'status' => 'completed',
                'reset_year' => $resetYear,
                'members_reset' => (int) $run->members_reset_count,
                'total_points_expired' => (int) $run->total_points_expired,
                'run_id' => $run->id,
                'message' => sprintf(
                    'Reset %d member wallet(s) totaling %s expired point(s) for %d.',
                    $run->members_reset_count,
                    number_format((int) $run->total_points_expired),
                    $resetYear,
                ),
            ];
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

    /**
     * @return array{
     *     status: string,
     *     reset_year: int,
     *     members_reset: int,
     *     total_points_expired: int,
     *     run_id: ?int,
     *     message: string
     * }
     */
    private function buildDryRunSummary(int $resetYear, string $description): array
    {
        $existingRun = PointWalletResetRun::query()
            ->where('reset_year', $resetYear)
            ->first();

        if ($existingRun && $existingRun->status === PointWalletResetRun::STATUS_COMPLETED) {
            return [
                'status' => 'already_completed',
                'reset_year' => $resetYear,
                'members_reset' => (int) $existingRun->members_reset_count,
                'total_points_expired' => (int) $existingRun->total_points_expired,
                'run_id' => $existingRun->id,
                'message' => "Annual wallet points reset for {$resetYear} has already completed.",
            ];
        }

        $activityTypeId = ActivityType::query()
            ->where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET)
            ->value('id');

        $query = DB::table('users')
            ->where('user_type', 'member')
            ->whereNull('deleted_at')
            ->where('total_points', '>', 0);

        if ($activityTypeId) {
            $query->whereNotExists(function ($sub) use ($activityTypeId, $description) {
                $sub->select(DB::raw(1))
                    ->from('member_activities')
                    ->whereColumn('member_activities.user_id', 'users.id')
                    ->where('member_activities.activity_type_id', $activityTypeId)
                    ->where('member_activities.description', $description);
            });
        }

        $totals = $query
            ->selectRaw('COUNT(*) as members_count, COALESCE(SUM(total_points), 0) as points_total')
            ->first();

        $membersCount = (int) ($totals->members_count ?? 0);
        $pointsTotal = (int) ($totals->points_total ?? 0);

        return [
            'status' => 'dry_run',
            'reset_year' => $resetYear,
            'members_reset' => $membersCount,
            'total_points_expired' => $pointsTotal,
            'run_id' => $existingRun?->id,
            'message' => sprintf(
                '[Dry run] Would reset %d member wallet(s) totaling %s point(s) for %d.',
                $membersCount,
                number_format($pointsTotal),
                $resetYear,
            ),
        ];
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
                        return [
                            'run' => null,
                            'result' => [
                                'status' => 'already_completed',
                                'reset_year' => $resetYear,
                                'members_reset' => (int) $existing->members_reset_count,
                                'total_points_expired' => (int) $existing->total_points_expired,
                                'run_id' => $existing->id,
                                'message' => "Annual wallet points reset for {$resetYear} has already completed.",
                            ],
                        ];
                    }

                    if ($existing->status === PointWalletResetRun::STATUS_RUNNING) {
                        return [
                            'run' => null,
                            'result' => [
                                'status' => 'already_running',
                                'reset_year' => $resetYear,
                                'members_reset' => (int) $existing->members_reset_count,
                                'total_points_expired' => (int) $existing->total_points_expired,
                                'run_id' => $existing->id,
                                'message' => "Annual wallet points reset for {$resetYear} is already in progress.",
                            ],
                        ];
                    }

                    // Resume a previously failed run without losing accumulated progress.
                    $existing->update([
                        'status' => PointWalletResetRun::STATUS_RUNNING,
                        'triggered_by' => $triggeredBy,
                        'triggered_by_user_id' => $triggeredByUserId,
                        'started_at' => $existing->started_at ?? now(),
                        'error_message' => null,
                    ]);

                    return ['run' => $existing];
                }

                $run = PointWalletResetRun::query()->create([
                    'reset_year' => $resetYear,
                    'status' => PointWalletResetRun::STATUS_RUNNING,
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

            return [
                'run' => null,
                'result' => [
                    'status' => $existing?->status === PointWalletResetRun::STATUS_COMPLETED
                        ? 'already_completed'
                        : 'already_running',
                    'reset_year' => $resetYear,
                    'members_reset' => (int) ($existing?->members_reset_count ?? 0),
                    'total_points_expired' => (int) ($existing?->total_points_expired ?? 0),
                    'run_id' => $existing?->id,
                    'message' => "Annual wallet points reset for {$resetYear} is already claimed by another process.",
                ],
            ];
        }
    }

    /**
     * Lock a chunk of members, write bulk MemberActivity + PointLog rows, and zero their wallets.
     *
     * @param  list<int>  $candidateIds
     */
    private function processChunk(
        array $candidateIds,
        PointWalletResetRun $run,
        ActivityType $activityType,
        PointSystemConfig $config,
        int $resetYear,
        string $description,
    ): void {
        DB::transaction(function () use ($candidateIds, $run, $activityType, $config, $resetYear, $description): void {
            // Lock only the members in this chunk so concurrent midnight transactions serialize safely.
            $lockedMembers = DB::table('users')
                ->select(['id', 'total_points'])
                ->whereIn('id', $candidateIds)
                ->where('user_type', 'member')
                ->whereNull('deleted_at')
                ->where('total_points', '>', 0)
                ->lockForUpdate()
                ->get();

            if ($lockedMembers->isEmpty()) {
                return;
            }

            $lockedIds = $lockedMembers->pluck('id')->map(fn ($id) => (int) $id)->all();

            // Guard against double-resetting any member on crash-resume (even if they earned new points after crash).
            $alreadyResetUserIds = DB::table('member_activities')
                ->where('activity_type_id', $activityType->id)
                ->whereIn('user_id', $lockedIds)
                ->where('description', $description)
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->flip();

            $eligibleMembers = $lockedMembers->filter(
                fn (object $member) => ! $alreadyResetUserIds->has((int) $member->id)
            )->values();

            if ($eligibleMembers->isEmpty()) {
                return;
            }

            $now = now()->format('Y-m-d H:i:s');
            $eligibleIds = [];
            $activityRows = [];
            $chunkPointsExpired = 0;

            foreach ($eligibleMembers as $member) {
                $userId = (int) $member->id;
                $balance = (int) $member->total_points;
                if ($balance <= 0) {
                    continue;
                }

                $eligibleIds[] = $userId;
                $chunkPointsExpired += $balance;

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
                        'previous_balance' => $balance,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($eligibleIds === []) {
                return;
            }

            // 1. Bulk insert MemberActivity rows.
            DB::table('member_activities')->insert($activityRows);

            // 2. Fetch inserted MemberActivity IDs keyed by user_id (indexed on activity_type_id + user_id).
            $activityIdByUser = DB::table('member_activities')
                ->where('activity_type_id', $activityType->id)
                ->whereIn('user_id', $eligibleIds)
                ->where('description', $description)
                ->pluck('id', 'user_id');

            $pointLogRows = [];
            foreach ($eligibleMembers as $member) {
                $userId = (int) $member->id;
                $balance = (int) $member->total_points;
                if ($balance <= 0) {
                    continue;
                }

                $pointLogRows[] = [
                    'user_id' => $userId,
                    'member_activity_id' => isset($activityIdByUser[$userId]) ? (int) $activityIdByUser[$userId] : null,
                    'point_system_config_id' => $config->id,
                    'activity_type_id' => $activityType->id,
                    'location_id' => null,
                    'amenity_id' => null,
                    'points' => -$balance,
                    'description' => $description,
                    'awarded_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // 3. Bulk insert PointLog rows (bypasses Eloquent per-row hook; lifetime_points stays untouched).
            DB::table('point_logs')->insert($pointLogRows);

            // 4. Bulk zero out total_points for locked eligible members.
            DB::table('users')
                ->whereIn('id', $eligibleIds)
                ->update([
                    'total_points' => 0,
                    'updated_at' => $now,
                ]);

            // 5. Increment run progress counters atomically within the chunk transaction.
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
