@props([
    // What the guide is for. Becomes the localStorage key, so a screen that
    // changes enough to need showing again gets a new one ("fee-setup-3.v2").
    'id',
    // list<array{target?: string, title: string, body: string}> - `target` is a
    // CSS selector on this page; leave it out for a balloon about the screen
    // as a whole. A target that is not on screen is skipped, not pointed at.
    'steps' => [],
    'delay' => 500,
    // A guide inside a drawer or a modal: it answers only its own "Show me
    // how" - $dispatch('guide-start', { id: '<id>' }) - never the page's
    // plain one, so the page's walk-through and the drawer's never run at once.
    'only' => false,
])

{{--
    A walk-through in balloons: what to do on this screen, one thing at a time,
    and what the next step is for.

    It is the answer to a fair complaint about any setup wizard - that it shows
    you five steps and tells you nothing about what any of them wants. It shows
    itself once per screen per browser; "Show me how" in the header replays it.

    Teleported to <body> and placed with fixed coordinates, like x-row-actions:
    almost every target here sits inside a card or a table's scroll wrapper,
    which would clip a balloon positioned inside it.
--}}
@if ($steps !== [])
    <div
        x-data="guide({{ Js::from(['key' => 'guide:'.$id, 'steps' => $steps, 'delay' => $delay]) }})"
        @guide-start.window="($event.detail?.id ? $event.detail.id === {{ Js::from($id) }} : {{ $only ? 'false' : 'true' }}) && start()"
        wire:key="guide-{{ $id }}"
        {{-- No box of its own: in a page's gap-10 column it would add a gap. --}}
        class="contents"
    >
        <template x-teleport="body">
            <div
                x-show="open"
                x-cloak
                x-transition.opacity.duration.150ms
                class="u-guide fixed z-60"
                :style="style"
                :data-placement="placement"
                x-ref="balloon"
                tabindex="-1"
                role="dialog"
                aria-live="polite"
                :aria-label="step?.title"
                @click.outside="outside()"
                @keydown.escape.prevent.stop="finish()"
                @keydown.arrow-right.prevent="next()"
                @keydown.arrow-left.prevent="back()"
                dusk="guide"
            >
                <span class="u-guide-arrow" :style="arrow" aria-hidden="true"></span>

                <div class="flex items-start justify-between gap-4">
                    <p class="t-overline text-copper-text" x-text="step?.title"></p>
                    <button
                        type="button"
                        @click="finish()"
                        class="-mt-1 -mr-1 min-h-9 min-w-9 text-lead leading-none text-ink-muted transition-colors hover:text-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                        aria-label="{{ __('Close the guide') }}"
                        dusk="guide-close"
                    >&times;</button>
                </div>

                <p class="mt-2 text-body leading-6 text-ink" x-text="step?.body"></p>

                <div class="mt-4 flex items-center justify-between gap-4 border-t border-line-soft pt-3">
                    <span class="t-num text-sm text-ink-muted">
                        <span x-text="index + 1"></span>&nbsp;/&nbsp;<span x-text="steps.length"></span>
                    </span>

                    <div class="flex items-center gap-2">
                        <x-button x-show="index > 0" @click="back()" variant="ghost" size="sm">{{ __('Back') }}</x-button>
                        <x-button @click="next()" size="sm" dusk="guide-next">
                            <span x-show="! isLast">{{ __('Next') }}</span>
                            <span x-show="isLast" x-cloak>{{ __('Got it') }}</span>
                        </x-button>
                    </div>
                </div>
            </div>
        </template>
    </div>
@endif
