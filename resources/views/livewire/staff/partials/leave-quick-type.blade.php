{{-- The "+ Add a kind" popup under Kind of leave on the apply form: the name
     and whether it is paid. The rest is set on the Kinds of leave tab. --}}
<div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);"
    x-data x-on:keydown.escape.window="$wire.closeQuickType()">
    <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="dialog" aria-modal="true" aria-labelledby="quick-type-title">
        <h2 id="quick-type-title" class="t-title text-xl">{{ __('Add a kind of leave') }}</h2>
        <p class="mt-2 text-sm leading-5 text-ink-muted">
            {{ __('It is added to Kinds of leave with no yearly limit, and chosen here straight away.') }}
        </p>

        <form wire:submit="saveQuickType" class="mt-6 flex flex-col gap-5">
            <x-form.field name="quickName" :label="__('Name')" required autofocus wire:model="quickName" />
            <x-form.checkbox name="quickPaid" wire:model="quickPaid" :label="__('Paid leave')" />

            <div class="flex flex-col gap-3 sm:flex-row sm:justify-end">
                <x-button variant="ghost" wire:click="closeQuickType">{{ __('Cancel') }}</x-button>
                <x-button type="submit" wire:loading.attr="disabled" wire:target="saveQuickType">{{ __('Add') }}</x-button>
            </div>
        </form>
    </div>
</div>
