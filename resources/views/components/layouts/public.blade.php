<!DOCTYPE html>
@php
    // The public pages (ADR-006): no sidebar, no login. The look is the one
    // this browser last used (RememberLook), else the school's copper.
    $appearance = app(\App\Services\AppearanceService::class);
    $look = $appearance->signInLook(request()->cookie(\App\Services\AppearanceService::DEVICE_COOKIE));
    $appearanceSizes = $appearance->lookVariables($look);
    $school = app(\App\Support\Context\SchoolContext::class)->school();
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-brand="{{ $look['brand'] }}" data-mode="{{ $look['mode'] }}"@if ($appearanceSizes) style="{{ $appearanceSizes }}"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? __('Admission') }} &middot; {{ $school?->name ?? config('app.name') }}</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">

    {{-- What a picture that cannot load shows instead (resources/js/image-fallback.js). --}}
    <meta name="image-placeholder" content="{{ asset('images/placeholder-image.svg') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    {{-- See layouts/app: Livewire's update URL, right under a subfolder. --}}
    <meta name="livewire-update-uri" data-update-uri="{{ url('livewire/update') }}">

    @if (filled(config('services.turnstile.secret')) && filled(config('services.turnstile.site_key')))
        {{-- Cloudflare Turnstile: only where it is configured. --}}
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer></script>
    @endif
</head>
<body class="min-h-dvh bg-surface">
    {{-- The school's band across the top, on the dark surface the sign-in
         screen uses, so the public pages are recognisably the same school. --}}
    <header class="px-[var(--gutter)] py-6" style="background-color: var(--color-surface-dark); background-image: var(--gradient-dark);">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <a href="{{ route('admission.landing') }}" class="min-w-0">
                <x-school-mark size="md" invert />
            </a>
            <p class="t-overline text-on-dark-muted">{{ __('Admissions') }}</p>
        </div>
    </header>

    <main class="px-[var(--gutter)] py-10 lg:py-12">
        {{ $slot }}
    </main>

    <footer class="border-t border-line px-[var(--gutter)] py-6">
        <p class="text-sm leading-6 text-ink-muted">
            {{ $school?->name }}
            @if ($school?->phone) &middot; {{ __('Phone :n', ['n' => $school->phone]) }} @endif
            @if ($school?->email) &middot; {{ $school->email }} @endif
        </p>
    </footer>

    <x-toast />
    {{-- Every wire:confirm and "leave without saving?" asks here, never the browser's own box. --}}
    <x-confirm-dialog />

    {{-- Words our scripts say on their own (resources/js/words.js). --}}
    <x-script-words />
    @livewireScripts(['url' => url(config('app.debug') ? 'livewire/livewire.js' : 'livewire/livewire.min.js')])
</body>
</html>
