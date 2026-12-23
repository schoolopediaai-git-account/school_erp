{{-- Lost and damaged copies, with what they cost: what the library has to replace. --}}
@php use App\Support\Fees\Money; @endphp

<x-card :lift="false" tone="raised" accent="copper" data-print-hide>
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
        <x-form.select name="kind" :label="__('Show')" wire:model.live="kind" :keyed="true" :placeholder="__('Lost and damaged')"
            :options="['lost' => __('Lost only'), 'damaged' => __('Damaged only')]" />
    </div>
</x-card>

{{-- Lost and Damaged set the "Show" filter above (owner, 2026-12-13); a second click shows both again. --}}
<div class="grid grid-cols-2 gap-4 lg:grid-cols-4" data-print-hide>
    <x-stat :label="__('Copies')" :value="number_format($summary['copies'])"
        :note="__('Every lost or damaged book in the list below.')" accent="copper" :index="0" />
    <x-stat :label="__('Lost')" :value="number_format($summary['lost'])"
        :note="__('Books that are missing and cannot be found.')"
        :click="'pickKind(\'lost\')'" :picked="$kind === 'lost'" accent="amber" :index="1" data-card="lost" />
    <x-stat :label="__('Damaged')" :value="number_format($summary['damaged'])"
        :note="__('Books that came back torn or spoilt.')"
        :click="'pickKind(\'damaged\')'" :picked="$kind === 'damaged'" accent="stone" :index="2" data-card="damaged" />
    <x-stat :label="__('Worth')" :value="Money::rupees((float) $summary['value'], false)"
        :meta="$summary['unpriced'] > 0 ? trans_choice('{1}1 book has no price|[2,*]:count books have no price', $summary['unpriced'], ['count' => $summary['unpriced']]) : null"
        :note="__('What these books cost, by the price on each book.')" accent="ink" :index="3" />
</div>

<x-card id="card-list" :lift="false" tone="raised" accent="copper" class="min-w-0 scroll-mt-20">
    <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" data-print-hide />
    <x-print-header :title="__('Lost and damaged books — :library', ['library' => $library->name])" />
    @if ($this->cardLabel())
        <p data-print-only class="mb-3 text-sm text-ink-soft">{{ __('Showing: :card', ['card' => $this->cardLabel()]) }}</p>
    @endif

    @if ($paged->isEmpty())
        <div class="px-2 py-12 text-center">
            <p class="text-lead text-ink">{{ $this->cardLabel() ? __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) : __('No lost or damaged books') }}</p>
            <p class="mt-1 text-body text-ink-muted">{{ __('A book shows here when it comes back damaged, is reported lost, or is marked lost or damaged on the Books page.') }}</p>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6">
            <table class="w-full min-w-[48rem] border-collapse text-body" data-stack data-pin="1" data-report-table>
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Book') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Status') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Last with') }}</th>
                        <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Reported on') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted md:pr-6">{{ __('Price') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lostRows as $id => $row)
                        <tr class="u-row border-b border-line-soft last:border-0" wire:key="lost-{{ $id }}">
                            <td class="px-4 py-3 md:pl-6" data-cell="identity">
                                <span class="block font-medium text-ink">{{ $row['title'] }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $row['book_no'] }}@if ($row['author'] !== '') · {{ $row['author'] }}@endif</span>
                            </td>
                            <td class="px-2.5 py-3" data-label="{{ __('Status') }}">
                                <span class="t-overline inline-block w-fit bg-error-fill px-2 py-0.5 whitespace-nowrap text-error">{{ $row['status_label'] }}</span>
                            </td>
                            <td class="px-2.5 py-3" data-label="{{ __('Last with') }}">
                                @if ($row['last_with'] !== '')
                                    <span class="block whitespace-nowrap text-ink">{{ $row['last_with'] }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row['last_member_id'] }}</span>
                                @else
                                    <span class="text-ink-muted">—</span>
                                @endif
                            </td>
                            <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Reported on') }}">{{ $row['reported_on']?->format('d/m/Y') ?? '—' }}</td>
                            <td class="t-num px-4 py-3 text-right whitespace-nowrap md:pr-6" data-label="{{ __('Price') }}">{{ $row['price'] !== null ? Money::rupees((float) $row['price']) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="hidden md:table-footer-group">
                    <tr class="border-t border-line bg-surface-sunk">
                        <td colspan="4" class="t-overline px-4 py-3 text-ink-muted md:pl-6">{{ __('Total (all pages)') }}</td>
                        <td class="t-num px-4 py-3 text-right font-medium whitespace-nowrap text-ink md:pr-6" data-lost-total>{{ Money::rupees((float) $summary['value']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @include('livewire.library.reports._pages')
    @endif
</x-card>
