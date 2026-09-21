{{--
    The card as it prints, drawn from the same partial as the PDF and scaled
    up to fill its box - up to 1.75×, so the details read at 14 px or more on
    a phone and a desk alike. Needs $preview (or null) and $frame; $empty is
    what to say when there is no card to show.
--}}
<section class="flex flex-col items-center gap-3 border border-line bg-surface-sunk px-1 py-6 sm:px-3" aria-label="{{ __('Preview') }}">
    <p class="t-overline self-start px-2 text-ink-muted sm:px-0">{{ __('Preview') }}</p>
    @if ($preview)
        {{-- 54 mm is about 204 px. The scale is worked out from the room there
             is, and again when the window changes; until then, 1.4×. --}}
        <div x-data="{ scale: 1.4, fit() { this.scale = Math.min(1.75, this.$el.parentElement.clientWidth / this.$refs.card.offsetWidth) } }"
            x-init="$nextTick(() => fit())" x-on:resize.window.debounce.100ms="fit()"
            class="w-full" :style="{ height: `calc(85.6mm * ${scale})` }" style="height: calc(85.6mm * 1.4);">
            {{-- Object syntax: a string would replace the whole style, width and all. --}}
            <div x-ref="card" :style="{ transform: `scale(${scale})` }"
                style="width: 54mm; margin: 0 auto; transform: scale(1.4); transform-origin: top center; box-shadow: 0 1px 4px rgba(0,0,0,.18);">
                @include('pdf.partials.id-card', ['card' => $preview, 'frame' => $frame])
            </div>
        </div>
        <p class="px-2 text-center text-sm text-ink-muted">{{ __('Actual size 54 × 86 mm, one side.') }}</p>
    @else
        <p class="py-10 text-center text-sm text-ink-muted">{{ $empty }}</p>
    @endif
</section>
