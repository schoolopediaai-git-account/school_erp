<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Menu order')"
        :subtitle="__('Drag the pages of a menu into the order you want. A page stays in its own menu. Everyone sees the new order.')"
    />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12 lg:items-start lg:gap-x-(--gutter)">
        {{-- Which menu, and putting it back (owner, 2026-12-04). --}}
        <x-card tone="raised" :lift="false" accent="amber" :title="__('Choose a menu')" class="min-w-0 lg:col-span-4">
            <div class="flex flex-col gap-5">
                <x-form.select
                    name="group"
                    :label="__('Main menu')"
                    :options="$groups"
                    keyed
                    search-threshold="0"
                    wire:model.live="group"
                    dusk="menu-group"
                />

                <ul class="flex list-disc flex-col gap-1 pl-5 text-sm text-ink-muted">
                    <li>{{ __('Hold a page and drag it up or down. It is saved when you let go.') }}</li>
                    <li>{{ __('Pages inside a dropdown are dragged inside that dropdown.') }}</li>
                    <li>{{ __('Or use the arrows to move a page one place.') }}</li>
                </ul>

                <div>
                    <x-button variant="ghost" wire:click="askReset" dusk="menu-order-reset">{{ __('Back to usual order') }}</x-button>
                </div>
            </div>
        </x-card>

        <x-card tone="raised" :lift="false" accent="copper" :title="$group" class="min-w-0 lg:col-span-8">
            {{-- Drag to arrange (resources/js/sort-grid.js), saved on drop. --}}
            <ul class="flex flex-col gap-2" x-data="sortGrid({ method: 'arrange' })" wire:key="menu-list-{{ md5($group) }}" dusk="menu-order-list">
                @foreach ($items as $item)
                    <li data-sort-id="{{ $item['key'] }}" wire:key="menu-item-{{ md5($item['key']) }}"
                        class="cursor-grab border border-line bg-surface-raised active:cursor-grabbing">
                        <div class="flex items-center gap-3 px-3 py-2.5">
                            {{-- Drag handle --}}
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true">
                                <circle cx="7" cy="5" r="1.4"/><circle cx="13" cy="5" r="1.4"/><circle cx="7" cy="10" r="1.4"/><circle cx="13" cy="10" r="1.4"/><circle cx="7" cy="15" r="1.4"/><circle cx="13" cy="15" r="1.4"/>
                            </svg>
                            <x-nav-icon :name="$item['icon']" />
                            <span class="flex-1 font-medium text-ink">{{ $item['label'] }}</span>
                            @if (! empty($item['children']))
                                <span class="text-sm text-ink-muted">{{ trans_choice('{1}1 page|[2,*]:count pages', count($item['children']), ['count' => count($item['children'])]) }}</span>
                            @endif
                            <div class="flex gap-1" data-sort-ignore>
                                <button type="button" wire:click="move(@js($item['key']), -1)" @disabled($loop->first)
                                    class="p-1.5 text-ink-soft hover:bg-surface-tint hover:text-ink disabled:opacity-30"
                                    title="{{ __('Move up') }}" aria-label="{{ __('Move :page up', ['page' => $item['label']]) }}">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="M5 12l5-5 5 5"/></svg>
                                </button>
                                <button type="button" wire:click="move(@js($item['key']), 1)" @disabled($loop->last)
                                    class="p-1.5 text-ink-soft hover:bg-surface-tint hover:text-ink disabled:opacity-30"
                                    title="{{ __('Move down') }}" aria-label="{{ __('Move :page down', ['page' => $item['label']]) }}">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4" aria-hidden="true"><path d="M5 8l5 5 5-5"/></svg>
                                </button>
                            </div>
                        </div>

                        {{-- A dropdown's own pages: dragged among themselves only. --}}
                        @if (! empty($item['children']))
                            <ul class="mx-3 mb-3 ml-10 flex flex-col gap-1 border-l border-line pl-3"
                                x-data="sortGrid({ method: 'arrange' })">
                                @foreach ($item['children'] as $kid)
                                    <li data-sort-id="{{ $kid['key'] }}" wire:key="menu-kid-{{ md5($kid['key']) }}"
                                        class="flex cursor-grab items-center gap-3 border border-line bg-surface px-3 py-1.5 text-sm active:cursor-grabbing">
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5 shrink-0 text-ink-muted" aria-hidden="true">
                                            <circle cx="7" cy="5" r="1.4"/><circle cx="13" cy="5" r="1.4"/><circle cx="7" cy="10" r="1.4"/><circle cx="13" cy="10" r="1.4"/><circle cx="7" cy="15" r="1.4"/><circle cx="13" cy="15" r="1.4"/>
                                        </svg>
                                        <span class="flex-1 text-ink-soft">{{ $kid['label'] }}</span>
                                        <div class="flex gap-1" data-sort-ignore>
                                            <button type="button" wire:click="move(@js($kid['key']), -1)" @disabled($loop->first)
                                                class="p-1 text-ink-soft hover:bg-surface-tint hover:text-ink disabled:opacity-30"
                                                title="{{ __('Move up') }}" aria-label="{{ __('Move :page up', ['page' => $kid['label']]) }}">
                                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-3.5 w-3.5" aria-hidden="true"><path d="M5 12l5-5 5 5"/></svg>
                                            </button>
                                            <button type="button" wire:click="move(@js($kid['key']), 1)" @disabled($loop->last)
                                                class="p-1 text-ink-soft hover:bg-surface-tint hover:text-ink disabled:opacity-30"
                                                title="{{ __('Move down') }}" aria-label="{{ __('Move :page down', ['page' => $kid['label']]) }}">
                                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" class="h-3.5 w-3.5" aria-hidden="true"><path d="M5 8l5 5 5-5"/></svg>
                                            </button>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-card>
    </div>

    @if ($resetting)
        <x-confirm
            :title="__('Put :group back to the usual order?', ['group' => $group])"
            :body="__('The pages of this menu, and of its dropdowns, go back to the order they came in. Everyone sees it.')"
            :confirm="__('Put back')"
            action="confirmReset"
            cancel="cancelReset"
            variant="primary"
            dusk="menu-order-reset-confirm"
        />
    @endif
</div>
