@props([
    // The Livewire method that forgets which record is open.
    'close' => null,
    // Or, for a drawer an Alpine island opens on its own (the report layout
    // designer), the Alpine expression that closes it - in the island's scope.
    'onClose' => null,
    // Names the dialog for a screen reader.
    'label',
    // Kept so existing callers still work; every drawer now fills the page
    // up to the sidebar (owner, 2026-10-03: "width increase karo upto
    // sidebar right side"), so these no longer change the width.
    'wide' => false,
    'half' => false,
])

{{--
    A panel that slides in from the right over a list, for reading one record
    without leaving the list. The X, Escape and a click on the dimmed page all
    close it.

    Livewire decides whether it exists; Alpine only plays it in and out. It
    opens on the next tick so the slide is seen, and on close it slides away
    first and tells Livewire after, or the panel would vanish mid-animation.
    Keep one wire:key for the drawer, not one per record: opening another row
    while it is open then swaps the contents instead of replaying the slide.
--}}
<div
    x-data="{
        open: false,
        init() {
            this.$nextTick(() => {
                this.open = true;
                this.$nextTick(() => this.$refs.close.focus());
            });
            document.documentElement.classList.add('overflow-hidden', 'u-drawer-open');
        },
        shut() {
            this.open = false;
            setTimeout(() => { {{ $onClose ?? '$wire.'.$close.'()' }} }, 250);
        },
        destroy() {
            document.documentElement.classList.remove('overflow-hidden', 'u-drawer-open');
        },
    }"
    x-on:keydown.escape.window="shut()"
    {{-- Everything right of the sidebar, which stays in sight - it follows
         the sidebar collapsing, through the same --sidebar-width. Below lg the
         sidebar is a drawer of its own, so this takes the whole screen. --}}
    {{ $attributes->merge(['class' => 'fixed inset-y-0 right-0 left-0 z-50 lg:left-(--sidebar-width)']) }}
    role="dialog"
    aria-modal="true"
    aria-label="{{ $label }}"
>
    <div
        x-show="open"
        x-transition:enter="transition-opacity duration-300 ease-out motion-reduce:transition-none"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition-opacity duration-200 ease-in motion-reduce:transition-none"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        x-on:click="shut()"
        class="absolute inset-0"
        style="background-color: var(--overlay-scrim);"
        aria-hidden="true"
    ></div>

    <aside
        x-show="open"
        x-transition:enter="transition-transform duration-300 ease-out motion-reduce:transition-none"
        x-transition:enter-start="translate-x-full"
        x-transition:enter-end="translate-x-0"
        x-transition:leave="transition-transform duration-200 ease-in motion-reduce:transition-none"
        x-transition:leave-start="translate-x-0"
        x-transition:leave-end="translate-x-full"
        {{-- The whole width of the page beside the sidebar (owner,
             2026-10-03; it was half the screen, then two thirds). --}}
        class="absolute inset-0 flex flex-col border-l border-line-strong bg-surface"
    >
        {{-- The header stays put while the record scrolls under it, so the X is
             always where the eye left it. --}}
        <header class="flex items-start gap-4 border-b border-line bg-surface-raised px-6 py-5">
            <div class="min-w-0 flex-1">
                {{ $header }}
            </div>

            <button
                type="button"
                x-ref="close"
                x-on:click="shut()"
                class="-mt-1 -mr-2 flex h-10 w-10 shrink-0 items-center justify-center text-ink-muted transition-colors duration-200 hover:bg-surface-tint hover:text-ink"
                aria-label="{{ __('Close') }}"
            >
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-5 w-5" aria-hidden="true">
                    <path d="M5 5l10 10M15 5L5 15" />
                </svg>
            </button>
        </header>

        <div class="flex-1 overflow-y-auto overscroll-contain px-6 py-6">
            <div class="flex flex-col gap-8">
                {{ $slot }}
            </div>
        </div>

        @isset($footer)
            <footer class="flex flex-wrap gap-3 border-t border-line bg-surface-raised px-6 py-4">
                {{ $footer }}
            </footer>
        @endisset
    </aside>
</div>
