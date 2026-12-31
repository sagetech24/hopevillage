<?php

namespace App\Livewire\Members;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\ActivityType;
use App\Models\PointLog;
use App\Models\User;
use App\Services\PointsService;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use PasswordValidationRules;
    use WithPagination;

    public string $search = '';

    public string $typeOfWorkFilter = 'all'; // all | Migrant worker | Migrant domestic worker | Others

    public string $userTypeFilter = 'member'; // member | merchant_user

    public string $dateSort = 'desc'; // desc | asc

    public string $pointsSort = 'default'; // default | highest | lowest | top_20 | top_50 | rank_top_10 | rank_top_50 | rank_top_100 | active_30d | active_90d

    public bool $showMessage = false;

    // Password reset properties
    public ?int $selectedUserId = null;

    public string $password = '';

    public string $password_confirmation = '';

    public bool $showPasswordReset = false;

    /** @var int|null ID of member selected for "Update Email Address" modal. */
    public ?int $updateEmailUserId = null;

    private const VALID_USER_TYPES = ['member', 'merchant_user'];

    private const VALID_WORK_TYPES = ['all', 'empty', 'Migrant worker', 'Migrant domestic worker', 'Others'];

    private const VALID_POINTS_SORTS = ['default', 'highest', 'lowest', 'top_20', 'top_50', 'rank_top_10', 'rank_top_50', 'rank_top_100', 'active_30d', 'active_90d', 'rank_asc', 'rank_desc'];

    private const VALID_DATE_SORTS = ['desc', 'asc'];

    protected $paginationTheme = 'tailwind';

    protected $queryString = [
        'search' => ['as' => 'keyword', 'except' => '', 'history' => true],
        'userTypeFilter' => ['as' => 'user_type', 'except' => 'member', 'history' => true],
        'typeOfWorkFilter' => ['as' => 'work_type', 'except' => 'all', 'history' => true],
        'pointsSort' => ['as' => 'sort', 'except' => 'default', 'history' => true],
        'dateSort' => ['as' => 'date_sort', 'except' => 'desc', 'history' => true],
    ];

    protected $listeners = [
        'updateEmailModalClosed' => 'closeUpdateEmailModal',
    ];

    public function mount(): void
    {
        $this->showMessage = session()->has('message') || session()->has('error');
        $this->sanitizeFilters();

        // Check for password reset action in URL
        $action = request()->query('action');
        $userId = request()->query('userid');

        if ($action === 'password-reset' && $userId) {
            $this->selectedUserId = (int) $userId;
            $this->showPasswordReset = true;
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingTypeOfWorkFilter(): void
    {
        $this->resetPage();
    }

    public function updatingUserTypeFilter(): void
    {
        $this->resetPage();
    }

    public function updatingPointsSort(): void
    {
        $this->resetPage();
    }

    public function hasUrlFilterValues(): bool
    {
        return $this->membersIndexQueryParams() !== [];
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->userTypeFilter = 'member';
        $this->typeOfWorkFilter = 'all';
        $this->pointsSort = 'default';
        $this->dateSort = 'desc';
        $this->resetPage();
    }

    public function sortByDate(): void
    {
        $this->pointsSort = 'default';
        $this->dateSort = $this->dateSort === 'desc' ? 'asc' : 'desc';
        $this->resetPage();
    }

    public function sortByRank(): void
    {
        $this->pointsSort = $this->pointsSort === 'rank_asc' ? 'rank_desc' : 'rank_asc';
        $this->resetPage();
    }

    public function sortByPoints(): void
    {
        $this->pointsSort = $this->pointsSort === 'highest' ? 'lowest' : 'highest';
        $this->resetPage();
    }

    public function delete($userId): void
    {

        // Only allow admin users to delete members
        if (! auth()->user()->isAdmin()) {
            session()->flash('error', 'You do not have permission to delete members.');
            $this->showMessage = true;

            return;
        }

        $member = User::where('id', $userId)->firstOrFail();

        // Capture member details before deletion
        $memberDetails = [
            'id' => $member->id,
            'name' => $member->name,
            'email' => $member->email,
            'fin' => $member->fin,
        ];

        $member->delete(); // This will now perform a soft delete

        // Get admin user details
        $adminUser = auth()->user();

        session()->flash('message', 'Member has been deleted successfully. The member can be restored if needed.');
        $this->showMessage = true;

        Log::info('Member soft deleted successfully', [
            'admin_user' => [
                'id' => $adminUser->id,
                'name' => $adminUser->name,
                'email' => $adminUser->email,
            ],
            'deleted_member' => $memberDetails,
            'deleted_at' => now()->toIso8601String(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    public function openUpdateEmailModal(int $userId): void
    {
        if (! auth()->user()->isAdmin()) {
            session()->flash('error', 'You do not have permission to update member email.');
            $this->showMessage = true;

            return;
        }
        $this->updateEmailUserId = $userId;

    }

    public function closeUpdateEmailModal(): void
    {
        $this->updateEmailUserId = null;
        if (session()->has('message') || session()->has('error')) {
            $this->showMessage = true;
        }
    }

    public function triggerPasswordReset($userId)
    {
        // Only allow admin users to reset passwords
        if (! auth()->user()->isAdmin()) {
            session()->flash('error', 'You do not have permission to reset passwords.');
            $this->showMessage = true;

            return;
        }

        return $this->redirect(route('admin.members.index', $this->membersIndexQueryParams([
            'action' => 'password-reset',
            'userid' => $userId,
        ])), navigate: true);
    }

    public function cancelPasswordReset()
    {
        $this->selectedUserId = null;
        $this->password = '';
        $this->password_confirmation = '';
        $this->showPasswordReset = false;

        return $this->redirect(route('admin.members.index', $this->membersIndexQueryParams()), navigate: true);
    }

    public function resetPassword()
    {
        // Only allow admin users to reset passwords
        if (! auth()->user()->isAdmin()) {
            session()->flash('error', 'You do not have permission to reset passwords.');
            $this->showMessage = true;

            return;
        }

        // Validate password
        Validator::make([
            'password' => $this->password,
            'password_confirmation' => $this->password_confirmation,
        ], [
            'password' => $this->passwordRules(),
        ])->validate();

        // Find the user
        $user = User::where('id', $this->selectedUserId)->firstOrFail();

        // Update password
        $user->forceFill([
            'password' => Hash::make($this->password),
        ])->save();

        // Log the password reset action
        $adminUser = auth()->user();
        Log::info('Member password reset by administrator', [
            'admin_user' => [
                'id' => $adminUser->id,
                'name' => $adminUser->name,
                'email' => $adminUser->email,
            ],
            'member_user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'fin' => $user->fin,
            ],
            'reset_at' => now()->toIso8601String(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);

        // Reset form and show success message
        $this->password = '';
        $this->password_confirmation = '';
        $this->selectedUserId = null;
        $this->showPasswordReset = false;

        session()->flash('message', 'Password reset successfully.');
        $this->showMessage = true;

        return $this->redirect(route('admin.members.index', $this->membersIndexQueryParams()), navigate: true);
    }

    public function exportToCsv()
    {
        $members = $this->buildMembersQuery()->get();
        $activeDays = $this->activeMembersPeriodDays();
        $filename = $this->exportFilename();

        return Response::streamDownload(function () use ($members, $activeDays) {
            $handle = fopen('php://output', 'w');

            $headers = [
                'Name',
                'Email',
                'WhatsApp',
                'FIN',
                'User Type',
                'Type of Work',
                'Rank',
                'Points',
                'Date Registered',
            ];

            if ($activeDays !== null) {
                $headers[] = "Activities ({$activeDays}d)";
            }

            fputcsv($handle, $headers);

            foreach ($members as $member) {
                $row = [
                    $member->name ?? '',
                    $member->email ?? '',
                    $member->whatsapp_number ?? '',
                    $member->fin ?? '',
                    $member->user_type === 'merchant_user' ? 'Merchant User' : 'Member',
                    $member->type_of_work ?? 'N/A',
                    $member->member_rank ?? '',
                    $member->total_points ?? 0,
                    $member->created_at?->format('d M Y g:i A') ?? 'N/A',
                ];

                if ($activeDays !== null) {
                    $row[] = $member->period_activity_count ?? 0;
                }

                fputcsv($handle, $row);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return 'member'|'merchant_user'
     */
    private function resolvedUserTypeFilter(): string
    {
        return $this->userTypeFilter === 'merchant_user' ? 'merchant_user' : 'member';
    }

    /**
     * @return Builder<User>
     */
    private function buildMembersQuery(): Builder
    {
        $query = User::query()
            ->select('users.*')
            ->where('user_type', $this->resolvedUserTypeFilter());

        if ($this->resolvedUserTypeFilter() === 'member') {
            // Same ordering as MemberRankingService: lifetime points DESC, created_at ASC, id ASC.
            $query->selectSub(
                DB::table('users as r')
                    ->selectRaw('COUNT(*) + 1')
                    ->where('r.user_type', 'member')
                    ->whereNull('r.deleted_at')
                    ->whereRaw('(COALESCE(r.lifetime_points, 0) > COALESCE(users.lifetime_points, 0)
                        OR (COALESCE(r.lifetime_points, 0) = COALESCE(users.lifetime_points, 0)
                            AND (r.created_at < users.created_at
                                OR (r.created_at = users.created_at AND r.id < users.id))))'),
                'member_rank'
            );
        }

        if ($this->search !== '') {
            $s = '%'.$this->search.'%';
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', $s)
                    ->orWhere('email', 'like', $s)
                    ->orWhere('fin', 'like', $s)
                    ->orWhere('whatsapp_number', 'like', $s);
            });
        }

        if ($this->typeOfWorkFilter === 'empty') {
            $query->whereNull('type_of_work');
        } elseif ($this->typeOfWorkFilter === 'Others') {
            $query->whereNotNull('type_of_work')
                ->whereNotIn('type_of_work', ['Migrant worker', 'Migrant domestic worker']);
        } elseif ($this->typeOfWorkFilter !== 'all') {
            $query->where('type_of_work', $this->typeOfWorkFilter);
        }

        if ($this->pointsSort === 'rank_asc') {
            $query->orderByDesc('lifetime_points')->orderBy('created_at')->orderBy('id');
        } elseif ($this->pointsSort === 'rank_desc') {
            $query->orderBy('lifetime_points')->orderByDesc('created_at')->orderByDesc('id');
        } elseif ($this->pointsSort === 'highest') {
            $query->orderByDesc('total_points');
        } elseif ($this->pointsSort === 'lowest') {
            $query->orderBy('total_points', 'asc');
        } elseif ($this->pointsSort === 'top_20') {
            $topIds = (clone $query)->orderByDesc('total_points')->limit(20)->pluck('id');
            $query->whereIn('id', $topIds)->orderByDesc('total_points');
        } elseif ($this->pointsSort === 'top_50') {
            $topIds = (clone $query)->orderByDesc('total_points')->limit(50)->pluck('id');
            $query->whereIn('id', $topIds)->orderByDesc('total_points');
        } elseif ($this->rankTopLimit() !== null) {
            $this->applyRankTopSort($query, (int) $this->rankTopLimit());
        } elseif (in_array($this->pointsSort, ['active_30d', 'active_90d'], true)) {
            $this->applyActiveMembersSort($query, (int) $this->activeMembersPeriodDays());
        } else {
            if ($this->dateSort === 'asc') {
                $query->orderBy('created_at', 'asc');
            } else {
                $query->orderByDesc('created_at');
            }
        }

        return $query;
    }

    /**
     * Keep the current filtered set's top N members by rank.
     *
     * Rank matches MemberRankingService: lifetime points DESC, then earlier
     * registration, then lower id.
     *
     * @param  Builder<User>  $query
     */
    private function applyRankTopSort(Builder $query, int $limit): void
    {
        $topIds = (clone $query)
            ->orderByDesc('lifetime_points')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $query->whereIn('id', $topIds)
            ->orderByDesc('lifetime_points')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    /**
     * Members with activity in the last N days, ranked by activity count.
     *
     * @param  Builder<User>  $query
     */
    private function applyActiveMembersSort(Builder $query, int $days): void
    {
        $since = now()->subDays($days);
        $resetTypeId = $this->annualResetActivityTypeId();

        $scope = function (Builder $activities) use ($since, $resetTypeId) {
            $activities->where('activity_time', '>=', $since);

            if ($resetTypeId) {
                $activities->where('member_activities.activity_type_id', '!=', $resetTypeId);
            }
        };

        $query->whereHas('memberActivities', $scope)
            ->withCount([
                'memberActivities as period_activity_count' => $scope,
            ])
            ->orderByDesc('period_activity_count')
            ->orderByDesc('total_points');
    }

    public function activeMembersPeriodDays(): ?int
    {
        return match ($this->pointsSort) {
            'active_30d' => 30,
            'active_90d' => 90,
            default => null,
        };
    }

    public function rankTopLimit(): ?int
    {
        return match ($this->pointsSort) {
            'rank_top_10' => 10,
            'rank_top_50' => 50,
            'rank_top_100' => 100,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function membersIndexQueryParams(array $extra = []): array
    {
        $params = array_filter([
            'keyword' => $this->search !== '' ? $this->search : null,
            'user_type' => $this->userTypeFilter !== 'member' ? $this->userTypeFilter : null,
            'work_type' => $this->typeOfWorkFilter !== 'all' ? $this->typeOfWorkFilter : null,
            'sort' => $this->pointsSort !== 'default' ? $this->pointsSort : null,
            'date_sort' => $this->dateSort !== 'desc' ? $this->dateSort : null,
        ], fn ($value) => $value !== null);

        return array_merge($params, $extra);
    }

    private function exportFilename(): string
    {
        $stamp = now()->format('Y-m-d-His');

        return match ($this->pointsSort) {
            'active_30d' => "top-30-day-active-members-{$stamp}.csv",
            'active_90d' => "top-90-day-active-members-{$stamp}.csv",
            'rank_top_10' => "top-10-ranked-members-{$stamp}.csv",
            'rank_top_50' => "top-50-ranked-members-{$stamp}.csv",
            'rank_top_100' => "top-100-ranked-members-{$stamp}.csv",
            default => ($this->resolvedUserTypeFilter() === 'merchant_user' ? 'merchant-users-' : 'members-').$stamp.'.csv',
        };
    }

    private function sanitizeFilters(): void
    {
        if (! in_array($this->userTypeFilter, self::VALID_USER_TYPES, true)) {
            $this->userTypeFilter = 'member';
        }

        if (! in_array($this->typeOfWorkFilter, self::VALID_WORK_TYPES, true)) {
            $this->typeOfWorkFilter = 'all';
        }

        if (! in_array($this->pointsSort, self::VALID_POINTS_SORTS, true)) {
            $this->pointsSort = 'default';
        }

        if (! in_array($this->dateSort, self::VALID_DATE_SORTS, true)) {
            $this->dateSort = 'desc';
        }
    }

    private function annualResetActivityTypeId(): ?int
    {
        $id = ActivityType::where('name', PointsService::ACTIVITY_ANNUAL_POINTS_RESET)->value('id');

        return $id ? (int) $id : null;
    }

    public function render()
    {
        $members = $this->buildMembersQuery()->paginate(10);

        $expiredByUser = [];
        $resetTypeId = $this->resolvedUserTypeFilter() === 'member' ? $this->annualResetActivityTypeId() : null;
        if ($resetTypeId && $members->isNotEmpty()) {
            $expiredByUser = PointLog::query()
                ->where('activity_type_id', $resetTypeId)
                ->whereIn('user_id', $members->pluck('id')->all())
                ->groupBy('user_id')
                ->selectRaw('user_id, SUM(points) as net_points')
                ->pluck('net_points', 'user_id')
                ->map(fn ($net) => max(0, -(int) $net))
                ->all();
        }

        $selectedUser = null;
        if ($this->showPasswordReset && $this->selectedUserId) {
            $selectedUser = User::where('id', $this->selectedUserId)->first();
        }

        return view('livewire.members.index', [
            'members' => $members,
            'expiredByUser' => $expiredByUser,
            'selectedUser' => $selectedUser,
        ])->layout('layouts.app');
    }
}
