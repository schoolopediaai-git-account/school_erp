{{-- The "+ Add to …" popup under a list dropdown (App\Livewire\Settings\QuickLookup). --}}
<div>
    @if ($open)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);"
            x-data x-on:keydown.escape.window="$wire.close()">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="dialog" aria-modal="true" aria-labelledby="quick-lookup-title">
                <h2 id="quick-lookup-title" class="t-title text-xl">{{ __('Add to :list', ['list' => $listName]) }}</h2>
                <p class="mt-2 text-sm leading-5 text-ink-muted">
                    {{ __('It is added to Settings → Master lists and chosen here straight away.') }}
                </p>

                <form wire:submit="save" class="mt-6 flex flex-col gap-5">
                    <x-form.field name="name" :label="__('Name')" required autofocus wire:model="name" />

                    {{-- A list whose values each behave like a built-in one says which. --}}
                    @if ($behaviour)
                        <x-form.select name="mapsTo" :label="$behaviour['label']" :options="$behaviour['options']" :keyed="true" required wire:model="mapsTo" />
                    @endif

                    <div class="flex flex-col gap-3 sm:flex-row sm:justify-end">
                        <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
                        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('Add') }}</x-button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
