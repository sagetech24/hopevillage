@php
    $member = auth()->user();
    $reminder = $member ? app(\App\Services\AnnualPointsResetService::class)->reminderFor($member) : null;
@endphp

@if($reminder)
    <div
        x-data="{ dismissed: false }"
        x-show="!dismissed"
        x-transition
        class="mb-6 rounded-2xl border border-amber-300 bg-amber-50 p-4 shadow-sm"
        role="status"
    >
        <div class="flex items-start justify-between gap-3">
            <div class="flex items-start gap-3">
                <div class="mt-0.5 flex size-8 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-600">
                    <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                    </svg>
                </div>
                <div>
                    <p class="text-sm font-bold text-amber-900">
                        {{ __('Annual Points Reset Reminder') }}
                    </p>
                    <p class="mt-0.5 text-xs text-amber-800 leading-relaxed">
                        @if($reminder['extended'])
                            {{ __(':points pts from :year will expire on :date. Use them by :lastDay. Points earned in :nextYear will stay in your wallet.', [
                                'points' => number_format($reminder['points']),
                                'year' => $reminder['reset_at']->year - 1,
                                'nextYear' => $reminder['reset_at']->year,
                                'date' => $reminder['reset_at']->format('M j, Y'),
                                'lastDay' => $reminder['reset_at']->copy()->subDay()->format('M j, Y'),
                            ]) }}
                        @else
                            {{ __('Your current spendable wallet balance of :points pts will reset to 0 on :date. Redeem your points before Dec 31 — your ranking and history will remain saved.', [
                                'points' => number_format($reminder['points']),
                                'date' => $reminder['reset_at']->format('M j, Y'),
                            ]) }}
                        @endif
                    </p>
                    <div class="mt-2.5 flex items-center gap-3">
                        <a href="{{ route('member.vouchers') }}" class="text-xs font-semibold text-orange-600 hover:text-orange-700 underline">
                            {{ __('Browse Vouchers') }}
                        </a>
                        <a href="{{ route('member.marketplace.index') }}" class="text-xs font-semibold text-orange-600 hover:text-orange-700 underline">
                            {{ __('Visit Marketplace') }}
                        </a>
                    </div>
                </div>
            </div>
            <button
                type="button"
                @click="dismissed = true"
                class="shrink-0 rounded-full p-1 text-amber-600 hover:bg-amber-100 transition"
                aria-label="{{ __('Dismiss reminder') }}"
            >
                <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                </svg>
            </button>
        </div>
    </div>
@endif
