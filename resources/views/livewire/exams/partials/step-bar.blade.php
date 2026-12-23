@php
    $list = $steps['steps'];
    $previous = $list[$current - 2] ?? null;
    $next = $list[$current] ?? null;
@endphp

<div class="flex flex-col gap-3 border border-line-soft bg-surface-alt px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
    <p class="t-overline text-ink-muted">
        {{ $next ? __('Next: :label', ['label' => $next['label']]) : __('Last step') }}
    </p>

    <div class="flex flex-wrap gap-3">
        @if ($previous && $previous['href'])
            <x-button variant="ghost" :href="$previous['href']" wire:navigate>{{ __('Back') }}</x-button>
        @endif

        @if ($next && $next['href'])
            <x-button :href="$next['href']" wire:navigate>{{ __('Continue') }}</x-button>
        @elseif (! $next)
            <x-button :href="route('exams.index')" wire:navigate>{{ __('Done') }}</x-button>
        @endif
    </div>
</div>
