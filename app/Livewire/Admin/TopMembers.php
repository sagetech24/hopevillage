<?php

namespace App\Livewire\Admin;

use App\Models\PointLog;
use App\Services\MemberRankingService;
use App\Services\PointsService;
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
        $topMembers = $this->topMembers;
        $memberIds = $topMembers->pluck('id')->all();

        [$redeemedByUser, $expiredByUser] = $this->summarizeNonLifetimeMovements($memberIds);

        return view('livewire.admin.top-members', [
            'topMembers' => $topMembers,
            'redeemedByUser' => $redeemedByUser,
            'expiredByUser' => $expiredByUser,
        ]);
    }

    /**
     * Compute net redeemed and expired points per displayed member in a single batched query.
     *
     * @param  list<int>  $memberIds
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    private function summarizeNonLifetimeMovements(array $memberIds): array
    {
        if ($memberIds === []) {
            return [[], []];
        }

        $rows = PointLog::query()
            ->join('activity_types', 'activity_types.id', '=', 'point_logs.activity_type_id')
            ->whereIn('point_logs.user_id', $memberIds)
            ->whereIn('activity_types.name', PointsService::NON_LIFETIME_ACTIVITY_TYPES)
            ->groupBy('point_logs.user_id', 'activity_types.name')
            ->selectRaw('point_logs.user_id as user_id, activity_types.name as activity_name, SUM(point_logs.points) as net_points')
            ->get();

        $redemptionNet = [];
        $expiredNet = [];

        foreach ($rows as $row) {
            $userId = (int) $row->user_id;
            $net = (int) $row->net_points;

            if ($row->activity_name === PointsService::ACTIVITY_ANNUAL_POINTS_RESET) {
                $expiredNet[$userId] = ($expiredNet[$userId] ?? 0) + $net;
            } elseif (in_array($row->activity_name, PointsService::REDEMPTION_ACTIVITY_TYPES, true)) {
                $redemptionNet[$userId] = ($redemptionNet[$userId] ?? 0) + $net;
            }
        }

        $redeemedByUser = [];
        foreach ($redemptionNet as $userId => $net) {
            $redeemedByUser[$userId] = max(0, -$net);
        }

        $expiredByUser = [];
        foreach ($expiredNet as $userId => $net) {
            $expiredByUser[$userId] = max(0, -$net);
        }

        return [$redeemedByUser, $expiredByUser];
    }
}
