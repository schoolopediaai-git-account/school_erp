@props([
    'file' => null,
    'note' => null,
])

{{--
    A picked-but-not-yet-saved upload, shown back to the person who picked it.

    Every image upload in this app previews before it is stored: a file input
    that only reports "photo.jpg" cannot tell you that you attached the wrong
    child's photograph, and that is exactly the mistake that survives to a
    printed marksheet. Anything that is not an image says what it is instead,
    because a PDF has nothing to show and a blank box reads as a failure.
--}}
@if ($file)
    <div class="flex items-center gap-4 border border-line bg-surface-sunk p-4">
        @if (method_exists($file, 'isPreviewable') && $file->isPreviewable())
            <img
                src="{{ $file->temporaryUrl() }}"
                alt="{{ __('Selected file') }}"
                class="h-24 w-24 shrink-0 border border-line bg-surface object-cover"
            >
        @else
            <span class="t-overline grid h-24 w-24 shrink-0 place-items-center border border-line bg-surface text-ink-muted">
                {{ strtoupper($file->getClientOriginalExtension() ?: __('File')) }}
            </span>
        @endif

        <div class="min-w-0">
            <p class="t-overline text-warning">{{ __('Not saved yet') }}</p>
            <p class="mt-1 truncate text-body text-ink">{{ $file->getClientOriginalName() }}</p>
            <p class="mt-0.5 font-mono text-sm tracking-[0.06em] text-ink-muted">
                {{ __(':n KB', ['n' => number_format($file->getSize() / 1024)]) }}
                @if ($note)
                    &middot; {{ $note }}
                @endif
            </p>
        </div>
    </div>
@endif
