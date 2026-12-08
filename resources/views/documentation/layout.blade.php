<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>@yield('title', 'Documentation') | Hope Village</title>
        <meta name="description" content="Step-by-step guides for using Hope Village.">
        <link rel="icon" type="image/png" href="{{ asset('hv-logo.png') }}">
        <link rel="shortcut icon" type="image/png" href="{{ asset('hv-logo.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('hv-logo.png') }}">

        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:ital,opsz,wght@0,6..12,200..1000;1,6..12,200..1000&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])

        {{-- Livewire bundles Alpine.js, which the documentation filter uses. --}}
        @livewireStyles
    </head>
    <body class="min-h-screen bg-slate-50 font-sans text-slate-900 antialiased" style="font-family: 'Nunito Sans', ui-sans-serif, system-ui, sans-serif;">
        <header class="border-b border-slate-200 bg-white">
            <div class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-4">
                <a href="{{ route('documentation.index') }}" class="flex min-w-0 items-center gap-3">
                    <img src="{{ asset('hv-logo.png') }}" alt="Hope Village" class="h-10 w-10 shrink-0 object-contain">
                    <span class="min-w-0">
                        <span class="block truncate text-lg font-semibold leading-tight sm:text-xl">Hope Village Documentation</span>
                        <span class="block truncate text-xs text-slate-500">Guides for the Hope Village admin portal</span>
                    </span>
                </a>

                <nav class="flex shrink-0 items-center gap-2 text-sm">
                    <a href="{{ route('home') }}" class="rounded-lg border border-slate-300 bg-slate-100 px-3 py-2 transition hover:bg-slate-200">
                        Back to site
                    </a>
                    @guest
                        <a href="{{ route('login') }}" class="hidden rounded-lg border border-indigo-500 bg-indigo-50 px-3 py-2 text-indigo-700 transition hover:bg-indigo-100 sm:inline-block">
                            Log in
                        </a>
                    @endguest
                </nav>
            </div>
        </header>

        <main class="mx-auto w-full max-w-7xl px-4 py-8">
            @yield('content')
        </main>

        <footer class="mx-auto max-w-7xl px-4 pb-8 text-center text-xs text-slate-400">
            &copy; {{ date('Y') }} Hope Village
        </footer>

        {{-- Page scripts first so Alpine components are defined before Alpine starts. --}}
        @stack('scripts')
        @livewireScripts
    </body>
</html>
