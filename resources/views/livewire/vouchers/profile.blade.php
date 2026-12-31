<div>
    @can('voucher.profile')
        <x-slot name="header">
            <div class="flex md:flex-row flex-col md:gap-0 gap-4 justify-between items-center">
                <div class="flex items-center gap-4">
                    <h2 class="font-semibold md:text-xl text-2xl text-gray-800 leading-tight">
                        {{ $voucher->name }} - Profile
                    </h2>
                </div>
                @can('voucher.edit')
                    <div class="flex gap-2">
                        <a href="{{ route('admin.vouchers.edit', $voucher->voucher_code) }}" class="bg-slate-600 md:text-base text-xs hover:bg-slate-700 text-white font-normal py-2 px-4 rounded-lg">
                            Edit Voucher
                        </a>
                    </div>
                @endcan
            </div>
        </x-slot>

        <div class="py-12">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
                <a href="{{ route('admin.vouchers.index') }}" class="text-gray-600 hover:text-gray-900 md:mx-0 mx-4">
                    ← Back to Vouchers
                </a>
                
                <div class="mt-4 grid grid-cols-1 lg:grid-cols-3 gap-6 md:mx-0 mx-4">
                    <!-- Left Column - Voucher Details -->
                    <div class="lg:col-span-2 space-y-6">
                        <!-- Voucher Information Card -->
                        <div class="bg-white overflow-hidden shadow-md sm:rounded-lg p-6">
                            <h3 class="text-lg font-semibold text-gray-800 mb-4 border-b pb-2">Voucher Information</h3>
                            
                            <div class="space-y-4">
                                <div>
                                    <label class="text-sm font-medium text-gray-500">Name</label>
                                    <p class="text-gray-900">{{ $voucher->name }}</p>
                                </div>
                                
                                @if($voucher->description)
                                <div>
                                    <label class="text-sm font-medium text-gray-500">Description</label>
                                    <p class="text-gray-900">{{ $voucher->description }}</p>
                                </div>
                                @endif

                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label class="text-sm font-medium text-gray-500">Voucher Code</label>
                                        <p class="text-gray-900 font-mono">{{ $voucher->voucher_code }}</p>
                                    </div>
                                    <div>
                                        <label class="text-sm font-medium text-gray-500">Status</label>
                                        <p>
                                            @php
                                                $isValid = $voucher->is_active && $voucher->isValid();
                                                $statusClass = $isValid ? 'bg-green-100 text-green-800 border border-green-500' : 'bg-red-100 text-red-800 border border-red-500';
                                            @endphp
                                            <span class="px-3 py-1 inline-flex text-md leading-5 font-semibold rounded-full {{ $statusClass }}">
                                                {{ $isValid ? 'Active' : 'Inactive' }}
                                            </span>
                                        </p>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label class="text-sm font-medium text-gray-500">Discount Type</label>
                                        <p class="text-gray-900 capitalize">{{ $voucher->discount_type }}</p>
                                    </div>
                                    <div>
                                        <label class="text-sm font-medium text-gray-500">Discount Value</label>
                                        <p class="text-gray-900 font-semibold text-lg">
                                            @if($voucher->discount_type === 'percentage')
                                                {{ $voucher->discount_value }}%
                                            @elseif($voucher->discount_type === 'item')
                                                Free Item
                                            @else
                                                ${{ number_format($voucher->discount_value, 2) }}
                                            @endif
                                        </p>
                                    </div>
                                </div>

                                @if($voucher->min_purchase)
                                <div>
                                    <label class="text-sm font-medium text-gray-500">Minimum Purchase</label>
                                    <p class="text-gray-900">${{ number_format($voucher->min_purchase, 2) }}</p>
                                </div>
                                @endif

                                @if($voucher->max_discount)
                                <div>
                                    <label class="text-sm font-medium text-gray-500">Maximum Discount</label>
                                    <p class="text-gray-900">${{ number_format($voucher->max_discount, 2) }}</p>
                                </div>
                                @endif

                                @if($voucher->valid_from || $voucher->valid_until)
                                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    @if($voucher->valid_from)
                                    <div>
                                        <label class="text-sm font-medium text-gray-500">Valid From</label>
                                        <p class="text-gray-900">{{ $voucher->valid_from->format('M d, Y g:i A') }}</p>
                                    </div>
                                    @endif
                                    @if($voucher->valid_until)
                                    <div>
                                        <label class="text-sm font-medium text-gray-500">Valid Until</label>
                                        <p class="text-gray-900">{{ $voucher->valid_until->format('M d, Y g:i A') }}</p>
                                    </div>
                                    @endif
                                </div>
                                @endif

                                @php
                                    $claimedOnlyCount = (int) $claimedMembersTotal;
                                    $redeemedCount = (int) $redeemedMembersTotal;
                                    $claimedCount = $claimedOnlyCount + $redeemedCount;
                                @endphp
                                <div>
                                    <label class="text-sm font-medium text-gray-500">Claimed and Redeemed</label>
                                    <div class="mt-2 grid grid-cols-1 sm:grid-cols-3 gap-3">
                                        <div class="rounded-lg border border-orange-100 bg-orange-50 px-4 py-3">
                                            <p class="text-xs font-semibold uppercase tracking-wide text-orange-700">Claimed</p>
                                            <p class="mt-1 text-2xl font-semibold text-gray-900 tabular-nums">{{ number_format($claimedCount) }}</p>
                                            <p class="mt-1 text-xs text-gray-500">{{ number_format($claimedOnlyCount) }} waiting to redeem</p>
                                        </div>
                                        <div class="rounded-lg border border-emerald-100 bg-emerald-50 px-4 py-3">
                                            <p class="text-xs font-semibold uppercase tracking-wide text-emerald-700">Redeemed</p>
                                            <p class="mt-1 text-2xl font-semibold text-gray-900 tabular-nums">{{ number_format($redeemedCount) }}</p>
                                            <p class="mt-1 text-xs text-gray-500">Completed at merchant</p>
                                        </div>
                                        <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3">
                                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-600">Total Qty</p>
                                            <p class="mt-1 text-2xl font-semibold text-gray-900 tabular-nums">
                                                {{ $voucher->usage_limit !== null ? number_format((int) $voucher->usage_limit) : '∞' }}
                                            </p>
                                            <p class="mt-1 text-xs text-gray-500">
                                                @if($voucher->usage_limit)
                                                    {{ number_format((int) $voucher->usage_count) }} used
                                                @else
                                                    Unlimited claims
                                                @endif
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Member Engagement Card -->
                        <div class="bg-white overflow-hidden shadow-md sm:rounded-lg p-6">
                            <h3 class="text-lg font-semibold text-gray-800 mb-4 border-b pb-2">Members</h3>

                            <div>
                                <div class="mb-4 flex items-center gap-2 border-b">
                                    <button
                                        type="button"
                                        wire:click="$set('engagementTab', 'claimed')"
                                        class="px-4 py-2 text-sm transition {{ $engagementTab === 'claimed' ? 'border-b-2 border-orange-500 text-orange-600 font-semibold' : 'text-gray-600 hover:text-gray-900' }}"
                                    >
                                        Claimed ({{ $claimedMembersTotal }})
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="$set('engagementTab', 'redeemed')"
                                        class="px-4 py-2 text-sm transition {{ $engagementTab === 'redeemed' ? 'border-b-2 border-orange-500 text-orange-600 font-semibold' : 'text-gray-600 hover:text-gray-900' }}"
                                    >
                                        Redeemed ({{ $redeemedMembersTotal }})
                                    </button>
                                </div>

                                @if($engagementTab === 'claimed')
                                    <div>
                                        @if($claimedMembersTotal > 0)
                                            <div class="mb-4">
                                                <label for="claimedMemberSearch" class="sr-only">Search claimed members</label>
                                                <div class="relative">
                                                    <input
                                                        type="search"
                                                        id="claimedMemberSearch"
                                                        wire:model.live.debounce.300ms="claimedMemberSearch"
                                                        placeholder="Search by name, email, FIN, or QR code..."
                                                        class="w-full md:w-1/2 px-4 py-2 border border-gray-300 rounded-lg focus:ring-0 focus:outline-none focus:ring-orange-500 focus:border-orange-500"
                                                    >
                                                    <div
                                                        wire:loading
                                                        wire:target="claimedMemberSearch"
                                                        class="absolute inset-y-0 right-3 flex items-center"
                                                    >
                                                        <svg class="h-4 w-4 animate-spin text-orange-500" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                                        </svg>
                                                    </div>
                                                </div>
                                            </div>

                                            <div wire:loading.class="opacity-40" wire:target="claimedMemberSearch">
                                                @if($claimedMembers->total() > 0)
                                                    <div class="overflow-x-auto">
                                                        <table class="min-w-full divide-y divide-gray-200">
                                                            <thead class="bg-gray-50">
                                                                <tr>
                                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Member</th>
                                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Claimed At</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody class="bg-white divide-y divide-gray-200">
                                                                @foreach($claimedMembers as $member)
                                                                    <tr class="hover:bg-gray-50" wire:key="claimed-member-{{ $member['id'] }}">
                                                                        <td class="px-6 py-4 whitespace-nowrap">
                                                                            <div class="text-md font-medium text-gray-900">
                                                                                @can('member.profile')
                                                                                    @if(! empty($member['qr_code']))
                                                                                        <a href="{{ route('admin.members.profile', $member['qr_code']) }}" class="hover:text-orange-600 hover:underline transition-all duration-300 cursor-pointer text-orange-500">{{ $member['name'] }}</a>
                                                                                    @else
                                                                                        {{ $member['name'] }}
                                                                                    @endif
                                                                                @else
                                                                                    {{ $member['name'] }}
                                                                                @endcan
                                                                            </div>
                                                                            <div class="text-xs text-gray-500">
                                                                                Member Code: <strong>{{ $member['qr_code'] ?? '—' }}</strong>
                                                                            </div>
                                                                        </td>
                                                                        <td class="px-6 py-4 whitespace-nowrap">
                                                                            <div class="text-sm text-gray-500">
                                                                                {{ $member['claimed_at'] ? \Carbon\Carbon::parse($member['claimed_at'])->format('d M Y g:i A') : 'N/A' }}
                                                                            </div>
                                                                        </td>
                                                                    </tr>
                                                                @endforeach
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                    @if($claimedMembers->hasPages())
                                                        <div class="mt-4">
                                                            {{ $claimedMembers->links() }}
                                                        </div>
                                                    @endif
                                                @else
                                                    <div class="text-center py-8 text-gray-500">
                                                        <p>No claimed members match “{{ trim($claimedMemberSearch) }}”.</p>
                                                    </div>
                                                @endif
                                            </div>
                                        @else
                                            <div class="text-center py-8 text-gray-500">
                                                <p>No members have claimed this voucher yet.</p>
                                            </div>
                                        @endif
                                    </div>
                                @endif

                                @if($engagementTab === 'redeemed')
                                    <div>
                                        @if($redeemedMembersTotal > 0)
                                            <div class="mb-4">
                                                <label for="redeemedMemberSearch" class="sr-only">Search redeemed members</label>
                                                <div class="relative">
                                                    <input
                                                        type="search"
                                                        id="redeemedMemberSearch"
                                                        wire:model.live.debounce.300ms="redeemedMemberSearch"
                                                        placeholder="Search by name, email, FIN, or QR code..."
                                                        class="w-full md:w-1/2 px-4 py-2 border border-gray-300 rounded-lg focus:ring-0 focus:outline-none focus:ring-orange-500 focus:border-orange-500"
                                                    >
                                                    <div
                                                        wire:loading
                                                        wire:target="redeemedMemberSearch"
                                                        class="absolute inset-y-0 right-3 flex items-center"
                                                    >
                                                        <svg class="h-4 w-4 animate-spin text-orange-500" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                                        </svg>
                                                    </div>
                                                </div>
                                            </div>

                                            <div wire:loading.class="opacity-40" wire:target="redeemedMemberSearch">
                                                @if($redeemedMembers->total() > 0)
                                                    <div class="overflow-x-auto">
                                                        <table class="min-w-full divide-y divide-gray-200">
                                                            <thead class="bg-gray-50">
                                                                <tr>
                                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Member</th>
                                                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Timestamps</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody class="bg-white divide-y divide-gray-200">
                                                                @foreach($redeemedMembers as $member)
                                                                    <tr class="hover:bg-gray-50" wire:key="redeemed-member-{{ $member['id'] }}">
                                                                        <td class="px-6 py-4 whitespace-nowrap">
                                                                            <div class="text-md font-medium text-gray-900">
                                                                                @can('member.profile')
                                                                                    @if(! empty($member['qr_code']))
                                                                                        <a href="{{ route('admin.members.profile', $member['qr_code']) }}" class="hover:text-orange-600 hover:underline transition-all duration-300 cursor-pointer text-orange-500">{{ $member['name'] }}</a>
                                                                                    @else
                                                                                        {{ $member['name'] }}
                                                                                    @endif
                                                                                @else
                                                                                    {{ $member['name'] }}
                                                                                @endcan
                                                                            </div>
                                                                            <div class="text-xs text-gray-500">
                                                                                Member Code: <strong>{{ $member['qr_code'] ?? '—' }}</strong>
                                                                            </div>
                                                                        </td>
                                                                        <td class="px-6 py-4 whitespace-nowrap">
                                                                            <div class="text-xs text-gray-500 mb-1">
                                                                                Claimed At: {{ $member['claimed_at'] ? \Carbon\Carbon::parse($member['claimed_at'])->format('d M Y g:i A') : 'N/A' }}
                                                                            </div>
                                                                            <div class="text-xs text-gray-500">
                                                                                Redeemed At: {{ $member['redeemed_at'] ? \Carbon\Carbon::parse($member['redeemed_at'])->format('d M Y g:i A') : 'N/A' }}
                                                                            </div>
                                                                        </td>
                                                                    </tr>
                                                                @endforeach
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                    @if($redeemedMembers->hasPages())
                                                        <div class="mt-4">
                                                            {{ $redeemedMembers->links() }}
                                                        </div>
                                                    @endif
                                                @else
                                                    <div class="text-center py-8 text-gray-500">
                                                        <p>No redeemed members match “{{ trim($redeemedMemberSearch) }}”.</p>
                                                    </div>
                                                @endif
                                            </div>
                                        @else
                                            <div class="text-center py-8 text-gray-500">
                                                <p>No members have redeemed this voucher yet.</p>
                                            </div>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>

                    <!-- Right Column - Quick Actions -->
                    <div class="space-y-6">
                        <!-- Quick Actions Card -->
                        <div class="bg-white overflow-hidden shadow-md sm:rounded-lg p-6">
                            <h3 class="text-lg font-semibold text-gray-800 mb-4 border-b pb-2">Quick Actions</h3>
                            
                            <div class="space-y-3">
                                @can('voucher.edit')
                                    <a href="{{ route('admin.vouchers.edit', $voucher->voucher_code) }}" class="flex items-center justify-center gap-2 w-full bg-indigo-500 hover:bg-indigo-600 hover:-translate-y-0.5 text-white text-center font-semibold py-4 px-4 rounded-lg transition-all duration-200">
                                        <svg class="size-5" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" stroke="#ffffff"><g id="SVGRepo_bgCarrier" stroke-width="0"></g><g id="SVGRepo_tracerCarrier" stroke-linecap="round" stroke-linejoin="round"></g><g id="SVGRepo_iconCarrier"> <path d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L6.832 19.82a4.5 4.5 0 01-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 011.13-1.897L16.863 4.487zm0 0L19.5 7.125" stroke="#ffffff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path> </g></svg>
                                        Edit Voucher
                                    </a>
                                @endcan
                                <a href="{{ route('admin.merchants.profile', $voucher->merchant->merchant_code) }}" class="flex items-center justify-center gap-2 w-full bg-gray-600 hover:bg-gray-700 hover:-translate-y-0.5 text-white text-center font-semibold py-4 px-4 rounded-lg transition-all duration-200">
                                    <svg class="size-5" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><g id="SVGRepo_bgCarrier" stroke-width="0"></g><g id="SVGRepo_tracerCarrier" stroke-linecap="round" stroke-linejoin="round"></g><g id="SVGRepo_iconCarrier"> <path d="M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007zM8.625 10.5a.375.375 0 11-.75 0 .375.375 0 01.75 0zm7.5 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z" stroke="#ffffff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path> </g></svg>
                                    View Merchant
                                </a>
                            </div>
                        </div>

                        <!-- Merchant Information Card -->
                        <div class="bg-white overflow-hidden shadow-md sm:rounded-lg p-6">
                            <h3 class="text-lg font-semibold text-gray-800 mb-4 border-b pb-2">Merchant Information</h3>
                            
                            <div class="space-y-4">
                                <div>
                                    <label class="text-sm font-medium text-gray-500">Merchant</label>
                                    <p class="text-gray-900">
                                        <a href="{{ route('admin.merchants.profile', $voucher->merchant->merchant_code) }}" class="text-indigo-600 hover:text-indigo-800">
                                            {{ $voucher->merchant->name }}
                                        </a>
                                    </p>
                                </div>
                                
                                @if($voucher->merchant->email)
                                <div>
                                    <label class="text-sm font-medium text-gray-500">Merchant Email</label>
                                    <p class="text-gray-900">{{ $voucher->merchant->email }}</p>
                                </div>
                                @endif

                                @if($voucher->merchant->phone)
                                <div>
                                    <label class="text-sm font-medium text-gray-500">Merchant Phone</label>
                                    <p class="text-gray-900">{{ $voucher->merchant->phone }}</p>
                                </div>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @else
        @php abort(403, 'Unauthorized.'); @endphp
    @endcan
</div>
