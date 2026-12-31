<?php

namespace App\Livewire\PointSystem;

use App\Models\ActivityType;
use App\Models\PointSystemConfig;
use App\Models\PointWalletResetRun;
use App\Models\Setting;
use App\Services\AnnualPointsResetService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;

class Index extends Component
{
    use WithPagination;

    public $search = '';
    public $statusFilter = 'all';
    public $activityTypeFilter = '';
    public $showMessage = false;
    public $pointSystemEnabled = true;
    public bool $annualResetEnabled = true;

    public bool $showExtensionForm = false;

    public string $extensionDate = '';

    public string $extensionReason = '';

    public bool $showResetPasswordModal = false;

    public string $resetPasswordAction = '';

    public string $resetPassword = '';

    protected $paginationTheme = 'tailwind';

    protected $listeners = ['point-system-toggled' => 'updatePointSystemState'];

    public function mount()
    {
        $this->showMessage = session()->has('message');
        $this->pointSystemEnabled = (bool) Setting::get('point_system_enabled', true);
        $this->annualResetEnabled = app(AnnualPointsResetService::class)->isEnabled();
    }

    private function authorizeResetManagement(): void
    {
        $user = auth()->user();
        if (! $user || (! $user->can('can_enable_disable_point_system') && ! $user->isSuperAdmin())) {
            abort(403, 'Unauthorized.');
        }
    }

    public function openExtensionForm(): void
    {
        $this->authorizeResetManagement();

        $service = app(AnnualPointsResetService::class);
        $year = $service->extendableResetYear();
        $extension = $service->extensionFor($year);

        $this->resetValidation(['extensionDate', 'extensionReason']);
        $this->extensionDate = $extension?->extended_until->toDateString() ?? $year.'-03-31';
        $this->extensionReason = $extension?->reason ?? '';
        $this->showExtensionForm = true;
    }

    public function requestSaveExtension(): void
    {
        $this->authorizeResetManagement();
        $this->validateExtension();

        $service = app(AnnualPointsResetService::class);
        try {
            $service->assertExtensionCanBeSaved($service->extendableResetYear(), $this->extensionDate, $this->extensionReason);
        } catch (\InvalidArgumentException $e) {
            $this->addError('extensionDate', $e->getMessage());

            return;
        }

        $this->openResetPasswordModal('save_extension');
    }

    public function requestRemoveExtension(): void
    {
        $this->authorizeResetManagement();
        $this->openResetPasswordModal('remove_extension');
    }

    public function openAnnualResetPasswordModal(): void
    {
        $this->authorizeAnnualResetToggle();
        $this->openResetPasswordModal('toggle_auto_reset');
    }

    public function closeResetPasswordModal(): void
    {
        $this->showResetPasswordModal = false;
        $this->resetPasswordAction = '';
        $this->resetPassword = '';
        $this->resetValidation(['resetPassword']);
    }

    public function confirmResetPassword(): void
    {
        if (! in_array($this->resetPasswordAction, ['toggle_auto_reset', 'save_extension', 'remove_extension'], true)) {
            abort(403, 'Unauthorized.');
        }

        if ($this->resetPasswordAction === 'toggle_auto_reset') {
            $this->authorizeAnnualResetToggle();
        } else {
            $this->authorizeResetManagement();
        }

        $this->validate([
            'resetPassword' => ['required', 'string'],
        ], [], ['resetPassword' => 'password']);

        $user = auth()->user();
        if (! $this->passwordMatches($user?->getRawOriginal('password'), $this->resetPassword)) {
            $this->resetPassword = '';
            $this->addError('resetPassword', 'The password is incorrect.');

            return;
        }

        $action = $this->resetPasswordAction;
        $this->closeResetPasswordModal();

        match ($action) {
            'toggle_auto_reset' => $this->toggleAnnualReset(),
            'save_extension' => $this->saveExtension(),
            'remove_extension' => $this->removeExtension(),
        };
    }

    private function openResetPasswordModal(string $action): void
    {
        $this->resetValidation(['resetPassword']);
        $this->resetPassword = '';
        $this->resetPasswordAction = $action;
        $this->showResetPasswordModal = true;
    }

    private function validateExtension(): void
    {
        $this->validate([
            'extensionDate' => ['required', 'date_format:Y-m-d'],
            'extensionReason' => ['required', 'string', 'max:500'],
        ], [], ['extensionDate' => 'last day to use points', 'extensionReason' => 'reason']);
    }

    private function saveExtension(): void
    {
        $this->validateExtension();

        $service = app(AnnualPointsResetService::class);
        $year = $service->extendableResetYear();

        try {
            $service->saveExtension($year, $this->extensionDate, $this->extensionReason, auth()->user());
        } catch (\InvalidArgumentException $e) {
            $this->addError('extensionDate', $e->getMessage());

            return;
        }

        $this->showExtensionForm = false;
        session()->flash('message', "The {$year} reset was extended.");
        $this->showMessage = true;
    }

    private function removeExtension(): void
    {
        $service = app(AnnualPointsResetService::class);
        $year = $service->extendableResetYear();

        try {
            $service->removeExtension($year, auth()->user());
        } catch (\InvalidArgumentException $e) {
            $this->addError('extensionDate', $e->getMessage());

            return;
        }

        $this->showExtensionForm = false;
        session()->flash('message', "The {$year} reset extension was removed.");
        $this->showMessage = true;
    }

    private function toggleAnnualReset(): void
    {
        $previous = $this->annualResetEnabled;
        $this->annualResetEnabled = ! $previous;
        Setting::set(
            AnnualPointsResetService::SETTING_ENABLED_KEY,
            $this->annualResetEnabled ? '1' : '0',
        );

        Log::info('Annual wallet points reset setting updated.', [
            'enabled' => $this->annualResetEnabled,
            'previous_enabled' => $previous,
            'admin_id' => auth()->id(),
            'admin_email' => auth()->user()?->email,
        ]);

        session()->flash(
            'message',
            $this->annualResetEnabled
                ? 'Annual wallet points reset enabled.'
                : 'Annual wallet points reset disabled.',
        );
        $this->showMessage = true;
    }

    private function authorizeAnnualResetToggle(): void
    {
        if (! auth()->user()?->isSuperAdmin()) {
            abort(403, 'Unauthorized.');
        }
    }

    private function passwordMatches(mixed $hash, string $password): bool
    {
        if (! is_string($hash) || $hash === '') {
            return false;
        }

        try {
            return Hash::check($password, $hash);
        } catch (RuntimeException) {
            return password_verify($password, $hash);
        }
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
        $pendingYear = $resetService->pendingResetYear();
        $extendableYear = $resetService->extendableResetYear();
        $annualResetRuns = PointWalletResetRun::query()
            ->orderByDesc('reset_year')
            ->limit(5)
            ->get();

        return view('livewire.point-system.index', [
            'configs' => $configs,
            'activityTypes' => $activityTypes,
            'nextAnnualResetAt' => $resetService->nextScheduledResetAt(),
            'pendingResetYear' => $pendingYear,
            'resetOverdue' => $resetService->isOverdue($pendingYear),
            'extendableYear' => $extendableYear,
            'resetExtension' => $resetService->extensionFor($extendableYear),
            'annualResetTimezone' => $resetService->timezone(),
            'annualResetRuns' => $annualResetRuns,
        ])->layout('layouts.app');
    }
}

