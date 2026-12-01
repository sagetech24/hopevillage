<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Activity types that represent wallet spend/refunds (see PointsService::REDEMPTION_ACTIVITY_TYPES).
     * Duplicated here so the migration keeps working if the constant ever changes.
     *
     * @var list<string>
     */
    private array $redemptionActivityTypes = [
        'member_claim_admin_voucher',
        'marketplace_redeem',
        'marketplace_refund',
        'admin_void_admin_voucher',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('users', 'lifetime_points')) {
            Schema::table('users', function (Blueprint $table) {
                $table->integer('lifetime_points')->default(0)->after('total_points');
                $table->index('lifetime_points');
            });
        }

        // Start from the current wallet balance...
        DB::table('users')->update([
            'lifetime_points' => DB::raw('COALESCE(total_points, 0)'),
        ]);

        // ...then add back what each member has net-spent on redemptions.
        $netByUser = DB::table('point_logs')
            ->join('activity_types', 'activity_types.id', '=', 'point_logs.activity_type_id')
            ->whereIn('activity_types.name', $this->redemptionActivityTypes)
            ->groupBy('point_logs.user_id')
            ->selectRaw('point_logs.user_id as user_id, SUM(point_logs.points) as net_points')
            ->havingRaw('SUM(point_logs.points) < 0')
            ->get();

        foreach ($netByUser as $row) {
            DB::table('users')
                ->where('id', $row->user_id)
                ->update([
                    'lifetime_points' => DB::raw('COALESCE(total_points, 0) + '.(int) abs((int) $row->net_points)),
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'lifetime_points')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['lifetime_points']);
                $table->dropColumn('lifetime_points');
            });
        }
    }
};
