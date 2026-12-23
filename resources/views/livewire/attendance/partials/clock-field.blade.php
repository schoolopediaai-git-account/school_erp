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
        class="group flex h-10 w-[6.75rem] items-center justify-between gap-1.5 border-b border-line-strong px-1 text-left transition-colors hover:border-copper disabled:cursor-not-allowed disabled:opacity-60"
        :class="open && 'border-copper'"
        @disabled($readOnly)
    >
        <span class="t-num text-body" :class="display ? 'text-ink' : 'text-line-strong'" x-text="display12 || @js($placeholder ?? '--:-- --')"></span>
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4 shrink-0 text-ink-muted group-hover:text-copper-text" aria-hidden="true">
            <circle cx="10" cy="10" r="7.5" /><path d="M10 5.5V10l3 2" />
        </svg>
    </button>

    @include('partials.clock-face', ['label' => $label])
</div>
