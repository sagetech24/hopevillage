<?php

namespace Tests\Feature;

use App\Livewire\Admin\DashboardStats;
use App\Livewire\Admin\TopMembers;
use App\Livewire\Members\SetActivityVoidButton;
use App\Livewire\PointSystem\Index as PointSystemIndex;
use App\Models\ActivityType;
use App\Models\AdminVoucher;
use App\Models\Location;
use App\Models\MarketplaceItem;
use App\Models\MarketplaceOrder;
use App\Models\MemberActivity;
use App\Models\PointLog;
use App\Models\PointWalletResetRun;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminVoucherVoidService;
use App\Services\AnnualPointsResetService;
use App\Services\MemberRankingService;
use App\Services\PointsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AnnualPointsResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 28, 10, 0, 0));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_annual_reset_zeroes_only_positive_member_wallets_and_preserves_history_and_ranking(): void
    {
        $location = Location::query()->create([
            'name' => 'Hope Hub',
            'location_code' => 'LOC-RESET-1',
            'is_active' => true,
        ]);

        $alice = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Alice',
            'qr_code' => 'alice-qr',
            'total_points' => 0,
            'created_at' => now()->subDays(10),
        ]);

        $bob = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Bob',
            'qr_code' => 'bob-qr',
            'total_points' => 0,
            'created_at' => now()->subDays(5),
        ]);

        $zeroMember = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Zero Member',
            'qr_code' => 'zero-qr',
            'total_points' => 0,
            'created_at' => now()->subDays(2),
        ]);

        $admin = User::factory()->create([
            'user_type' => 'admin',
            'total_points' => 999,
        ]);

        $merchantUser = User::factory()->create([
            'user_type' => 'merchant_user',
            'total_points' => 888,
        ]);

        // Alice earns 300 and spends 100 (wallet = 200, lifetime = 300).
        $this->earn($alice, 300, $location->id);
        app(PointsService::class)->deductWithinTransaction(
            $alice->fresh(),
            100,
            PointsService::ACTIVITY_MARKETPLACE_REDEEM,
            'Prior marketplace purchase',
        );

        // Bob earns 150 (wallet = 150, lifetime = 150).
        $this->earn($bob, 150, $location->id);

        $priorAliceLogs = PointLog::query()->where('user_id', $alice->id)->count();
        $priorBobLogs = PointLog::query()->where('user_id', $bob->id)->count();

        $ranking = app(MemberRankingService::class);
        $this->assertSame(1, $ranking->rankFor($alice->fresh()));
        $this->assertSame(2, $ranking->rankFor($bob->fresh()));

        // Execute reset for 2027 via Artisan command.
        $this->artisan('points:annual-reset', ['--year' => 2027, '--force' => true])
            ->assertExitCode(0);

        $alice->refresh();
        $bob->refresh();
        $zeroMember->refresh();
        $admin->refresh();
        $merchantUser->refresh();

        // Spendable wallets reset to 0 for positive members only.
        $this->assertSame(0, (int) $alice->total_points);
        $this->assertSame(0, (int) $bob->total_points);
        $this->assertSame(0, (int) $zeroMember->total_points);

        // Non-members untouched.
        $this->assertSame(999, (int) $admin->total_points);
        $this->assertSame(888, (int) $merchantUser->total_points);

        // Lifetime points and rankings remain intact.
        $this->assertSame(300, (int) $alice->lifetime_points);
        $this->assertSame(150, (int) $bob->lifetime_points);
        $this->assertSame(1, $ranking->rankFor($alice));
        $this->assertSame(2, $ranking->rankFor($bob));

        // All historical logs preserved + exactly 1 reset log & activity appended per reset member.
        $this->assertSame($priorAliceLogs + 1, PointLog::query()->where('user_id', $alice->id)->count());
        $this->assertSame($priorBobLogs + 1, PointLog::query()->where('user_id', $bob->id)->count());
        $this->assertSame(0, PointLog::query()->where('user_id', $zeroMember->id)->count());
        $this->assertSame(0, MemberActivity::query()->where('user_id', $zeroMember->id)->count());

        $resetType = ActivityType::query()->where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET)->first();
        $this->assertNotNull($resetType);

        $aliceResetActivity = MemberActivity::query()
            ->where('user_id', $alice->id)
            ->where('activity_type_id', $resetType->id)
            ->first();
        $this->assertNotNull($aliceResetActivity);
        $this->assertSame(2027, $aliceResetActivity->metadata['reset_year'] ?? null);
        $this->assertSame(200, $aliceResetActivity->metadata['previous_balance'] ?? null);

        $aliceResetLog = PointLog::query()
            ->where('user_id', $alice->id)
            ->where('activity_type_id', $resetType->id)
            ->first();
        $this->assertNotNull($aliceResetLog);
        $this->assertSame(-200, (int) $aliceResetLog->points);
        $this->assertSame($aliceResetActivity->id, $aliceResetLog->member_activity_id);

        // Run audit row recorded accurately.
        $run = PointWalletResetRun::query()->where('reset_year', 2027)->first();
        $this->assertNotNull($run);
        $this->assertSame(PointWalletResetRun::STATUS_COMPLETED, $run->status);
        $this->assertSame(2, $run->members_reset_count);
        $this->assertSame(350, $run->total_points_expired);
        $this->assertNotNull($run->completed_at);
    }

    public function test_eloquent_annual_reset_point_log_does_not_decrease_lifetime_points(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 120,
        ]);

        $resetType = app(PointsService::class)->activityTypeForPointMovement(
            PointsService::ACTIVITY_ANNUAL_POINTS_RESET,
        );

        PointLog::query()->create([
            'user_id' => $member->id,
            'activity_type_id' => $resetType->id,
            'points' => -120,
            'description' => 'Direct Eloquent reset log test',
            'awarded_at' => now(),
        ]);

        $this->assertSame(120, (int) $member->fresh()->lifetime_points);
    }

    public function test_dry_run_mutates_nothing_and_repeated_runs_are_idempotent(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 75,
        ]);

        $service = app(AnnualPointsResetService::class);
        $dryRun = $service->run(resetYear: 2027, dryRun: true);

        $this->assertSame('dry_run', $dryRun['status']);
        $this->assertSame(1, $dryRun['members_reset']);
        $this->assertSame(75, $dryRun['total_points_expired']);
        $this->assertSame(75, (int) $member->fresh()->total_points);
        $this->assertSame(0, PointWalletResetRun::query()->count());

        // First real run resets the wallet.
        $first = $service->run(resetYear: 2027);
        $this->assertSame('completed', $first['status']);
        $this->assertSame(0, (int) $member->fresh()->total_points);

        // Member earns new points in 2027.
        $this->earn($member->fresh(), 40);
        $this->assertSame(40, (int) $member->fresh()->total_points);

        // Second run for 2027 is an idempotent no-op and does NOT wipe new 2027 points.
        $second = $service->run(resetYear: 2027);
        $this->assertSame('already_completed', $second['status']);
        $this->assertSame(40, (int) $member->fresh()->total_points);
        $this->assertSame(
            1,
            PointLog::query()
                ->where('user_id', $member->id)
                ->whereHas('activityType', fn ($q) => $q->where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET))
                ->count()
        );
    }

    public function test_disabled_setting_skips_reset_unless_forced(): void
    {
        Setting::set(AnnualPointsResetService::SETTING_ENABLED_KEY, '0');

        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 50,
        ]);

        $service = app(AnnualPointsResetService::class);
        $skipped = $service->run(resetYear: 2027);

        $this->assertSame('disabled', $skipped['status']);
        $this->assertSame(50, (int) $member->fresh()->total_points);
        $this->assertSame(0, PointWalletResetRun::query()->count());

        $forced = $service->run(resetYear: 2027, force: true);
        $this->assertSame('completed', $forced['status']);
        $this->assertSame(0, (int) $member->fresh()->total_points);
    }

    public function test_failed_run_resumes_cleanly_without_double_resetting_already_processed_members(): void
    {
        $memberA = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 0,
        ]);
        $memberB = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 0,
        ]);

        $this->earn($memberA, 100);
        $this->earn($memberB, 250);

        $service = app(AnnualPointsResetService::class);
        $resetType = app(PointsService::class)->activityTypeForPointMovement(
            PointsService::ACTIVITY_ANNUAL_POINTS_RESET,
        );
        $description = $service->resetDescription(2027);

        // Simulate a partial run that reset memberA, then crashed before memberB.
        $failedRun = PointWalletResetRun::query()->create([
            'reset_year' => 2027,
            'status' => PointWalletResetRun::STATUS_FAILED,
            'triggered_by' => PointWalletResetRun::TRIGGER_SCHEDULE,
            'members_reset_count' => 1,
            'total_points_expired' => 100,
            'started_at' => now()->subMinute(),
            'error_message' => 'Simulated mid-run crash',
        ]);

        $existingActivity = MemberActivity::query()->create([
            'user_id' => $memberA->id,
            'activity_type_id' => $resetType->id,
            'location_id' => null,
            'activity_time' => now()->subMinute(),
            'description' => $description,
            'metadata' => ['reset_year' => 2027, 'reset_run_id' => $failedRun->id, 'previous_balance' => 100],
        ]);

        PointLog::query()->create([
            'user_id' => $memberA->id,
            'member_activity_id' => $existingActivity->id,
            'activity_type_id' => $resetType->id,
            'points' => -100,
            'description' => $description,
            'awarded_at' => now()->subMinute(),
        ]);

        // memberA was zeroed, then earned 35 brand-new 2027 points before the resume!
        $memberA->update(['total_points' => 35]);

        // Resume the 2027 run.
        $resumed = $service->run(resetYear: 2027);

        $this->assertSame('completed', $resumed['status']);
        $this->assertSame(2, $resumed['members_reset']);
        $this->assertSame(350, $resumed['total_points_expired']);

        // memberA's new 2027 points were NOT wiped and no duplicate reset log was written.
        $this->assertSame(35, (int) $memberA->fresh()->total_points);
        $this->assertSame(
            1,
            MemberActivity::query()
                ->where('user_id', $memberA->id)
                ->where('activity_type_id', $resetType->id)
                ->count()
        );

        // memberB was reset to 0 cleanly.
        $this->assertSame(0, (int) $memberB->fresh()->total_points);
        $this->assertSame(
            1,
            PointLog::query()
                ->where('user_id', $memberB->id)
                ->where('activity_type_id', $resetType->id)
                ->count()
        );
    }

    public function test_admin_dashboard_stats_and_top_members_remain_accurate_after_reset(): void
    {
        $spender = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Spender Member',
            'qr_code' => 'spender-reset-qr',
            'total_points' => 0,
            'created_at' => now()->subDays(10),
        ]);
        $saver = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Saver Member',
            'qr_code' => 'saver-reset-qr',
            'total_points' => 0,
            'created_at' => now()->subDays(5),
        ]);

        $this->earn($spender, 400);
        app(PointsService::class)->deductWithinTransaction(
            $spender->fresh(),
            150,
            PointsService::ACTIVITY_MARKETPLACE_REDEEM,
            'Marketplace purchase',
        );
        // Spender now: lifetime=400, redeemed=150, wallet=250.

        $this->earn($saver, 200);
        // Saver now: lifetime=200, redeemed=0, wallet=200.

        app(AnnualPointsResetService::class)->run(resetYear: 2027);

        // TopMembers: Spender still ranks #1 with Received: 400, Redeemed: 150 (NOT 400!), Expired: 250.
        Livewire::test(TopMembers::class)
            ->assertSeeInOrder(['Spender Member', 'Saver Member'])
            ->assertSee('Received: 400')
            ->assertSee('Redeemed: 150')
            ->assertSee('Expired: 250')
            ->assertSee('Received: 200')
            ->assertSee('Redeemed: 0')
            ->assertSee('Expired: 200');

        // DashboardStats: Total Points Awarded = 600, Total Redeemed = 150, Active Wallet Balance = 0.
        Livewire::test(DashboardStats::class)
            ->assertViewHas('totalPoints', 600)
            ->assertViewHas('totalRedemptionPoints', 150)
            ->assertViewHas('activeWalletBalance', 0);

        // Earning new points in 2027 updates active wallet balance accurately.
        $this->earn($saver->fresh(), 30);

        Livewire::test(DashboardStats::class)
            ->assertViewHas('totalPoints', 630)
            ->assertViewHas('totalRedemptionPoints', 150)
            ->assertViewHas('activeWalletBalance', 30);
    }

    public function test_annual_points_reset_activity_cannot_be_voided(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 100,
        ]);

        app(AnnualPointsResetService::class)->run(resetYear: 2027);

        $resetActivity = MemberActivity::query()
            ->where('user_id', $member->id)
            ->whereHas('activityType', fn ($q) => $q->where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET))
            ->firstOrFail();

        $this->actingAs($admin);

        Livewire::test(SetActivityVoidButton::class, ['memberActivity' => $resetActivity])
            ->assertSee('System reset')
            ->call('setAsVoid');

        $resetActivity->refresh();
        $this->assertNull($resetActivity->metadata['status'] ?? null);
        $this->assertSame(0, (int) $member->fresh()->total_points);
    }

    public function test_prior_year_admin_voucher_void_refunds_zero_points_after_annual_reset_while_current_year_refunds_normally(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 0,
        ]);

        $priorVoucher = AdminVoucher::query()->create([
            'name' => 'Prior Year Voucher',
            'voucher_code' => 'AV-PRIOR-2026',
            'points_cost' => 80,
            'amount_cost' => 5.00,
            'is_active' => true,
            'usage_count' => 1,
            'created_by' => $admin->id,
        ]);

        $currentVoucher = AdminVoucher::query()->create([
            'name' => 'Current Year Voucher',
            'voucher_code' => 'AV-CURR-2027',
            'points_cost' => 60,
            'amount_cost' => 5.00,
            'is_active' => true,
            'usage_count' => 1,
            'created_by' => $admin->id,
        ]);

        // Dec 2026: Member earns 200 and claims priorVoucher (80 pts).
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 10, 0, 0));
        $this->earn($member, 200);
        $member->claimAdminVoucherAssignment($priorVoucher);
        app(PointsService::class)->deductAdminVoucherClaim($member->fresh(), $priorVoucher);
        $this->assertSame(120, (int) $member->fresh()->total_points);

        // Jan 1, 2027: Annual reset runs and zeroes remaining 120 pts.
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 0, 0, 0));
        app(AnnualPointsResetService::class)->run(resetYear: 2027);
        $this->assertSame(0, (int) $member->fresh()->total_points);

        // Jan 5, 2027: Voiding priorVoucher refunds 0 pts (prior-year points expired).
        Carbon::setTestNow(Carbon::create(2027, 1, 5, 10, 0, 0));
        $voidService = app(AdminVoucherVoidService::class);
        $this->assertSame(0, $voidService->previewRefundAmount($priorVoucher, $member->fresh()));

        $priorResult = $voidService->voidForMember($priorVoucher, $member->fresh(), $admin, 'Late void');
        $this->assertSame(0, $priorResult['points_refunded']);
        $this->assertSame(0, (int) $member->fresh()->total_points);

        // Jan 10, 2027: Member earns 100, claims currentVoucher (60 pts), then admin voids it -> full 60 pts refunded.
        Carbon::setTestNow(Carbon::create(2027, 1, 10, 10, 0, 0));
        $this->earn($member->fresh(), 100);
        $member->fresh()->claimAdminVoucherAssignment($currentVoucher);
        app(PointsService::class)->deductAdminVoucherClaim($member->fresh(), $currentVoucher);
        $this->assertSame(40, (int) $member->fresh()->total_points);

        $this->assertSame(60, $voidService->previewRefundAmount($currentVoucher, $member->fresh()));
        $currResult = $voidService->voidForMember($currentVoucher, $member->fresh(), $admin, 'Mistake');
        $this->assertSame(60, $currResult['points_refunded']);
        $this->assertSame(100, (int) $member->fresh()->total_points);

        Carbon::setTestNow();
    }

    public function test_prior_year_marketplace_order_cancel_and_void_refund_zero_points_after_annual_reset(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 0,
        ]);

        Location::query()->create([
            'name' => 'Shop Hub',
            'location_code' => 'LOC-SHOP-1',
            'is_active' => true,
        ]);

        $item = MarketplaceItem::query()->create([
            'name' => 'Rice Bag',
            'points_cost' => 50,
            'amount_cost' => 5.00,
            'stock' => 20,
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        // Dec 2026: Member earns 200 and places two orders (one pending_pickup, one fulfilled).
        Carbon::setTestNow(Carbon::create(2026, 12, 28, 10, 0, 0));
        $this->earn($member, 200);

        $pendingOrder = MarketplaceOrder::openCartForUser($member->id);
        $pendingOrder->orderItems()->create([
            'marketplace_item_id' => $item->id,
            'quantity' => 1,
            'points_per_item' => 50,
        ]);
        $pendingOrder->submit();

        $fulfilledOrder = MarketplaceOrder::recordCashierSale(
            $member->fresh(),
            $admin,
            [['marketplace_item_id' => $item->id, 'quantity' => 1]],
        );

        $this->assertSame(100, (int) $member->fresh()->total_points);

        // Jan 1, 2027: Annual reset runs.
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 0, 0, 0));
        app(AnnualPointsResetService::class)->run(resetYear: 2027);
        $this->assertSame(0, (int) $member->fresh()->total_points);

        // Jan 2, 2027: Cancelling/voiding 2026 orders refunds 0 pts and records expiry note.
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 10, 0, 0));
        $pendingOrder->cancelByAdmin($admin, 'No pickup');
        $fulfilledOrder->voidByAdmin($admin, 'Returned');

        $this->assertSame(MarketplaceOrder::STATUS_CANCELLED, $pendingOrder->fresh()->status);
        $this->assertStringContainsString('Prior-year points expired on annual reset', (string) $pendingOrder->fresh()->notes);

        $this->assertSame(MarketplaceOrder::STATUS_VOIDED, $fulfilledOrder->fresh()->status);
        $this->assertStringContainsString('Prior-year points expired on annual reset', (string) $fulfilledOrder->fresh()->notes);

        $this->assertSame(0, (int) $member->fresh()->total_points);

        // Jan 3, 2027: A new 2027 order cancelled in 2027 refunds normally.
        Carbon::setTestNow(Carbon::create(2027, 1, 3, 10, 0, 0));
        $this->earn($member->fresh(), 90);
        $newOrder = MarketplaceOrder::recordCashierSale(
            $member->fresh(),
            $admin,
            [['marketplace_item_id' => $item->id, 'quantity' => 1]],
        );
        $this->assertSame(40, (int) $member->fresh()->total_points);

        $newOrder->voidByAdmin($admin, 'Same-year void');
        $this->assertSame(90, (int) $member->fresh()->total_points);

        Carbon::setTestNow();
    }

    public function test_member_december_banner_shows_only_in_december_when_enabled_and_balance_positive(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 85,
            'is_verified' => true,
        ]);

        $this->actingAs($member);

        // December with positive balance & enabled -> banner visible.
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 12, 0, 0, 'Asia/Singapore'));
        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertSee('Annual Points Reset Reminder')
            ->assertSee('85 pts');

        // Disabled -> hidden.
        Setting::set(AnnualPointsResetService::SETTING_ENABLED_KEY, '0');
        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertDontSee('Annual Points Reset Reminder');

        // Re-enabled in January -> hidden.
        Setting::set(AnnualPointsResetService::SETTING_ENABLED_KEY, '1');
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 12, 0, 0, 'Asia/Singapore'));
        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertDontSee('Annual Points Reset Reminder');

        // December with 0 balance -> hidden.
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 12, 0, 0, 'Asia/Singapore'));
        $member->update(['total_points' => 0]);
        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertDontSee('Annual Points Reset Reminder');

        Carbon::setTestNow();
    }

    public function test_admin_point_system_page_can_toggle_annual_reset_and_view_run_history(): void
    {
        Permission::findOrCreate('point-system.view');
        Permission::findOrCreate('can_enable_disable_point_system');

        $admin = User::factory()->create(['user_type' => 'admin']);
        $admin->givePermissionTo(['point-system.view', 'can_enable_disable_point_system']);

        PointWalletResetRun::query()->create([
            'reset_year' => 2027,
            'status' => PointWalletResetRun::STATUS_COMPLETED,
            'triggered_by' => PointWalletResetRun::TRIGGER_SCHEDULE,
            'members_reset_count' => 42,
            'total_points_expired' => 12500,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(59),
        ]);

        $this->actingAs($admin);

        Livewire::test(PointSystemIndex::class)
            ->assertSee('Annual Wallet Points Reset')
            ->assertSee('2027')
            ->assertSee('12,500')
            ->assertSet('annualResetEnabled', true)
            ->assertDontSee('Disable Auto-Reset')
            ->call('openAnnualResetPasswordModal')
            ->assertForbidden();

        $this->assertTrue(app(AnnualPointsResetService::class)->isEnabled());

        $superAdmin = User::factory()->create([
            'user_type' => 'admin',
            'email' => 'marnelle24@gmail.com',
            'password' => 'password',
        ]);
        $superAdmin->givePermissionTo('point-system.view');
        $this->actingAs($superAdmin);

        Log::spy();

        Livewire::test(PointSystemIndex::class)
            ->assertSee('Disable Auto-Reset')
            ->call('openAnnualResetPasswordModal')
            ->assertSet('showResetPasswordModal', true)
            ->set('resetPassword', 'wrong-password')
            ->call('confirmResetPassword')
            ->assertHasErrors('resetPassword')
            ->assertSet('annualResetEnabled', true)
            ->set('resetPassword', 'password')
            ->call('confirmResetPassword')
            ->assertHasNoErrors()
            ->assertSet('showResetPasswordModal', false)
            ->assertSet('annualResetEnabled', false);

        $this->assertFalse(app(AnnualPointsResetService::class)->isEnabled());
        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) use ($superAdmin) {
            return $message === 'Annual wallet points reset setting updated.'
                && $context['enabled'] === false
                && $context['previous_enabled'] === true
                && $context['admin_id'] === $superAdmin->id;
        })->once();
    }

    private function earn(User $user, int $points, ?int $locationId = null): void
    {
        $type = ActivityType::query()->firstOrCreate(
            ['name' => PointsService::ACTIVITY_EVENT_JOIN],
            ['description' => 'Member joined event', 'is_active' => true],
        );

        PointLog::query()->create([
            'user_id' => $user->id,
            'activity_type_id' => $type->id,
            'location_id' => $locationId,
            'points' => $points,
            'description' => 'Test earn',
            'awarded_at' => now(),
        ]);

        $user->increment('total_points', $points);
    }
}
