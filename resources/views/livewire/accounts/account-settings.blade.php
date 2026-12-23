@php
    use Illuminate\Support\Carbon;
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Accounts settings')"
        :subtitle="__('Basis of accounting, approval limits, the Cash / Bank ledger for each payment mode, and month locks.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" href="{{ route('accounts.ledgers') }}" wire:navigate>{{ __('Ledgers') }}</x-button>
            @can('accounts.opening-balances')
                <x-button variant="ghost" href="{{ route('accounts.opening-balances') }}" wire:navigate>{{ __('Opening Balances') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-1 gap-10 xl:grid-cols-2 xl:gap-x-(--gutter)">
        {{-- --------------------------------------------------- the books --}}
        <x-card :title="__('Books')" tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col gap-7">
                <x-form.radio-group
                    name="form.basis"
                    :label="__('Basis')"
                    :options="['cash' => __('Cash basis'), 'accrual' => __('Accrual basis — fee income when due')]"
                    required
                    wire:model.live="form.basis"
                />
                @if ($form['basis'] === 'accrual')
                    <p class="-mt-4 border-l-[3px] border-l-amber bg-surface-sunk px-4 py-3 text-sm leading-6 text-ink-soft">
                        {{ __('Accrual is saved, but fees still post on cash basis; posting fees when due comes in a later release.') }}
                    </p>
                @endif

                <div class="grid grid-cols-1 gap-7 sm:grid-cols-2">
                    <x-form.money name="form.approval_limit_amount" :label="__('Approval limit')" required
                        :helper="__('A Payment voucher above this waits for the principal’s approval')" wire:model="form.approval_limit_amount" />
                    <x-form.money name="form.cashier_limit_amount" :label="__('Cashier limit')" required
                        :helper="__('A cashier’s Payment voucher above this waits for approval')" wire:model="form.cashier_limit_amount" />
                    <x-form.money name="form.petty_cash_float_amount" :label="__('Petty cash float')" required
                        :helper="__('Imprest amount petty cash is topped up to')" wire:model="form.petty_cash_float_amount" />
                </div>
            </div>

            <div class="mt-8">
                <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save">{{ __('Save settings') }}</x-button>
            </div>
        </x-card>

        {{-- -------------------------------------------- payment mode ledgers --}}
        <x-card :title="__('Payment mode → Cash / Bank ledger')" tone="raised" accent="amber" :lift="false">
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
                {{ __('The Cash-in-Hand or Bank Accounts ledger each payment mode on a fee receipt or voucher posts to. A change affects new vouchers only.') }}
            </p>

            @if ($modes->isEmpty())
                <p class="text-body text-ink-soft">{{ __('No payment modes are active. Add them under Settings → Lists → Payment modes.') }}</p>
            @else
                <div class="-mx-6 -mb-6 overflow-x-auto">
                    <table class="w-full min-w-[28rem] border-collapse text-body" data-stack>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Payment mode') }}</th>
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Ledger') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($modes as $mode)
                                <tr wire:key="mode-{{ $mode->id }}" class="border-b border-line-soft last:border-0">
                                    <td class="px-6 py-3 align-top" data-cell="identity">
                                        <span class="font-medium text-ink">{{ $mode->name }}</span>
                                        @unless ($mapped->has($mode->id))
                                            <span class="t-overline ml-2 bg-surface-sunk px-2 py-1 text-ink-muted">{{ __('Default') }}</span>
                                        @endunless
                                    </td>
                                    <td class="px-6 py-2 align-top" data-label="{{ __('Ledger') }}">
                                        <x-form.select
                                            name="modeLedgers.{{ $mode->id }}"
                                            :label="__('Ledger for :mode', ['mode' => $mode->name])"
                                            hide-label
                                            :options="$ledgerOptions"
                                            keyed
                                            :disabled="! Gate::allows('accounts.settings:edit')"
                                            wire:model.live="modeLedgers.{{ $mode->id }}"
                                        />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    </div>

    {{-- ------------------------------------------------------ month locks --}}
    <x-card :title="__('Month locks · :year', ['year' => $year->name])" tone="raised" accent="stone" :lift="false">
        <div class="-mt-2 mb-6 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
            <x-form.select
                name="yearId"
                :label="__('Financial year')"
                :options="$years->mapWithKeys(fn ($y) => [(string) $y->id => $y->name.' · '.($y->status === 'closed' ? __('Closed') : __('Open'))])->all()"
                keyed
                required
                wire:model.live="yearId"
            />
            <p class="flex items-end text-sm leading-6 text-ink-muted lg:col-span-2">
                {{ $canLock
                    ? __('Lock a month once reviewed: no voucher can then be entered, approved or cancelled in it. Unlocking is recorded.')
                    : __('Only the principal can lock and unlock months.') }}
            </p>
        </div>

        <div class="-mx-6 -mb-6 overflow-x-auto">
            <table class="w-full min-w-[36rem] border-collapse text-body" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Month') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Last change') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($months as $m)
                        <tr wire:key="month-{{ $m['key'] }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3 align-top font-medium text-ink" data-cell="identity">{{ $m['label'] }}</td>
                            <td class="px-4 py-3 align-top" data-label="{{ __('State') }}">
                                @if ($m['locked'])
                                    <span class="t-overline bg-warning-fill px-2 py-1 whitespace-nowrap text-warning">{{ __('Locked') }}</span>
                                @else
                                    <span class="t-overline bg-success-fill px-2 py-1 whitespace-nowrap text-success">{{ __('Open') }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 align-top text-sm text-ink-soft" data-label="{{ __('Last change') }}">
                                @if ($m['locked'] && $m['locked_at'])
                                    {{ __('Locked by :who on :when', ['who' => $m['locked_by'] ?? __('someone'), 'when' => Carbon::parse($m['locked_at'])->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y H:i')]) }}
                                @elseif ($m['unlocked_at'])
                                    {{ __('Unlocked by :who on :when', ['who' => $m['unlocked_by'] ?? __('someone'), 'when' => Carbon::parse($m['unlocked_at'])->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d/m/Y H:i')]) }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-6 py-3 align-top" data-cell="actions">
                                <div class="flex items-center justify-end">
                                    @if ($canLock && $year->status === 'open')
                                        @if ($m['locked'])
                                            <x-button size="sm" variant="ghost" wire:click="unlock('{{ $m['key'] }}')" wire:loading.attr="disabled"
                                                wire:confirm="{{ __('Unlock :month? Vouchers can then be entered and cancelled in it again. The unlock is recorded.', ['month' => $m['label']]) }}">{{ __('Unlock') }}</x-button>
                                        @else
                                            <x-button size="sm" variant="ghost" wire:click="lock('{{ $m['key'] }}')" wire:loading.attr="disabled">{{ __('Lock') }}</x-button>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>

    {{-- -------------------------------------------------- financial years --}}
    <x-card :title="__('Financial years')" tone="raised" accent="ink" :lift="false">
        <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted">
            {{ __('A year is created by itself with its first voucher. Close or reopen it on the Year-end page.') }}
        </p>
        <div class="-mx-6 -mb-6 overflow-x-auto">
            <table class="w-full min-w-[32rem] border-collapse text-body" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Year') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('From – to') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($years as $fy)
                        <tr wire:key="fy-{{ $fy->id }}" class="border-b border-line-soft last:border-0">
                            <td class="t-num px-6 py-3 font-medium text-ink" data-cell="identity">{{ $fy->name }}</td>
                            <td class="t-num px-4 py-3 text-sm text-ink-soft" data-label="{{ __('From – to') }}">{{ Carbon::parse($fy->starts_on)->format('d/m/Y') }} – {{ Carbon::parse($fy->ends_on)->format('d/m/Y') }}</td>
                            <td class="px-4 py-3" data-label="{{ __('State') }}">
                                @if ($fy->status === 'closed')
                                    <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Closed') }}</span>
                                @else
                                    <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Open') }}</span>
                                @endif
                            </td>
                            <td class="px-6 py-3" data-cell="actions">
                                <div class="flex items-center justify-end">
                                    @can('accounts.yearend')
                                        <x-button size="sm" variant="ghost" href="{{ route('accounts.yearend', ['year' => $fy->id]) }}" wire:navigate>
                                            {{ __('Year-end') }}
                                        </x-button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>
</div>
