{{-- Inventory setup: the Categories tab (M19-19). --}}
<x-card tone="raised" accent="stone" :lift="false">
    <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">{{ __('What kind of thing an item is. Used to filter the stock list and the reports.') }}</p>

    @if ($categories->isEmpty())
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
            <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No categories yet. Add one, such as Stationery or Uniform.') }}</p>
            <x-button size="sm" wire:click="addCategory">{{ __('Add category') }}</x-button>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full border-collapse text-body md:min-w-[32rem]" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Category') }}</th>
                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Items') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($categories as $category)
                        <tr wire:key="category-{{ $category->id }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3 align-top" data-cell="identity">
                                <button type="button" wire:click="editCategory({{ $category->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $category->name }}</button>
                                @unless ($category->is_active)
                                    <span class="t-overline block text-ink-muted">{{ __('Not in use') }}</span>
                                @endunless
                            </td>
                            <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Items') }}">{{ $category->items_count }}</td>
                            <td class="px-6 py-3 align-top" data-cell="actions">
                                <div class="flex items-center justify-end">
                                    <x-button size="sm" variant="ghost" wire:click="editCategory({{ $category->id }})" dusk="edit-category-{{ $category->id }}">{{ __('Edit') }}</x-button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-card>
