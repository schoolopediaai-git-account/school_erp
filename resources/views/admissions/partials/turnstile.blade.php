{{--
    Cloudflare Turnstile, when the school has configured it. The token lands
    in the component's turnstileToken (deferred - it goes with the next
    Continue or Submit). wire:ignore, so a re-render does not wipe the widget.
--}}
@if ($siteKey)
    <div class="flex flex-col gap-2">
        <div
            wire:ignore
            x-data="{
                id: null,
                draw() {
                    if (! window.turnstile) { setTimeout(() => this.draw(), 300); return; }
                    this.id = window.turnstile.render(this.$refs.box, {
                        sitekey: @js($siteKey),
                        callback: (token) => { $wire.turnstileToken = token },
                        'expired-callback': () => { $wire.turnstileToken = '' },
                    });
                },
            }"
            x-init="draw()"
            x-on:turnstile-reset.window="window.turnstile && id !== null && window.turnstile.reset(id)"
        >
            <div x-ref="box"></div>
        </div>
        @error('form.turnstile')
            <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
        @enderror
    </div>
@endif
