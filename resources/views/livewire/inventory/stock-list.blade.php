{{--
 | Stock (M19-04): what each store holds now, low stock first.
 |
 | Tiles (items, value - with the reports permission only - low, out of
 | stock), then the filters and the table. Low rows are red with a "Low"
 | label, and come first. A row opens a drawer with that line's recent
 | movements. Every figure is StockListService's.
--}}
@php
    use App\Services\Inventory\StockListService;
    use App\Support\Fees\Money;

    $qty = fn ($v) => StockListService::qty($v);
    $multiStore = count($stores) > 1;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Stock')"
        :subtitle="__('How much of each item every store holds, and what is running low.')"
    >
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-3 sm:justify-end">
                @can('inventory.entry')
                    <x-button :href="route('inventory.stock-in')" wire:navigate dusk="go-stock-in">{{ __('Stock in') }}</x-button>
                    <x-button variant="ghost" :href="route('inventory.stock-out')" wire:navigate dusk="go-stock-out">{{ __('Stock out') }}</x-button>
                @endcan
                @if ($hasItems)
                    <x-button variant="ghost" wire:click="export" wire:loading.attr="disabled" wire:target="export" dusk="export-stock">
                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                        <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                        <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                    </x-button>
                @endif
            </div>
        </x-slot:actions>
    </x-page-header>

    @if (! $hasItems)
        {{-- ============================================== nothing set up --}}
        <x-card :title="__('No items yet')" tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col items-start gap-6" data-state="empty">
                <ol class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                    <li class="flex gap-3"><span class="t-num text-copper-text">1</span><span>{{ __('Set up what you keep: categories, units, stores and items, on Setup.') }}</span></li>
                    <li class="flex gap-3"><span class="t-num text-ink-muted">2</span><span>{{ __('Bring in what each store already holds — fill in the starting stock sheet and upload it.') }}</span></li>
                    <li class="flex gap-3"><span class="t-num text-ink-muted">3</span><span>{{ __('From then on, record every Stock in and Stock out. This page shows what is left.') }}</span></li>
                </ol>
                @can('inventory.settings')
                    <div class="flex flex-wrap gap-3">
                        <x-button :href="route('inventory.setup')" wire:navigate>{{ __('Go to Setup') }}</x-button>
                        <x-button variant="ghost" :href="route('inventory.opening')" wire:navigate>{{ __('Starting stock from Excel') }}</x-button>
                    </div>
                @else
                    <p class="text-body text-ink-muted">{{ __('Ask the admin to set up the items first.') }}</p>
                @endcan
            </div>
        </x-card>
    @else
        {{-- ======================================================= tiles --}}
        <div @class(['grid grid-cols-1 gap-4 sm:grid-cols-2', 'lg:grid-cols-4' => $canSeeValue, 'lg:grid-cols-3' => ! $canSeeValue])>
            {{-- Running low and Out of stock narrow the list below (owner, 2026-12-13);
                 a second click shows all again. Items and value are not rows of it. --}}
            <x-stat :label="__('Items')" :value="number_format($tiles['items'])" :meta="__('Set up and in use')"
                :note="__('Things set up in the store and still in use.')" accent="stone" :index="0"
                :click="'showAll'" :picked="! $low && ! $zero && ! $instock" aria-label="{{ __('Show every item') }}" data-tile="items" />
            @if ($canSeeValue)
                <x-stat :label="__('Stock value')" :value="Money::rupees((float) $tiles['value'])" :meta="$store !== '' ? ($stores[(int) $store] ?? '') : __('All stores, at average cost')"
                    :note="__('What everything in stock cost to buy.')" accent="copper" :index="1"
                    :click="'showInStock'" :picked="$instock" aria-label="{{ __('Show only the items in stock') }}" data-tile="value" />
            @endif
            <x-stat :label="__('Running low')" :value="number_format($tiles['low'])"
                :meta="$tiles['low'] > 0 ? __('At or below the “Remind me below” number') : __('Nothing is low')"
                :note="__('Lines to buy again soon.')"
                :status="$tiles['low'] > 0 ? 'danger' : 'ok'" accent="amber" :index="2"
                :click="'showLow'" :picked="$low" aria-label="{{ __('Show only the items running low') }}" data-tile="low" />
            <x-stat :label="__('Out of stock')" :value="number_format($tiles['zero'])" :meta="$tiles['zero'] > 0 ? __('Nothing left') : __('Every item has some')"
                :note="__('Lines with none left in the store.')"
                :status="$tiles['zero'] > 0 ? 'warn' : 'ok'" accent="ink" :index="3"
                :click="'showZero'" :picked="$zero" aria-label="{{ __('Show only the items out of stock') }}" data-tile="zero" />
        </div>

        {{-- ============================== what needs doing (M19-29, §6) --}}
        {{-- Each tile opens the page that lists it, and shows only to whoever may open that page. --}}
        @php
            $todo = array_filter([
                'approvals' => $canApprove,
                'overdue' => $canEnter,
                'to_give' => $canEnter,
                'today' => true,
            ]);
        @endphp
        <div @class(['grid grid-cols-1 gap-4 sm:grid-cols-2', 'lg:grid-cols-4' => count($todo) === 4, 'lg:grid-cols-3' => count($todo) === 3]) data-tiles="alerts">
            @if ($canApprove)
                <x-stat :label="__('Waiting to be passed')" :value="number_format($alerts['approvals'])"
                    :meta="$alerts['approvals'] > 0 ? __('Damaged or lost, and counts, to pass') : __('Nothing to pass')"
                    :note="__('Entries and counts a senior must check and pass.')"
                    :status="$alerts['approvals'] > 0 ? 'warn' : 'ok'" accent="amber" :index="4"
                    :href="route('inventory.approvals')" :cta="__('Open')" data-tile="approvals" />
            @endif
            @if ($canEnter)
                <x-stat :label="__('Still out past due date')" :value="number_format($alerts['overdue'])"
                    :meta="$alerts['overdue'] > 0 ? __('Lent and not back on time') : __('Nothing is late')"
                    :note="__('Things lent to staff and not back by the due date.')"
                    :status="$alerts['overdue'] > 0 ? 'danger' : 'ok'" accent="copper" :index="5"
                    :href="route('inventory.returns')" :cta="__('Open')" data-tile="overdue" />
                <x-stat :label="__('Still to give')" :value="number_format($alerts['to_give'])"
                    :meta="$alerts['to_give'] > 0 ? trans_choice('{1}Child paid with the fees, not handed over|[2,*]Children paid with the fees, not handed over', $alerts['to_give']) : __('Every child has their things')"
                    :note="__('Students who paid in fees and still wait for things.')"
                    :status="$alerts['to_give'] > 0 ? 'warn' : 'ok'" accent="stone" :index="6"
                    :href="route('inventory.handover')" :cta="__('Open')" data-tile="to-give" />
            @endif
            <x-stat :label="__('Entries today')" :value="number_format($alerts['today'])"
                :meta="$alerts['today'] > 0 ? __('Came in, went out or sold today') : __('Nothing entered yet today')"
                :note="__('Stock in, stock out and sales entered today.')"
                accent="ink" :index="7"
                :href="route('inventory.entries', ['period' => 'today'])" :cta="__('Open')" data-tile="today" />
        </div>

        {{-- ================================================ filters + list --}}
        <x-card id="card-list" tone="raised" accent="copper" :lift="false" class="scroll-mt-20">
            <x-card-filter-chip :label="$this->cardLabel()" class="mb-4" />
            <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
                <div @class(['grid grid-cols-1 gap-6 sm:grid-cols-2', 'lg:grid-cols-4' => $multiStore, 'lg:grid-cols-3' => ! $multiStore])>
                    <x-form.field name="search" type="search" :label="__('Search')" :placeholder="__('Item name, code or size')" wire:model.live.debounce.400ms="search" />
                    @if ($multiStore)
                        <x-form.select name="store" :label="__('Store')" :options="$stores" keyed :placeholder="__('All stores')" wire:model.live="store" />
                    @endif
                    <x-form.select name="category" :label="__('Category')" :options="$categories" keyed :placeholder="__('All categories')" wire:model.live="category" />
                    <div class="flex items-end pb-2">
                        <x-form.checkbox name="low" :label="__('Low stock only')" wire:model.live="low" />
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-4">
                    <p class="t-overline text-ink-muted" wire:loading.class="opacity-50" wire:target="search,store,category,low,zero,showLow,showZero,clearCard">
                        {{ trans_choice('{0}No lines|{1}1 line|[2,*]:count lines', $rows->total(), ['count' => number_format($rows->total())]) }}
                    </p>
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="w-32"><x-rows-per-page /></div>
                        {{-- M19-09: a new order to a shop, filled with what is running low. --}}
                        @if ($low && $canEnter && $rows->total() > 0)
                            <x-button size="sm" :href="route('inventory.orders', array_filter(['from' => 'low', 'store' => $store]))" wire:navigate dusk="order-these">{{ __('Order these') }}</x-button>
                        @endif
                        @if ($hasFilters)
                            <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                        @endif
                    </div>
                </div>
            </div>

            <div wire:loading.class="opacity-60" wire:target="search,store,category,low,zero,instock,perPage,showLow,showZero,showInStock,showAll,clearCard,gotoPage,nextPage,previousPage">
                @if ($rows->isEmpty())
                    <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10" data-state="no-match">
                        <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                        <p class="max-w-xl text-lead leading-7 text-ink-soft">
                            {{ $this->cardLabel() ? __('Nothing under :card for these filters.', ['card' => $this->cardLabel()]) : __('No item matches. Try fewer letters, or clear the filters.') }}
                        </p>
                        <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                    </div>
                @else
                    <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $rows->hasPages()])>
                        <table class="w-full min-w-208 border-collapse text-body" data-stack data-pin>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Item') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Category') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Store') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('In stock') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Remind below') }}</th>
                                    @if ($canSeeValue)
                                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Value') }}</th>
                                    @endif
                                    <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Last moved') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $r)
                                    <tr wire:key="stock-{{ $r['variant_id'] }}-{{ $r['store_id'] ?? 0 }}"
                                        wire:click="open({{ $r['variant_id'] }}, {{ $r['store_id'] ?? 'null' }})"
                                        data-line="{{ $r['item'] }}{{ $r['size'] !== '' ? ' · '.$r['size'] : '' }}" data-low="{{ $r['low'] ? '1' : '0' }}"
                                        @class([
                                            'u-row cursor-pointer border-b border-line-soft last:border-0',
                                            'bg-error-fill' => $r['low'],
                                            'bg-surface-tint' => ! $r['low'] && $openVariant === $r['variant_id'] && $openStore === $r['store_id'],
                                        ])>
                                        <td class="px-6 py-3 align-top" data-cell="identity">
                                            <button type="button" wire:click.stop="open({{ $r['variant_id'] }}, {{ $r['store_id'] ?? 'null' }})" @class(['text-left font-medium hover:text-copper-text', 'text-error' => $r['low'], 'text-ink' => ! $r['low']])>
                                                {{ $r['item'] }}@if ($r['size'] !== '') <span class="text-ink-soft">· {{ $r['size'] }}</span>@endif
                                            </button>
                                            @if ($r['low'])
                                                <span class="t-overline ml-2 inline-block bg-surface-raised px-1.5 py-0.5 text-error">{{ __('Low') }}</span>
                                            @endif
                                            @if ($r['code'])
                                                <span class="t-overline block text-ink-muted">{{ $r['code'] }}</span>
                                            @endif
                                        </td>
                                        <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Category') }}">{{ $r['category'] !== '' ? $r['category'] : '—' }}</td>
                                        <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Store') }}">{{ $r['store'] ?? __('Not stocked yet') }}</td>
                                        <td @class(['t-num px-4 py-3 text-right align-top', 'font-medium text-error' => $r['low'], 'text-ink' => ! $r['low']]) data-label="{{ __('In stock') }}">
                                            {{ $qty($r['qty']) }} <span class="text-sm text-ink-muted">{{ $r['unit'] }}</span>
                                        </td>
                                        <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Remind below') }}">{{ $r['reorder'] !== null ? $qty($r['reorder']) : '—' }}</td>
                                        @if ($canSeeValue)
                                            <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Value') }}">{{ Money::rupees((float) $r['value']) }}</td>
                                        @endif
                                        <td class="t-num px-6 py-3 align-top text-ink-soft" data-label="{{ __('Last moved') }}">{{ $r['last_moved'] ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($rows->hasPages())
                        <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $rows->onEachSide(0)->links() }}</div>
                    @endif
                @endif
            </div>
        </x-card>
    @endif

    {{-- ================================================ a line's movements --}}
    @if ($line)
        @php $l = $line['row']; @endphp
        <x-drawer wire:key="stock-drawer" close="close" :label="__('Stock of :item', ['item' => $l['item']])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $l['store'] ?? __('Not stocked yet') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $l['item'] }}{{ $l['size'] !== '' ? ' · '.$l['size'] : '' }}</h2>
            </x-slot:header>

            <dl @class(['grid grid-cols-2 gap-px border border-line bg-line', 'sm:grid-cols-3' => $canSeeValue])>
                <div class="bg-surface-raised px-5 py-4">
                    <dt class="t-overline text-ink-muted">{{ __('In stock') }}</dt>
                    <dd @class(['t-num pt-1 text-2xl', 'text-error' => $l['low'], 'text-ink' => ! $l['low']]) data-figure="qty">{{ $qty($l['qty']) }} <span class="text-sm text-ink-muted">{{ $l['unit'] }}</span></dd>
                    @if ($l['low'])
                        <dd class="t-overline pt-1 text-error">{{ __('Low — at or below the “Remind me below” number') }}</dd>
                    @endif
                </div>
                <div class="bg-surface-raised px-5 py-4">
                    <dt class="t-overline text-ink-muted">{{ __('Remind below') }}</dt>
                    <dd class="t-num pt-1 text-2xl text-ink">{{ $l['reorder'] !== null ? $qty($l['reorder']) : '—' }}</dd>
                </div>
                @if ($canSeeValue)
                    <div class="col-span-2 bg-surface-raised px-5 py-4 sm:col-span-1">
                        <dt class="t-overline text-ink-muted">{{ __('Value') }}</dt>
                        <dd class="t-num pt-1 text-2xl text-ink" data-figure="value">{{ Money::rupees((float) $l['value']) }}</dd>
                    </div>
                @endif
            </dl>

            <section class="flex flex-col gap-3">
                <h3 class="t-title text-lg">{{ __('Recent movements') }}</h3>
                @if ($line['movements'] === [])
                    <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6">
                        <p class="t-overline text-ink-muted">{{ __('Nothing has moved yet') }}</p>
                        <p class="text-body leading-6 text-ink-soft">{{ __('This item has not come into this store. Use Stock in when it arrives.') }}</p>
                    </div>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full border-collapse text-body" data-stack>
                            <thead>
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Entry') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('In / out') }}</th>
                                    <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Left') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($line['movements'] as $i => $m)
                                    @php $in = bccomp($m['qty'], '0', 3) >= 0; @endphp
                                    <tr wire:key="mv-{{ $i }}" class="border-b border-line-soft last:border-0" data-movement="{{ $m['number'] }}">
                                        <td class="t-num px-4 py-3 text-ink-soft" data-cell="identity">{{ $m['date'] }}</td>
                                        <td class="px-4 py-3" data-label="{{ __('Entry') }}">
                                            <span class="t-num text-ink">{{ $m['number'] }}</span>
                                            <span class="t-overline block text-ink-muted">{{ $m['type'] }}{{ $m['reversed'] ? ' · '.__('Corrected') : '' }}</span>
                                        </td>
                                        <td @class(['t-num px-4 py-3 text-right', 'text-success' => $in, 'text-error' => ! $in]) data-label="{{ __('In / out') }}">
                                            {{ $in ? '+' : '' }}{{ $qty($m['qty']) }} <span class="sr-only">{{ $in ? __('in') : __('out') }}</span>
                                        </td>
                                        <td class="t-num px-4 py-3 text-right text-ink" data-label="{{ __('Left') }}">{{ $qty($m['balance']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if (count($line['movements']) >= StockListService::MOVEMENTS_SHOWN)
                        <p class="text-sm text-ink-muted">{{ __('The latest :count movements. Every entry is on All entries.', ['count' => StockListService::MOVEMENTS_SHOWN]) }}</p>
                    @endif
                @endif
            </section>

            <x-slot:footer>
                @can('inventory.entry')
                    <x-button :href="route('inventory.stock-in')" wire:navigate>{{ __('Stock in') }}</x-button>
                    <x-button variant="ghost" :href="route('inventory.stock-out')" wire:navigate>{{ __('Stock out') }}</x-button>
                @endcan
                <x-button variant="ghost" :href="route('inventory.entries')" wire:navigate>{{ __('All entries') }}</x-button>
                <x-button variant="ghost" class="ml-auto" wire:click="close">{{ __('Close') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
