{{--
 | Fixed asset register and depreciation (M10-33).
 |
 | The register for one financial year - cost, depreciation charged, written-
 | down value - per asset with ledger subtotals. An asset's form and the
 | year's depreciation preview open in the side panel. Every figure is
 | FixedAssetService's.
--}}
@php
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);
    // Figures in a column as Tally writes them (M10-64); ₹ only inside a sentence.
    $amt = fn ($v) => \App\Services\Accounts\LedgerBalanceService::grouped((string) $v);
    $methods = ['wdv' => __('Written-down value (WDV)'), 'slm' => __('Straight line (SLM)')];
    $rows = collect($register['rows'])->groupBy(fn ($r) => $r['asset']->ledger_id);
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Fixed assets')"
        :subtitle="__('Asset register — cost, depreciation and written-down value of each Fixed Asset.')"
    >
        @if ($canEdit)
            <x-slot:actions>
                <x-button variant="ghost" wire:click="startRun" wire:loading.attr="disabled" wire:target="startRun">{{ __('Run depreciation') }}</x-button>
                <x-button wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding">{{ __('Add asset') }}</x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-card :title="__('Asset register :name', ['name' => $year->name])" tone="raised" accent="copper" :lift="false">
        <div class="mb-6 flex flex-wrap items-end gap-4 border-b border-line-soft pb-5">
            <div class="w-full sm:w-44">
                <x-form.select name="yearId" :label="__('Financial year')" :options="$years" :keyed="true" wire:model.live="yearId" />
            </div>
            <div class="w-full sm:w-64">
                <x-form.field name="search" :label="__('Search')" :placeholder="__('Tag, name, place, vch no. or amount')" wire:model.live.debounce.400ms="search" />
            </div>
        </div>

        <div class="mb-6 grid grid-cols-1 gap-4 md:grid-cols-3">
            <x-stat :label="__('Cost')" :value="$amt($register['total']['cost'])" :note="__('What every asset in the register cost when bought.')" />
            <x-stat :label="__('Depreciation this year')" :value="$amt($register['total']['year'])" :meta="$journal ? __('Journal :no', ['no' => $journal->number]) : __('Not run yet')" :note="__('Depreciation worked out for this financial year, all assets.')" />
            <x-stat :label="__('Written-down value')" :value="$amt($register['total']['wdv'])" :meta="__('At :date', ['date' => $year->ends_on->format('d/m/Y')])" :note="__('Cost less all depreciation, at the year end.')" />
        </div>

        <div wire:loading.class="opacity-60" wire:target="yearId,search">
            @if ($register['rows'] === [])
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                    @if (trim($search) !== '')
                        <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                        <p class="text-body text-ink-soft">{{ __('No asset, ledger, purchase voucher or amount matches “:q”.', ['q' => trim($search)]) }}</p>
                        <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No assets in the register yet. Add each piece of furniture, computer or vehicle with its tag, cost and purchase date.') }}</p>
                        @if ($canEdit)
                            <x-button size="sm" wire:click="startAdding">{{ __('Add asset') }}</x-button>
                        @endif
                    @endif
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6">
                    <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Asset') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Bought') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Cost') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('This year') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Accumulated') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Written-down value') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $ledgerId => $group)
                                @php $sub = $register['ledgers'][$ledgerId]; @endphp
                                <tr wire:key="fl-{{ $ledgerId }}" class="border-b border-line bg-surface-alt">
                                    <th scope="rowgroup" colspan="2" class="px-6 py-3 text-left font-medium text-ink" data-cell="identity">{{ $sub['name'] }}</th>
                                    <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Cost') }}">{{ $amt($sub['cost']) }}</td>
                                    <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('This year') }}">{{ $amt($sub['year']) }}</td>
                                    <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Accumulated') }}">{{ $amt($sub['accumulated']) }}</td>
                                    <td class="t-num px-6 py-3 text-right font-medium text-ink" data-label="{{ __('Written-down value') }}">{{ $amt($sub['wdv']) }}</td>
                                </tr>
                                @foreach ($group as $row)
                                    @php $a = $row['asset']; @endphp
                                    <tr wire:key="fa-{{ $a->id }}" class="u-row border-b border-line-soft">
                                        <td class="px-6 py-3 align-top" data-cell="identity">
                                            @if ($canEdit)
                                                <button type="button" wire:click="edit({{ $a->id }})" class="text-left font-medium text-ink hover:text-copper-text">{{ $a->name }}</button>
                                            @else
                                                <span class="font-medium text-ink">{{ $a->name }}</span>
                                            @endif
                                            <span class="t-overline block text-ink-muted">
                                                {{ $a->asset_tag }}{{ $a->location ? ' · '.$a->location : '' }} · {{ strtoupper($a->method) }} {{ rtrim(rtrim($a->rate_percent, '0'), '.') }}%
                                            </span>
                                            @if ($a->disposed_on)
                                                <span class="t-overline block text-warning">{{ __('Disposed :date', ['date' => $a->disposed_on->format('d/m/Y')]) }}</span>
                                            @endif
                                        </td>
                                        <td class="t-num px-4 py-3 align-top text-ink-soft" data-label="{{ __('Bought') }}">{{ $a->purchased_on->format('d/m/Y') }}</td>
                                        <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Cost') }}">{{ $amt($row['cost']) }}</td>
                                        <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('This year') }}">{{ bccomp($row['year'], '0', 2) > 0 ? $amt($row['year']) : '—' }}</td>
                                        <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Accumulated') }}">{{ $amt($row['accumulated']) }}</td>
                                        <td class="t-num px-6 py-3 text-right align-top text-ink" data-label="{{ __('Written-down value') }}">{{ $amt($row['wdv']) }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-ink font-medium text-ink">
                                <th scope="row" colspan="2" class="px-6 py-3 text-left">{{ __('Total') }}</th>
                                <td class="t-num px-4 py-3 text-right" data-label="{{ __('Cost') }}">{{ $amt($register['total']['cost']) }}</td>
                                <td class="t-num px-4 py-3 text-right" data-label="{{ __('This year') }}">{{ $amt($register['total']['year']) }}</td>
                                <td class="t-num px-4 py-3 text-right" data-label="{{ __('Accumulated') }}">{{ $amt($register['total']['accumulated']) }}</td>
                                <td class="t-num px-6 py-3 text-right" data-label="{{ __('Written-down value') }}">{{ $amt($register['total']['wdv']) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </div>
    </x-card>

    @if ($drawer === 'form')
        <x-drawer wire:key="assets-drawer" close="close" :label="$assetId ? __('Edit asset') : __('Add asset')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Fixed asset') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $editing ? $editing->name : __('Add asset') }}</h2>
            </x-slot:header>

            <form wire:submit="save" id="asset-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('The asset')" :columns="1">
                    <x-form.field name="form.asset_tag" :label="__('Tag')" :helper="__('The number painted or stuck on it, e.g. FUR-0012.')" wire:model="form.asset_tag" required autofocus />
                    <x-form.field name="form.name" :label="__('Name')" wire:model="form.name" required />
                    <x-form.select name="form.ledger_id" :label="__('Asset ledger')" :options="$assetLedgers" :placeholder="__('Choose')" wire:model.live="form.ledger_id" required />
                    <x-form.field name="form.location" :label="__('Where it is')" :placeholder="__('Room, lab, store')" wire:model="form.location" />
                    <x-form.date name="form.purchased_on" range="past" :value="$form['purchased_on'] ?? null" :label="__('Purchase date')" wire:model="form.purchased_on" required />
                    <x-form.money name="form.cost_amount" :label="__('Cost')" wire:model.blur="form.cost_amount" required />
                </x-fieldset>

                <x-fieldset :title="__('Depreciation')" :note="__('WDV: the rate on what the asset is worth at the start of each year. SLM: the rate on the cost, every year, until it is worth nothing. In the year it is bought, only the days held count (days held ÷ days in the year); the same in the year it is disposed of.')" :columns="1">
                    <x-form.radio-group name="form.method" :label="__('Method')" :options="$methods" wire:model="form.method" />
                    <x-form.field name="form.rate_percent" :label="__('Rate per year (%)')" inputmode="decimal" :helper="__('Filled from the ledger’s usual rate; change it if the auditor uses another.')" wire:model="form.rate_percent" required />
                    <x-form.money name="form.opening_depreciation" :label="__('Depreciation charged before these books')" :helper="__('Only for an asset bought before the Books Beginning date.')" wire:model.blur="form.opening_depreciation" />
                </x-fieldset>

                @if ($assetId === null)
                    <x-fieldset :title="__('Purchase entry')" :columns="1">
                        <x-form.checkbox name="form.post_purchase" :label="__('Post a Payment voucher now (Cr Cash / Bank)')" :helper="__('Leave unticked when the purchase is already in the books, through a Purchase bill or the Opening Balances.')" wire:model.live="form.post_purchase" />
                        @if (! empty($form['post_purchase']))
                            <x-form.select name="form.through_ledger_id" :label="__('Account')" :options="$moneyLedgers" :placeholder="__('Choose')" wire:model="form.through_ledger_id" required />
                        @endif
                    </x-fieldset>
                @endif

                <x-fieldset :title="__('Disposal')" :note="__('Sold, scrapped or lost. Depreciation stops on this date. Enter the sale proceeds as a Receipt to Scrap sale, and write off the balance with a Journal.')" :columns="1">
                    <x-form.date name="form.disposed_on" range="past" :value="($form['disposed_on'] ?? '') ?: null" :label="__('Disposed on')" wire:model="form.disposed_on" />
                    <x-form.money name="form.disposal_amount" :label="__('Sold for')" wire:model.blur="form.disposal_amount" />
                    <x-form.textarea name="form.notes" :label="__('Notes')" rows="2" wire:model="form.notes" />
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="asset-form" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save asset') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
                @if ($assetId)
                    <x-button variant="ghost-danger" class="ml-auto" wire:click="confirmRemove">{{ __('Remove') }}</x-button>
                @endif
            </x-slot:footer>
        </x-drawer>

        @if ($confirmingRemove && $editing)
            <x-confirm
                :title="__('Remove :tag?', ['tag' => $editing->asset_tag])"
                :body="__('“:name” (cost :cost) leaves the register. Only an asset entered by mistake should be removed — one that was sold or scrapped gets a disposal date instead.', ['name' => $editing->name, 'cost' => $rupees($editing->cost_amount)])"
                :confirm="__('Remove asset')"
                action="remove"
                cancel="cancelRemove"
            />
        @endif
    @elseif ($drawer === 'run')
        @php $runTotal = array_reduce($preview, fn ($c, $r) => bcadd($c, $r['amount'], 2), '0.00'); @endphp
        <x-drawer wire:key="assets-drawer" close="close" :label="__('Run depreciation')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Depreciation') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Depreciation for :name', ['name' => $year->name]) }}</h2>
            </x-slot:header>

            @if ($journal)
                <p class="border border-line bg-surface-alt px-4 py-3 text-body text-ink-soft">
                    {{ __('Already posted as :no. To run it again, cancel that Journal in the Day Book first.', ['no' => $journal->number]) }}
                </p>
            @endif

            <x-fieldset :title="__('What will be posted')" :note="__('One Journal dated :date: Dr Depreciation, Cr each asset ledger. Assets bought this year count from their purchase date.', ['date' => $year->ends_on->format('d/m/Y')])" :columns="1">
                @if ($preview === [])
                    <p class="text-body text-ink-muted">{{ __('Nothing to depreciate for this year.') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[30rem] border-collapse text-body" data-stack>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Asset') }}</th>
                                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Opening value') }}</th>
                                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Days') }}</th>
                                    <th class="t-overline px-3 py-2 text-right font-medium text-ink-muted">{{ __('Depreciation') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($preview as $row)
                                    <tr wire:key="pv-{{ $row['asset']->id }}" class="border-b border-line-soft">
                                        <td class="px-3 py-2" data-cell="identity">{{ $row['asset']->asset_tag }} · {{ $row['asset']->name }}
                                            <span class="t-overline block text-ink-muted">{{ strtoupper($row['asset']->method) }} {{ rtrim(rtrim($row['asset']->rate_percent, '0'), '.') }}%</span>
                                        </td>
                                        <td class="t-num px-3 py-2 text-right" data-label="{{ __('Opening value') }}">{{ $amt($row['opening']) }}</td>
                                        <td class="t-num px-3 py-2 text-right" data-label="{{ __('Days') }}">{{ $row['days'] }}</td>
                                        <td class="t-num px-3 py-2 text-right text-ink" data-label="{{ __('Depreciation') }}">{{ $amt($row['amount']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr class="border-t-2 border-ink font-medium text-ink">
                                    <th scope="row" colspan="3" class="px-3 py-2 text-left">{{ __('Total') }}</th>
                                    <td class="t-num px-3 py-2 text-right">{{ $amt($runTotal) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif
            </x-fieldset>

            <x-slot:footer>
                @if (! $journal && $preview !== [])
                    <x-button wire:click="askRun">{{ __('Post depreciation') }}</x-button>
                @endif
                <x-button variant="ghost" wire:click="close">{{ __('Close') }}</x-button>
            </x-slot:footer>
        </x-drawer>

        @if ($confirmingRun)
            <x-confirm
                variant="primary"
                :title="__('Post depreciation of :amount?', ['amount' => $rupees($runTotal)])"
                :body="__('This posts one Journal of :amount dated :date for :count assets. It can be undone only by cancelling the Journal.', ['amount' => $rupees($runTotal), 'date' => $year->ends_on->format('d/m/Y'), 'count' => count($preview)])"
                :confirm="__('Post depreciation')"
                action="runDepreciation"
                cancel="cancelRun"
            />
        @endif
    @endif
</div>
