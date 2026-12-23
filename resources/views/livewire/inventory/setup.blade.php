{{--
 | Inventory setup (M19-19): items with their sizes, categories, units,
 | stores, sets (M19-25), and the settings.
 |
 | One tab at a time; each list opens its form in a drawer over it, with
 | Remove as a red button of its own in the drawer's footer. The Settings
 | tab is only there for whoever has inventory.settings - the store keeper
 | runs the other four without it.
--}}
@php
    $tabs = array_filter([
        'items' => __('Items'),
        'categories' => __('Categories'),
        'units' => __('Units'),
        'stores' => __('Stores'),
        'kits' => __('Sets'),
        'settings' => $canSettings ? __('Settings') : null,
    ]);
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Store setup')"
        :subtitle="__('Your items and their sizes, the units they are counted in, the stores they are kept in, and how the store works at your school.')"
    >
        <x-slot:actions>
            @if ($tab === 'items' && $hasItems)
                <x-button size="sm" wire:click="addItem" wire:loading.attr="disabled" wire:target="addItem" dusk="add-item">{{ __('Add item') }}</x-button>
            @elseif ($tab === 'categories')
                <x-button size="sm" wire:click="addCategory" wire:loading.attr="disabled" wire:target="addCategory" dusk="add-category">{{ __('Add category') }}</x-button>
            @elseif ($tab === 'units')
                <x-button size="sm" wire:click="addUnit" wire:loading.attr="disabled" wire:target="addUnit" dusk="add-unit">{{ __('Add unit') }}</x-button>
            @elseif ($tab === 'stores' && ($settings->multiple_stores || $stores->isEmpty()))
                <x-button size="sm" wire:click="addStore" wire:loading.attr="disabled" wire:target="addStore" dusk="add-store">{{ __('Add store') }}</x-button>
            @elseif ($tab === 'kits' && $canSettings && $kits->isNotEmpty())
                <x-button size="sm" wire:click="addKit" wire:loading.attr="disabled" wire:target="addKit" dusk="add-kit">{{ __('Add set') }}</x-button>
            @elseif ($tab === 'settings')
                <x-button size="sm" wire:click="editSettings" wire:loading.attr="disabled" wire:target="editSettings" dusk="edit-settings">{{ __('Change settings') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="-mt-4 flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist" aria-label="{{ __('Store setup') }}">
        @foreach ($tabs as $key => $label)
            <button
                type="button"
                role="tab"
                aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                wire:click="showTab('{{ $key }}')"
                dusk="tab-{{ $key }}"
                @class([
                    't-label -mb-px shrink-0 border-b-2 pb-2 text-sm whitespace-nowrap transition-colors',
                    'border-copper text-copper-text' => $tab === $key,
                    'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                ])
            >{{ $label }}</button>
        @endforeach
    </div>

    <div wire:loading.class="opacity-60" wire:target="showTab">
        @include('livewire.inventory.setup.'.$tab)
    </div>

    {{-- One drawer at a time, whichever tab opened it. --}}
    @if ($drawer !== null)
        @include('livewire.inventory.setup.'.$drawer.'-form')
    @endif

    @if ($confirmingRemove && $editing)
        @php
            $removeName = $editing instanceof \App\Models\Inventory\Unit ? $editing->code : $editing->name;
            $removeBody = match ($drawer) {
                'item' => __('“:name” leaves the item list and cannot be chosen on new entries. Its old entries stay as they are. An item still in stock cannot be removed.', ['name' => $removeName]),
                'category' => __('“:name” leaves the category list. A category that still has items cannot be removed — move them first.', ['name' => $removeName]),
                'unit' => __('“:name” leaves the unit list. A unit items are counted in, or that other units are counted in, cannot be removed.', ['name' => $removeName]),
                'kit' => __('“:name” leaves the list of sets and is no longer offered on Sell. Sales already made stay as they are. A set a student is still owed cannot be removed.', ['name' => $removeName]),
                default => __('“:name” leaves the store list. A store that still holds stock cannot be removed — move the stock first.', ['name' => $removeName]),
            };
        @endphp
        <x-confirm
            :title="__('Remove :name?', ['name' => $removeName])"
            :body="$removeBody"
            :confirm="__('Remove')"
            action="remove"
            cancel="cancelRemove"
        />
    @endif
</div>
