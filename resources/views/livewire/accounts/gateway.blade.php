{{--
 | The Gateway of Accounts (Tally plan section 4.1, M10-65). Left: the menu,
 | worked like Tally's - up / down arrows walk it, Enter opens the item, the
 | highlighted letter opens it straight away. Right: the year, the period,
 | Cash-in-Hand and the banks in Dr / Cr, today's vouchers and approvals.
 | The keys are Alpine only; every item is a real link, so a mouse, a tap
 | and a screen reader work the same.
--}}
@php
    use Carbon\CarbonImmutable;

    $date = fn (string $d) => CarbonImmutable::parse($d)->format('d/m/Y');
    $period = $overview['period'];
    $ledgerHref = fn (int $id) => $canReports
        ? route('accounts.reports', ['report' => 'ledger', 'ledger' => $id, 'from' => $period['from'], 'to' => $period['to']])
        : null;
    $today = $overview['today'];
    $flat = collect($menu)->flatten(1)->values();
@endphp

<div class="flex flex-col gap-8"
    x-data="{
        at: 0,
        items() { return [...this.$refs.menu.querySelectorAll('[data-gw-item]')]; },
        move(step) {
            const all = this.items();
            if (! all.length) { return; }
            this.at = (this.at + step + all.length) % all.length;
            all[this.at].focus();
        },
        key(e) {
            if (e.defaultPrevented || e.ctrlKey || e.altKey || e.metaKey) { return; }
            const t = e.target;
            if (['INPUT', 'SELECT', 'TEXTAREA'].includes(t.tagName) || t.isContentEditable) { return; }
            if (document.querySelector('[role=dialog][aria-modal=true]') || document.documentElement.classList.contains('u-drawer-open')) { return; }
            {{-- Only from the page itself, never while the sidebar or the top bar has the focus. --}}
            if (t !== document.body && ! this.$root.contains(t)) { return; }
            if (e.key === 'ArrowDown') { e.preventDefault(); this.move(1); return; }
            if (e.key === 'ArrowUp') { e.preventDefault(); this.move(-1); return; }
            if (e.key === 'Enter' && ! this.$refs.menu.contains(t)) { e.preventDefault(); this.items()[this.at]?.click(); return; }
            if (e.key.length === 1) {
                const hit = this.items().find((a) => a.dataset.key === e.key.toUpperCase());
                if (hit) { e.preventDefault(); hit.click(); }
            }
        },
    }"
    x-init="$nextTick(() => items()[0]?.focus({ preventScroll: true }))"
    x-on:keydown.window="key($event)"
>
    <x-page-header
        :title="__('Gateway of Accounts')"
        :subtitle="__('Press the highlighted letter to open an item, or walk the list with the arrow keys and press Enter.')"
    >
        {{-- Whose books these are (multi-company plan §6), always - also with one company. --}}
        <x-slot:eyebrow>
            <p class="text-xl leading-7 font-medium text-copper-text" dusk="gateway-company">{{ app(\App\Support\Context\AccountsContext::class)->company()->name }}</p>
        </x-slot:eyebrow>
    </x-page-header>

    <div class="grid grid-cols-1 gap-6 md:grid-cols-[minmax(0,17rem)_minmax(0,1fr)] lg:grid-cols-[minmax(0,20rem)_minmax(0,1fr)]">
        {{-- ------------------------------------------------------------ the menu --}}
        <nav aria-label="{{ __('Gateway of Accounts') }}" class="min-w-0 border-t-[3px] border-t-copper bg-surface-raised border border-line-soft">
            <p class="border-b border-line bg-surface-sunk px-5 py-3 text-center t-overline text-ink-muted">{{ __('Gateway of Accounts') }}</p>

            @if ($flat->isEmpty())
                <p class="px-5 py-8 text-body text-ink-muted">{{ __('No accounts page is open to you yet. Ask the admin for one on Settings → Permissions.') }}</p>
            @else
                <div x-ref="menu" class="flex flex-col py-2">
                    @php $index = 0; @endphp
                    @foreach ($menu as $heading => $items)
                        <p class="t-overline px-5 pt-4 pb-1 text-ink-muted">{{ $heading }}</p>
                        <ul class="flex flex-col">
                            @foreach ($items as $item)
                                <li>
                                    <a href="{{ $item['href'] }}" wire:navigate
                                        data-gw-item data-key="{{ $item['key'] }}"
                                        dusk="gateway-{{ strtolower($item['key']) }}"
                                        aria-keyshortcuts="{{ $item['key'] }}"
                                        x-on:focus="at = {{ $index }}"
                                        x-on:mouseenter="at = {{ $index }}"
                                        :class="at === {{ $index }} ? 'bg-copper text-ink-invert' : 'text-ink hover:bg-surface-tint'"
                                        class="flex items-center justify-between gap-3 px-5 py-2.5 text-body transition-colors duration-150 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-amber">
                                        <span class="min-w-0 truncate">{{ $item['parts'][0] }}<span class="font-semibold underline decoration-2 underline-offset-4" :class="at === {{ $index }} ? '' : 'text-copper-text'">{{ $item['parts'][1] }}</span>{{ $item['parts'][2] }}</span>
                                        <kbd class="shrink-0 font-mono text-[11px] tracking-[0.06em] opacity-70">{{ $item['key'] }}</kbd>
                                    </a>
                                </li>
                                @php $index++; @endphp
                            @endforeach
                        </ul>
                    @endforeach
                </div>
            @endif
        </nav>

        {{-- --------------------------------------------------------- the books --}}
        <div class="flex min-w-0 flex-col gap-6">
            <div class="grid grid-cols-1 border border-line-soft bg-surface-raised sm:grid-cols-3">
                <div class="flex flex-col gap-1 border-b border-line-soft px-5 py-4 sm:border-r sm:border-b-0">
                    <p class="t-overline text-ink-muted">{{ __('Current period') }}</p>
                    <p class="t-num text-body text-ink" dusk="gateway-period">{{ $date($period['from']) }} {{ __('to') }} {{ $date($period['to']) }}</p>
                </div>
                <div class="flex flex-col gap-1 border-b border-line-soft px-5 py-4 sm:border-r sm:border-b-0">
                    <p class="t-overline text-ink-muted">{{ __('Financial year') }}</p>
                    <p class="text-body text-ink">
                        <span class="t-num">{{ $overview['year']['name'] }}</span>
                        <span @class([
                            'ml-2 inline-block px-2 py-0.5 font-mono text-[11px] uppercase tracking-[0.06em]',
                            'bg-success-fill text-success' => ! $overview['year']['closed'],
                            'bg-surface-sunk text-ink-muted' => $overview['year']['closed'],
                        ])>{{ $overview['year']['closed'] ? __('Closed') : __('Open') }}</span>
                    </p>
                </div>
                <div class="flex flex-col gap-1 px-5 py-4">
                    <p class="t-overline text-ink-muted">{{ __('Current date') }}</p>
                    <p class="t-num text-body text-ink">{{ CarbonImmutable::parse($today)->translatedFormat('l') }}, {{ $date($today) }}</p>
                    @if ($overview['month_locked'])
                        <p class="font-mono text-[11px] uppercase tracking-[0.06em] text-warning">{{ __('This month is locked.') }}</p>
                    @endif
                </div>
            </div>

            {{-- Cash-in-Hand and the banks, as Tally's closing balances. --}}
            <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
                <div class="mb-4 flex flex-wrap items-baseline justify-between gap-3 border-b border-line-soft pb-4">
                    <p class="text-lead text-ink">{{ __('Cash and bank') }}</p>
                    <p class="t-overline text-ink-muted">{{ __('Closing balance as of :date', ['date' => $date($today)]) }}</p>
                </div>

                @if ($overview['cash'] === [] && $overview['bank'] === [])
                    <div class="px-2 py-10 text-center">
                        <p class="text-lead text-ink">{{ __('No cash or bank ledger yet') }}</p>
                        <p class="mt-1 text-body text-ink-muted">{{ __('Add a bank under Masters → Bank accounts.') }}</p>
                    </div>
                @else
                    <div class="-mx-6 -mb-6 overflow-x-auto">
                        <table class="w-full border-collapse text-body">
                            <thead>
                                <tr class="border-b border-line bg-surface-sunk text-left">
                                    <th scope="col" class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Particulars') }}</th>
                                    <th scope="col" class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Closing balance') }}</th>
                                </tr>
                            </thead>
                            @foreach ([['label' => __('Cash-in-Hand'), 'rows' => $overview['cash'], 'total' => $overview['cash_total'], 'key' => 'cash'], ['label' => __('Bank Accounts'), 'rows' => $overview['bank'], 'total' => $overview['bank_total'], 'key' => 'bank']] as $group)
                                <tbody wire:key="gw-{{ $group['key'] }}">
                                    <tr class="border-b border-line-soft">
                                        <th scope="rowgroup" class="px-6 py-3 text-left font-semibold text-ink">{{ $group['label'] }}</th>
                                        <td class="t-num px-6 py-3 text-right font-semibold whitespace-nowrap text-ink" dusk="gateway-{{ $group['key'] }}-total">{{ $group['total'] }}</td>
                                    </tr>
                                    @forelse ($group['rows'] as $row)
                                        <tr class="u-row border-b border-line-soft" wire:key="gw-ledger-{{ $row['id'] }}">
                                            <td class="py-2.5 pr-6 pl-10 text-ink-soft">
                                                @if ($href = $ledgerHref($row['id']))
                                                    <a href="{{ $href }}" wire:navigate class="underline-offset-4 hover:text-ink hover:underline">{{ $row['name'] }}</a>
                                                @else
                                                    {{ $row['name'] }}
                                                @endif
                                            </td>
                                            <td class="t-num px-6 py-2.5 text-right whitespace-nowrap text-ink-soft">{{ $row['balance'] }}</td>
                                        </tr>
                                    @empty
                                        <tr class="border-b border-line-soft">
                                            <td colspan="2" class="py-2.5 pr-6 pl-10 text-ink-muted">{{ __('None yet') }}</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            @endforeach
                        </table>
                    </div>
                @endif
            </x-card>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <x-stat
                    :label="__('Vouchers today')"
                    :value="$overview['vouchers_today']"
                    :meta="__('Posted on :date', ['date' => $date($today)])"
                    accent="copper" :index="0"
                    :note="__('Posted vouchers dated today.')"
                    :href="route('accounts.daybook', ['from' => $today, 'to' => $today])"
                />
                <x-stat
                    :label="__('Waiting for approval')"
                    :value="$overview['pending']"
                    :meta="$overview['pending'] > 0 ? __('Open the Day Book to approve') : __('Nothing waiting')"
                    :status="$overview['pending'] > 0 ? 'warn' : null"
                    accent="amber" :index="1"
                    :note="__('Vouchers saved but not yet approved, of any date.')"
                    :href="route('accounts.daybook', ['from' => $period['from'], 'to' => $today, 'status' => 'pending'])"
                />
                <x-stat
                    :label="__('Sundry Creditors')"
                    :value="$overview['creditors']"
                    :meta="trans_choice('{0} No bill to pay|{1} :count party with bills to pay|[2,*] :count parties with bills to pay', $overview['creditors_count'], ['count' => $overview['creditors_count']])"
                    accent="stone" :index="2"
                    :note="__('What the school owes vendors on their ledgers today.')"
                    :href="$canReports ? route('accounts.reports', ['report' => 'payables']) : null"
                />
            </div>
        </div>
    </div>
</div>
