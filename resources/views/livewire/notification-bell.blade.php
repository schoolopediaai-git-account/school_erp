{{-- The bell, beside the account. `click.outside` is on the wrapper, not the
     panel: on the panel it would also fire for the trigger and close the menu
     in the same click that opened it.

     No wire:poll: bellWatch (resources/js/notification-popups.js) asks
     `check` every 30 seconds while the tab is in view, and pops up what is
     new. --}}
<div
    class="relative"
    x-data="bellWatch({ user: {{ (int) auth()->id() }} })"
    @click.outside="bell = false"
    @keydown.escape.window="bell = false"
    @bell-popups.window="arrived($event.detail.items)"
>
    <button
        type="button"
        @click="bell = ! bell"
        class="relative grid h-9 w-9 place-items-center border border-transparent bg-surface-sunk text-ink-muted transition-colors hover:text-ink"
        :class="bell ? 'border-line-strong text-ink' : ''"
        :aria-expanded="bell.toString()"
        aria-haspopup="menu"
        aria-label="{{ $unread
            ? trans_choice('{1}1 notification you have not read|[2,*]:count notifications you have not read', $unread, ['count' => $unread])
            : __('Notifications') }}"
    >
        <x-nav-icon name="bell" class="h-5 w-5" />

        {{-- The count, not only a dot: "3 waiting" and "11 waiting" are
             different mornings. Past 9 it stops counting and says so. --}}
        @if ($unread)
            <span class="t-num absolute -top-2 -right-2 grid h-5 min-w-5 place-items-center bg-copper px-1 text-sm leading-none font-medium text-ink-invert">
                {{ $unread > 9 ? '9+' : $unread }}
            </span>
        @endif
    </button>

    <div
        x-cloak
        x-show="bell"
        x-transition.opacity.duration.100ms
        class="absolute top-full right-0 z-30 mt-2 flex max-h-[70vh] w-[min(22rem,calc(100vw-2rem))] flex-col border border-line bg-surface"
        style="box-shadow: var(--shadow-navbar);"
        role="menu"
    >
        <div class="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
            <p class="t-overline text-ink-muted">{{ __('Notifications') }}</p>
            @if ($unread)
                <button type="button" wire:click="markAllRead" class="t-label text-copper transition-colors hover:text-copper-deep">
                    {{ __('Mark all read') }}
                </button>
            @endif
        </div>

        {{-- Only what is still unread. Reading one - by opening it or with the
             tick - takes it off this list; the full history is on the
             Notifications page linked below. --}}
        <ol class="min-h-0 flex-1 overflow-y-auto">
            @forelse ($notices as $notice)
                @php
                    $data = $notice->data;
                    $accents = [
                        'amber' => 'bg-amber',
                        'success' => 'bg-success',
                        'error' => 'bg-error',
                        'stone' => 'bg-stone',
                    ];
                @endphp

                <li wire:key="notice-{{ $notice->id }}" class="group relative flex items-stretch border-b border-line-soft bg-surface-tint last:border-b-0">
                    <button
                        type="button"
                        wire:click="open('{{ $notice->id }}')"
                        class="u-row flex min-w-0 flex-1 items-start gap-3 py-3 pr-2 pl-4 text-left transition-colors hover:bg-surface-sunk"
                    >
                        {{-- Unread is a bar, not only a tint: a tint alone is
                             the first thing to go on a dim phone screen. --}}
                        <span class="mt-1.5 h-2 w-2 shrink-0 {{ $accents[$data['accent'] ?? 'amber'] ?? 'bg-amber' }}" aria-hidden="true"></span>

                        <span class="min-w-0 flex-1">
                            <span class="block text-body leading-5 font-medium text-ink">
                                {{ $data['title'] ?? __('Something happened') }}
                            </span>
                            @if (! empty($data['body']))
                                <span class="mt-0.5 block text-sm leading-5 text-ink-muted">{{ $data['body'] }}</span>
                            @endif
                            <span class="t-num mt-1 block text-sm text-ink-muted">{{ $notice->created_at->diffForHumans() }}</span>
                        </span>
                    </button>

                    <button
                        type="button"
                        wire:click="markRead('{{ $notice->id }}')"
                        class="grid w-10 shrink-0 place-items-center text-ink-muted transition-colors hover:bg-surface-sunk hover:text-copper"
                        title="{{ __('Mark as read') }}"
                        aria-label="{{ __('Mark “:title” as read', ['title' => $data['title'] ?? __('this notification')]) }}"
                    >
                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true">
                            <path d="m3 8.5 3.25 3.25L13 5" />
                        </svg>
                    </button>
                </li>
            @empty
                <li class="px-4 py-8 text-center">
                    <p class="text-body text-ink">{{ __('You are all caught up.') }}</p>
                    <p class="mt-1 text-sm text-ink-muted">{{ __('Notifications you have read are on the Notifications page.') }}</p>
                </li>
            @endforelse
        </ol>

        {{-- Desktop alerts: the browser asks only after this click, never on
             page load. Hidden once answered or where the browser has none. --}}
        <div x-cloak x-show="alerts === 'default' || alerts === 'denied'" class="border-t border-line px-4 py-3">
            <button
                type="button"
                x-show="alerts === 'default'"
                @click="enableAlerts()"
                class="t-label flex w-full items-center gap-2 text-left text-copper transition-colors hover:text-copper-deep"
            >
                <x-nav-icon name="bell" class="h-4 w-4" />
                {{ __('Turn on desktop alerts') }}
            </button>
            <p x-show="alerts === 'denied'" class="text-sm text-ink-muted">
                {{ __('Desktop alerts are blocked for this site. Allow notifications in the browser settings to turn them on.') }}
            </p>
        </div>

        <a
            href="{{ route('notifications.index') }}"
            wire:navigate
            @click="bell = false"
            class="group flex items-center justify-between gap-3 border-t border-line px-4 py-3 transition-colors hover:bg-surface-tint"
        >
            <span class="t-label text-copper group-hover:text-copper-deep">{{ __('See all notifications') }}</span>
            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4 text-copper transition-transform duration-200 group-hover:translate-x-1" aria-hidden="true">
                <path d="M3 8h10M9 4l4 4-4 4" />
            </svg>
        </a>
    </div>

    {{-- New notifications pop up here, bottom right (full width at a phone,
         inside the 16px gutter). Teleported to the body: below lg the bell
         itself sits in a hidden bar, and the popups must still show. Up to
         three, newest on top; each goes after 10 seconds unless the pointer
         or focus is on it. The word "New" carries the meaning; the accent
         only reinforces it. --}}
    <template x-teleport="body">
        <div
            class="pointer-events-none fixed inset-x-0 bottom-0 z-[59] flex flex-col items-stretch gap-2 px-4 pb-4 sm:items-end sm:px-6 sm:pb-6"
            aria-live="polite"
            aria-relevant="additions"
        >
            <template x-for="popup in popups" :key="popup.id">
                <div
                    x-transition:enter="transition ease-out duration-150"
                    x-transition:enter-start="opacity-0 translate-y-2"
                    x-transition:enter-end="opacity-100 translate-y-0"
                    class="pointer-events-auto w-full border border-line border-l-[3px] bg-surface sm:w-[24rem]"
                    :class="{
                        'border-l-amber': popup.accent === 'amber',
                        'border-l-success': popup.accent === 'success',
                        'border-l-error': popup.accent === 'error',
                        'border-l-stone': popup.accent === 'stone',
                    }"
                    style="box-shadow: var(--shadow-navbar);"
                    role="status"
                    data-bell-popup
                    @mouseenter="hold(popup.id)"
                    @mouseleave="resume(popup.id)"
                    @focusin="hold(popup.id)"
                    @focusout="resume(popup.id)"
                >
                    <div class="flex items-start gap-3 px-4 pt-3">
                        <span
                            class="mt-0.5 grid h-8 w-8 shrink-0 place-items-center bg-surface-sunk"
                            :class="{
                                'text-amber': popup.accent === 'amber',
                                'text-success': popup.accent === 'success',
                                'text-error': popup.accent === 'error',
                                'text-stone': popup.accent === 'stone',
                            }"
                            x-html="popup.icon"
                            aria-hidden="true"
                        ></span>
                        <div class="min-w-0 flex-1">
                            <p class="t-overline text-ink-muted" x-text="popup.overline || @js(__('New notification'))"></p>
                            <p class="mt-0.5 text-body leading-5 font-medium text-ink" x-text="popup.title"></p>
                            <p x-show="popup.body" class="mt-0.5 line-clamp-3 text-sm leading-5 text-ink-muted" x-text="popup.body"></p>
                        </div>
                    </div>
                    <div class="flex items-center justify-end gap-2 px-4 pt-2 pb-3">
                        <x-button variant="ghost" size="sm" @click="close(popup.id)">{{ __('Cancel') }}</x-button>
                        <x-button size="sm" @click="open(popup.id)">{{ __('Open') }}</x-button>
                    </div>
                </div>
            </template>
        </div>
    </template>
</div>
