<?php

namespace App\Livewire\Admin;

use App\Models\ActivityType;
use App\Models\MemberActivity;
use App\Services\PointsService;
use Livewire\Component;

class RecentActivity extends Component
{
    public function placeholder()
    {
        return view('livewire.admin.partials.card-placeholder');
    }

    public function getRecentActivitiesProperty()
    {
        return MemberActivity::with(['user', 'activityType', 'location'])
            ->whereNotIn('activity_type_id', ActivityType::query()
                ->select('id')
                ->where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET))
            ->orderBy('activity_time', 'desc')
            ->take(5)
            ->get();
    }

    public function render()
    {
        return view('livewire.admin.recent-activity', [
            'recentActivities' => $this->recentActivities,
        ]);
    }
}
