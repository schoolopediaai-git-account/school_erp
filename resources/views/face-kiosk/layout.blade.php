<!DOCTYPE html>
{{--
 | Staff face attendance kiosk: the page's own frame (staff-face-kiosk-plan.md 4).
 |
 | A page of its own - no sidebar, no top bar - because it runs full screen on
 | the taker's phone all day. The ERP's look comes from the same theme
 | (AppearanceService) and the same two fonts as every other page.
--}}
@php
    $appearance = app(\App\Services\AppearanceService::class);
    $look = auth()->user()
        ? $appearance->remembered(auth()->user())
        : $appearance->signInLook(request()->cookie(\App\Services\AppearanceService::DEVICE_COOKIE));
    $appearanceSizes = $appearance->lookVariables($look);
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-brand="{{ $look['brand'] }}" data-mode="{{ $look['mode'] }}"@if ($appearanceSizes) style="{{ $appearanceSizes }}"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', __('Face attendance')) &middot; {{ config('app.name') }}</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">

    @stack('head')
</head>
<body class="flex h-dvh flex-col overflow-hidden bg-surface-dark text-on-dark">
    @yield('body')
</body>
</html>
