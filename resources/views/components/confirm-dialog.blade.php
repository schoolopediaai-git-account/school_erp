{{--
    The one confirm dialog (resources/js/app-confirm.js). Mounted once per
    layout; every wire:confirm, every "leave without saving?" and every
    script that used to call window.confirm() asks this instead, so the
    browser's own "localhost says ..." box never appears.

    Looks like <x-confirm>: the question as the title, what happens beneath
    it, Cancel and the action. The action is red when it removes something.
    Above drawers (z-50), the chat (z-55); below toasts (z-60), so a toast
    raised by the confirmed action is not hidden behind a closing dialog.
--}}
<div
    data-app-confirm
    data-default-title="{{ __('Please confirm') }}"
    data-default-label="{{ __('Continue') }}"
    data-leave-title="{{ __('Leave without saving?') }}"
    data-leave-label="{{ __('Leave') }}"
    data-expired-title="{{ __('This page has expired') }}"
    data-expired-body="{{ __('You were away for a while. Reload the page to carry on; anything not saved on it is lost.') }}"
    data-expired-label="{{ __('Reload') }}"
    data-upload-title="{{ __('This file is too big') }}"
    data-upload-image-body="{{ __(':name is :size. A photo can be at most 2 MB. Please choose a smaller photo.') }}"
    data-upload-pdf-body="{{ __(':name is :size. A PDF can be at most 3 MB. Please choose a smaller PDF.') }}"
    data-upload-label="{{ __('OK') }}"
    x-data="confirmDialog"
    x-on:app-confirm-next.window="next()"
    x-show="open"
    x-cloak
    x-transition.opacity.duration.100ms
    x-on:keydown.escape.prevent.stop="answer(false)"
    x-on:keydown.enter.prevent.stop="enter($event)"
    x-on:keydown.tab="trap($event)"
    class="fixed inset-0 z-[58] flex items-end justify-center p-4 sm:items-center"
    style="background-color: var(--overlay-scrim);"
>
    <div
        x-ref="panel"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="app-confirm-title"
        x-bind:aria-describedby="body ? 'app-confirm-body' : null"
        class="w-full max-w-md border border-line-strong bg-surface-raised p-6"
    >
        <h2 id="app-confirm-title" class="t-title text-xl" x-text="title"></h2>

        <p id="app-confirm-body" x-show="body" class="mt-4 whitespace-pre-line text-body leading-6 text-ink-soft" x-text="body"></p>

        <template x-if="expect !== null">
            <label class="mt-5 block">
                <span class="t-label text-ink-muted">{{ __('Type it to confirm') }}</span>
                <input x-ref="typed" x-model="typed" type="text" autocomplete="off" class="u-input mt-2 w-full bg-transparent py-2 text-body text-ink" />
            </label>
        </template>

        <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
            <x-button variant="ghost" x-ref="cancel" x-show="! alert" x-on:click="answer(false)" data-app-confirm-cancel>{{ __('Cancel') }}</x-button>
            <x-button variant="primary" x-ref="confirm" x-show="! danger" x-on:click="answer(true)" x-text="confirmLabel" data-app-confirm-ok></x-button>
            <x-button variant="danger" x-ref="confirmDanger" x-show="danger" x-on:click="answer(true)" x-text="confirmLabel" data-app-confirm-ok></x-button>
        </div>
    </div>
</div>
