{{--
    The one place a "that saved" message appears.

    It sits in the app layout, so every screen gets it without re-implementing
    an Alpine block - and, more importantly, without any screen forgetting to.
    A flash from a redirect (admitting a student, then landing on the register)
    is picked up here too; before this existed those messages were set on the
    server and never rendered anywhere.

    Fixed to the viewport rather than the top of the page: when someone ticks a
    checkbox halfway down a long form, their eye is on the checkbox, not on the
    page header.
--}}
<div
    class="pointer-events-none fixed inset-x-0 bottom-0 z-[60] flex justify-center px-4 pb-4 sm:justify-end sm:px-6 sm:pb-6"
    x-data="{
        show: false,
        message: '',
        variant: 'success',
        timer: null,

        push(message, variant = 'success') {
            if (! message) return;

            this.message = message;
            this.variant = variant;
            this.show = true;

            // Replace rather than stack: ticking four boxes quickly should
            // leave one current message, not a pile to dismiss.
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.show = false, variant === 'error' ? 9000 : 5000);
        },

        init() {
            @if (session('status'))
                this.push(@js(session('status')), 'success');
            @endif

            @if (session('error'))
                this.push(@js(session('error')), 'error');
            @endif
        },
    }"
    @toast.window="push($event.detail.message, $event.detail.variant ?? 'success')"
    aria-live="polite"
    aria-atomic="true"
>
    <div
        x-show="show"
        x-cloak
        x-transition:enter="transition ease-out duration-150"
        x-transition:enter-start="opacity-0 translate-y-2"
        x-transition:enter-end="opacity-100 translate-y-0"
        x-transition:leave="transition ease-in duration-100"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        class="pointer-events-auto flex w-full max-w-md items-start gap-4 border-l-[3px] px-5 py-4"
        :class="{
            'border-l-success bg-success-fill': variant === 'success',
            'border-l-error bg-error-fill': variant === 'error',
            'border-l-copper bg-surface-sunk': variant === 'info',
        }"
        style="box-shadow: var(--shadow-navbar);"
        role="status"
    >
        {{-- The word carries the meaning; the colour only reinforces it. --}}
        <span
            class="t-overline shrink-0 pt-0.5"
            :class="{
                'text-success': variant === 'success',
                'text-error': variant === 'error',
                'text-copper-text': variant === 'info',
            }"
            x-text="variant === 'error' ? @js(__('Not done')) : (variant === 'info' ? @js(__('Note')) : @js(__('Saved')))"
        ></span>

        <p
            class="min-w-0 flex-1 text-[15px] leading-6"
            :class="{
                'text-success': variant === 'success',
                'text-error': variant === 'error',
                'text-ink-soft': variant === 'info',
            }"
            x-text="message"
        ></p>

        <button
            type="button"
            @click="show = false"
            class="t-overline shrink-0 pt-0.5 opacity-60 hover:opacity-100"
            :class="{
                'text-success': variant === 'success',
                'text-error': variant === 'error',
                'text-ink-muted': variant === 'info',
            }"
            aria-label="{{ __('Dismiss') }}"
        >&times;</button>
    </div>
</div>
