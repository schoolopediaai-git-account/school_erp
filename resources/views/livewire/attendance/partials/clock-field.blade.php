{{--
    A time, picked on a clock face. The box shows the time; a tap opens the
    clock on that time, or on the current time when there is none, so marking
    somebody as they walk in is: tap, Set.

    Needs:
      $read     JS expression that reads the value   (notes[5].check_in)
      $write    JS expression that stores `v`         (notes[5].check_in = v)
      $label    what the time is                      (In)
      $readOnly
      $placeholder (optional)

    On a phone the clock rises from the bottom of the screen, where the
    thumb is; on a wider screen it opens under the box.
--}}
<div
    x-data="clockPicker({ value: () => {{ $read }}, onPick: (v) => { {{ $write }} } })"
    class="relative"
    x-on:keydown.escape.window="open && close()"
>
    <span class="t-overline mb-1 block text-sm text-ink-muted">{{ $label }}</span>
    <button
        type="button"
        x-on:click="show()"
        :aria-expanded="open"
        aria-haspopup="dialog"
        aria-label="{{ $label }} {{ __('time') }}"
        class="group flex h-10 w-[5.75rem] items-center justify-between gap-1.5 border-b border-line-strong px-1 text-left transition-colors hover:border-copper disabled:cursor-not-allowed disabled:opacity-60"
        :class="open && 'border-copper'"
        @disabled($readOnly)
    >
        <span class="t-num text-body" :class="display ? 'text-ink' : 'text-line-strong'" x-text="display || @js($placeholder ?? '--:--')"></span>
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4 shrink-0 text-ink-muted group-hover:text-copper-text" aria-hidden="true">
            <circle cx="10" cy="10" r="7.5" /><path d="M10 5.5V10l3 2" />
        </svg>
    </button>

    <template x-teleport="body">
        <div x-show="open" x-cloak class="fixed inset-0 z-[70] sm:contents">
            {{-- Phone: a dimmed page behind the sheet; tap it to close. --}}
            <div class="absolute inset-0 sm:hidden" style="background-color: var(--overlay-scrim);" x-on:click="close()"></div>
        </div>
    </template>

    <div
        x-show="open"
        x-cloak
        x-transition:enter="transition duration-200 ease-out motion-reduce:transition-none"
        x-transition:enter-start="translate-y-4 opacity-0"
        x-transition:enter-end="translate-y-0 opacity-100"
        x-on:click.outside="close()"
        role="dialog"
        aria-label="{{ __('Pick the :part time', ['part' => $label]) }}"
        class="fixed inset-x-0 bottom-0 z-[71] flex flex-col border-t-[3px] border-t-copper bg-surface-raised px-5 pt-4 pb-5 sm:absolute sm:inset-x-auto sm:top-full sm:bottom-auto sm:left-0 sm:mt-2 sm:w-72 sm:border sm:border-t-[3px] sm:border-line-strong sm:border-t-copper sm:px-4 sm:pb-4"
        style="padding-bottom: max(1.25rem, env(safe-area-inset-bottom));"
    >
        {{-- The time as it stands, large. Hours and minutes are tabs: tap
             one to set it on the dial. --}}
        <div class="flex items-center justify-between gap-3">
            <p class="t-overline text-ink-muted">{{ $label }}</p>
            <button type="button" x-on:click="setNow()" class="t-label text-sm text-copper-text hover:underline">{{ __('Now') }}</button>
        </div>

        <div class="mt-2 flex items-center justify-center gap-3">
            <button type="button" x-on:click="nudge(-1)" class="grid h-9 w-9 place-items-center border border-line text-ink-muted hover:border-copper hover:text-copper-text" aria-label="{{ __('One minute earlier') }}">−</button>

            <div class="t-num flex items-baseline text-figure-xl leading-none font-medium">
                <button type="button" x-on:click="mode = 'hour'" class="px-1 transition-colors" :class="mode === 'hour' ? 'bg-surface-tint text-copper-text' : 'text-ink'" x-text="String(hour12).padStart(2, '0')"></button>
                <span class="text-ink-muted">:</span>
                <button type="button" x-on:click="mode = 'minute'" class="px-1 transition-colors" :class="mode === 'minute' ? 'bg-surface-tint text-copper-text' : 'text-ink'" x-text="String(minute).padStart(2, '0')"></button>
            </div>

            <div class="flex flex-col">
                <button type="button" x-on:click="setPm(false)" class="t-label border px-2 py-0.5 text-sm" :class="! pm ? 'border-copper bg-copper text-ink-invert' : 'border-line text-ink-muted'">AM</button>
                <button type="button" x-on:click="setPm(true)" class="t-label -mt-px border px-2 py-0.5 text-sm" :class="pm ? 'border-copper bg-copper text-ink-invert' : 'border-line text-ink-muted'">PM</button>
            </div>

            <button type="button" x-on:click="nudge(1)" class="grid h-9 w-9 place-items-center border border-line text-ink-muted hover:border-copper hover:text-copper-text" aria-label="{{ __('One minute later') }}">+</button>
        </div>

        <p class="mt-1 text-center text-sm text-ink-muted" x-text="mode === 'hour' ? @js(__('Tap the hour')) : @js(__('Tap or drag to the minute'))"></p>

        {{-- The face. Round because a clock is; the radius comes from the
             one round token the system keeps (--radius-avatar). --}}
        <div
            x-ref="face"
            x-on:pointerdown.prevent="press($event)"
            x-on:pointermove="move($event)"
            x-on:pointerup="release()"
            x-on:pointerleave="release()"
            class="relative mx-auto mt-3 aspect-square w-full max-w-60 cursor-pointer touch-none select-none"
            style="border-radius: var(--radius-avatar); background-image: radial-gradient(circle, var(--color-surface-raised) 0 20%, var(--color-surface-tint) 21%);"
        >
            {{-- The hand, from the centre to the chosen mark. --}}
            {{-- Bottom pinned to the centre and turned about it: no translate
                 in the transform, or the pivot drifts off the centre. --}}
            <div class="pointer-events-none absolute bottom-1/2 h-[40%] w-0.5 origin-bottom bg-copper transition-transform duration-150 motion-reduce:transition-none" :style="`left: calc(50% - 1px); transform: rotate(${handAngle}deg)`">
                <span class="absolute -top-4 left-1/2 h-8 w-8 -translate-x-1/2 bg-copper/25" style="border-radius: var(--radius-avatar);"></span>
            </div>
            <span class="pointer-events-none absolute top-1/2 left-1/2 h-2.5 w-2.5 -translate-x-1/2 -translate-y-1/2 bg-copper" style="border-radius: var(--radius-avatar);"></span>

            <template x-for="(mark, index) in marks" :key="mode + index">
                <button
                    type="button"
                    x-on:pointerdown.stop
                    x-on:click.stop="pickMark(index)"
                    class="t-num absolute grid h-9 w-9 -translate-x-1/2 -translate-y-1/2 place-items-center text-sm transition-colors"
                    :class="mark.active ? 'bg-copper font-medium text-ink-invert' : 'text-ink hover:bg-surface-raised'"
                    :style="`left: ${mark.left}%; top: ${mark.top}%; border-radius: var(--radius-avatar);`"
                    x-text="mark.label"
                ></button>
            </template>
        </div>

        <div class="mt-4 grid grid-cols-3 gap-2">
            <x-button variant="ghost" size="sm" x-on:click="clear()">{{ __('Clear') }}</x-button>
            <x-button variant="ghost" size="sm" x-on:click="close()">{{ __('Cancel') }}</x-button>
            <x-button size="sm" x-on:click="confirm()">{{ __('Set') }}</x-button>
        </div>
    </div>
</div>
