{{-- Book list: every book of the library with its copies in each state - the stock check sheet. --}}
@php use App\Support\Fees\Money; @endphp

<x-card :lift="false" tone="raised" accent="copper" data-print-hide>
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
        <div class="sm:col-span-2">
            <x-form.field name="search" :label="__('Search')" wire:model.live.debounce.400ms="search" :helper="__('Title, author or ISBN')" />
        </div>
        <x-form.select name="category" :label="__('Category')" wire:model.live="category" :options="$categories" :keyed="true" :placeholder="__('Every category')" />
        <x-form.select name="status" :label="__('Copies that are')" wire:model.live="status" :options="$statuses" :keyed="true" :placeholder="__('Any state')" />
    </div>
    <div class="mt-5 flex justify-end border-t border-line-soft pt-4">
        <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
    </div>
</x-card>

<div class="grid grid-cols-2 gap-4 lg:grid-cols-4" data-print-hide>
    <x-stat :label="__('Books')" :value="number_format($summary['books'])" :meta="trans_choice('{0}No copies|{1}1 copy|[2,*]:count copies', $summary['copies'], ['count' => number_format($summary['copies'])])" accent="copper" :index="0"
        :note="__('Different books in the list below, with their copies.')" />
    {{-- Copies, not books: a book with 3 copies counts 3 here, so these stay
         plain figures; the Status filter above narrows the list by copy. --}}
    <x-stat :label="__('On the shelf')" :value="number_format($summary['available'])" accent="amber" :index="1"
        :note="__('Copies in the library now, ready to lend.')" />
    <x-stat :label="__('Given out')" :value="number_format($summary['issued'])" accent="stone" :index="2"
        :note="__('Copies with a student or staff member now.')" />
    <x-stat :label="__('Lost or damaged')" :value="number_format($summary['lost_damaged'])" accent="ink" :index="3"
        :note="__('Copies marked lost or damaged.')" />
</div>

<x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
    <x-print-header :title="__('Book list — :library', ['library' => $library->name])" />
    <p data-print-only class="mb-3 text-sm text-ink-soft">
        {{ trans_choice('{1}1 book|[2,*]:count books', $summary['books'], ['count' => number_format($summary['books'])]) }} ·
        {{ trans_choice('{0}no copies|{1}1 copy|[2,*]:count copies', $summary['copies'], ['count' => number_format($summary['copies'])]) }} ·
        {{ __('Printed :date', ['date' => now(\App\Services\Library\LibraryReportService::TZ)->format('d/m/Y')]) }}
    </p>

    @if ($paged->isEmpty())
        <div class="px-2 py-12 text-center">
            <p class="text-lead text-ink">{{ __('No books here') }}</p>
            <p class="mt-1 text-body text-ink-muted">{{ filled($search) || filled($category) || filled($status) ? __('No book matches what you picked. Clear the filters to see every book.') : __('Add books on the Books page, or bring them in from an Excel file.') }}</p>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6">
            <table class="w-full min-w-[56rem] border-collapse text-body" data-stack data-pin="1" data-report-table>
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Book') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Category') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Shelf') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Price') }}</th>
                        <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Copies') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('State') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted md:pr-6">{{ __('Book numbers') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($bookRows as $id => $row)
                        <tr class="u-row border-b border-line-soft last:border-0" wire:key="book-{{ $id }}">
                            <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                <span class="block font-medium text-ink">{{ $row['title'] }}</span>
                                @if ($row['author'] !== '')
                                    <span class="block text-sm text-ink-muted">{{ $row['author'] }}</span>
                                @endif
                            </td>
                            <td class="px-2.5 py-3" data-label="{{ __('Category') }}">
                                <span class="block">{{ $row['category'] ?: '—' }}</span>
                                @if ($row['language'] !== '')
                                    <span class="block text-sm text-ink-muted">{{ $row['language'] }}</span>
                                @endif
                            </td>
                            <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Shelf') }}">{{ $row['rack'] ?: '—' }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Price') }}">{{ $row['price'] !== null ? Money::rupees((float) $row['price']) : '—' }}</td>
                            <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Copies') }}">{{ $row['copies'] }}</td>
                            <td class="px-2.5 py-3" data-label="{{ __('State') }}">
                                <span class="flex flex-wrap gap-1.5">
                                    @if ($row['available'])<span class="t-overline bg-success-fill px-2 py-0.5 whitespace-nowrap text-success">{{ __(':n on the shelf', ['n' => $row['available']]) }}</span>@endif
                                    @if ($row['issued'])<span class="t-overline bg-surface-tint px-2 py-0.5 whitespace-nowrap text-copper-text">{{ __(':n given out', ['n' => $row['issued']]) }}</span>@endif
                                    @if ($row['lost'])<span class="t-overline bg-error-fill px-2 py-0.5 whitespace-nowrap text-error">{{ __(':n lost', ['n' => $row['lost']]) }}</span>@endif
                                    @if ($row['damaged'])<span class="t-overline bg-error-fill px-2 py-0.5 whitespace-nowrap text-error">{{ __(':n damaged', ['n' => $row['damaged']]) }}</span>@endif
                                    @if ($row['withdrawn'])<span class="t-overline bg-surface-sunk px-2 py-0.5 whitespace-nowrap text-ink-muted">{{ __(':n removed from library', ['n' => $row['withdrawn']]) }}</span>@endif
                                    @if (! $row['copies'])<span class="text-sm text-ink-muted">{{ __('No copies') }}</span>@endif
                                </span>
                            </td>
                            <td class="t-num px-4 py-3 text-sm text-ink-soft md:pr-6" data-label="{{ __('Book numbers') }}">
                                <span class="block max-w-[16rem] break-words">{{ $row['numbers'] ?: '—' }}</span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @include('livewire.library.reports._pages')
    @endif
</x-card>
