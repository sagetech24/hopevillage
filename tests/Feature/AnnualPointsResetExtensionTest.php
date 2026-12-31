<?php

namespace Tests\Feature;

use App\Livewire\Member\DashboardPoints;
use App\Livewire\Members\SetActivityVoidButton;
use App\Livewire\PointSystem\Index as PointSystemIndex;
use App\Models\ActivityType;
use App\Models\AdminVoucher;
use App\Models\Location;
use App\Models\MarketplaceItem;
use App\Models\MarketplaceOrder;
use App\Models\MemberActivity;
use App\Models\PointLog;
use App\Models\PointWalletResetExtension;
use App\Models\PointWalletResetRun;
use App\Models\User;
use App\Services\AdminVoucherVoidService;
use App\Services\AnnualPointsResetService;
use App\Services\PointsExpiryLedger;
use App\Services\PointsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AnnualPointsResetExtensionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-01 10:00:00');
        $this->admin = User::factory()->create(['user_type' => 'admin']);
        Location::query()->create(['name' => 'Hub', 'location_code' => 'EXT-HUB', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_extension_expires_only_unused_prior_year_points(): void
    {
        $member = $this->member(300);
        $this->extend();

        $this->at('2027-01-01 00:00:00');
        $this->artisan('points:annual-reset', ['--scheduled' => true])->assertExitCode(0);
        $this->assertSame(300, $this->wallet($member));
        $this->assertSame(0, PointWalletResetRun::query()->count());

        $this->at('2027-01-15 10:00:00');
        $this->earn($member, 100);
        $this->at('2027-02-10 10:00:00');
        $this->spend($member, 200);

        $this->assertSame(100, $this->expiring($member));

        $preview = $this->service()->preview(2027);
        $this->assertSame(100, $preview['total_points_expired']);
        $this->assertSame(100, $preview['total_points_kept']);

        $this->at('2027-03-31 23:00:00');
        $this->artisan('points:annual-reset', ['--scheduled' => true])->assertExitCode(0);
        $this->assertSame(200, $this->wallet($member));

        $this->at('2027-04-01 00:00:00');
        $this->artisan('points:annual-reset', ['--scheduled' => true])->assertExitCode(0);

        $this->assertSame(100, $this->wallet($member));
        $this->assertSame(400, (int) $member->fresh()->lifetime_points);

        $run = PointWalletResetRun::query()->where('reset_year', 2027)->firstOrFail();
        $this->assertTrue($run->is_extended);
        $this->assertSame(100, $run->total_points_expired);

        $activity = MemberActivity::query()->where('user_id', $member->id)
            ->whereHas('activityType', fn ($q) => $q->where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET))
            ->firstOrFail();
        $this->assertSame(100, $activity->metadata['expired_points']);
        $this->assertSame(100, $activity->metadata['carried_over_points']);
        $this->assertSame(-100, (int) $activity->pointLog->points);

        $this->assertSame(2028, $this->service()->pendingResetYear());
        $this->assertSame('2028-01-01', $this->service()->nextScheduledResetAt()->toDateString());
    }

    public function test_order_of_events_is_respected(): void
    {
        $spentOut = $this->member(100);
        $mixed = $this->member(100);
        $this->extend();

        $this->at('2027-01-05 10:00:00');
        $this->spend($spentOut, 100);
        $this->earn($spentOut, 80);

        $this->earn($mixed, 100);
        $this->spend($mixed, 150);

        $this->at('2027-04-01 00:00:00');
        $this->service()->run(2027);

        $this->assertSame(80, $this->wallet($spentOut));
        $this->assertSame(50, $this->wallet($mixed));
        $this->assertSame(0, PointWalletResetRun::query()->value('members_reset_count'));
    }

    public function test_refund_of_prior_year_points_during_extension_still_expires(): void
    {
        $member = $this->member(300);
        $order = $this->sale($member, 100);
        $this->extend();

        $this->at('2027-02-01 10:00:00');
        $this->earn($member, 40);
        $order->voidByAdmin($this->admin);
        $this->assertSame(340, $this->wallet($member));
        $this->assertSame(300, $this->expiring($member));

        $extensionOrder = $this->sale($member, 50);
        $extensionOrder->voidByAdmin($this->admin);
        $this->assertSame(300, $this->expiring($member));

        $this->at('2027-04-01 00:00:00');
        $this->service()->run(2027);
        $this->assertSame(40, $this->wallet($member));
    }

    public function test_legacy_unlinked_refund_is_matched_by_order_number(): void
    {
        $member = $this->member(50);
        $this->extend();

        $this->at('2027-02-01 10:00:00');
        $this->earn($member, 100);
        $order = $this->sale($member, 120); // 50 old + 70 new
        $order->voidByAdmin($this->admin);
        PointLog::query()->where('source_point_log_id', '!=', null)->update(['source_point_log_id' => null]);

        $this->assertSame(50, $this->expiring($member));
    }

    public function test_after_reset_only_the_current_year_portion_is_refunded(): void
    {
        $member = $this->member(60);
        $this->extend();

        $this->at('2027-02-01 10:00:00');
        $this->earn($member, 100);
        $order = $this->sale($member, 100); // 60 old + 40 new

        $voucherMember = $this->member(30, '2026-12-01 10:00:00');
        $this->at('2027-02-02 10:00:00');
        $this->earn($voucherMember, 100);
        $voucher = AdminVoucher::query()->create([
            'name' => 'Mixed', 'voucher_code' => 'AV-MIX', 'points_cost' => 80,
            'amount_cost' => 5, 'is_active' => true, 'usage_count' => 1, 'created_by' => $this->admin->id,
        ]);
        $voucherMember->claimAdminVoucherAssignment($voucher);
        app(PointsService::class)->deductAdminVoucherClaim($voucherMember->fresh(), $voucher);

        $this->at('2027-04-01 00:00:00');
        $this->service()->run(2027);

        $this->at('2027-04-02 10:00:00');
        $order->voidByAdmin($this->admin);
        $this->assertSame(100, $this->wallet($member));
        $this->assertStringContainsString('40 pts refunded', $order->fresh()->notes);

        $result = app(AdminVoucherVoidService::class)->voidForMember($voucher, $voucherMember->fresh(), $this->admin);
        $this->assertSame(50, $result['points_refunded']);
        $this->assertSame(100, $this->wallet($voucherMember));

        // Undoing the void re-charges only what was refunded.
        $activity = MemberActivity::query()->where('user_id', $member->id)
            ->whereHas('activityType', fn ($q) => $q->where('name', PointsService::ACTIVITY_MARKETPLACE_REDEEM))
            ->firstOrFail();
        $activity->update(['metadata' => array_merge($activity->metadata, [
            'status' => 'void',
            'void_context' => ['points_credited' => 40, 'marketplace_order_id' => $order->id, 'tracks_expired_points' => true],
        ])]);
        $this->actingAs($this->admin);
        Livewire::test(SetActivityVoidButton::class, ['memberActivity' => $activity->fresh()])->call('undoVoid');
        $this->assertSame(60, $this->wallet($member));

        $order->fresh()->voidByAdmin($this->admin);
        $this->assertSame(100, $this->wallet($member));
    }

    public function test_admin_member_metrics_ignore_expired_points(): void
    {
        $member = $this->member(300);
        $this->spend($member, 100);

        $this->at('2027-01-01 00:00:00');
        $this->service()->run(2027);

        Permission::findOrCreate('member.view');
        $this->admin->givePermissionTo('member.view');
        $this->actingAs($this->admin);
        Livewire::test(\App\Livewire\Members\Index::class)
            ->assertSee('Redeemed: 100')
            ->assertSee('Expired: 200')
            ->set('pointsSort', 'active_30d')
            ->assertDontSee($member->email);

        $this->assertCount(0, (new \App\Livewire\Admin\RecentActivity)->recentActivities);
    }

    public function test_scheduler_ignores_years_before_first_year_and_limits_catch_up(): void
    {
        $member = $this->member(100);

        $this->artisan('points:annual-reset', ['--scheduled' => true])->assertExitCode(0);
        $this->assertSame(100, $this->wallet($member));

        $this->artisan('points:annual-reset')->assertExitCode(1);
        $this->assertSame(100, $this->wallet($member));

        $this->at('2027-01-03 00:00:00');
        $this->earn($member, 25);
        $this->assertSame(2027, $this->service()->dueResetYear());

        $this->at('2027-01-04 00:00:00');
        $this->assertNull($this->service()->dueResetYear());
        $this->assertTrue($this->service()->isOverdue(2027));

        $this->at('2027-01-03 12:00:00');
        $this->artisan('points:annual-reset', ['--scheduled' => true])->assertExitCode(0);
        $this->assertSame(25, $this->wallet($member));
    }

    public function test_member_sees_expiring_points_during_extension(): void
    {
        $member = $this->member(300);
        $this->extend();

        $this->actingAs($member);
        $this->get(route('member.dashboard'))->assertSee('will expire on Apr 1, 2027');
        Livewire::test(DashboardPoints::class)->assertDontSee('expire on');

        $this->at('2027-02-01 10:00:00');
        $this->earn($member, 50);
        $this->spend($member, 120);
        $this->actingAs($member->fresh());

        Livewire::test(DashboardPoints::class)->assertSee('180 pts expire on Apr 1, 2027');
        $this->get(route('member.dashboard'))->assertSee('180 pts from 2026');

        $this->at('2027-04-01 00:00:00');
        $this->service()->run(2027);
        $this->actingAs($member->fresh());
        Livewire::test(DashboardPoints::class)->assertDontSee('expire on');
    }

    public function test_admin_can_manage_extension(): void
    {
        Permission::findOrCreate('point-system.view');
        Permission::findOrCreate('can_enable_disable_point_system');
        $this->admin->givePermissionTo(['point-system.view', 'can_enable_disable_point_system']);
        $this->actingAs($this->admin);

        Livewire::test(PointSystemIndex::class)
            ->call('openExtensionForm')
            ->set('extensionDate', '2026-12-31')
            ->set('extensionReason', 'Q1 extension')
            ->call('requestSaveExtension')
            ->assertHasErrors('extensionDate')
            ->assertSet('showResetPasswordModal', false)
            ->set('extensionDate', '2027-03-31')
            ->call('requestSaveExtension')
            ->assertSet('showResetPasswordModal', true)
            ->set('resetPassword', 'wrong-password')
            ->call('confirmResetPassword')
            ->assertHasErrors('resetPassword');

        $this->assertSame(0, PointWalletResetExtension::query()->count());

        Livewire::test(PointSystemIndex::class)
            ->call('openExtensionForm')
            ->set('extensionDate', '2027-03-31')
            ->set('extensionReason', 'Q1 extension')
            ->call('requestSaveExtension')
            ->set('resetPassword', 'password')
            ->call('confirmResetPassword')
            ->assertHasNoErrors()
            ->assertSee('Apr 1, 2027 at 12:00 AM')
            ->call('requestRemoveExtension')
            ->set('resetPassword', 'password')
            ->call('confirmResetPassword');

        $this->assertSame(0, PointWalletResetExtension::query()->count());

        $viewer = User::factory()->create(['user_type' => 'admin']);
        $viewer->givePermissionTo('point-system.view');
        $this->actingAs($viewer);
        Livewire::test(PointSystemIndex::class)->call('openExtensionForm')->assertForbidden();
    }

    public function test_extension_is_locked_once_reset_started(): void
    {
        $this->at('2027-01-01 00:00:00');
        $this->service()->run(2027);

        $this->expectException(InvalidArgumentException::class);
        $this->extend();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Singapore')->setTimezone(config('app.timezone')));
    }

    private function service(): AnnualPointsResetService
    {
        return app(AnnualPointsResetService::class);
    }

    private function extend(): void
    {
        $this->service()->saveExtension(2027, '2027-03-31', 'Extended to end of Q1', $this->admin);
    }

    private function member(int $points, ?string $earnedAt = null): User
    {
        $member = User::factory()->create(['user_type' => 'member', 'is_verified' => true, 'total_points' => 0]);
        $now = now();
        if ($earnedAt) {
            $this->at($earnedAt);
        }
        $this->earn($member, $points);
        Carbon::setTestNow($now);

        return $member->fresh();
    }

    private function wallet(User $user): int
    {
        return (int) $user->fresh()->total_points;
    }

    private function expiring(User $user): int
    {
        return app(PointsExpiryLedger::class)
            ->expiringBalances([$user->id => $this->wallet($user)], $this->service()->cutoffAt(2027))[$user->id];
    }

    private function earn(User $user, int $points): void
    {
        $type = ActivityType::query()->firstOrCreate(
            ['name' => PointsService::ACTIVITY_EVENT_JOIN],
            ['description' => 'Member joined event', 'is_active' => true],
        );
        PointLog::query()->create([
            'user_id' => $user->id,
            'activity_type_id' => $type->id,
            'points' => $points,
            'description' => 'Test earn',
            'awarded_at' => now(),
        ]);
        $user->fresh()->increment('total_points', $points);
    }

    private function spend(User $user, int $points): void
    {
        app(PointsService::class)->deduct($user->fresh(), $points, PointsService::ACTIVITY_MARKETPLACE_REDEEM, 'Spend');
    }

    private function sale(User $user, int $points): MarketplaceOrder
    {
        $item = MarketplaceItem::query()->create([
            'name' => 'Item '.$points, 'points_cost' => $points, 'amount_cost' => 5,
            'stock' => 10, 'is_active' => true, 'created_by' => $this->admin->id,
        ]);

        return MarketplaceOrder::recordCashierSale($user->fresh(), $this->admin, [['marketplace_item_id' => $item->id, 'quantity' => 1]]);
    }
}
