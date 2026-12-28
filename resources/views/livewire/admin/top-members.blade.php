<div class="card bg-white shadow border border-gray-300">
    <style>
        .top-members-rank-row td {
            background-color: rgb(249 115 22 / var(--rank-hl)) !important;
        }
        .top-members-rank-row:hover td {
            background-color: rgb(249 115 22 / var(--rank-hl)) !important;
        }
    </style>
    <div class="card-body" style="padding:0px !important;">
        <h2 class="card-title text-gray-800 px-4 pt-4 pb-2">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" class="w-5 h-5 stroke-current">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z"></path>
            </svg>
            Top Ranked Members
        </h2>
        <div class="overflow-x-auto scrollbar-hide">
            <table class="table">
                <tbody>
                    @forelse($topMembers as $index => $member)
                        @php
                            $rank = $index + 1;
                            // Rank 1 is strongest (~24% orange); rank 10 is fully transparent.
                            $highlight = number_format(max(0, (10 - $rank) / 9) * 0.24, 3);
                        @endphp
                        <tr class="top-members-rank-row" style="--rank-hl: {{ $highlight }};">
                            @php
                                $received = (int) ($member->lifetime_points ?? 0);
                                $wallet = (int) ($member->total_points ?? 0);
                                // Net spent on marketplace/admin vouchers (refunds already netted out).
                                $redeemed = (int) ($redeemedByUser[$member->id] ?? 0);
                                // Points expired during annual wallet reset(s).
                                $expired = (int) ($expiredByUser[$member->id] ?? 0);
                            @endphp
                            <td class="align-top">
                                <p class="bg-gray-500 text-white px-2 py-1.5 flex items-center justify-center text-sm rounded-full">{{ $rank }}</p>
                            </td>
                            <td class="align-top">
                                <a href="{{ route('admin.members.profile', $member->qr_code) }}" class="font-medium transition-all duration-300 hover:underline text-orange-600 hover:text-orange-700 cursor-pointer">{{ $member->name }}</a>
                            </td>
                            <td class="align-top text-right">
                                <div class="text-sm font-semibold text-gray-800">{{ number_format($wallet) }}</div>
                                <span class="block text-xs font-normal text-gray-500 whitespace-nowrap" title="Total points ever received. Used for ranking.">Received: {{ number_format($received) }}</span>
                                <span class="block text-xs font-normal text-gray-500 whitespace-nowrap" title="Points spent on marketplace items and admin vouchers (net of refunds).">Redeemed: {{ number_format($redeemed) }}</span>
                                @if($expired > 0)
                                    <span class="block text-xs font-normal text-gray-500 whitespace-nowrap" title="Points expired during annual wallet reset.">Expired: {{ number_format($expired) }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="text-center text-base-content/70">No members found</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
