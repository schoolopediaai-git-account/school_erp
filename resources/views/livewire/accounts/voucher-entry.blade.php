{{--
 | Voucher entry (M10-66 to M10-70, Tally plan §4.2). Laid out after
 | docs/design/reference/accounts-voucher-entry.png: type tabs on top, the
 | voucher card, the lines, pending bills on the left and the accounting
 | entry on the right. Tally's words throughout - the reader is an
 | accountant (owner, 2026-10-14).
 |
 | The keys are caught here, on this screen only: F4-F9, Ctrl+F8/F9, F2,
 | Ctrl+A, Esc, Alt+2, Alt+C, Alt+X. Browser F5 (reload) and Ctrl+A (select
 | all) are stopped here and nowhere else (§8 q6). Enter moves to the next
 | field. Every key also has a button, for a phone or a mouse.
--}}
@php
    use App\Models\Accounts\Voucher;
    use App\Services\Accounts\VoucherEntryService;

    $fmt = fn (string $amount) => VoucherEntryService::grouped($amount);
    $isSingle = $single;
    $accountLabel = match ($type) {
        Voucher::RECEIPT => __('Received in'),
        Voucher::CONTRA => __('From account'),
        default => __('Paid from'),
    };
    $particularsTitle = match ($type) {
        Voucher::RECEIPT => __('Received from'),
        Voucher::CONTRA => __('To account'),
        default => __('Pay to'),
    };
    $sourceTags = [
        'opening' => ['label' => __('Opening'), 'class' => 'bg-warning-fill text-warning'],
        'purchase' => ['label' => __('Purchase'), 'class' => 'bg-surface-tint text-copper-text'],
        'advance' => ['label' => __('Advance'), 'class' => 'bg-surface-sunk text-ink-muted'],
    ];
    $backUrl = $canView ? route('accounts.daybook') : route('accounts.dashboard');
@endphp

<div
    class="flex flex-col gap-6"
    x-data="{
        line: null,
        dirty() {
            return ($wire.lines ?? []).some((l) => l.ledger_id || String(l.amount ?? '').trim() !== '')
                || String($wire.narration ?? '').trim() !== '';
        },
        busy() {
            const confirm = document.querySelector('[data-app-confirm]');
            return document.documentElement.classList.contains('u-drawer-open')
                || (confirm !== null && confirm.style.display !== 'none')
                || this.$root.querySelector('[data-voucher-modal]') !== null;
        },
        key(e) {
            const k = e.key;
            const fn = { F4: 'CV', F5: 'PV', F6: 'RV', F7: 'JV', F8: 'SV', F9: 'PU' };
            {{-- F5 never reloads this page, even under a drawer. --}}
            if (fn[k] !== undefined || k === 'F2') { e.preventDefault(); }
            if (e.ctrlKey && (k === 'a' || k === 'A')) { e.preventDefault(); }
            if (this.busy()) { return; }

            if (e.ctrlKey && k === 'F8') { $wire.switchType('CN'); return; }
            if (e.ctrlKey && k === 'F9') { $wire.switchType('DN'); return; }
            if (! e.ctrlKey && ! e.altKey && fn[k] !== undefined) { $wire.switchType(fn[k]); return; }
            if (k === 'F2') { document.getElementById('date-display')?.focus(); return; }
            if (e.ctrlKey && (k === 'a' || k === 'A')) { $wire.save(false); return; }
            if (e.altKey && k === '2') { e.preventDefault(); $wire.duplicate(); return; }
            if (e.altKey && (k === 'c' || k === 'C')) { e.preventDefault(); $wire.startLedger(this.line); return; }
            if (e.altKey && (k === 'x' || k === 'X')) { e.preventDefault(); $wire.askCancel(); return; }
            if (k === 'Escape' && ! e.defaultPrevented) { this.back(); }
        },
        back() {
            if ($wire.alterId !== null) { $wire.leaveAlter(); return; }
            const go = () => window.Livewire.navigate(@js($backUrl));
            if (! this.dirty() || typeof window.appConfirm !== 'function') { go(); return; }
            window.appConfirm({ message: @js(__('This voucher is not saved. Leave it?')), leave: true }).then((ok) => { if (ok) go(); });
        },
        fields() {
            return Array.from(this.$refs.form.querySelectorAll('input:not([type=hidden]):not([tabindex=\'-1\']):not([type=checkbox]), button[role=combobox], textarea'))
                .filter((el) => el.offsetParent !== null && ! el.disabled);
        },
        next(from) {
            const all = this.fields();
            const at = all.indexOf(from);
            if (at > -1 && all[at + 1]) { all[at + 1].focus(); }
        },
        enter(e) {
            if (e.defaultPrevented || e.ctrlKey || e.altKey) { return; }
            const t = e.target;
            if (t.tagName === 'TEXTAREA' || (t.tagName === 'BUTTON' && t.getAttribute('role') !== 'combobox')) { return; }
            e.preventDefault();
            this.next(t);
        },
        chosen(e) {
            {{-- A ledger picked from a list: on to the next field, as Enter would. --}}
            const trigger = e.target.closest('.flex.w-full.flex-col')?.querySelector('button[role=combobox]');
            if (trigger) { setTimeout(() => this.next(trigger), 0); }
        },
    }"
    x-on:keydown.window="key($event)"
>
    {{-- ------------------------------------------------------------ header --}}
    <header class="flex flex-col gap-4">
        <div class="min-w-0">
            <p class="t-overline text-ink-muted">
                {{ __('Accounts') }} › {{ __('Vouchers') }} › {{ $altering ? __('Alter') : __('New') }}
            </p>
            <h1 class="t-display mt-1 flex flex-wrap items-baseline gap-x-3">
                <span>{{ $altering ? __('Alter voucher') : __('Voucher entry') }}</span>
                @if ($numberPrefix)
                    <span class="t-num text-lead text-ink-muted">{{ $numberPrefix }}@unless ($altering){{ __('[auto no.]') }}@endunless</span>
                @endif
            </h1>
        </div>

        {{-- The type tabs - the F-keys switch these. Eight of them: a row of
             their own under the heading, scrolling sideways on a phone. --}}
        <div class="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0">
            <div class="inline-flex min-w-max border border-line bg-surface-raised" role="tablist" aria-label="{{ __('Voucher type') }}">
                @foreach ($types as $t)
                    <button
                        type="button"
                        role="tab"
                        aria-selected="{{ $type === $t ? 'true' : 'false' }}"
                        wire:click="switchType('{{ $t }}')"
                        @disabled(! $allowed[$t] || ($altering && $type !== $t))
                        dusk="type-{{ $t }}"
                        @class([
                            'flex flex-col items-center gap-0.5 px-3 py-2 transition-colors duration-200 disabled:cursor-not-allowed disabled:opacity-40',
                            'bg-ink text-ink-invert' => $type === $t,
                            'text-ink-soft hover:bg-surface-tint hover:text-ink' => $type !== $t,
                        ])
                    >
                        <span class="text-sm font-medium whitespace-nowrap">{{ Voucher::label($t) }}</span>
                        <span @class(['font-mono text-[11px] tracking-[0.06em]', 'text-ink-invert/70' => $type === $t, 'text-ink-muted' => $type !== $t])>{{ $keys[$t] }}</span>
                    </button>
                @endforeach
            </div>
        </div>
    </header>

    {{-- ---------------------------------------------------- alter refused --}}
    @if ($altering && $blocked)
        <div class="flex flex-col gap-3 border border-line-strong bg-surface-tint px-5 py-4 sm:flex-row sm:items-center sm:justify-between" role="alert">
            <div>
                <p class="t-overline text-ink-muted">{{ __(':number cannot be altered here', ['number' => $altering->number]) }}</p>
                <p class="mt-1 text-body text-ink">{{ $blocked['message'] }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
                @if ($blocked['route'])
                    <x-button size="sm" href="{{ $blocked['route'] }}" wire:navigate>{{ __('Go there') }}</x-button>
                @endif
                <x-button size="sm" variant="ghost" wire:click="leaveAlter">{{ __('New voucher') }}</x-button>
            </div>
        </div>
    @else
        @if ($altering)
            <div class="flex flex-col gap-3 border border-line bg-surface-raised px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-body text-ink-soft">
                    {{ __('Altering :number. Saving cancels it and posts the corrected voucher with the same number; both stay in the books and the edit log.', ['number' => $altering->number]) }}
                </p>
                <div class="flex flex-wrap gap-3">
                    <x-button size="sm" variant="ghost" wire:click="toggleLog" :active="$showLog" dusk="edit-log">{{ __('Edit log') }}</x-button>
                    <x-button size="sm" variant="ghost" wire:click="leaveAlter">{{ __('Leave Alter') }} · Esc</x-button>
                </div>
            </div>
        @endif

        <div x-ref="form" class="flex flex-col gap-6" x-on:keydown.enter="enter($event)" x-on:change="if ($event.target.tagName === 'SELECT') chosen($event)">
            {{-- ------------------------------------------------- voucher card --}}
            <x-card :lift="false" tone="raised" accent="copper">
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
                    <div>
                        <x-form.date name="date" :label="__('Date').' · F2'" :value="$date" range="any" required wire:model.live="date" />
                        @if ($monthLocked)
                            <p class="mt-2 font-mono text-sm tracking-[0.06em] text-error">{{ __('This month is locked.') }}</p>
                        @endif
                    </div>

                    @if ($isSingle)
                        <div>
                            <x-form.select name="accountId" wire:model.live="accountId" required keyed
                                :label="$accountLabel" :options="$accountOptions" :placeholder="__('Choose cash or bank…')" />
                            @if ($accountId && isset($balances[$accountId]))
                                <p class="t-num mt-1 text-sm text-ink-muted">{{ __('Cur Bal') }}: {{ $balances[$accountId] }}</p>
                            @endif
                        </div>
                    @endif

                    @if (in_array($type, [Voucher::PAYMENT, Voucher::RECEIPT, Voucher::CONTRA], true))
                        <x-form.select name="mode" wire:model="mode" keyed :label="__('Mode')" :options="$modes" :placeholder="__('Choose…')" />
                        <x-form.field name="reference" wire:model="reference" :label="__('Cheque / UTR no.')" maxlength="40" />
                    @endif

                    <div class="sm:col-span-2 xl:col-span-4">
                        <x-form.field name="narration" wire:model="narration" :label="__('Narration')" maxlength="300"
                            :placeholder="__('e.g. Payment against bill no. 221 — stationery')" />
                    </div>

                    @if ($altering)
                        <div class="sm:col-span-2 xl:col-span-4">
                            <x-form.field name="alterReason" wire:model="alterReason" :label="__('Reason for the change')" maxlength="200"
                                :helper="__('Optional. Kept in the edit log.')" />
                        </div>
                    @endif
                </div>
            </x-card>

            {{-- -------------------------------------------------------- lines --}}
            <x-card :lift="false" tone="raised" accent="stone">
                <div class="flex flex-col gap-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 class="t-title text-xl">{{ $isSingle ? $particularsTitle : __('Particulars (Dr / Cr)') }}</h2>
                        @if (in_array($type, \App\Services\Accounts\VoucherEntryService::SINGLE_ENTRY, true))
                            <x-button size="sm" variant="ghost" wire:click="toggleSingle" dusk="toggle-single">
                                {{ $isSingle ? __('Use Dr/Cr lines') : __('Use single entry') }}
                            </x-button>
                        @endif
                    </div>

                    @error('lines')<p class="text-sm text-error" role="alert">{{ $message }}</p>@enderror
                    @error('accountId')<p class="text-sm text-error" role="alert">{{ $message }}</p>@enderror

                    <div class="flex flex-col">
                        @foreach ($lines as $i => $line)
                            <div
                                wire:key="vline-{{ $i }}"
                                x-on:focusin="line = {{ $i }}"
                                @class([
                                    'grid grid-cols-1 gap-3 border-b border-line-soft py-4 last:border-0',
                                    'sm:grid-cols-[minmax(0,1fr)_10rem_auto]' => $isSingle,
                                    'sm:grid-cols-[6.5rem_minmax(0,1fr)_10rem_auto]' => ! $isSingle,
                                    'bg-surface-sunk sm:-mx-3 sm:px-3' => $activeLine === $i && in_array($line['ledger_id'], $vendorIds, true),
                                ])
                            >
                                @unless ($isSingle)
                                    <x-form.select name="lines.{{ $i }}.side" wire:model.live="lines.{{ $i }}.side" keyed
                                        :label="__('Dr / Cr')" :options="['Dr' => __('Dr (By)'), 'Cr' => __('Cr (To)')]" />
                                @endunless

                                <div class="min-w-0">
                                    <x-form.select name="lines.{{ $i }}.ledger_id" wire:model.live="lines.{{ $i }}.ledger_id" keyed search-threshold="0"
                                        :label="__('Ledger').($i === 0 ? ' · Alt+C' : '')" :options="$lineOptions" :placeholder="__('Type to find a ledger…')" />
                                    <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1">
                                        @if ($line['ledger_id'] && isset($balances[$line['ledger_id']]))
                                            <p class="t-num text-sm text-ink-muted">{{ __('Cur Bal') }}: {{ $balances[$line['ledger_id']] }}</p>
                                        @endif
                                        @if (in_array($line['ledger_id'], $vendorIds, true) && $activeLine !== $i)
                                            <button type="button" wire:click="focusLine({{ $i }})" class="t-label text-sm text-copper-text underline-offset-4 hover:underline">{{ __('Bill-wise') }}</button>
                                        @endif
                                    </div>
                                </div>

                                <div>
                                    <x-form.money name="lines.{{ $i }}.amount" :label="$line['auto'] ? __('Amount (balance)') : __('Amount')" wire:model.blur="lines.{{ $i }}.amount" />
                                </div>

                                <div class="flex items-end">
                                    @if (count($lines) > ($isSingle ? 1 : 2))
                                        <x-button size="sm" variant="ghost-danger" wire:click="removeLine({{ $i }})" :aria-label="__('Remove line :n', ['n' => $i + 1])">{{ __('Remove') }}</x-button>
                                    @endif
                                </div>

                                @if ($rteLedgerId !== null && $line['ledger_id'] === $rteLedgerId)
                                    {{-- Money from the government: which session's RTE claim it pays. --}}
                                    <div @class(['sm:col-span-3' => $isSingle, 'sm:col-span-4' => ! $isSingle]) dusk="rte-session-{{ $i }}">
                                        <div class="sm:max-w-sm">
                                            <x-form.select name="lines.{{ $i }}.academic_session_id" wire:model.live="lines.{{ $i }}.academic_session_id" keyed required
                                                :label="__('RTE claim for session')" :options="$sessionOptions" :placeholder="__('Choose a session…')"
                                                :helper="__('Which session\'s RTE claim this money is for.')" />
                                        </div>
                                    </div>
                                @endif

                                <div @class(['sm:col-span-3' => $isSingle, 'sm:col-span-4' => ! $isSingle])>
                                    <x-form.field name="lines.{{ $i }}.narration" wire:model="lines.{{ $i }}.narration" :label="__('Line narration')" maxlength="200" />
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <x-button size="sm" variant="ghost" wire:click="addLine">{{ __('Add line') }}</x-button>
                        @if ($canAddLedger)
                            <x-button size="sm" variant="ghost" x-on:click="$wire.startLedger(line)">{{ __('New ledger') }} · Alt+C</x-button>
                        @endif
                    </div>
                </div>
            </x-card>
        </div>

        {{-- ------------------------------------- pending bills + the entry --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(18rem,1fr)]">
            <x-card :lift="false" tone="raised" accent="stone">
                <div class="flex flex-col gap-4">
                    <h2 class="t-title text-xl">
                        {{ __('Pending bills') }}
                        @if ($activeLine !== null && isset($lines[$activeLine]) && $lines[$activeLine]['ledger_id'])
                            <span class="text-ink-muted"> — {{ \Illuminate\Support\Str::before($lineOptions[$lines[$activeLine]['ledger_id']] ?? '', ' — ') }}</span>
                        @endif
                    </h2>

                    @if ($activeLine === null)
                        <div class="flex flex-col gap-2 py-4">
                            <p class="t-overline text-ink-muted">{{ __('No vendor on this voucher') }}</p>
                            <p class="text-body text-ink-soft">{{ __('Choose a vendor’s ledger and its open bills show here: tick the ones being cleared (Agst Ref). Anything left over stays on account - an advance on a debit, a new bill on a credit.') }}</p>
                        </div>
                    @else
                        <div class="overflow-x-auto md:-mx-6">
                            <table class="w-full min-w-[36rem] border-collapse text-body" data-stack data-pin="1">
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        <th class="w-10 px-6 py-3"><span class="sr-only">{{ __('Pick') }}</span></th>
                                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ $activeSide === 'Dr' ? __('Bill no.') : __('Advance') }}</th>
                                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Date') }}</th>
                                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Source') }}</th>
                                        <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Pending') }}</th>
                                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ $activeSide === 'Dr' ? __('Paying now') : __('Adjusting now') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($pending as $item)
                                        @php($picked = isset($lines[$activeLine]['allocs'][$item['id']]))
                                        <tr wire:key="bill-{{ $activeLine }}-{{ $item['id'] }}" class="u-row border-b border-line-soft">
                                            <td class="px-6 py-3 align-middle" data-cell="actions">
                                                <input type="checkbox" class="h-4 w-4 accent-copper" @checked($picked)
                                                    wire:click="toggleBill({{ $item['id'] }})"
                                                    aria-label="{{ __('Agst Ref :ref', ['ref' => $item['reference']]) }}" dusk="bill-{{ $item['id'] }}" />
                                            </td>
                                            <td class="px-4 py-3 font-medium text-ink" data-cell="identity">{{ $item['reference'] }}</td>
                                            <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Date') }}">{{ \Illuminate\Support\Carbon::parse($item['date'])->format('d/m/Y') }}</td>
                                            <td class="px-4 py-3" data-label="{{ __('Source') }}">
                                                <span class="t-overline px-2 py-1 {{ $sourceTags[$item['source']]['class'] }}">{{ $sourceTags[$item['source']]['label'] }}</span>
                                            </td>
                                            <td class="t-num px-4 py-3 text-right text-ink" data-label="{{ __('Pending') }}">{{ $fmt($item['pending']) }}</td>
                                            <td class="px-6 py-3 text-right" data-label="{{ $activeSide === 'Dr' ? __('Paying now') : __('Adjusting now') }}">
                                                @if ($picked)
                                                    <input type="text" inputmode="decimal" class="u-input t-num w-28 text-right"
                                                        wire:model.blur="lines.{{ $activeLine }}.allocs.{{ $item['id'] }}"
                                                        aria-label="{{ __('Amount against :ref', ['ref' => $item['reference']]) }}" />
                                                @else
                                                    <span class="text-ink-muted">—</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach

                                    {{-- What is not placed: an advance (Dr) or a new bill (Cr). --}}
                                    <tr class="u-row">
                                        <td class="px-6 py-3" data-cell="actions"></td>
                                        <td class="px-4 py-3" data-cell="identity">
                                            <span class="font-medium text-ink">{{ $activeSide === 'Dr' ? __('On account') : __('New Ref') }}</span>
                                        </td>
                                        <td class="px-4 py-3" data-label="{{ $activeSide === 'Dr' ? __('Reference') : __('Bill no.') }}" colspan="2">
                                            <input type="text" class="u-input w-full max-w-[12rem]" maxlength="60"
                                                wire:model.blur="lines.{{ $activeLine }}.billNo"
                                                placeholder="{{ $activeSide === 'Dr' ? __('Reference (optional)') : __('Vendor’s bill no.') }}"
                                                aria-label="{{ $activeSide === 'Dr' ? __('Advance reference') : __('New bill number') }}" />
                                        </td>
                                        <td class="px-4 py-3 text-right" data-label="{{ __('Source') }}">
                                            <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-muted">{{ $activeSide === 'Dr' ? __('Advance') : __('New Ref') }}</span>
                                        </td>
                                        <td class="t-num px-6 py-3 text-right text-ink" data-label="{{ __('Amount') }}">
                                            {{ bccomp($onAccount, '0', 2) > 0 ? $fmt($onAccount) : '—' }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        @if ($pending === [])
                            <p class="text-sm text-ink-muted">{{ $activeSide === 'Dr' ? __('No pending bills for this vendor. The amount goes on account as an advance.') : __('No open advance for this vendor. The amount opens a new bill.') }}</p>
                        @endif
                    @endif
                </div>
            </x-card>

            <div class="flex flex-col gap-4">
                <x-card :lift="false" tone="raised" accent="copper" :title="__('Accounting entry (auto)')">
                    <div class="flex flex-col gap-2">
                        @forelse ($preview as $row)
                            <div class="flex items-baseline justify-between gap-3">
                                <span class="min-w-0 truncate text-body text-ink">{{ $row['side'] === 'Cr' ? __('To') : __('By') }} {{ $row['name'] }}</span>
                                <span class="t-num shrink-0 text-body text-ink">{{ $row['side'] }} {{ $fmt($row['amount']) }}</span>
                            </div>
                        @empty
                            <p class="text-sm text-ink-muted">{{ __('The Dr and Cr lines show here as you type.') }}</p>
                        @endforelse
                        <p class="mt-3 border-t border-line-soft pt-3 text-sm text-ink-muted">
                            {{ __('Payment: Party Dr, Cash/Bank Cr · Receipt: Cash/Bank Dr, Party Cr · Contra: Bank Dr, Cash Cr · Journal: choose Dr/Cr lines yourself.') }}
                        </p>
                    </div>
                </x-card>

                <x-card :lift="false" tone="raised" accent="stone">
                    <div class="flex flex-col gap-1">
                        <div class="flex items-baseline justify-between gap-3">
                            <span class="t-label text-ink-muted">{{ __('Total') }}</span>
                            <span class="t-num text-xl font-medium text-ink">₹{{ $fmt($totalDr) }}</span>
                        </div>
                        @if (bccomp($totalDr, $totalCr, 2) !== 0)
                            <p class="t-num text-sm text-error" role="status">{{ __('Not balanced') }}: Dr {{ $fmt($totalDr) }} · Cr {{ $fmt($totalCr) }}</p>
                        @elseif ($balanced)
                            <p class="t-overline text-copper-text" role="status">{{ __('Balanced') }}</p>
                        @endif
                    </div>
                </x-card>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <x-button variant="ghost" wire:click="save(true)" wire:loading.attr="disabled" wire:target="save" dusk="save-print">
                        {{ __('Save & print') }}
                    </x-button>
                    <x-button wire:click="save(false)" wire:loading.attr="disabled" wire:target="save" dusk="post-voucher">
                        <span wire:loading.remove wire:target="save">{{ $altering ? __('Save alter') : __('Post voucher') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                    </x-button>
                </div>

                @if ($lastVoucher)
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line-soft pt-3 text-sm text-ink-soft">
                        <span>{{ __('Last posted') }}: <span class="t-num text-ink">{{ $lastVoucher->number }}</span></span>
                        @if ($canPrint)
                            <a href="{{ route('accounts.voucher.print', $lastVoucher) }}" target="_blank" class="t-label text-copper-text underline-offset-4 hover:underline">{{ __('Print') }}</a>
                        @endif
                        <button type="button" wire:click="duplicate" class="t-label text-copper-text underline-offset-4 hover:underline">{{ __('Duplicate') }} · Alt+2</button>
                        @if ($lastVoucher->status === 'posted')
                            @can(\App\Services\Accounts\VoucherEntryService::abilityFor($lastVoucher->type, 'edit'))
                                <a href="{{ route('accounts.voucher', ['alter' => $lastVoucher->id]) }}" wire:navigate class="t-label text-copper-text underline-offset-4 hover:underline">{{ __('Alter') }}</a>
                            @endcan
                            @can(\App\Services\Accounts\VoucherEntryService::abilityFor($lastVoucher->type, 'delete'))
                                <button type="button" wire:click="askCancel" class="t-label text-error underline-offset-4 hover:underline">{{ __('Cancel') }} · Alt+X</button>
                            @endcan
                        @endif
                    </div>
                @elseif ($altering && $canEdit)
                    <div class="flex flex-wrap gap-x-4 border-t border-line-soft pt-3 text-sm">
                        <button type="button" wire:click="duplicate" class="t-label text-copper-text underline-offset-4 hover:underline">{{ __('Duplicate') }} · Alt+2</button>
                        @if ($canDelete)
                            <button type="button" wire:click="askCancel" class="t-label text-error underline-offset-4 hover:underline">{{ __('Cancel voucher') }} · Alt+X</button>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- The keys, said once, for whoever has not used Tally. --}}
    <p class="hidden font-mono text-sm tracking-[0.06em] text-ink-muted md:block">
        F4 {{ __('Contra') }} · F5 {{ __('Payment') }} · F6 {{ __('Receipt') }} · F7 {{ __('Journal') }} · F8 {{ __('Sales') }} · F9 {{ __('Purchase') }} · Ctrl+F8 {{ __('Credit Note') }} · Ctrl+F9 {{ __('Debit Note') }} · F2 {{ __('Date') }} · Ctrl+A {{ __('Save') }} · Alt+2 {{ __('Duplicate') }} · Alt+C {{ __('New ledger') }} · Alt+X {{ __('Cancel') }} · Esc {{ __('Back') }}
    </p>

    {{-- ----------------------------------------------- Alt+C: new ledger --}}
    @if ($creatingLedger)
        <x-drawer wire:key="new-ledger-drawer" close="closeLedger" :label="__('New ledger')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Alt+C') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('New ledger') }}</h2>
            </x-slot:header>

            <form wire:submit="saveLedger" id="new-ledger-form" class="flex max-w-xl flex-col gap-6">
                <x-form.field name="newLedgerName" wire:model="newLedgerName" :label="__('Name')" required maxlength="120" autofocus />
                <x-form.select name="newLedgerGroup" wire:model="newLedgerGroup" keyed required search-threshold="0"
                    :label="__('Under (group)')" :options="$groups" :placeholder="__('Choose a group…')" />
                <p class="text-sm text-ink-muted">{{ __('Cash and bank accounts are added on the Bank accounts page; a ledger under Sundry Creditors / Vendors becomes a vendor.') }}</p>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="new-ledger-form" wire:loading.attr="disabled" wire:target="saveLedger">{{ __('Create ledger') }}</x-button>
                <x-button variant="ghost" wire:click="closeLedger">{{ __('Close') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    {{-- ------------------------------------------------------ edit log --}}
    @if ($showLog && $altering)
        <x-drawer wire:key="edit-log-drawer" close="toggleLog" :label="__('Edit log')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $altering->number }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Edit log') }}</h2>
            </x-slot:header>

            @forelse ($editLog as $log)
                <section class="flex flex-col gap-4 border-b border-line-soft pb-6" wire:key="log-{{ $log->id }}">
                    <p class="text-body text-ink">
                        {{ __('Altered by :name on :when', ['name' => $log->user?->name ?? __('someone'), 'when' => $log->created_at->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y H:i')]) }}
                        @if ($log->reason)<span class="text-ink-soft"> — {{ $log->reason }}</span>@endif
                    </p>
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        @foreach (['old_values' => __('Before'), 'new_values' => __('After')] as $key => $title)
                            @php($v = $log->{$key})
                            <div class="border border-line-soft bg-surface-sunk p-4">
                                <p class="t-overline text-ink-muted">{{ $title }}</p>
                                <p class="t-num mt-2 text-sm text-ink-soft">{{ \Illuminate\Support\Carbon::parse($v['voucher_date'])->format('d/m/Y') }} · ₹{{ $fmt((string) $v['total']) }}</p>
                                @if (! empty($v['narration']))<p class="mt-1 text-sm text-ink-soft">{{ $v['narration'] }}</p>@endif
                                <ul class="mt-3 flex flex-col gap-1">
                                    @foreach ($v['lines'] as $l)
                                        <li class="flex justify-between gap-3 text-sm">
                                            <span class="min-w-0 truncate text-ink">{{ bccomp((string) $l['debit'], '0', 2) > 0 ? __('By') : __('To') }} {{ $l['ledger'] }}@if (! empty($l['session'])) <span class="text-ink-soft">({{ __('RTE :session', ['session' => $l['session']]) }})</span>@endif</span>
                                            <span class="t-num shrink-0 text-ink">{{ bccomp((string) $l['debit'], '0', 2) > 0 ? 'Dr '.$fmt((string) $l['debit']) : 'Cr '.$fmt((string) $l['credit']) }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                </section>
            @empty
                <div class="flex flex-col gap-2">
                    <p class="t-overline text-ink-muted">{{ __('Not altered yet') }}</p>
                    <p class="text-body text-ink-soft">{{ __('Every Alter of this voucher is listed here: who, when, and the values before and after.') }}</p>
                </div>
            @endforelse
        </x-drawer>
    @endif

    {{-- --------------------------------------------- Alt+X: cancel modal --}}
    @if ($cancelling)
        @php($target = $altering ?? $lastVoucher)
        <div data-voucher-modal x-on:keydown.escape.window.stop="$wire.closeCancel()">
            <x-confirm
                :title="__('Cancel :number?', ['number' => $target?->number])"
                :body="__('This will cancel a :amount :type voucher. A reversal is posted; the original stays in the books, marked cancelled, and any bills it cleared are open again.', ['amount' => '₹'.$fmt((string) $target?->total_amount), 'type' => Voucher::label((string) $target?->type)])"
                :confirm="__('Cancel voucher')"
                action="confirmCancel"
                cancel="closeCancel"
            >
                <div class="mt-5">
                    <x-form.field name="cancelReason" wire:model="cancelReason" :label="__('Reason')" required maxlength="200" autofocus />
                </div>
            </x-confirm>
        </div>
    @endif
</div>
