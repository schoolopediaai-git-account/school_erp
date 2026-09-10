<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? __('Sign in') }} &middot; {{ config('app.name') }}</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh">
    {{-- Two panes on desktop, one column on phone. The dark pane is the
         reference's warm near-black with --gradient-dark, not brown. --}}
    <div class="min-h-dvh lg:grid lg:grid-cols-[1.1fr_1fr]">

        <aside
            class="hidden lg:flex lg:flex-col lg:justify-between lg:p-12 lg:text-ink-invert"
            style="background-color: var(--color-surface-dark); background-image: var(--gradient-dark);"
        >
            <x-school-mark size="md" invert />

            <div class="max-w-xl">
                {{-- Eyebrow bar: amber is decorative only and carries no text. --}}
                <span class="mb-8 block h-[3px] w-16" style="background-image: var(--gradient-brand);"></span>

                <h2 class="text-[clamp(32px,4vw,48px)] leading-[1.14] font-medium tracking-[-0.01em] text-ink-invert">
                    {{ __('One place for admissions, attendance, fees and results.') }}
                </h2>
                <p class="mt-6 max-w-md text-[17px] leading-7 text-ink-invert-muted">
                    {{ __('Built for CBSE and ICSE schools. Every screen works on a phone, a tablet and a desktop.') }}
                </p>
            </div>

            <p class="t-overline text-ink-invert-muted">{{ __('Session') }} {{ now()->year }}&ndash;{{ substr(now()->addYear()->year, 2) }}</p>
        </aside>

        <main class="flex min-h-dvh items-center justify-center px-[var(--gutter)] py-12">
            <div class="w-full max-w-sm">
                {{ $slot }}
            </div>
        </main>
    </div>
</body>
</html>
