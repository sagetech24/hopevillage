<?php

namespace Tests\Feature;

use App\Livewire\Merchant\Reimbursements\Index;
use App\Livewire\Merchants\AdminVoucherLedger;
use App\Models\AdminVoucher;
use App\Models\AdminVoucherLedgerEntry;
use App\Models\AdminVoucherReimbursement;
use App\Models\Location;
use App\Models\Merchant;
use App\Models\MerchantAdminVoucherInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MerchantReimbursementsIndexTest extends TestCase
{
    use RefreshDatabase;

    private function actingMerchant(): array
    {
        $user = User::factory()->create([
            'user_type' => 'merchant_user',
        ]);

        $merchant = Merchant::query()->create([
            'name' => 'Kampong Grocer',
            'is_active' => true,
        ]);

        $user->merchants()->attach($merchant->id, ['is_default' => true]);
        $user->update(['current_merchant_id' => $merchant->id]);

        return [$user, $merchant];
    }

    private function createAdminVoucher(User $admin, string $name, string $code): AdminVoucher
    {
        return AdminVoucher::query()->create([
            'voucher_code' => $code,
            'name' => $name,
            'points_cost' => 10,
            'amount_cost' => 1.00,
            'is_active' => true,
            'valid_from' => now()->subDay(),
            'valid_until' => now()->addMonth(),
            'created_by' => $admin->id,
        ]);
    }

    public function test_merchant_user_can_view_reimbursement_records_page(): void
    {
        [$user] = $this->actingMerchant();

        $this->actingAs($user)
            ->get(route('merchant.reimbursements.index'))
            ->assertOk()
            ->assertSee('Merchant Portal')
            ->assertSee('Reimbursement Records')
            ->assertSee('Records by voucher')
            ->assertSee(route('merchant.reimbursements.index'), false);
    }

    public function test_merchant_without_store_can_open_reimbursements_without_forbidden(): void
    {
        $user = User::factory()->create([
            'user_type' => 'merchant_user',
        ]);

        $this->actingAs($user)
            ->get(route('merchant.reimbursements.index'))
            ->assertOk()
            ->assertSee('No store assigned yet');
    }

    public function test_non_merchant_user_cannot_access_reimbursements(): void
    {
        $user = User::factory()->create([
            'user_type' => 'member',
        ]);

        $this->actingAs($user)
            ->get(route('merchant.reimbursements.index'))
            ->assertForbidden();
    }

    public function test_reimbursement_records_show_only_this_store(): void
    {
        [$user, $merchant] = $this->actingMerchant();

        $admin = User::factory()->create([
            'user_type' => 'admin',
        ]);

        $adminVoucher = $this->createAdminVoucher($admin, 'Meal Voucher', 'AVOU-REIMB-PAGE');
        $adminVoucher->merchants()->attach($merchant->id);

        $otherMerchant = Merchant::query()->create([
            'name' => 'Other Store',
            'is_active' => true,
        ]);

        $ownEntry = AdminVoucherLedgerEntry::query()->create([
            'merchant_id' => $merchant->id,
            'admin_voucher_id' => $adminVoucher->id,
            'period_month' => now()->startOfMonth()->toDateString(),
            'total_redemptions' => 20,
            'total_amount_dispensed' => 200.00,
        ]);
        $otherEntry = AdminVoucherLedgerEntry::query()->create([
            'merchant_id' => $otherMerchant->id,
            'admin_voucher_id' => $adminVoucher->id,
            'period_month' => now()->startOfMonth()->toDateString(),
            'total_redemptions' => 40,
            'total_amount_dispensed' => 400.00,
        ]);

        AdminVoucherReimbursement::query()->create([
            'admin_voucher_ledger_entry_id' => $ownEntry->id,
            'amount' => 75.50,
            'reimbursed_at' => now()->toDateString(),
            'notes' => 'Store reimbursement',
            'created_by' => $admin->id,
        ]);
        AdminVoucherReimbursement::query()->create([
            'admin_voucher_ledger_entry_id' => $otherEntry->id,
            'amount' => 310.00,
            'reimbursed_at' => now()->toDateString(),
            'notes' => 'Other store reimbursement',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($user)
            ->get(route('merchant.reimbursements.index'))
            ->assertOk()
            ->assertSee('Meal Voucher')
            ->assertSee('Store reimbursement')
            ->assertSee('75.50')
            ->assertSee('Print to PDF')
            ->assertSee(route('merchant.vouchers.admin-reimbursements-pdf', $adminVoucher->voucher_code), false)
            ->assertDontSee('Other store reimbursement')
            ->assertDontSee('310.00');
    }

    public function test_reimbursement_records_exclude_unassigned_admin_vouchers(): void
    {
        [$user, $merchant] = $this->actingMerchant();

        $admin = User::factory()->create([
            'user_type' => 'admin',
        ]);

        $assigned = $this->createAdminVoucher($admin, 'Assigned Meal', 'AVOU-ASSIGNED');
        $unassigned = $this->createAdminVoucher($admin, 'Unassigned Meal', 'AVOU-UNASSIGNED');
        $assigned->merchants()->attach($merchant->id);

        $assignedEntry = AdminVoucherLedgerEntry::query()->create([
            'merchant_id' => $merchant->id,
            'admin_voucher_id' => $assigned->id,
            'period_month' => now()->startOfMonth()->toDateString(),
            'total_redemptions' => 10,
            'total_amount_dispensed' => 100.00,
        ]);
        $unassignedEntry = AdminVoucherLedgerEntry::query()->create([
            'merchant_id' => $merchant->id,
            'admin_voucher_id' => $unassigned->id,
            'period_month' => now()->startOfMonth()->toDateString(),
            'total_redemptions' => 8,
            'total_amount_dispensed' => 80.00,
        ]);

        AdminVoucherReimbursement::query()->create([
            'admin_voucher_ledger_entry_id' => $assignedEntry->id,
            'amount' => 40.00,
            'reimbursed_at' => now()->toDateString(),
            'notes' => 'Assigned store payment',
            'created_by' => $admin->id,
        ]);
        AdminVoucherReimbursement::query()->create([
            'admin_voucher_ledger_entry_id' => $unassignedEntry->id,
            'amount' => 55.00,
            'reimbursed_at' => now()->toDateString(),
            'notes' => 'Unassigned voucher payment',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($user)
            ->get(route('merchant.reimbursements.index'))
            ->assertOk()
            ->assertSee('Assigned Meal')
            ->assertSee('Assigned store payment')
            ->assertDontSee('Unassigned Meal')
            ->assertDontSee('Unassigned voucher payment');
    }

    public function test_search_filters_reimbursement_records_by_notes(): void
    {
        [$user, $merchant] = $this->actingMerchant();

        $admin = User::factory()->create([
            'user_type' => 'admin',
        ]);

        $adminVoucher = $this->createAdminVoucher($admin, 'Meal Voucher', 'AVOU-SEARCH');
        $adminVoucher->merchants()->attach($merchant->id);

        $entry = AdminVoucherLedgerEntry::query()->create([
            'merchant_id' => $merchant->id,
            'admin_voucher_id' => $adminVoucher->id,
            'period_month' => now()->startOfMonth()->toDateString(),
            'total_redemptions' => 10,
            'total_amount_dispensed' => 100.00,
        ]);

        AdminVoucherReimbursement::query()->create([
            'admin_voucher_ledger_entry_id' => $entry->id,
            'amount' => 25.00,
            'reimbursed_at' => now()->toDateString(),
            'notes' => 'September payout',
            'created_by' => $admin->id,
        ]);
        AdminVoucherReimbursement::query()->create([
            'admin_voucher_ledger_entry_id' => $entry->id,
            'amount' => 15.00,
            'reimbursed_at' => now()->subDay()->toDateString(),
            'notes' => 'August adjustment',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->set('search', 'September')
            ->assertSee('September payout')
            ->assertDontSee('August adjustment');
    }

    public function test_outstanding_filter_hides_fully_reimbursed_vouchers(): void
    {
        [$user, $merchant] = $this->actingMerchant();

        $admin = User::factory()->create([
            'user_type' => 'admin',
        ]);

        $openVoucher = $this->createAdminVoucher($admin, 'Open Balance Voucher', 'AVOU-OPEN');
        $paidVoucher = $this->createAdminVoucher($admin, 'Paid In Full Voucher', 'AVOU-PAID');
        $openVoucher->merchants()->attach($merchant->id);
        $paidVoucher->merchants()->attach($merchant->id);

        $openEntry = AdminVoucherLedgerEntry::query()->create([
            'merchant_id' => $merchant->id,
            'admin_voucher_id' => $openVoucher->id,
            'period_month' => now()->startOfMonth()->toDateString(),
            'total_redemptions' => 10,
            'total_amount_dispensed' => 100.00,
        ]);
        $paidEntry = AdminVoucherLedgerEntry::query()->create([
            'merchant_id' => $merchant->id,
            'admin_voucher_id' => $paidVoucher->id,
            'period_month' => now()->startOfMonth()->toDateString(),
            'total_redemptions' => 5,
            'total_amount_dispensed' => 50.00,
        ]);

        AdminVoucherReimbursement::query()->create([
            'admin_voucher_ledger_entry_id' => $openEntry->id,
            'amount' => 20.00,
            'reimbursed_at' => now()->toDateString(),
            'created_by' => $admin->id,
        ]);
        AdminVoucherReimbursement::query()->create([
            'admin_voucher_ledger_entry_id' => $paidEntry->id,
            'amount' => 50.00,
            'reimbursed_at' => now()->toDateString(),
            'created_by' => $admin->id,
        ]);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->assertSee('Open Balance Voucher')
            ->assertSee('Paid In Full Voucher')
            ->call('setStatusFilter', 'outstanding')
            ->assertSee('Open Balance Voucher')
            ->assertDontSee('Paid In Full Voucher');
    }

    public function test_invoice_list_shows_finished_or_inactive_assigned_vouchers_only(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);

        $expired = $this->createAdminVoucher($admin, 'August Meal', 'AVOU-AUG');
        $expired->update([
            'is_active' => true,
            'valid_from' => now()->subMonths(2),
            'valid_until' => now()->subDay(),
        ]);
        $expired->merchants()->attach($merchant->id);

        $inactive = $this->createAdminVoucher($admin, 'Paused Meal', 'AVOU-PAUSE');
        $inactive->update([
            'is_active' => false,
            'valid_from' => now()->subDay(),
            'valid_until' => now()->addMonth(),
        ]);
        $inactive->merchants()->attach($merchant->id);

        $running = $this->createAdminVoucher($admin, 'Still Running Voucher', 'AVOU-RUN');
        $running->merchants()->attach($merchant->id);

        $otherMerchant = Merchant::query()->create([
            'name' => 'Other Store',
            'is_active' => true,
        ]);
        $otherVoucher = $this->createAdminVoucher($admin, 'Other Store Meal', 'AVOU-OTHER');
        $otherVoucher->update(['valid_until' => now()->subDay()]);
        $otherVoucher->merchants()->attach($otherMerchant->id);

        $this->redeem($expired, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->assertSee('August Meal')
            ->assertSee('Paused Meal')
            ->assertSee('Generate Invoice')
            ->assertSee('Transaction History')
            ->assertSee(route('merchant.vouchers.admin-transaction-history-pdf', $expired->voucher_code), false)
            ->assertSee(route('merchant.vouchers.admin-transaction-history-pdf', $inactive->voucher_code), false)
            ->assertSee('No redemptions to invoice')
            ->assertDontSee('Still Running Voucher')
            ->assertDontSee('Other Store Meal');
    }

    public function test_blank_invoice_number_is_generated_and_amount_is_redemptions_times_cost(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $voucher = $this->finishedVoucher($admin, $merchant, 'Billable Meal', 'AVOU-BILL');
        $this->redeem($voucher, $merchant, 2);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $voucher->id)
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors()
            ->assertSee('Download invoice');

        $invoice = MerchantAdminVoucherInvoice::query()->first();
        $this->assertNotNull($invoice);
        $this->assertSame('INV-'.now()->year.'-0001', $invoice->invoice_number);
        $this->assertSame(2, $invoice->redeemed_count);
        $this->assertSame('10.00', $invoice->cost_per_voucher);
        $this->assertSame('20.00', $invoice->amount);
        $this->assertNull($invoice->uen);
        $this->assertSame([
            'bank_name' => 'DBS',
            'account_name' => 'Kampong Grocer',
            'account_number' => '123-456',
        ], $invoice->bank_account);
        $this->assertSame(1, MerchantAdminVoucherInvoice::query()->count());

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $voucher->id)
            ->call('saveInvoice');

        $this->assertSame(1, MerchantAdminVoucherInvoice::query()->count());
    }

    public function test_invoice_for_gst_member_adds_nine_percent_gst_to_the_grand_total(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $merchant->update(['is_gst_member' => true]);
        $admin = User::factory()->create(['user_type' => 'admin']);
        $voucher = $this->finishedVoucher($admin, $merchant, 'Billable Meal', 'AVOU-GST');
        $this->redeem($voucher, $merchant, 2);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $voucher->id)
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $invoice = MerchantAdminVoucherInvoice::query()->firstOrFail();
        $this->assertSame('20.00', $invoice->amount);
        $this->assertSame('9.00', $invoice->gst_rate);
        $this->assertSame('1.80', $invoice->gst_amount);
        $this->assertTrue($invoice->hasGst());
        $this->assertSame(21.8, $invoice->grandTotal());

        $html = view('pdf.merchant-admin-voucher-invoice', [
            'invoice' => $invoice->load(['merchant', 'generatedBy']),
            'merchant' => $merchant,
            'logoSrc' => null,
        ])->render();

        $this->assertStringContainsString('GST (9%)', $html);
        $this->assertStringContainsString('SGD 1.80', $html);
        $this->assertStringContainsString('Grand Total', $html);
        $this->assertStringContainsString('SGD 21.80', $html);
    }

    public function test_invoice_for_non_gst_merchant_has_no_gst(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $voucher = $this->finishedVoucher($admin, $merchant, 'Billable Meal', 'AVOU-NOGST');
        $this->redeem($voucher, $merchant, 2);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $voucher->id)
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $invoice = MerchantAdminVoucherInvoice::query()->firstOrFail();
        $this->assertSame('0.00', $invoice->gst_rate);
        $this->assertSame('0.00', $invoice->gst_amount);
        $this->assertFalse($invoice->hasGst());
        $this->assertSame(20.0, $invoice->grandTotal());

        $html = view('pdf.merchant-admin-voucher-invoice', [
            'invoice' => $invoice->load(['merchant', 'generatedBy']),
            'merchant' => $merchant,
            'logoSrc' => null,
        ])->render();

        $this->assertStringNotContainsString('GST (', $html);
        $this->assertStringNotContainsString('Grand Total', $html);
        $this->assertStringContainsString('Total due', $html);
    }

    public function test_custom_invoice_number_is_saved_and_duplicates_are_rejected(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $first = $this->finishedVoucher($admin, $merchant, 'First Meal', 'AVOU-FIRST');
        $second = $this->finishedVoucher($admin, $merchant, 'Second Meal', 'AVOU-SECOND');
        $this->redeem($first, $merchant, 1);
        $this->redeem($second, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $first->id)
            ->set('invoiceNumber', 'SHOP-99')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $this->assertSame('SHOP-99', MerchantAdminVoucherInvoice::query()->first()->invoice_number);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $second->id)
            ->set('invoiceNumber', 'SHOP-99')
            ->set('bankName', 'OCBC')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '999')
            ->call('saveInvoice')
            ->assertHasErrors(['invoiceNumber']);

        $this->assertSame(1, MerchantAdminVoucherInvoice::query()->count());
    }

    public function test_merchant_can_regenerate_an_invoice_and_the_previous_one_is_deleted(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $first = $this->finishedVoucher($admin, $merchant, 'Replace Meal', 'AVOU-REPLACE');
        $second = $this->finishedVoucher($admin, $merchant, 'Keep Meal', 'AVOU-KEEP');
        $this->redeem($first, $merchant, 2);
        $this->redeem($second, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $first->id)
            ->set('invoiceNumber', 'SHOP-99')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $second->id)
            ->set('invoiceNumber', 'KEEP-1')
            ->set('bankName', 'UOB')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '111')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $original = MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $first->id)->firstOrFail();

        Livewire::test(Index::class)
            ->assertSee('Regenerate Invoice')
            ->call('openRegenerateInvoiceModal', $first->id)
            ->assertSet('showInvoiceModal', true)
            ->assertSet('replacingInvoiceId', $original->id)
            ->assertSee('The previous invoice')
            ->assertSee('SHOP-99')
            ->set('invoiceNumber', 'KEEP-1')
            ->set('bankName', 'OCBC')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '999')
            ->call('saveInvoice')
            ->assertHasErrors(['invoiceNumber']);

        $this->assertTrue($original->fresh()->exists);
        $this->assertSame('SHOP-99', $original->fresh()->invoice_number);

        Livewire::test(Index::class)
            ->call('openRegenerateInvoiceModal', $first->id)
            ->set('invoiceNumber', 'SHOP-100')
            ->set('bankName', 'OCBC')
            ->set('accountName', 'Kampong Grocer Pte Ltd')
            ->set('accountNumber', '987-654')
            ->call('saveInvoice')
            ->assertHasNoErrors()
            ->assertSee('Download invoice')
            ->assertSee('SHOP-100')
            ->assertDontSee('SHOP-99');

        $this->assertNull(MerchantAdminVoucherInvoice::query()->find($original->id));
        $this->assertSame(2, MerchantAdminVoucherInvoice::query()->count());

        $replacement = MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $first->id)->firstOrFail();
        $this->assertNotSame($original->id, $replacement->id);
        $this->assertSame('SHOP-100', $replacement->invoice_number);
        $this->assertSame(2, $replacement->redeemed_count);
        $this->assertSame('20.00', $replacement->amount);
        $this->assertSame([
            'bank_name' => 'OCBC',
            'account_name' => 'Kampong Grocer Pte Ltd',
            'account_number' => '987-654',
        ], $replacement->bank_account);
        $this->assertSame('KEEP-1', MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $second->id)->first()->invoice_number);

        Livewire::test(Index::class)
            ->call('openRegenerateInvoiceModal', $first->id)
            ->set('invoiceNumber', 'SHOP-100')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $reusedNumber = MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $first->id)->firstOrFail();
        $this->assertNotSame($replacement->id, $reusedNumber->id);
        $this->assertSame('SHOP-100', $reusedNumber->invoice_number);
        $this->assertNull(MerchantAdminVoucherInvoice::query()->find($replacement->id));

        Livewire::test(Index::class)
            ->call('openRegenerateInvoiceModal', $first->id)
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $autoNumbered = MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $first->id)->firstOrFail();
        $this->assertSame('INV-'.now()->year.'-0001', $autoNumbered->invoice_number);
        $this->assertNull(MerchantAdminVoucherInvoice::query()->find($reusedNumber->id));
        $this->assertSame(2, MerchantAdminVoucherInvoice::query()->count());
    }

    public function test_bank_account_fields_are_required(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $voucher = $this->finishedVoucher($admin, $merchant, 'Bank Meal', 'AVOU-BANK');
        $this->redeem($voucher, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $voucher->id)
            ->call('saveInvoice')
            ->assertHasErrors(['bankName', 'accountName', 'accountNumber']);

        $this->assertSame(0, MerchantAdminVoucherInvoice::query()->count());
    }

    public function test_invoice_uen_defaults_from_a_previous_invoice_and_can_be_changed(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $first = $this->finishedVoucher($admin, $merchant, 'Uen Meal', 'AVOU-UEN-1');
        $second = $this->finishedVoucher($admin, $merchant, 'Uen Meal Two', 'AVOU-UEN-2');
        $this->redeem($first, $merchant, 1);
        $this->redeem($second, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $first->id)
            ->assertSet('uen', '')
            ->set('invoiceNumber', 'UEN-1')
            ->set('uen', '201912345A')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $this->assertSame('201912345A', MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $first->id)->first()->uen);
        $this->assertSame('201912345A', $merchant->fresh()->uen);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $second->id)
            ->assertSet('uen', '201912345A')
            ->set('invoiceNumber', 'UEN-2')
            ->set('uen', 'T09LL0001A')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $this->assertSame('T09LL0001A', MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $second->id)->first()->uen);
        $this->assertSame('T09LL0001A', $merchant->fresh()->uen);

        Livewire::test(Index::class)
            ->call('openRegenerateInvoiceModal', $first->id)
            ->assertSet('uen', 'T09LL0001A')
            ->set('uen', '202099999Z')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $this->assertSame('202099999Z', MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $first->id)->first()->uen);
        $this->assertSame('202099999Z', $merchant->fresh()->uen);
        $this->assertSame('T09LL0001A', MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $second->id)->first()->uen);
    }

    public function test_invoice_uen_defaults_from_the_merchant_when_no_invoice_has_one(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $merchant->update(['uen' => '53321234K']);
        $admin = User::factory()->create(['user_type' => 'admin']);
        $first = $this->finishedVoucher($admin, $merchant, 'Profile Uen Meal', 'AVOU-UEN-M1');
        $second = $this->finishedVoucher($admin, $merchant, 'Profile Uen Meal Two', 'AVOU-UEN-M2');
        $this->redeem($first, $merchant, 1);
        $this->redeem($second, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $first->id)
            ->assertSet('uen', '53321234K')
            ->set('uen', '')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $invoice = MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $first->id)->firstOrFail();
        $this->assertNull($invoice->uen);
        $this->assertSame('53321234K', $merchant->fresh()->uen);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $second->id)
            ->assertSet('uen', '53321234K');
    }

    public function test_invoice_uen_falls_back_to_a_previous_invoice_when_the_merchant_uen_is_empty(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $first = $this->finishedVoucher($admin, $merchant, 'Stored Uen Meal', 'AVOU-UEN-S1');
        $second = $this->finishedVoucher($admin, $merchant, 'Stored Uen Meal Two', 'AVOU-UEN-S2');
        $this->redeem($first, $merchant, 1);
        $this->redeem($second, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $first->id)
            ->set('uen', '201912345A')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $merchant->update(['uen' => '53321234K']);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $second->id)
            ->assertSet('uen', '53321234K');

        $merchant->update(['uen' => null]);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $second->id)
            ->assertSet('uen', '201912345A')
            ->call('openRegenerateInvoiceModal', $first->id)
            ->assertSet('uen', '201912345A');
    }

    public function test_merchant_can_reuse_bank_details_from_a_previous_invoice(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $first = $this->finishedVoucher($admin, $merchant, 'First Saved Bank Meal', 'AVOU-BANK-1');
        $second = $this->finishedVoucher($admin, $merchant, 'Second Saved Bank Meal', 'AVOU-BANK-2');
        $this->redeem($first, $merchant, 1);
        $this->redeem($second, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $first->id)
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $second->id)
            ->assertSee('Saved details')
            ->call('setBankDetailsMode', 'saved')
            ->assertSee('DBS')
            ->assertSee('123-456')
            ->call('saveInvoice')
            ->assertHasErrors(['selectedSavedBank'])
            ->set('selectedSavedBank', 'dbs|kampong grocer|123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $reused = MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $second->id)->first();
        $this->assertNotNull($reused);
        $this->assertSame([
            'bank_name' => 'DBS',
            'account_name' => 'Kampong Grocer',
            'account_number' => '123-456',
        ], $reused->bank_account);
    }

    public function test_merchant_can_edit_saved_bank_details(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        [$otherUser, $otherMerchant] = $this->actingMerchant();
        $admin = User::factory()->create(['user_type' => 'admin']);
        $first = $this->finishedVoucher($admin, $merchant, 'Editable Bank Meal', 'AVOU-BANK-EDIT');
        $second = $this->finishedVoucher($admin, $merchant, 'Next Bank Meal', 'AVOU-BANK-NEXT');
        $otherVoucher = $this->finishedVoucher($admin, $otherMerchant, 'Other Store Meal', 'AVOU-BANK-OTHER');
        $this->redeem($first, $merchant, 1);
        $this->redeem($second, $merchant, 1);
        $this->redeem($otherVoucher, $otherMerchant, 1);

        $this->actingAs($user);
        Livewire::test(Index::class)
            ->call('openInvoiceModal', $first->id)
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $this->actingAs($otherUser);
        Livewire::test(Index::class)
            ->call('openInvoiceModal', $otherVoucher->id)
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $this->actingAs($user);
        Livewire::test(Index::class)
            ->call('openInvoiceModal', $second->id)
            ->call('setBankDetailsMode', 'saved')
            ->assertSee('Edit saved bank details')
            ->call('editSavedBank', 'dbs|kampong grocer|123-456')
            ->assertSet('editBankName', 'DBS')
            ->set('editBankName', '')
            ->call('updateSavedBank')
            ->assertHasErrors(['editBankName'])
            ->set('editBankName', 'OCBC')
            ->set('editAccountName', 'Kampong Grocer Pte Ltd')
            ->set('editAccountNumber', '987-654')
            ->call('updateSavedBank')
            ->assertHasNoErrors()
            ->assertSet('editingSavedBankKey', '')
            ->assertSet('selectedSavedBank', 'ocbc|kampong grocer pte ltd|987-654')
            ->assertSee('OCBC')
            ->assertSee('987-654')
            ->assertDontSee('123-456')
            ->call('saveInvoice')
            ->assertHasNoErrors();

        $this->assertSame([
            'bank_name' => 'OCBC',
            'account_name' => 'Kampong Grocer Pte Ltd',
            'account_number' => '987-654',
        ], MerchantAdminVoucherInvoice::query()->where('merchant_id', $merchant->id)->orderBy('id')->first()->bank_account);

        $this->assertSame([
            'bank_name' => 'OCBC',
            'account_name' => 'Kampong Grocer Pte Ltd',
            'account_number' => '987-654',
        ], MerchantAdminVoucherInvoice::query()->where('admin_voucher_id', $second->id)->first()->bank_account);

        $this->assertSame([
            'bank_name' => 'DBS',
            'account_name' => 'Kampong Grocer',
            'account_number' => '123-456',
        ], MerchantAdminVoucherInvoice::query()->where('merchant_id', $otherMerchant->id)->first()->bank_account);
    }

    public function test_invoice_pdf_is_limited_to_the_store_and_visible_to_admin(): void
    {
        [$user, $merchant] = $this->actingMerchant();
        $merchant->update([
            'address' => '12 Market Street',
            'city' => 'Singapore',
            'postal_code' => '048980',
            'phone' => '6123 4567',
            'email' => 'hello@kampong.test',
            'website' => 'https://kampong.test',
        ]);
        $user->update(['name' => 'Mina Merchant']);
        $admin = User::factory()->create([
            'user_type' => 'admin',
            'name' => 'Hope Admin',
        ]);
        Location::query()->create([
            'name' => 'Hope Village Kaki Bukit Recreation Centre',
            'address' => '7 Kaki Bukit Ave 3, #01-110',
            'city' => 'Singapore',
            'postal_code' => '415814',
            'is_active' => true,
        ]);

        $voucher = $this->finishedVoucher($admin, $merchant, 'Pdf Meal', 'AVOU-PDF');
        $this->redeem($voucher, $merchant, 1);

        $this->actingAs($user);

        Livewire::test(Index::class)
            ->call('openInvoiceModal', $voucher->id)
            ->set('invoiceNumber', 'PDF-1')
            ->set('uen', '201912345A')
            ->set('bankName', 'DBS')
            ->set('accountName', 'Kampong Grocer')
            ->set('accountNumber', '123-456')
            ->call('saveInvoice');

        $invoice = MerchantAdminVoucherInvoice::query()->firstOrFail();
        $invoice->load(['merchant', 'generatedBy']);

        $html = view('pdf.merchant-admin-voucher-invoice', [
            'invoice' => $invoice,
            'merchant' => $invoice->merchant,
            'logoSrc' => null,
        ])->render();

        $this->assertStringContainsString('Kampong Grocer', $html);
        $this->assertStringContainsString('12 Market Street, Singapore, 048980', $html);
        $this->assertStringContainsString('Tel. No.: 6123 4567', $html);
        $this->assertStringContainsString('Email: hello@kampong.test', $html);
        $this->assertStringContainsString('Website: https://kampong.test', $html);
        $this->assertStringContainsString('Hope Village Kaki Bukit Recreation Centre', $html);
        $this->assertStringContainsString('Name & Signature', $html);
        $this->assertStringContainsString('HOPE INITIATIVE ALLIANCE', $html);
        $this->assertStringContainsString('7 Kaki Bukit Ave 3, #01-110, Singapore, 415814', $html);
        $this->assertStringContainsString('class="org-name">Kampong Grocer', $html);
        $this->assertStringContainsString('UEN : 201912345A', $html);
        $this->assertStringNotContainsString('XXXXXX', $html);
        $this->assertStringNotContainsString('class="org-name">Hope Village', $html);

        $this->actingAs($user)
            ->get(route('merchant.admin-voucher-invoices.pdf', $invoice))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        [$otherUser] = $this->actingMerchant();
        $this->actingAs($otherUser)
            ->get(route('merchant.admin-voucher-invoices.pdf', $invoice))
            ->assertForbidden();

        $this->actingAs($admin)
            ->get(route('admin.merchant-admin-voucher-invoices.pdf', $invoice))
            ->assertOk();

        $this->actingAs($admin)
            ->get(route('admin.merchant-admin-voucher-invoices.transaction-history-pdf', $invoice))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs($user)
            ->get(route('admin.merchant-admin-voucher-invoices.transaction-history-pdf', $invoice))
            ->assertForbidden();

        Livewire::actingAs($admin)
            ->test(AdminVoucherLedger::class)
            ->assertSee('Admin Vouchers')
            ->assertSee('Merchant Invoices')
            ->assertDontSee('PDF-1')
            ->set('ledgerSection', 'invoices')
            ->assertSee('PDF-1')
            ->assertSee('Kampong Grocer')
            ->assertSee('Mina Merchant')
            ->assertSee('Pdf Meal')
            ->assertSee('Invoice actions')
            ->assertSee(route('admin.merchant-admin-voucher-invoices.pdf', $invoice), false)
            ->assertSee(route('admin.merchant-admin-voucher-invoices.transaction-history-pdf', $invoice), false)
            ->set('ledgerSection', 'vouchers')
            ->assertDontSee('PDF-1');
    }

    public function test_merchant_invoices_on_the_ledger_are_paginated_without_a_scroll_box(): void
    {
        $admin = User::factory()->create(['user_type' => 'admin']);
        $merchant = Merchant::query()->create([
            'name' => 'Kampong Grocer',
            'is_active' => true,
        ]);

        foreach (range(1, 16) as $number) {
            $voucher = $this->createAdminVoucher($admin, "Meal {$number}", 'AVOU-PAGE-'.$number);
            MerchantAdminVoucherInvoice::query()->create([
                'invoice_number' => 'INV-PAGE-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                'merchant_id' => $merchant->id,
                'admin_voucher_id' => $voucher->id,
                'generated_by' => $admin->id,
                'voucher_name' => $voucher->name,
                'voucher_code' => $voucher->voucher_code,
                'redeemed_count' => 1,
                'cost_per_voucher' => 10,
                'amount' => 10,
                'bank_account' => [
                    'bank_name' => 'DBS',
                    'account_name' => 'Kampong Grocer',
                    'account_number' => '123-456',
                ],
                'generated_at' => now()->subMinutes(16 - $number),
            ]);
        }

        Livewire::actingAs($admin)
            ->test(AdminVoucherLedger::class)
            ->set('ledgerSection', 'invoices')
            ->assertSee('16 total')
            ->assertSee('INV-PAGE-16')
            ->assertDontSee('INV-PAGE-01')
            ->assertDontSee('max-h-[450px]')
            ->call('gotoPage', 2, 'invoicesPage')
            ->assertSee('INV-PAGE-01')
            ->assertDontSee('INV-PAGE-16');
    }

    private function finishedVoucher(User $admin, Merchant $merchant, string $name, string $code): AdminVoucher
    {
        $voucher = $this->createAdminVoucher($admin, $name, $code);
        $voucher->update([
            'is_active' => true,
            'valid_from' => now()->subMonth(),
            'valid_until' => now()->subDay(),
        ]);
        $voucher->merchants()->attach($merchant->id);

        return $voucher;
    }

    private function redeem(AdminVoucher $voucher, Merchant $merchant, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $member = User::factory()->create(['user_type' => 'member']);
            $member->adminVouchers()->attach($voucher->id, [
                'status' => 'redeemed',
                'claimed_at' => now(),
                'redeemed_at' => now(),
                'redeemed_at_merchant_id' => $merchant->id,
            ]);
        }
    }
}
