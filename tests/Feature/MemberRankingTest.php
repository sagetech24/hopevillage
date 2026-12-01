<?php

namespace Tests\Feature;

use App\Livewire\Admin\TopMembers;
use App\Livewire\Member\DashboardRanking;
use App\Models\ActivityType;
use App\Models\PointLog;
use App\Models\User;
use App\Services\MemberRankingService;
use App\Services\PointsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MemberRankingTest extends TestCase
{
    use RefreshDatabase;

    public function test_higher_points_ranks_above_lower_points(): void
    {
        $low = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 10,
            'created_at' => now()->subDays(10),
        ]);

        $high = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 100,
            'created_at' => now()->subDay(),
        ]);

        $ranking = app(MemberRankingService::class);

        $this->assertSame(1, $ranking->rankFor($high));
        $this->assertSame(2, $ranking->rankFor($low));
    }

    public function test_same_points_earlier_registration_ranks_higher(): void
    {
        $first = User::factory()->create([
            'user_type' => 'member',
            'name' => 'First',
            'total_points' => 50,
            'created_at' => now()->subDays(4),
        ]);

        $second = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Second',
            'total_points' => 50,
            'created_at' => now()->subDays(3),
        ]);

        $third = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Third',
            'total_points' => 50,
            'created_at' => now()->subDays(2),
        ]);

        $fourth = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Fourth',
            'total_points' => 50,
            'created_at' => now()->subDay(),
        ]);

        $ranking = app(MemberRankingService::class);

        $this->assertSame(1, $ranking->rankFor($first));
        $this->assertSame(2, $ranking->rankFor($second));
        $this->assertSame(3, $ranking->rankFor($third));
        $this->assertSame(4, $ranking->rankFor($fourth));

        $top = $ranking->topMembers(5);
        $this->assertSame(
            [$first->id, $second->id, $third->id, $fourth->id],
            $top->pluck('id')->all()
        );
    }

    public function test_admins_and_merchant_users_are_not_counted(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 20,
            'created_at' => now()->subDay(),
        ]);

        User::factory()->create([
            'user_type' => 'admin',
            'total_points' => 9999,
            'created_at' => now()->subDays(30),
        ]);

        User::factory()->create([
            'user_type' => 'merchant_user',
            'total_points' => 9999,
            'created_at' => now()->subDays(30),
        ]);

        $ranking = app(MemberRankingService::class);

        $this->assertSame(1, $ranking->memberCount());
        $this->assertSame(1, $ranking->rankFor($member));
        $this->assertCount(1, $ranking->topMembers(5));
    }

    public function test_new_user_lifetime_points_default_to_starting_balance(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 75,
        ]);

        $this->assertSame(75, (int) $member->fresh()->lifetime_points);
    }

    public function test_spending_points_does_not_lower_rank(): void
    {
        $one = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 0,
            'created_at' => now()->subDays(2),
        ]);
        $two = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 0,
            'created_at' => now()->subDays(5),
        ]);

        $this->earn($one, 600);
        $this->earn($two, 550);

        app(PointsService::class)->deductWithinTransaction(
            $one,
            200,
            PointsService::ACTIVITY_MARKETPLACE_REDEEM,
            'Marketplace purchase',
        );

        $one->refresh();
        $two->refresh();

        // Wallet dropped below member two, but lifetime points (ranking) did not.
        $this->assertSame(400, (int) $one->total_points);
        $this->assertSame(600, (int) $one->lifetime_points);

        $ranking = app(MemberRankingService::class);
        $this->assertSame(1, $ranking->rankFor($one));
        $this->assertSame(2, $ranking->rankFor($two));
        $this->assertSame(
            [$one->id, $two->id],
            $ranking->topMembers(5)->pluck('id')->all()
        );
    }

    public function test_marketplace_refund_does_not_inflate_lifetime_points(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 0,
        ]);

        $this->earn($member, 100);

        $points = app(PointsService::class);
        $points->deductWithinTransaction($member, 50, PointsService::ACTIVITY_MARKETPLACE_REDEEM, 'Purchase');
        $points->creditPointsWithinTransaction($member->refresh(), 50, PointsService::ACTIVITY_MARKETPLACE_REFUND, 'Refund');

        $member->refresh();

        $this->assertSame(100, (int) $member->total_points);
        $this->assertSame(100, (int) $member->lifetime_points);
    }

    public function test_reversing_an_earned_activity_lowers_lifetime_points(): void
    {
        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 0,
        ]);

        $this->earn($member, 100);
        $this->earn($member, -30);

        $this->assertSame(70, (int) $member->fresh()->lifetime_points);
    }

    public function test_admin_top_ranked_members_follow_lifetime_rank_and_show_received_and_redeemed(): void
    {
        $spender = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Spender',
            'qr_code' => 'spender-qr',
            'total_points' => 0,
            'created_at' => now()->subDay(),
        ]);
        $saver = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Saver',
            'qr_code' => 'saver-qr',
            'total_points' => 0,
            'created_at' => now()->subDays(5),
        ]);

        $this->earn($spender, 300);
        $this->earn($saver, 285);

        app(PointsService::class)->deductWithinTransaction(
            $spender,
            188,
            PointsService::ACTIVITY_MARKETPLACE_REDEEM,
            'Marketplace purchase',
        );

        // Spender has the smaller wallet (112) but the higher lifetime total, so they rank first.
        Livewire::test(TopMembers::class)
            ->assertSeeInOrder(['Spender', 'Saver'])
            ->assertSee('112')
            ->assertSee('Received: 300')
            ->assertSee('Redeemed: 188')
            ->assertSee('Received: 285')
            ->assertSee('Redeemed: 0');
    }

    public function test_dashboard_shows_authenticated_member_rank(): void
    {
        User::factory()->create([
            'user_type' => 'member',
            'total_points' => 80,
            'created_at' => now()->subDays(5),
        ]);

        $member = User::factory()->create([
            'user_type' => 'member',
            'total_points' => 50,
            'created_at' => now()->subDays(2),
        ]);

        User::factory()->create([
            'user_type' => 'member',
            'total_points' => 50,
            'created_at' => now()->subDay(),
        ]);

        $this->actingAs($member);

        $this->get(route('member.dashboard'))
            ->assertOk()
            ->assertSeeLivewire(DashboardRanking::class);

        Livewire::test(DashboardRanking::class, ['variant' => 'header'])
            ->assertSet('variant', 'header')
            ->assertSee('#2')
            ->assertSee('of 3');

        Livewire::test(DashboardRanking::class, ['variant' => 'list'])
            ->assertSee('Top Members')
            ->assertSee('You: #2');
    }

    /**
     * Award (or reverse, when negative) points through an earn-type activity,
     * mirroring how the app writes a point log and moves the wallet balance.
     */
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

        $user->increment('total_points', $points);
    }
}
