{{--
 | A book made from a book zip on the E-library read screen's cover grid
 | (elibrary-flipbook-plan.md 6.2, Q8): read in the mobile app only, so no
 | link - its cover, title and an "App only" badge.
 |
 | @var \App\Models\SmartClass\Document $doc
--}}
<div class="flex h-full flex-col gap-3" data-book="{{ $doc->title }}" data-app-only>
    <span class="relative block aspect-3/4 w-full overflow-hidden border border-line bg-surface-sunk">
        @if ($doc->cover_path)
            <img src="{{ route('smartclass.elibrary.cover', $doc) }}" alt="" loading="lazy" class="h-full w-full object-cover">
        @else
            <span class="flex h-full w-full flex-col items-center justify-center gap-3 text-ink-muted">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.25" class="h-12 w-12" aria-hidden="true"><path d="M4 4.75h6.5a2 2 0 0 1 2 2v13a1.5 1.5 0 0 0-1.5-1.5H4z"/><path d="M20 4.75h-6.5a2 2 0 0 0-2 2v13a1.5 1.5 0 0 1 1.5-1.5H20z"/></svg>
                <span class="t-label">{{ __('Flip book') }}</span>
            </span>
        @endif
        <span class="t-label absolute top-2 left-2 bg-surface-dark px-1.5 py-0.5 text-xs text-on-dark">{{ __('App only') }}</span>
    </span>
    <span class="flex flex-col gap-1">
        <span class="text-body font-medium leading-5 text-ink">{{ $doc->title }}</span>
        <span class="text-sm text-ink-muted">{{ collect([$doc->author, __('Open it in the mobile app')])->filter()->implode(' · ') }}</span>
    </span>
</div>
