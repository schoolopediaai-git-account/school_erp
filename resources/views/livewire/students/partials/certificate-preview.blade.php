{{--
    A character certificate as it prints, drawn from the same partial as the
    PDF (pdf/partials/character-certificate) and scaled down to fit its box -
    the A4 page is 210 mm wide, the box is whatever the screen has. Needs
    $preview: cert, images, letterhead (CharacterCertificateService::preview).
--}}
<section class="flex flex-col gap-3 border border-line bg-surface-sunk p-3" aria-label="{{ __('Preview') }}">
    <p class="t-overline text-ink-muted">{{ __('Preview — as it will print on A4') }}</p>

    @include('pdf.partials.character-certificate-style')

    {{-- 210 mm is about 794 px. The scale is worked out from the room there
         is, and again when the window changes. --}}
    <div
        x-data="{
            scale: 0.5,
            height: 0,
            fit() {
                this.scale = Math.min(1, this.$el.clientWidth / this.$refs.page.offsetWidth);
                this.height = this.$refs.page.offsetHeight * this.scale;
            },
        }"
        x-init="$nextTick(() => fit()); new ResizeObserver(() => fit()).observe($refs.page)"
        x-on:resize.window.debounce.100ms="fit()"
        class="w-full overflow-hidden"
        {{-- The page's own height, scaled: wording that runs past one A4
             page shows the second page too, never cut off. --}}
        :style="height ? { height: `${height}px` } : { height: `calc(297mm * ${scale})` }"
        style="height: calc(297mm * 0.5);"
    >
        <div x-ref="page" :style="{ transform: `scale(${scale})` }"
            class="ccx-paper" style="transform: scale(0.5); transform-origin: top left;">
            @include('pdf.partials.character-certificate', $preview)
        </div>
    </div>
</section>
