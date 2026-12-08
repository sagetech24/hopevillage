@php
    // Literal class names so Tailwind can detect them. Do not build these in PHP.
    $tones = [
        'indigo' => ['band' => 'bg-indigo-50', 'icon' => 'bg-indigo-100 text-indigo-700'],
        'emerald' => ['band' => 'bg-emerald-50', 'icon' => 'bg-emerald-100 text-emerald-700'],
        'sky' => ['band' => 'bg-sky-50', 'icon' => 'bg-sky-100 text-sky-700'],
        'amber' => ['band' => 'bg-amber-50', 'icon' => 'bg-amber-100 text-amber-800'],
        'violet' => ['band' => 'bg-violet-50', 'icon' => 'bg-violet-100 text-violet-700'],
        'rose' => ['band' => 'bg-rose-50', 'icon' => 'bg-rose-100 text-rose-700'],
        'teal' => ['band' => 'bg-teal-50', 'icon' => 'bg-teal-100 text-teal-700'],
        'slate' => ['band' => 'bg-slate-100', 'icon' => 'bg-white text-slate-600'],
    ];
    $docCount = count($documents);
@endphp

@extends('documentation.layout')

@section('title', 'Documentation')

@section('content')
    <section class="grid grid-cols-1 items-start gap-6">
        <div
            class="space-y-6"
            x-data="docsBrowser()"
            data-initial-query="{{ $query }}"
            data-initial-category="{{ $category }}"
        >
            <div class="rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-200 p-5">
                    <div class="flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <h2 class="text-lg font-semibold">Documentation</h2>
                            <p class="mt-1 max-w-2xl text-sm text-slate-500">
                                Guides for the Hope Village admin portal, grouped by the menu they belong to.
                            </p>
                        </div>
                        <p class="shrink-0 text-sm text-slate-500" x-text="resultLabel()" x-cloak>
                            {{ $docCount === 1 ? '1 guide' : $docCount.' guides' }}
                        </p>
                    </div>
                </div>

                @if ($docCount > 0)
                    <div class="space-y-4 p-5">
                        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
                            <div class="relative flex-1">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-slate-400" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                                </svg>
                                <label class="sr-only" for="doc_search">Search documentation</label>
                                <input
                                    id="doc_search"
                                    type="search"
                                    x-model="query"
                                    placeholder="Search by title, topic, or file name"
                                    class="w-full rounded-lg border border-slate-300 bg-white py-2 pl-9 pr-3 text-sm focus:border-indigo-500 focus:outline-none"
                                />
                            </div>
                            <button
                                type="button"
                                class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                                x-show="query !== '' || category !== 'all'"
                                x-cloak
                                @click="clearFilters()"
                            >
                                Clear
                            </button>
                        </div>

                        <div class="flex flex-wrap gap-2" role="tablist" aria-label="Documentation categories">
                            <button
                                type="button"
                                role="tab"
                                class="rounded-full border px-3 py-1 text-sm transition"
                                :class="category === 'all' ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300'"
                                :aria-selected="category === 'all'"
                                @click="category = 'all'"
                            >
                                All
                                <span class="ml-1 text-xs opacity-80">{{ $docCount }}</span>
                            </button>
                            @foreach ($groups as $group)
                                <button
                                    type="button"
                                    role="tab"
                                    class="rounded-full border px-3 py-1 text-sm transition"
                                    :class="category === @js($group['slug']) ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300'"
                                    :aria-selected="category === @js($group['slug'])"
                                    @click="category = @js($group['slug'])"
                                >
                                    {{ $group['label'] }}
                                    <span class="ml-1 text-xs opacity-80">{{ $group['count'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>

            @if ($docCount === 0)
                <div class="rounded-xl border border-dashed border-slate-300 bg-white px-4 py-10 text-center">
                    <p class="text-sm text-slate-600">No documentation files found yet.</p>
                    <p class="mt-2 text-xs text-slate-500">
                        Add markdown files to a category folder, for example
                        <span class="font-mono">documentation/events/how-to-create-an-event.md</span>.
                    </p>
                </div>
            @else
                <div
                    class="rounded-xl border border-dashed border-slate-300 bg-white px-4 py-10 text-center"
                    x-show="visibleCount === 0"
                    x-cloak
                >
                    <p class="text-sm text-slate-600">No guides match that search.</p>
                    <button type="button" class="mt-3 text-sm font-medium text-indigo-700 hover:text-indigo-800" @click="clearFilters()">
                        Show all guides
                    </button>
                </div>

                <div class="space-y-8">
                    @foreach ($groups as $group)
                        <section x-show="sectionVisible($el)" data-doc-section="{{ $group['slug'] }}">
                            <div class="mb-3 flex items-center justify-between gap-3">
                                <h3 class="text-sm font-semibold uppercase tracking-wide text-slate-500">{{ $group['label'] }}</h3>
                                <span class="text-xs text-slate-400">
                                    {{ $group['count'] === 1 ? '1 guide' : $group['count'].' guides' }}
                                </span>
                            </div>

                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                @foreach ($group['documents'] as $card)
                                    @php($tone = $tones[$card['tone'] ?? 'slate'] ?? $tones['slate'])
                                    <a
                                        href="{{ $card['href'] }}"
                                        data-doc-card
                                        data-category="{{ $card['category_slug'] }}"
                                        data-search="{{ $card['search'] }}"
                                        x-show="cardVisible($el)"
                                        class="group flex h-full flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm transition hover:border-indigo-300 hover:shadow-md"
                                    >
                                        <div class="flex items-center justify-between gap-3 px-4 py-3 {{ $tone['band'] }}">
                                            <span class="inline-flex min-w-0 items-center gap-2">
                                                <span class="inline-flex size-7 shrink-0 items-center justify-center rounded-lg {{ $tone['icon'] }}">
                                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4" aria-hidden="true">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                                                    </svg>
                                                </span>
                                                <h4 class="text-sm font-semibold text-slate-900 group-hover:text-indigo-700">{{ $card['title'] }}</h4>
                                            </span>
                                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4 shrink-0 text-slate-400 transition group-hover:text-indigo-600" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="m8.25 4.5 7.5 7.5-7.5 7.5" />
                                            </svg>
                                        </div>
                                        <div class="flex flex-1 flex-col p-4">
                                            @if (! empty($card['summary']))
                                                <p class="mt-2 line-clamp-3 flex-1 text-sm leading-6 text-slate-600">{{ $card['summary'] }}</p>
                                            @endif
                                            <div class="mt-4 flex items-center justify-between gap-3 border-t border-slate-100 pt-3 text-xs text-slate-400">
                                                <span class="truncate font-mono">{{ $card['filename'] }}</span>
                                                @if (! empty($card['updated_at']))
                                                    <span class="shrink-0">{{ $card['updated_at'] }}</span>
                                                @endif
                                            </div>
                                        </div>
                                    </a>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
@endsection

@push('scripts')
    <script>
        function docsBrowser() {
            return {
                query: '',
                category: 'all',
                cardCount: 0,
                visibleCount: 0,
                init() {
                    this.query = this.$root.dataset.initialQuery || '';
                    this.category = this.$root.dataset.initialCategory || 'all';
                    this.cardCount = this.$root.querySelectorAll('[data-doc-card]').length;
                    this.$watch('query', () => {
                        this.recount();
                        this.syncUrl();
                    });
                    this.$watch('category', () => {
                        this.recount();
                        this.syncUrl();
                    });
                    this.recount();
                },
                cardVisible(el) {
                    const cat = el.getAttribute('data-category') || '';
                    if (this.category !== 'all' && cat !== this.category) {
                        return false;
                    }
                    const hay = (el.getAttribute('data-search') || '').toLowerCase();
                    const tokens = this.query.toLowerCase().trim().split(/\s+/).filter(Boolean);
                    return tokens.every((token) => hay.includes(token));
                },
                sectionVisible(el) {
                    for (const card of el.querySelectorAll('[data-doc-card]')) {
                        if (this.cardVisible(card)) {
                            return true;
                        }
                    }
                    return false;
                },
                recount() {
                    let visible = 0;
                    this.$root.querySelectorAll('[data-doc-card]').forEach((card) => {
                        if (this.cardVisible(card)) {
                            visible += 1;
                        }
                    });
                    this.visibleCount = visible;
                },
                resultLabel() {
                    if (this.cardCount === 0) {
                        return 'No guides';
                    }
                    if (this.visibleCount === this.cardCount) {
                        return this.cardCount === 1 ? '1 guide' : this.cardCount + ' guides';
                    }
                    return 'Showing ' + this.visibleCount + ' of ' + this.cardCount;
                },
                clearFilters() {
                    this.query = '';
                    this.category = 'all';
                },
                syncUrl() {
                    const url = new URL(window.location.href);
                    if (this.category && this.category !== 'all') {
                        url.searchParams.set('category', this.category);
                    } else {
                        url.searchParams.delete('category');
                    }
                    const query = this.query.trim();
                    if (query !== '') {
                        url.searchParams.set('q', query);
                    } else {
                        url.searchParams.delete('q');
                    }
                    window.history.replaceState({}, '', url);
                },
            };
        }
    </script>
@endpush
