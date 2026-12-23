{{--
 | Monthly expenses (M10-28). Every template with this month's state - due,
 | posted, upcoming, paused - and "Post now" on the ones not yet paid.
--}}
@php
    use App\Support\Fees\Money;

    $rupees = fn ($v) => Money::rupees((float) $v);
    // Figures in a column as Tally writes them (M10-64); ₹ only inside a sentence.
    $amt = fn ($v) => \App\Services\Accounts\LedgerBalanceService::grouped((string) $v);
    $labels = ['due' => __('Due'), 'posted' => __('Posted'), 'upcoming' => __('Upcoming'), 'paused' => __('Paused')];
    $tones = ['due' => 'text-error', 'posted' => 'text-success', 'upcoming' => 'text-ink-muted', 'paused' => 'text-ink-muted'];
    $days = collect(range(1, 31))->mapWithKeys(fn ($d) => [(string) $d => $d === 31 ? __('31 (last day of the month)') : (string) $d])->all();
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Monthly expenses')"
        :subtitle="__('Recurring monthly Payment vouchers — rent, internet, AMC. Reminder on the due day; one click posts it.')"
    >
        <x-slot:actions>
            <x-button wire:click="startAdding" wire:loading.attr="disabled" wire:target="startAdding">{{ __('Add monthly expense') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-card :title="__(':month', ['month' => now()->format('F Y')])" tone="raised" accent="copper" :lift="false">
        @if ($anyTemplate)
            <div class="mb-5 flex flex-wrap items-end gap-4 border-b border-line-soft pb-5">
                <div class="w-full sm:w-64">
                    <x-form.field name="search" :label="__('Search')" :placeholder="__('Narration, paid to, ledger or amount')" wire:model.live.debounce.400ms="search" />
                </div>
            </div>
        @endif

        <div wire:loading.class="opacity-60" wire:target="search">
        @if ($templates->isEmpty() && trim($search) !== '')
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No monthly expense matches “:q”.', ['q' => trim($search)]) }}</p>
                <x-button size="sm" variant="ghost" wire:click="$set('search', '')">{{ __('Clear the search') }}</x-button>
            </div>
        @elseif ($templates->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No monthly expenses yet. Add rent, internet or an AMC once, with the day it falls due.') }}</p>
                <x-button size="sm" wire:click="startAdding">{{ __('Add monthly expense') }}</x-button>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Expense') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Due') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('This month') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($templates as $t)
                            @php $state = $states[$t->id]; @endphp
                            <tr wire:key="rec-{{ $t->id }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="px-6 py-4 align-top" data-cell="identity">
                                    <button type="button" wire:click="edit({{ $t->id }})" class="text-left font-medium text-ink hover:text-copper-text">{{ $t->narration }}</button>
                                    <span class="t-overline block text-ink-muted">{{ collect([$t->ledger?->name, $t->party, __('from :ledger', ['ledger' => $t->throughLedger?->name])])->filter()->implode(' · ') }}</span>
                                </td>
                                <td class="t-num px-4 py-4 align-top text-ink-soft" data-label="{{ __('Due') }}">{{ $t->dueOn(today())->format('d/m/Y') }}</td>
                                <td class="t-num px-4 py-4 text-right align-top text-ink" data-label="{{ __('Amount') }}">{{ $amt($t->amount) }}</td>
                                <td class="px-4 py-4 align-top" data-label="{{ __('This month') }}">
                                    <span class="t-overline {{ $tones[$state] }}">{{ $labels[$state] }}</span>
                                    @if ($state === 'posted')
                                        <span class="t-num block text-sm text-ink-soft">{{ $t->last_posted_on?->format('d/m/Y') }}</span>
                                    @endif
                                </td>
                                <td class="px-6 py-4 text-right align-top whitespace-nowrap" data-cell="actions">
                                    @if (in_array($state, ['due', 'upcoming'], true))
                                        <x-button size="sm" :variant="$state === 'due' ? 'primary' : 'ghost'" wire:click="askPost({{ $t->id }})">{{ __('Post now') }}</x-button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </div>
    </x-card>

    @if ($editing)
        <x-drawer wire:key="recurring-drawer" close="close" :label="$templateId ? __('Edit monthly expense') : __('Add monthly expense')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Monthly expense') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $templateId ? __('Edit monthly expense') : __('Add monthly expense') }}</h2>
            </x-slot:header>

            <form wire:submit="save" id="recurring-form" class="flex flex-col gap-8">
                <x-fieldset :title="__('What')" :columns="1">
                    <x-form.field name="form.narration" :label="__('Narration')" :placeholder="__('e.g. Building rent')" wire:model="form.narration" required autofocus />
                    <x-form.select name="form.ledger_id" :label="__('Expense ledger')" :options="$expenseLedgers" :keyed="true" :placeholder="__('Choose')" wire:model="form.ledger_id" required />
                    <x-form.field name="form.party" :label="__('Paid to')" wire:model="form.party" />
                </x-fieldset>
                <x-fieldset :title="__('When and how much')" :columns="1">
                    <x-form.money name="form.amount" :label="__('Amount')" wire:model.blur="form.amount" required />
                    <x-form.select name="form.day_of_month" :label="__('Due on day')" :options="$days" :keyed="true" :helper="__('In a shorter month it falls on the last day.')" wire:model="form.day_of_month" required />
                    <x-form.select name="form.through_ledger_id" :label="__('Account')" :options="$moneyLedgers" :keyed="true" :placeholder="__('Choose')" wire:model="form.through_ledger_id" required />
                    <x-form.checkbox name="form.is_active" :label="__('Active — remind me every month')" :helper="__('Untick to pause it without losing it.')" wire:model="form.is_active" />
                </x-fieldset>
            </form>

            <x-slot:footer>
                <x-button type="submit" form="recurring-form" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ __('Save') }}</span>
                    <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                </x-button>
                <x-button variant="ghost" wire:click="close">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif

    @if ($posting)
        <x-confirm
            variant="primary"
            :title="__('Post :what?', ['what' => $posting->narration])"
            :body="__('This posts a Payment voucher of :amount today: Dr :ledger, Cr :from. Above the approval limit it waits for approval.', ['amount' => $rupees($posting->amount), 'from' => $posting->throughLedger?->name, 'ledger' => $posting->ledger?->name])"
            :confirm="__('Post :amount', ['amount' => $rupees($posting->amount)])"
            action="postNow"
            cancel="cancelPost"
        />
    @endif
</div>
