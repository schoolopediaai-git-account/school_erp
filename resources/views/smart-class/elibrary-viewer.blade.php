<!DOCTYPE html>
{{--
 | E-library: the full page PDF viewer (smart-class-elibrary-plan.md 9.3; E7.6, E7.8).
 |
 | A page of its own - no sidebar - so the PDF gets the whole screen, a phone
 | most of all. PDF.js (resources/js/elibrary-viewer.js) draws the pages one
 | under the other as they scroll into view; the bar has Back, page number,
 | zoom, and - only when E-library settings allow it - Download and Print.
 | The PDF itself comes from the file route, which checks again and writes
 | the open log.
--}}
@php
    $appearance = app(\App\Services\AppearanceService::class);
    $appearanceSizes = $appearance->cssVariables(auth()->user());
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-brand="{{ $appearance->current(auth()->user())['brand'] }}" data-mode="{{ $appearance->modeFor(auth()->user()) }}"@if ($appearanceSizes) style="{{ $appearanceSizes }}"@endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $document->title }} &middot; {{ config('app.name') }}</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Sans:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/elibrary-viewer.js'])
</head>
<body class="flex h-dvh flex-col overflow-hidden bg-surface-dark text-on-dark">
    <div
        id="elibrary-viewer"
        class="flex min-h-0 flex-1 flex-col"
        data-file="{{ $fileUrl }}"
        data-text="{{ json_encode([
            'pageOf' => __('of :count', ['count' => ':count']),
            'failed' => __('This PDF could not be opened. Check your internet and try again. If it still does not open, tell the school office.'),
            'printing' => __('Getting the PDF ready to print...'),
        ]) }}"
    >
        {{-- The bar: Back and the title on top; page and zoom below on a phone, beside on a wider screen. --}}
        <header class="sticky top-0 z-10 flex flex-col gap-2 border-b border-on-dark/15 bg-surface-dark px-4 py-2 shadow-md md:flex-row md:items-center md:gap-6 md:px-6">
            <div class="flex min-w-0 flex-1 items-center gap-3">
                <a href="{{ $backUrl }}" class="t-label inline-flex h-10 shrink-0 items-center gap-2 border border-on-dark/30 px-3 text-on-dark transition-colors hover:border-copper hover:text-copper focus-visible:outline-2 focus-visible:outline-copper" dusk="viewer-back">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M10 3.5 5.5 8l4.5 4.5"/></svg>
                    {{ __('Back') }}
                </a>
                <div class="min-w-0">
                    <h1 class="truncate text-body font-medium text-on-dark" title="{{ $document->title }}">{{ $document->title }}</h1>
                    @if ($where)
                        <p class="truncate text-sm text-on-dark-muted">{{ $where }}</p>
                    @endif
                </div>
            </div>

            <div class="flex items-center justify-between gap-2 md:justify-end md:gap-3">
                <div class="flex items-center gap-1.5 text-sm">
                    <label for="viewer-page" class="sr-only">{{ __('Page number') }}</label>
                    <input id="viewer-page" type="number" min="1" value="1" inputmode="numeric" data-page-input
                        class="t-num h-9 w-12 border-0 md:h-10 md:w-16 border-b border-on-dark/40 bg-transparent px-1 text-center text-on-dark focus:border-copper focus:outline-none" />
                    <span class="t-num whitespace-nowrap text-on-dark-muted" data-page-count aria-live="polite"></span>
                </div>

                <div class="flex items-center" role="group" aria-label="{{ __('Zoom') }}">
                    <button type="button" data-zoom="out" class="flex h-9 w-9 items-center justify-center md:h-10 md:w-10 border border-on-dark/30 text-on-dark transition-colors hover:border-copper hover:text-copper disabled:opacity-40" aria-label="{{ __('Zoom out') }}">
                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4" aria-hidden="true"><path d="M3.5 8h9"/></svg>
                    </button>
                    <button type="button" data-zoom="fit" class="t-num h-9 min-w-13 border-y md:h-10 md:min-w-16 border-on-dark/30 px-2 text-sm text-on-dark transition-colors hover:text-copper" title="{{ __('Fit to width') }}" aria-label="{{ __('Fit to width') }}" data-zoom-label>100%</button>
                    <button type="button" data-zoom="in" class="flex h-9 w-9 items-center justify-center md:h-10 md:w-10 border border-on-dark/30 text-on-dark transition-colors hover:border-copper hover:text-copper disabled:opacity-40" aria-label="{{ __('Zoom in') }}">
                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4" aria-hidden="true"><path d="M3.5 8h9M8 3.5v9"/></svg>
                    </button>
                </div>

                @if ($allowDownload)
                    <div class="flex items-center gap-1 md:gap-2">
                        <a href="{{ $fileUrl }}" download class="flex h-9 w-9 items-center justify-center md:h-10 md:w-10 border border-on-dark/30 text-on-dark transition-colors hover:border-copper hover:text-copper" aria-label="{{ __('Download') }}" title="{{ __('Download') }}" dusk="viewer-download">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                        </a>
                        <button type="button" data-print class="flex h-9 w-9 items-center justify-center md:h-10 md:w-10 border border-on-dark/30 text-on-dark transition-colors hover:border-copper hover:text-copper" aria-label="{{ __('Print') }}" title="{{ __('Print') }}" dusk="viewer-print">
                            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4" aria-hidden="true"><path d="M4.5 6V2.5h7V6M4.5 11.5h-2v-5h11v5h-2M4.5 9.5h7v4h-7z"/></svg>
                        </button>
                    </div>
                @endif
            </div>
        </header>

        <main class="relative min-h-0 flex-1 overflow-auto" data-scroller tabindex="-1">
            {{-- Shown until the first page is drawn: the shape of a page, not a blank. --}}
            <div data-loading class="mx-auto my-6 flex w-[min(100%-2rem,48rem)] flex-col items-center gap-4" role="status">
                <div class="aspect-[1/1.414] w-full animate-pulse bg-on-dark/10"></div>
                <p class="t-label text-on-dark-muted">{{ __('Opening the PDF...') }}</p>
            </div>
            <div data-error hidden class="mx-auto my-10 flex max-w-xl flex-col items-start gap-4 border border-on-dark/20 px-6 py-8" role="alert">
                <p class="t-overline text-on-dark-muted">{{ __('Could not open') }}</p>
                <p class="text-lead leading-7 text-on-dark" data-error-text></p>
                <a href="{{ $backUrl }}" class="t-label inline-flex h-10 items-center border border-on-dark/30 px-3 text-on-dark hover:border-copper hover:text-copper">{{ __('Back') }}</a>
            </div>
            <div data-pages class="flex flex-col items-center gap-3 px-2 py-3 md:gap-4 md:py-6"></div>
        </main>
    </div>
</body>
</html>
