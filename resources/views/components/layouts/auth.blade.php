@props([
    // /licence: an installation without an active licence speaks as the
    // product, never as a school (insidedigit/erp-licence, page.blade.php).
    'generic' => false,
    'title' => null,
])
<!DOCTYPE html>
@php
    // Theme & fonts (AppearanceService): the look last used on this browser
    // (RememberLook), else copper - on <html>, so the first paint is right.
    $appearance = app(\App\Services\AppearanceService::class);
    $look = auth()->user()
        ? $appearance->remembered(auth()->user())
        : $appearance->signInLook(request()->cookie(\App\Services\AppearanceService::DEVICE_COOKIE));
    $appearanceSizes = $appearance->lookVariables($look);
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-brand="{{ $look['brand'] }}" data-mode="{{ $look['mode'] }}"@if ($appearanceSizes) style="{{ $appearanceSizes }}"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? __('Sign in') }} &middot; {{ config('app.name') }}</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">

    {{-- What a picture that cannot load shows instead (resources/js/image-fallback.js). --}}
    <meta name="image-placeholder" content="{{ asset('images/placeholder-image.svg') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh">
    {{-- Two panes on desktop, one column on phone. The dark pane is the
         reference's warm near-black with --gradient-dark, not brown. --}}
    <div class="min-h-dvh lg:grid lg:grid-cols-[1.1fr_1fr]">

        <aside
            class="hidden lg:flex lg:flex-col lg:justify-between lg:p-12 lg:text-on-dark"
            style="background-color: var(--color-surface-dark); background-image: var(--gradient-dark);"
        >
            {{-- The school first, and big: whose system this is. --}}
            <div class="border-b border-on-dark/10 pb-10">
                @if ($generic)
                    <p class="text-3xl font-medium text-on-dark">{{ config('app.name') }}</p>
                @else
                    <x-school-mark size="xl" invert details />
                @endif
            </div>

            <div class="max-w-xl">
                {{-- Eyebrow bar: amber is decorative only and carries no text. --}}
                <span class="mb-8 block h-[3px] w-16" style="background-image: var(--gradient-brand);"></span>

                <h2 class="text-[length:clamp(calc(var(--fs-display)*0.8),4vw,calc(var(--fs-display)*1.2))] leading-[1.14] font-medium tracking-[-0.01em] text-on-dark">
                    {{ __('Built for mission schools only') }}
                </h2>

                {{-- Under the headline, what the system does, typed one phrase
                     after another (owner, 2026-09-15). Every phrase sits
                     invisibly in the same grid cell, so the line is always as
                     wide as the longest one and nothing below jumps while typing. --}}
                @php
                    $typedPhrases = [
                        __('admissions.'),
                        __('attendance.'),
                        __('fee collection.'),
                        __('exams and results.'),
                        __('report cards.'),
                        __('timetables.'),
                        __('parent updates.'),
                    ];
                @endphp
                <p class="mt-5 text-3xl leading-tight font-medium tracking-[-0.01em] text-on-dark-muted">
                    <span class="sr-only">{{ __('For admissions, attendance, fees and results.') }}</span>
                    <span aria-hidden="true">
                        {{ __('For') }}
                        <span class="inline-grid whitespace-nowrap text-on-dark">
                            @foreach ($typedPhrases as $phrase)
                                <span class="invisible [grid-area:1/1]">{{ $phrase }}<span class="typewriter-caret"></span></span>
                            @endforeach
                            <span class="[grid-area:1/1]"><span data-typewriter='@json($typedPhrases)'>{{ $typedPhrases[0] }}</span><span class="typewriter-caret"></span></span>
                        </span>
                    </span>
                </p>
                <p class="mt-6 max-w-md text-lead leading-7 text-on-dark-muted">
                    {{ __('Built for CBSE and ICSE schools. Every screen works on a phone, a tablet and a desktop.') }}
                </p>
            </div>

            <p class="t-overline text-on-dark-muted">{{ __('Session') }} {{ now()->year }}&ndash;{{ substr(now()->addYear()->year, 2) }}</p>
        </aside>

        {{-- Phone and tablet: the dark pane's school block as a band across
             the top, on the same gradient, so the small screen keeps the look. --}}
        <header
            class="flex flex-col items-center px-[var(--gutter)] pt-10 pb-8 lg:hidden"
            style="background-color: var(--color-surface-dark); background-image: var(--gradient-dark);"
        >
            @if ($generic)
                <p class="text-3xl font-medium text-on-dark">{{ config('app.name') }}</p>
            @else
                <x-school-mark size="xl" invert details stack />
            @endif
            <span class="mt-6 block h-[3px] w-16" style="background-image: var(--gradient-brand);" aria-hidden="true"></span>
        </header>

        <main class="flex justify-center px-[var(--gutter)] py-10 lg:min-h-dvh lg:items-center lg:py-12">
            <div class="w-full max-w-sm">
                {{ $slot }}
            </div>
        </main>
    </div>
{{-- Words our scripts say on their own (resources/js/words.js). --}}
<x-script-words />
</body>
</html>
