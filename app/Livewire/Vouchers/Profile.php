<?php

namespace App\Livewire\Vouchers;

use App\Models\Voucher;
use Livewire\Component;
use Livewire\WithPagination;

class Profile extends Component
{
    use WithPagination;

    public $voucherCode;

    public $voucher;

    public string $claimedMemberSearch = '';

    public string $redeemedMemberSearch = '';

    public string $engagementTab = 'claimed';

    protected $paginationTheme = 'tailwind';

    public function mount($voucher_code)
    {
        $this->voucherCode = $voucher_code;
        $this->loadVoucher();
    }

    public function updatedClaimedMemberSearch(): void
    {
        $this->resetPage('claimedPage');
    }

    public function updatedRedeemedMemberSearch(): void
    {
        $this->resetPage('redeemedPage');
    }

    public function loadVoucher()
    {
        $this->voucher = Voucher::with('merchant')
            ->where('voucher_code', $this->voucherCode)
            ->firstOrFail();
    }

    public function getClaimedMembersTotalProperty(): int
    {
        return $this->voucher->users()
            ->wherePivot('status', 'claimed')
            ->count();
    }

    public function getRedeemedMembersTotalProperty(): int
    {
        return $this->voucher->users()
            ->wherePivot('status', 'redeemed')
            ->count();
    }

    public function getClaimedMembersProperty()
    {
        $query = $this->voucher->users()
            ->wherePivot('status', 'claimed');

        $search = trim($this->claimedMemberSearch);
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', '%'.$search.'%')
                    ->orWhere('users.email', 'like', '%'.$search.'%')
                    ->orWhere('users.fin', 'like', '%'.$search.'%')
                    ->orWhere('users.qr_code', 'like', '%'.$search.'%');
            });
        }

        return $query
            ->orderBy('user_voucher.claimed_at', 'desc')
            ->paginate(10, pageName: 'claimedPage')
            ->through(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'fin' => $user->fin,
                    'qr_code' => $user->qr_code,
                    'claimed_at' => $user->pivot->claimed_at,
                ];
            });
    }

    public function getRedeemedMembersProperty()
    {
        $query = $this->voucher->users()
            ->wherePivot('status', 'redeemed');

        $search = trim($this->redeemedMemberSearch);
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', '%'.$search.'%')
                    ->orWhere('users.email', 'like', '%'.$search.'%')
                    ->orWhere('users.fin', 'like', '%'.$search.'%')
                    ->orWhere('users.qr_code', 'like', '%'.$search.'%');
            });
        }

        return $query
            ->orderBy('user_voucher.redeemed_at', 'desc')
            ->paginate(10, pageName: 'redeemedPage')
            ->through(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'fin' => $user->fin,
                    'qr_code' => $user->qr_code,
                    'claimed_at' => $user->pivot->claimed_at,
                    'redeemed_at' => $user->pivot->redeemed_at,
                ];
            });
    }

    public function render()
    {
        return view('livewire.vouchers.profile', [
            'voucher' => $this->voucher,
            'claimedMembers' => $this->claimedMembers,
            'redeemedMembers' => $this->redeemedMembers,
            'claimedMembersTotal' => $this->claimedMembersTotal,
            'redeemedMembersTotal' => $this->redeemedMembersTotal,
        ])->layout('layouts.app');
    }
}
