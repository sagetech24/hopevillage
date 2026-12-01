<?php

namespace App\Livewire\Admin;

use App\Services\MemberRankingService;
use Livewire\Component;

class TopMembers extends Component
{
    public function placeholder()
    {
        return view('livewire.admin.partials.card-placeholder');
    }

    public function getTopMembersProperty()
    {
        return app(MemberRankingService::class)->topMembers(10);
    }

    public function render()
    {
        return view('livewire.admin.top-members', [
            'topMembers' => $this->topMembers,
        ]);
    }
}
