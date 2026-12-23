{{--
 | A note on Manage Games where nothing can be listed yet: what it is and
 | what to do next.
 |
 | $title  the short heading
 | $body   one or two plain sentences
 | $link   true: a button to Manage E-library (for whoever may open it)
--}}
<div class="flex flex-col items-start gap-3 px-4 py-10 sm:px-8" dusk="games-empty">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="size-10 text-line-strong" aria-hidden="true">
        <rect x="2.5" y="6.5" width="19" height="11"/>
        <path d="M7 10v4M5 12h4M15.5 11h.01M18 13h.01" stroke-linecap="square" />
    </svg>
    <p class="t-overline text-ink-muted">{{ $title }}</p>
    <p class="text-body text-ink-soft">{{ $body }}</p>
    @if (! empty($link) && auth()->user()?->canAny(['elibrary.manage', 'elibrary.general', 'smartclass.subjects']))
        <x-button variant="ghost" size="sm" :href="route('smartclass.elibrary.manage')" wire:navigate>{{ __('Open Manage E-library') }}</x-button>
    @endif
</div>
