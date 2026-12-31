<?php

namespace App\Console\Commands;

use App\Models\PointWalletResetRun;
use App\Services\AnnualPointsResetService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ResetAnnualMemberPoints extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'points:annual-reset
                            {--year= : Target reset year (defaults to the next pending reset year)}
                            {--dry-run : Preview affected members and points without modifying data}
                            {--force : Run even if the reset is disabled or not yet due}
                            {--scheduled : Mark run as triggered by the scheduler}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Expire members previous-year wallet points while preserving lifetime_points and all historical records';

    public function handle(AnnualPointsResetService $resetService): int
    {
        $yearOption = $this->option('year');
        $hasYear = $yearOption !== null && $yearOption !== '';
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $scheduled = (bool) $this->option('scheduled');

        if ($scheduled && ! $hasYear) {
            $resetYear = $resetService->dueResetYear();
            if ($resetYear === null) {
                $this->warnIfJustOverdue($resetService);
                $this->line('No annual wallet points reset is due.');

                return self::SUCCESS;
            }
        } else {
            $resetYear = $hasYear ? (int) $yearOption : $resetService->pendingResetYear();
        }

        if ($resetYear < 2020 || $resetYear > 2100) {
            $this->error("Invalid --year value '{$yearOption}'. Expected a 4-digit year between 2020 and 2100.");

            return self::INVALID;
        }

        $effective = $resetService->effectiveResetAt($resetYear);
        if (! $dryRun && ! $force && now()->lt($effective)) {
            $this->error("The {$resetYear} reset is scheduled for {$effective->format('M j, Y g:i A')} ({$resetService->timezone()}). Use --force to run it early.");

            return self::FAILURE;
        }

        $startedAt = microtime(true);

        $result = $resetService->run(
            resetYear: $resetYear,
            triggeredBy: $scheduled ? PointWalletResetRun::TRIGGER_SCHEDULE : PointWalletResetRun::TRIGGER_MANUAL,
            triggeredByUserId: null,
            dryRun: $dryRun,
            force: $force,
        );

        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        match ($result['status']) {
            'completed' => $this->info("{$result['message']} ({$elapsedMs} ms)"),
            'dry_run' => $this->line("{$result['message']} ({$elapsedMs} ms)"),
            'already_completed', 'already_running', 'disabled' => $this->comment($result['message']),
            default => $this->line($result['message']),
        };

        return self::SUCCESS;
    }

    private function warnIfJustOverdue(AnnualPointsResetService $resetService): void
    {
        $year = $resetService->pendingResetYear();
        if (! $resetService->isEnabled() || ! $resetService->isOverdue($year)) {
            return;
        }

        $overdueSince = $resetService->effectiveResetAt($year)
            ->addDays(max(1, (int) config('points.annual_reset_catch_up_days', 3)));

        if (now()->lt($overdueSince->copy()->addDay())) {
            Log::warning('Annual wallet points reset was missed and needs a manual run.', ['reset_year' => $year]);
        }
    }
}
