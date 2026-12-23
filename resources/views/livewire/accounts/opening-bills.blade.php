{{--
 | Go-live opening bills (M10-41).
 |
 | Every vendor the opening journal credits, with the bills entered behind
 | that credit. One side panel takes one vendor's bills; the difference from
 | the opening balance shows as the accountant types, and the list is saved
 | only when it matches exactly (OpeningBillService).
--}}
@php
    use App\Support\Fees\Money;
    use Illuminate\Support\Carbon;

    // Figures as Tally writes them (M10-64); ₹ only inside a sentence.
    $rupees = fn ($v) => Money::rupees((float) $v);
    $amt = fn ($v) => \App\Services\Accounts\LedgerBalanceService::grouped((string) $v);
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Opening bills')"
        :subtitle="__('Bill-wise break-up (New Ref) of each Sundry Creditor’s Opening Balance, aged from each bill’s own date.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" href="{{ route('accounts.opening-balances') }}" wire:navigate>{{ __('Opening Balances') }}</x-button>
            <x-button variant="ghost" href="{{ route('accounts.vendors') }}" wire:navigate>{{ __('Vendors') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-card :title="__('Sundry Creditors with an Opening Balance')" tone="raised" accent="copper" :lift="false">
        @if (! $journal)
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('Nothing here yet') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('Post the Opening Balances first. Each vendor’s Cr balance there is what its bills must total.') }}</p>
                <x-button size="sm" href="{{ route('accounts.opening-balances') }}" wire:navigate>{{ __('Opening Balances') }}</x-button>
            </div>
        @elseif (! $anyVendor)
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No vendor balances') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __(':number has no Cr balance on any Sundry Creditor, so there are no opening bills to enter.', ['number' => $journal->number]) }}</p>
            </div>
        @else
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
                {{ __('From :number. Bills are dated before :date, the Books Beginning date.', ['number' => $journal->number, 'date' => $goLiveOn?->format('d/m/Y')]) }}
            </p>

            <div class="mb-5 flex flex-wrap items-end gap-4 border-b border-line-soft pb-5">
                <div class="w-full sm:w-64">
                    <x-form.field name="search" :label="__('Search')" :placeholder="__('Vendor, bill no. or amount')" wire:model.live.debounce.400ms="search" />
                </div>
            </div>

            <div wire:loading.class="opacity-60" wire:target="search">
                @if ($vendors === [])
                    <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                        <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No vendor, bill number or amount matches “:q”.', ['q' => trim($search)]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                    </div>
                @else
                    <div class="overflow-x-auto md:-mx-6">
                        <table class="w-full min-w-[40rem] border-collapse text-body" data-stack data-pin>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Vendor') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Opening Balance') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Bills entered') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                                    <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($vendors as $row)
                                    @php $matched = bccomp($row['difference'], '0', 2) === 0; @endphp
                                    <tr wire:key="ob-vendor-{{ $row['vendor']->id }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-sunk' => $vendorId === $row['vendor']->id])>
                                        <td class="px-6 py-4 align-top font-medium text-ink" data-cell="identity">{{ $row['vendor']->name }}</td>
                                        <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Opening Balance') }}">{{ $amt($row['opening']) }} Cr</td>
                                        <td class="t-num px-4 py-4 text-right align-top text-ink-soft" data-label="{{ __('Bills entered') }}">
                                            {{ $row['bills'] > 0 ? $amt($row['entered']) : '—' }}
                                            @if ($row['bills'] > 0)
                                                <span class="t-overline block text-ink-muted">{{ trans_choice('{1}1 bill|[2,*]:count bills', $row['bills'], ['count' => $row['bills']]) }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-4 align-top" data-label="{{ __('Status') }}">
                                            @if ($matched)
                                                <span class="t-overline bg-success-fill px-2 py-1 whitespace-nowrap text-success">{{ __('Matched') }}</span>
                                            @elseif ($row['bills'] === 0)
                                                <span class="t-overline bg-warning-fill px-2 py-1 whitespace-nowrap text-warning">{{ __('Not entered') }}</span>
                                            @else
                                                <span class="t-overline bg-error-fill px-2 py-1 whitespace-nowrap text-error">{{ __(':amount short', ['amount' => $rupees($row['difference'])]) }}</span>
                                            @endif
                                        </td>
                                        <td class="px-6 py-4 text-right align-top whitespace-nowrap" data-cell="actions">
                                            <x-button size="sm" :variant="$row['bills'] > 0 ? 'ghost' : 'primary'" wire:click="open({{ $row['vendor']->id }})" wire:loading.attr="disabled" wire:target="open({{ $row['vendor']->id }})">
                                                {{ $row['locked'] ? __('View bills') : ($row['bills'] > 0 ? __('Change bills') : __('Enter bills')) }}
                                            </x-button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif
    </x-card>

    @if ($current)
        @php
            $difference = $typedDifference;
            $cmp = bccomp($difference, '0', 2);
            $locked = $current['locked'];
        @endphp
        <x-drawer wire:key="opening-bills-drawer" close="close" :label="__('Opening bills of :name', ['name' => $current['vendor']->name])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Opening bills') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink">{{ $current['vendor']->name }}</h2>
                <p class="t-num pt-2 text-sm text-ink-soft">{{ __('Opening Balance :amount Cr', ['amount' => $amt($current['opening'])]) }}</p>
            </x-slot:header>

            @if ($locked)
                <p class="border border-line bg-surface-alt px-4 py-3 text-body text-ink-soft">
                    {{ __('Some bills are already adjusted (Agst Ref), so the list is locked. Settle the rest on the Vendors page.') }}
                </p>
            @endif

            <form wire:submit="save" id="opening-bills-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('Pending bills on the Books Beginning date')" :note="__('Dated before :date. They show in Payment (Agst Ref) with their own year.', ['date' => $goLiveOn?->format('d/m/Y')])" :columns="1">
                    @error('rows')
                        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
                    @enderror
                    @foreach ($rows as $i => $row)
                        <div wire:key="ob-row-{{ $i }}" class="grid grid-cols-1 gap-4 border-b border-line-soft pb-5 last:border-0">
                            <p class="t-overline text-ink-muted">{{ __('Bill :n', ['n' => $i + 1]) }}</p>
                            <x-form.field name="rows.{{ $i }}.bill_no" :label="__('Bill No.')" wire:model="rows.{{ $i }}.bill_no" required :disabled="$locked" />
                            <x-form.date name="rows.{{ $i }}.bill_date" range="past" :max="$goLiveOn?->subDay()->toDateString()" :value="$row['bill_date'] ?: null" :label="__('Bill date')" wire:model="rows.{{ $i }}.bill_date" required />
                            <x-form.money name="rows.{{ $i }}.amount" :label="__('Amount')" wire:model.blur="rows.{{ $i }}.amount" required :disabled="$locked" />
                            @if (! $locked && count($rows) > 1)
                                <div><button type="button" wire:click="removeRow({{ $i }})" class="t-label text-error">{{ __('Remove bill') }}</button></div>
                            @endif
                        </div>
                    @endforeach

                    @unless ($locked)
                        <div><x-button size="sm" variant="ghost" wire:click="addRow">{{ __('Add bill') }}</x-button></div>
                    @endunless
                </x-fieldset>

                <div class="grid grid-cols-1 gap-3 border-t border-line pt-5" aria-live="polite">
                    <div class="flex flex-wrap items-baseline justify-between gap-3">
                        <span class="t-overline text-ink-muted">{{ __('Total of bills') }}</span>
                        <span class="t-num text-body font-medium text-ink">{{ $amt($typedTotal) }}</span>
                    </div>
                    <div class="flex flex-wrap items-baseline justify-between gap-3">
                        <span class="t-overline text-ink-muted">{{ __('Opening Balance') }}</span>
                        <span class="t-num text-body text-ink">{{ $amt($current['opening']) }} Cr</span>
                    </div>
                    <div class="flex flex-wrap items-baseline justify-between gap-3">
                        <span class="t-overline text-ink-muted">{{ __('Difference') }}</span>
                        @if ($cmp === 0)
                            <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Matches') }}</span>
                        @else
                            <span class="t-overline bg-error-fill px-2 py-1 text-error">
                                {{ $cmp > 0 ? __(':amount short', ['amount' => $rupees($difference)]) : __(':amount over', ['amount' => $rupees(ltrim($difference, '-'))]) }}
                            </span>
                        @endif
                    </div>
                </div>
            </form>

            <x-slot:footer>
                @unless ($locked)
                    <x-button type="submit" form="opening-bills-form" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ __('Save bills') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                    </x-button>
                @endunless
                <x-button variant="ghost" wire:click="close">{{ $locked ? __('Close') : __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
