<?php

namespace Tests\Feature;

use App\Livewire\Vouchers\Profile;
use App\Models\Merchant;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AdminMerchantVoucherProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::findOrCreate('voucher.profile', 'web');
        Permission::findOrCreate('member.profile', 'web');
    }

    public function test_admin_can_see_claimed_and_redeemed_breakdown_and_member_lists(): void
    {
        $admin = $this->actingAsAdmin();
        $merchant = $this->createMerchant();
        $voucher = $this->createVoucher($merchant);

        $claimedMember = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Claimed Member',
            'qr_code' => 'MEM-CLAIM01',
        ]);
        $redeemedMember = User::factory()->create([
            'user_type' => 'member',
            'name' => 'Redeemed Member',
            'qr_code' => 'MEM-REDEEM1',
        ]);

        $voucher->users()->attach($claimedMember->id, [
            'status' => 'claimed',
            'claimed_at' => now()->subDay(),
        ]);
        $voucher->users()->attach($redeemedMember->id, [
            'status' => 'redeemed',
            'claimed_at' => now()->subDays(2),
            'redeemed_at' => now()->subHour(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.vouchers.profile', $voucher->voucher_code))
            ->assertOk()
            ->assertSee('Claimed and Redeemed')
            ->assertSee('waiting to redeem')
            ->assertSee('Completed at merchant')
            ->assertSee('Total Qty')
            ->assertSee('Members')
            ->assertSee('Claimed (1)')
            ->assertSee('Redeemed (1)')
            ->assertSee('Claimed Member')
            ->assertSee('Merchant Information')
            ->assertSee($merchant->name);

        Livewire::actingAs($admin)
            ->test(Profile::class, ['voucher_code' => $voucher->voucher_code])
            ->assertSee('Claimed Member')
            ->assertDontSee('Redeemed Member')
            ->call('$set', 'engagementTab', 'redeemed')
            ->assertSee('Redeemed Member')
            ->assertDontSee('Claimed Member');
    }

    public function test_admin_without_voucher_profile_permission_cannot_view_page(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $merchant = $this->createMerchant();
        $voucher = $this->createVoucher($merchant);

        $this->actingAs($admin)
            ->get(route('admin.vouchers.profile', $voucher->voucher_code))
            ->assertForbidden();
    }

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $admin->givePermissionTo(['voucher.profile', 'member.profile']);

        return $admin;
    }

    private function createMerchant(): Merchant
    {
        return Merchant::query()->create([
            'name' => 'Kampong Grocer',
            'email' => 'grocer@example.com',
            'phone' => '61234567',
            'is_active' => true,
        ]);
    }

    private function createVoucher(Merchant $merchant, array $attributes = []): Voucher
    {
        return Voucher::query()->create(array_merge([
            'merchant_id' => $merchant->id,
            'name' => 'Lunch 20% Off',
            'description' => 'Weekday lunch discount',
            'discount_type' => 'percentage',
            'discount_value' => 20,
            'is_active' => true,
            'usage_count' => 2,
            'usage_limit' => 20,
            'valid_from' => now()->subDay(),
            'valid_until' => now()->addMonth(),
        ], $attributes));
    }
}
