<?php

namespace App\Livewire\Raffle;

use App\Models\Event;
use App\Models\EventRegistration;
use App\Models\User;
use Livewire\Component;

class RouletteV2 extends Component
{
    public string $source = 'range'; // range | members_fin | members_qr_code | event_attendees

    public ?int $rangeStart = 1;

    public ?int $rangeEnd = 10;

    public ?int $selectedEventId = null;

    /** When true, load all event attendees regardless of type of work. Default for Event Attendees. */
    public bool $typeOfWorkAll = true;

    /** Selected type_of_work values when typeOfWorkAll is false. */
    public array $selectedTypeOfWork = [];

    /** Fixed type of work options to display as checkboxes (excluding "All"). */
    public const TYPE_OF_WORK_OPTIONS = [
        'Highest points - Top 20%',
        'Migrant worker',
        'Migrant domestic worker',
        'Others',
    ];

    /** @var array<int, string> */
    public array $entries = [];

    /**
     * Full pool snapshot for the current `source` (excluding persisted exclusions for event attendees).
     * Used to restore `$entries` after winners/rejected are cleared.
     */
    public array $baseEntries = [];

    /** @var array<string, int> Map of QR code => total_points for top 20 mode */
    public array $top20PointsByQr = [];

    public ?string $winner = null;

    public ?int $winnerIndex = null;

    public ?array $latestWinner = null; // Store latest winner with member details

    /** @var array<int, array{place:int,value:string,member:array|null}> */
    public array $winners = [];

    /** @var array<int, array{place:int,value:string,member:array|null}> */
    public array $rejected = [];

    /** QR codes excluded from the pool (localStorage sync + confirm) for event attendees. */
    public array $persistedExcludedQrs = [];

    /** Full attendee QR list before persisted exclusions; used when re-applying exclusions. */
    public array $rawEventAttendeeEntries = [];

    public ?string $selectedEventEndIso = null;

    public ?string $selectedEventQrCode = null;

    /** @var array<int, array{id:int,title:string,attendee_count:int,end_date_iso:?string,event_qr_code:?string}> */
    public array $events = [];

    private function applyQueryParamsToState(): void
    {
        $type = request()->query('type');
        $eventId = request()->query('event_id');
        $entrySource = request()->query('entry_source');

        if (! is_string($type) || trim($type) === '') {
            return;
        }

        $type = trim($type);

        if ($type === 'number_range') {
            $this->source = 'range';

            return;
        }

        if ($type === 'fin-nirc') {
            $this->source = 'members_fin';

            return;
        }

        if ($type === 'qr_code') {
            $this->source = 'members_qr_code';

            return;
        }

        if ($type === 'event_attendees') {
            $this->source = 'event_attendees';
            $this->selectedEventId = is_numeric($eventId) ? (int) $eventId : null;

            // Default behavior: "all" => include all type_of_work values.
            if (! is_string($entrySource) || trim($entrySource) === '' || $entrySource === 'all') {
                $this->typeOfWorkAll = true;
                $this->selectedTypeOfWork = [];

                return;
            }

            $slugToLabel = [
                'top20' => self::TYPE_OF_WORK_OPTIONS[0] ?? 'Highest points - Top 20%',
                'migrant_worker' => 'Migrant worker',
                'migrant_domestic_worker' => 'Migrant domestic worker',
                'others' => 'Others',
            ];

            $label = $slugToLabel[$entrySource] ?? null;
            if (! $label) {
                // Unknown entry_source => fall back to all.
                $this->typeOfWorkAll = true;
                $this->selectedTypeOfWork = [];

                return;
            }

            $this->typeOfWorkAll = false;
            $this->selectedTypeOfWork = [$label];
        }
    }

    private function getEntrySourceSlugForCurrentState(): string
    {
        if ($this->typeOfWorkAll || empty($this->selectedTypeOfWork)) {
            return 'all';
        }

        $label = $this->selectedTypeOfWork[0] ?? null;
        if ($label === self::TYPE_OF_WORK_OPTIONS[0]) {
            return 'top20';
        }
        if ($label === 'Migrant worker') {
            return 'migrant_worker';
        }
        if ($label === 'Migrant domestic worker') {
            return 'migrant_domestic_worker';
        }
        if ($label === 'Others') {
            return 'others';
        }

        return 'all';
    }

    private function dispatchRaffleUrlUpdate(): void
    {
        $params = [];

        if ($this->source === 'range') {
            $params['type'] = 'number_range';
        } elseif ($this->source === 'members_fin') {
            $params['type'] = 'fin-nirc';
        } elseif ($this->source === 'members_qr_code') {
            $params['type'] = 'qr_code';
        } elseif ($this->source === 'event_attendees') {
            $params['type'] = 'event_attendees';
            $params['event_id'] = $this->selectedEventId;
            $params['entry_source'] = $this->getEntrySourceSlugForCurrentState();
        }

        $params = collect($params)
            ->filter(fn ($v) => $v !== null && $v !== '')
            ->all();

        $this->dispatch('raffle-url-update', params: $params);
    }

    public function mount(): void
    {
        $this->applyQueryParamsToState();

        $attendeeFilter = fn ($q) => $q->where('status', 'attended')->whereNotNull('user_id');

        $this->events = Event::query()
            ->where('status', 'published')
            ->where('end_date', '>=', now())
            ->whereHas('registrations', $attendeeFilter)
            ->withCount(['registrations as attendee_count' => $attendeeFilter])
            ->orderByDesc('start_date')
            ->get(['id', 'title', 'end_date', 'event_code'])
            ->map(fn (Event $e) => [
                'id' => $e->id,
                'title' => $e->title,
                'attendee_count' => (int) $e->attendee_count,
                'end_date_iso' => $e->end_date?->toIso8601String(),
                'event_qr_code' => (string) ($e->event_code ?? ''),
            ])
            ->all();

        if ($this->source === 'event_attendees' && ! $this->selectedEventId) {
            // Avoid validation error when someone visits ?type=event_attendees without event_id.
            $this->entries = [];
            $this->dispatchRaffleUrlUpdate();

            return;
        }

        $this->loadEntries();
        $this->dispatchRaffleUrlUpdate();
    }

    public function updatedSource(): void
    {
        $this->resetWinners();
        if ($this->source !== 'event_attendees') {
            $this->persistedExcludedQrs = [];
            $this->rawEventAttendeeEntries = [];
            $this->selectedEventEndIso = null;
            $this->selectedEventQrCode = null;
        }
        $this->loadEntries();
        $this->dispatchRaffleUrlUpdate();
    }

    public function updatedRangeStart(): void
    {
        if ($this->source === 'range' && $this->rangeStart !== null && $this->rangeEnd !== null) {
            if ($this->rangeStart >= 1 && $this->rangeEnd >= 1) {
                $this->resetWinners();
                $this->loadEntries();
            }
        }
    }

    public function updatedRangeEnd(): void
    {
        if ($this->source === 'range' && $this->rangeStart !== null && $this->rangeEnd !== null) {
            if ($this->rangeStart >= 1 && $this->rangeEnd >= 1) {
                $this->resetWinners();
                $this->loadEntries();
            }
        }
    }

    public function updatedSelectedEventId(): void
    {
        if ($this->source === 'event_attendees' && $this->selectedEventId) {
            $this->typeOfWorkAll = true;
            $this->selectedTypeOfWork = [];
            $this->persistedExcludedQrs = [];
            $this->rawEventAttendeeEntries = [];
            $this->resetWinners();
            $this->loadEntries();
        } elseif ($this->source === 'event_attendees' && ! $this->selectedEventId) {
            $this->entries = [];
            $this->typeOfWorkAll = true;
            $this->selectedTypeOfWork = [];
            $this->persistedExcludedQrs = [];
            $this->rawEventAttendeeEntries = [];
            $this->selectedEventEndIso = null;
            $this->selectedEventQrCode = null;
            $this->resetWinners();
        }

        $this->dispatchRaffleUrlUpdate();
    }

    public function updatedTypeOfWorkAll(): void
    {
        if ($this->source === 'event_attendees' && $this->selectedEventId) {
            if ($this->typeOfWorkAll) {
                $this->selectedTypeOfWork = [];
            }
            $this->resetWinners();
            $this->loadEntries();
        }

        if ($this->source === 'event_attendees') {
            $this->dispatchRaffleUrlUpdate();
        }
    }

    public function updatedSelectedTypeOfWork(): void
    {
        if ($this->source === 'event_attendees' && $this->selectedEventId) {
            $top20Label = self::TYPE_OF_WORK_OPTIONS[0];
            if (in_array($top20Label, $this->selectedTypeOfWork, true)) {
                // When Top 20% is selected, clear other selections
                $this->selectedTypeOfWork = [$top20Label];
            }
            $this->resetWinners();
            $this->loadEntries();
        }

        if ($this->source === 'event_attendees') {
            $this->dispatchRaffleUrlUpdate();
        }
    }

    public function loadEntries(): void
    {
        $this->resetValidation();
        $this->resetWinners();
        $this->entries = [];
        $this->baseEntries = [];
        $this->top20PointsByQr = [];

        if ($this->source === 'range') {
            $this->validate([
                'rangeStart' => ['required', 'integer', 'min:1'],
                'rangeEnd' => ['required', 'integer', 'min:1'],
            ]);

            if ($this->rangeStart > $this->rangeEnd) {
                $this->addError('rangeEnd', 'End must be greater than or equal to start.');

                return;
            }

            $count = ($this->rangeEnd - $this->rangeStart) + 1;
            if ($count > 500) {
                $this->addError('rangeEnd', 'Range is too large (max 500).');

                return;
            }

            $this->entries = collect(range($this->rangeStart, $this->rangeEnd))
                ->map(fn ($n) => (string) $n)
                ->values()
                ->all();

            $this->baseEntries = $this->entries;

            $this->dispatch('entries-loaded');

            return;
        }

        if ($this->source === 'members_fin') {
            $this->entries = User::query()
                ->where('user_type', 'member')
                ->whereNotNull('fin')
                ->where('fin', '!=', '')
                ->orderBy('fin')
                ->pluck('fin')
                ->map(fn ($v) => (string) $v)
                ->unique()
                ->values()
                ->all();

            $this->baseEntries = $this->entries;

            $this->dispatch('entries-loaded');

            return;
        }

        if ($this->source === 'members_qr_code') {
            $this->entries = User::query()
                ->where('user_type', 'member')
                ->whereNotNull('qr_code')
                ->where('qr_code', '!=', '')
                ->orderBy('qr_code')
                ->pluck('qr_code')
                ->map(fn ($v) => (string) $v)
                ->unique()
                ->values()
                ->all();

            $this->baseEntries = $this->entries;

            $this->dispatch('entries-loaded');

            return;
        }

        if ($this->source === 'event_attendees') {
            $this->validate([
                'selectedEventId' => ['required', 'integer'],
            ]);

            $eventMeta = Event::query()
                ->whereKey($this->selectedEventId)
                ->first(['id', 'end_date', 'event_code']);
            $this->selectedEventEndIso = $eventMeta?->end_date?->toIso8601String() ?? '';
            $this->selectedEventQrCode = (string) ($eventMeta?->event_code ?? '');

            $top20Label = self::TYPE_OF_WORK_OPTIONS[0];
            $isTop20Selected = in_array($top20Label, $this->selectedTypeOfWork, true);

            $query = EventRegistration::query()
                ->where('event_id', $this->selectedEventId)
                ->where('status', 'attended')
                ->whereNotNull('user_id')
                ->with('user:id,qr_code,type_of_work,total_points');

            if ($isTop20Selected) {

                $desiredPercentage = 0.2; // 20% of the result
                $registrations = $query
                    ->whereHas('user', fn ($q) => $q->whereNotNull('total_points'))
                    ->get()
                    ->sortByDesc(fn (EventRegistration $r) => $r->user?->total_points ?? 0);

                $takeCount = (int) ceil($registrations->count() * $desiredPercentage);
                $registrations = $registrations->take($takeCount);

                $qrCodes = $registrations
                    ->map(fn (EventRegistration $r) => $r->user?->qr_code)
                    ->filter(fn ($qrCode) => is_string($qrCode) && trim($qrCode) !== '')
                    ->map(fn ($qrCode) => strtoupper(trim($qrCode)))
                    ->unique()
                    ->values();

                $this->rawEventAttendeeEntries = $qrCodes->all();
                $this->applyPersistedExclusionsToEventEntries();

                $this->top20PointsByQr = $registrations
                    ->mapWithKeys(function (EventRegistration $r) {
                        $qr = $r->user?->qr_code;
                        if (! is_string($qr) || trim($qr) === '') {
                            return [];
                        }

                        $normalizedQr = strtoupper(trim($qr));
                        $points = (int) ($r->user?->total_points ?? 0);

                        return [$normalizedQr => $points];
                    })
                    ->toArray();

                $this->dispatch('entries-loaded');

                return;
            }

            if (! $this->typeOfWorkAll && ! empty($this->selectedTypeOfWork)) {
                $query->whereHas('user', fn ($q) => $q->whereIn('type_of_work', $this->selectedTypeOfWork));
            }

            $qrCodes = $query
                ->get()
                ->map(fn (EventRegistration $r) => $r->user?->qr_code)
                ->filter(fn ($qrCode) => is_string($qrCode) && trim($qrCode) !== '')
                ->map(fn ($qrCode) => strtoupper(trim($qrCode)))
                ->unique()
                ->values();

            $this->rawEventAttendeeEntries = $qrCodes->all();
            $this->applyPersistedExclusionsToEventEntries();

            $this->dispatch('entries-loaded');

            return;
        }
    }

    /**
     * Search attended members of the selected event for the exclude-members modal.
     *
     * @return array<int, array{qr_code:string,name:string,email:string,fin:string,whatsapp_number:string}>
     */
    public function searchEventAttendeesForExclusion(string $search = ''): array
    {
        if ($this->source !== 'event_attendees' || ! $this->selectedEventId) {
            return [];
        }

        $search = trim($search);

        $registrations = EventRegistration::query()
            ->where('event_id', $this->selectedEventId)
            ->where('status', 'attended')
            ->whereNotNull('user_id')
            ->whereHas('user', function ($q) use ($search) {
                $q->where('user_type', 'member')
                    ->whereNotNull('qr_code')
                    ->where('qr_code', '!=', '');

                if ($search !== '') {
                    $like = '%'.$search.'%';
                    $q->where(function ($inner) use ($like) {
                        $inner->where('name', 'like', $like)
                            ->orWhere('qr_code', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('fin', 'like', $like);
                    });
                }
            })
            ->with('user:id,name,email,qr_code,fin,whatsapp_number')
            ->limit(20)
            ->get();

        return $registrations
            ->map(fn (EventRegistration $registration) => $this->formatAttendeeForExclusion($registration))
            ->filter()
            ->unique('qr_code')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Resolve stored excluded QR codes to attendee details for the modal and summary.
     *
     * @param  array<int, mixed>  $qrCodes
     * @return array<int, array{qr_code:string,name:string,email:string,fin:string,whatsapp_number:string}>
     */
    public function resolveExcludedMembers(array $qrCodes): array
    {
        if ($this->source !== 'event_attendees' || ! $this->selectedEventId) {
            return [];
        }

        $normalized = collect($qrCodes)
            ->map(fn ($q) => is_string($q) ? strtoupper(trim($q)) : '')
            ->filter(fn ($q) => $q !== '')
            ->unique()
            ->take(2000)
            ->values();

        if ($normalized->isEmpty()) {
            return [];
        }

        $registrations = EventRegistration::query()
            ->where('event_id', $this->selectedEventId)
            ->where('status', 'attended')
            ->whereNotNull('user_id')
            ->whereHas('user', function ($q) use ($normalized) {
                $placeholders = implode(',', array_fill(0, $normalized->count(), '?'));
                $q->where('user_type', 'member')
                    ->whereRaw('UPPER(qr_code) IN ('.$placeholders.')', $normalized->all());
            })
            ->with('user:id,name,email,qr_code,fin,whatsapp_number')
            ->get();

        $byQr = $registrations
            ->map(fn (EventRegistration $registration) => $this->formatAttendeeForExclusion($registration))
            ->filter()
            ->keyBy('qr_code');

        return $normalized
            ->map(function (string $qr) use ($byQr) {
                return $byQr->get($qr) ?? [
                    'qr_code' => $qr,
                    'name' => '',
                    'email' => '',
                    'fin' => '',
                    'whatsapp_number' => '',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{qr_code:string,name:string,email:string,fin:string,whatsapp_number:string}|null
     */
    private function formatAttendeeForExclusion(EventRegistration $registration): ?array
    {
        $qr = $registration->user?->qr_code;
        if (! is_string($qr) || trim($qr) === '') {
            return null;
        }

        return [
            'qr_code' => strtoupper(trim($qr)),
            'name' => (string) ($registration->user?->name ?? ''),
            'email' => (string) ($registration->user?->email ?? ''),
            'fin' => (string) ($registration->user?->fin ?? ''),
            'whatsapp_number' => (string) ($registration->user?->whatsapp_number ?? ''),
        ];
    }

    /**
     * Called from JS after reading localStorage so server-side spin excludes prior winners.
     */
    public function syncPersistedExcludedFromClient(array $qrCodes): void
    {
        $normalized = collect($qrCodes)
            ->map(fn ($q) => is_string($q) ? strtoupper(trim($q)) : '')
            ->filter(fn ($q) => $q !== '')
            ->unique()
            ->take(2000)
            ->values()
            ->all();

        $this->persistedExcludedQrs = $normalized;

        if ($this->source === 'event_attendees' && $this->selectedEventId) {
            $this->applyPersistedExclusionsToEventEntries();
        }
    }

    private function applyPersistedExclusionsToEventEntries(): void
    {
        if ($this->source !== 'event_attendees' || $this->rawEventAttendeeEntries === []) {
            return;
        }

        $exclude = array_flip($this->persistedExcludedQrs);
        $this->entries = collect($this->rawEventAttendeeEntries)
            ->filter(fn ($e) => ! isset($exclude[(string) $e]))
            ->values()
            ->all();

        // Keep the base snapshot in sync with persisted exclusions.
        $this->baseEntries = $this->entries;
    }

    public function spin(): void
    {
        $this->resetValidation();

        // Get available entries (excluding already selected winners)
        $availableEntries = $this->getAvailableEntries();

        if (count($availableEntries) === 0) {
            $this->addError('entries', 'No entries available.');

            return;
        }

        // Select random winner from available entries
        $count = count($availableEntries);
        $availableIndex = random_int(0, $count - 1);
        $this->winner = $availableEntries[$availableIndex] ?? null;

        if ($this->winner === null) {
            $this->addError('entries', 'Failed to select winner.');

            return;
        }

        // Find the index in the original entries array for the wheel
        // The wheel is initialized with filtered entries, so we use the available index
        $this->winnerIndex = $availableIndex;

        // Dispatch event to trigger spin-wheel spin
        $this->dispatch('spin-wheel', index: $this->winnerIndex);
    }

    private function getAvailableEntries(): array
    {
        // Get winner values
        $winnerValues = collect($this->winners)->pluck('value')->toArray();

        // Get rejected values (ensure they are strings)
        $rejectedValues = collect($this->rejected)
            ->map(function ($value) {
                return is_string($value) ? $value : (string) $value;
            })
            ->toArray();

        $persisted = ($this->source === 'event_attendees' && $this->persistedExcludedQrs !== [])
            ? $this->persistedExcludedQrs
            : [];

        // Filter out entries that are already winners, rejected, or persisted (event attendees)
        return collect($this->entries)
            ->filter(function ($entry) use ($winnerValues, $rejectedValues, $persisted) {
                $entryStr = (string) $entry;

                return ! in_array($entryStr, $winnerValues, true)
                    && ! in_array($entryStr, $rejectedValues, true)
                    && ! in_array($entryStr, $persisted, true);
            })
            ->values()
            ->all();
    }

    public function onSpinComplete($winnerIndex): void
    {
        $this->winnerIndex = $winnerIndex;

        // Use the winner value that was already determined in spin() method
        // If not set, fallback to getting from entries array (shouldn't happen normally)
        if ($this->winner === null) {
            $this->winner = $this->entries[$winnerIndex] ?? null;
        }

        // Validate winner is not null
        if ($this->winner === null) {
            return;
        }

        // Ensure winner is a string
        $winnerValue = is_string($this->winner) ? $this->winner : (string) $this->winner;

        // Validate winner value is not empty
        if (trim($winnerValue) === '') {
            return;
        }

        // Check if this winner already exists in the winners array to prevent duplicates
        $existingWinner = collect($this->winners)->firstWhere('value', $winnerValue);
        if ($existingWinner !== null) {
            // Winner already exists, don't add duplicate
            return;
        }

        // Fetch member details based on entry source
        $memberDetails = $this->getMemberDetails($winnerValue);

        // Add winner to winners array
        $place = count($this->winners) + 1;

        $winnerData = [
            'place' => $place,
            'value' => $winnerValue,
            'member' => $memberDetails,
        ];

        $this->winners[] = $winnerData;
        $this->latestWinner = $winnerData; // Store for modal display

        // Dispatch event to open winner modal
        // Don't update wheel yet - wait for modal to close
        $this->dispatch('show-winner-modal');

        // Also dispatch browser event as fallback
        $this->dispatch('show-winner-modal-browser');
    }

    public function updateWheelAfterModalClose(bool $persistConfirmedEventWinner = false): void
    {
        if ($persistConfirmedEventWinner && $this->source === 'event_attendees' && $this->latestWinner !== null) {
            $qr = strtoupper(trim((string) ($this->latestWinner['value'] ?? '')));
            if ($qr !== '') {
                $this->persistedExcludedQrs = collect($this->persistedExcludedQrs)
                    ->push($qr)
                    ->map(fn ($q) => strtoupper(trim((string) $q)))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                $this->applyPersistedExclusionsToEventEntries();

                $member = $this->latestWinner['member'] ?? null;
                $this->dispatch(
                    'raffle-persist-winner',
                    eventId: $this->selectedEventId,
                    eventEnd: $this->selectedEventEndIso ?? '',
                    eventQrCode: $this->selectedEventQrCode ?? '',
                    qrCode: $qr,
                    name: is_array($member) ? (string) ($member['name'] ?? '') : '',
                    whatsappNumber: is_array($member) ? (string) ($member['whatsapp_number'] ?? '') : '',
                    emailAddress: is_array($member) ? (string) ($member['email'] ?? '') : '',
                );
            }
        }

        // Update entries to exclude winners
        $availableEntries = $this->getAvailableEntries();
        $this->entries = $availableEntries;

        // Dispatch event to reinitialize wheel with updated entries
        $this->dispatch('entries-loaded');
    }

    private function getMemberDetails(string $value): ?array
    {
        // For range source, there's no member associated
        if ($this->source === 'range') {
            return null;
        }

        $user = null;

        // Find user based on source type
        if ($this->source === 'members_qr_code') {
            $user = User::where('qr_code', $value)
                ->where('user_type', 'member')
                ->first();
        } elseif ($this->source === 'members_fin') {
            $user = User::where('fin', $value)
                ->where('user_type', 'member')
                ->first();
        } elseif ($this->source === 'event_attendees') {
            // For event attendees, find by QR code through event registration
            $user = User::where('qr_code', strtoupper(trim($value)))
                ->where('user_type', 'member')
                ->first();
        }

        if (! $user) {
            return null;
        }

        // Return member details
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'whatsapp_number' => $user->whatsapp_number,
            'fin' => $user->fin,
            'qr_code' => $user->qr_code,
            'age' => $user->age,
            'gender' => $user->gender,
            'type_of_work' => $user->type_of_work,
            'is_verified' => $user->is_verified,
            'total_points' => $user->total_points,
        ];
    }

    private function getEntryType(): string
    {
        return match ($this->source) {
            'members_qr_code' => 'qr_code',
            'members_fin' => 'fin',
            'event_attendees' => 'qr_code',
            'range' => 'number',
            default => 'unknown',
        };
    }

    public function clearWinners(): void
    {
        $this->resetWinners();
        $this->entries = $this->baseEntries;
        $this->dispatch('entries-loaded');
    }

    public function reSpin(): void
    {
        // Store the latest winner in rejected array and remove from winners array if it exists
        if ($this->latestWinner !== null) {
            $winnerValue = $this->latestWinner['value'] ?? null;
            if ($winnerValue !== null) {
                // Add to rejected array
                $this->rejected[] = $this->latestWinner['value'];

                // Remove from winners array
                $this->winners = collect($this->winners)
                    ->reject(fn ($winner) => ($winner['value'] ?? '') === $winnerValue)
                    ->values()
                    ->map(function ($winner, $index) {
                        $winner['place'] = $index + 1;

                        return $winner;
                    })
                    ->all();
            }
        }

        // Reset latest winner state
        $this->latestWinner = null;
        $this->winner = null;
        $this->winnerIndex = null;

        // Update entries to exclude rejected values
        $availableEntries = $this->getAvailableEntries();
        $this->entries = $availableEntries;

        // Dispatch event to update wheel with entries excluding rejected values
        $this->dispatch('entries-loaded');

        // Trigger a new spin after a short delay to allow wheel to update
        // Use JavaScript to handle the delay and spin
        $this->dispatch('trigger-respin');
    }

    private function resetWinners(): void
    {
        $this->winners = [];
        $this->rejected = [];
        $this->winner = null;
        $this->winnerIndex = null;
        $this->latestWinner = null;
    }

    public function render()
    {
        return view('livewire.raffle.roulette-v2')->layout('layouts.app');
    }
}
