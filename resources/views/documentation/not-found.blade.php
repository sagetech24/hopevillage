@extends('documentation.layout')

@section('title', 'Guide not found')

@section('content')
    <div class="rounded-xl border border-dashed border-slate-300 bg-white px-4 py-12 text-center">
        <p class="text-sm font-medium text-slate-700">This documentation page could not be found.</p>
        <a href="{{ route('documentation.index') }}" class="mt-3 inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-800">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" class="size-4" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
            </svg>
            Back to documentation
        </a>
    </div>
@endsection
