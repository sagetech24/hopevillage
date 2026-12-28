<?php

namespace App\Livewire\PointSystem;

use App\Models\ActivityType;
use App\Models\PointSystemConfig;
use App\Models\PointWalletResetRun;
use App\Models\Setting;
use App\Services\AnnualPointsResetService;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public $search = '';
    public $statusFilter = 'all';
    public $activityTypeFilter = '';
    public $showMessage = false;
    public $pointSystemEnabled = true;
    public bool $annualResetEnabled = true;

    protected $paginationTheme = 'tailwind';

    protected $listeners = ['point-system-toggled' => 'updatePointSystemState'];

    public function mount()
    {
        $this->showMessage = session()->has('message');
        $this->pointSystemEnabled = (bool) Setting::get('point_system_enabled', true);
        $this->annualResetEnabled = app(AnnualPointsResetService::class)->isEnabled();
    }

    public function toggleAnnualReset(): void
    {
        $user = auth()->user();
        if (! $user || (! $user->can('can_enable_disable_point_system') && ! $user->isSuperAdmin())) {
            abort(403, 'Unauthorized.');
        }

        $this->annualResetEnabled = ! $this->annualResetEnabled;
        Setting::set(
            AnnualPointsResetService::SETTING_ENABLED_KEY,
            $this->annualResetEnabled ? '1' : '0',
        );

        session()->flash(
            'message',
            $this->annualResetEnabled
                ? 'Annual wallet points reset enabled (runs every Jan 1 at 00:00 SGT).'
                : 'Annual wallet points reset disabled.',
        );
        $this->showMessage = true;
    }

    public function updatePointSystemState($enabled)
    {
        // Ensure we're getting a boolean value
        $this->pointSystemEnabled = (bool) $enabled;
    }

    public function updatingSearch()
    {
        $this->resetPage();
    }

    public function updatingStatusFilter()
    {
        $this->resetPage();
    }

    public function updatingActivityTypeFilter()
    {
        $this->resetPage();
    }

    public function edit($id)
    {
        return redirect()->route('admin.point-system.edit', $id);
    }

    public function delete($id)
    {
        $config = PointSystemConfig::findOrFail($id);
        $config->delete();
        
        session()->flash('message', 'Point System configuration deleted successfully.');
        $this->showMessage = true;
        $this->dispatch('point-system-deleted');
    }

    public function render()
    {
        $query = PointSystemConfig::with(['activityType', 'location', 'amenity']);

        if ($this->search) {
            $query->where(function ($q) {
                $q->where('description', 'like', '%' . $this->search . '%')
                  ->orWhere('points', 'like', '%' . $this->search . '%')
                  ->orWhereHas('activityType', function ($q) {
                      $q->where('name', 'like', '%' . $this->search . '%')
                        ->orWhere('description', 'like', '%' . $this->search . '%');
                  });
            });
        }

        if ($this->statusFilter !== 'all') {
            $query->where('is_active', $this->statusFilter === 'active');
        }

        if ($this->activityTypeFilter) {
            $query->where('activity_type_id', $this->activityTypeFilter);
        }

        $configs = $query->orderBy('created_at', 'desc')->paginate(10);
        $activityTypes = ActivityType::orderBy('name')->get();
        $resetService = app(AnnualPointsResetService::class);
        $annualResetRuns = PointWalletResetRun::query()
            ->orderByDesc('reset_year')
            ->limit(5)
            ->get();

        return view('livewire.point-system.index', [
            'configs' => $configs,
            'activityTypes' => $activityTypes,
            'nextAnnualResetAt' => $resetService->nextScheduledResetAt(),
            'annualResetTimezone' => $resetService->timezone(),
            'annualResetRuns' => $annualResetRuns,
        ])->layout('layouts.app');
    }
}

