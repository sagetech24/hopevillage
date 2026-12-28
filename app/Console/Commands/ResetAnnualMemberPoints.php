<?php

namespace App\Console\Commands;

use App\Models\PointWalletResetRun;
use App\Services\AnnualPointsResetService;
use Illuminate\Console\Command;

class ResetAnnualMemberPoints extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'points:annual-reset
                            {--year= : Target reset year (defaults to current year in reset timezone)}
                            {--dry-run : Preview affected members and points without modifying data}
                            {--force : Bypass the annual_points_reset_enabled setting check}
                            {--scheduled : Mark run as triggered by the scheduler}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reset all members spendable wallet points (total_points) to zero for the new year while preserving lifetime_points and all historical records';

    public function handle(AnnualPointsResetService $resetService): int
    {
        $yearOption = $this->option('year');
        $resetYear = $yearOption !== null && $yearOption !== ''
            ? (int) $yearOption
            : (int) now($resetService->timezone())->year;

        if ($resetYear < 2020 || $resetYear > 2100) {
            $this->error("Invalid --year value '{$yearOption}'. Expected a 4-digit year between 2020 and 2100.");

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $triggeredBy = $this->option('scheduled')
            ? PointWalletResetRun::TRIGGER_SCHEDULE
            : PointWalletResetRun::TRIGGER_MANUAL;

        $startedAt = microtime(true);

        $result = $resetService->run(
            resetYear: $resetYear,
            triggeredBy: $triggeredBy,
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
}
