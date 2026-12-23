{{--
    The date range of a ledger statement (PagesALedgerStatement): From, To
    and the quick dates of Account reports, in one compact row.
    $from, $to: the range read (Y-m-d). The search box narrows the lines
    (statementSearch).
--}}
<div class="flex flex-col gap-3">
    <div class="flex flex-wrap items-end gap-4">
        <div class="w-full sm:w-44" wire:key="statement-from-{{ $from }}">
            <x-form.date name="statementFrom" :label="__('From')" :value="$from" range="any" wire:model.live="statementFrom" />
        </div>
        <div class="w-full sm:w-44" wire:key="statement-to-{{ $to }}">
            <x-form.date name="statementTo" :label="__('To')" :value="$to" range="any" wire:model.live="statementTo" />
        </div>
        <div class="w-full sm:w-64">
            <x-form.field name="statementSearch" type="search" :label="__('Search')" autocomplete="off"
                :placeholder="__('Voucher no., name, narration or amount')"
                wire:model.live.debounce.400ms="statementSearch" />
        </div>
    </div>
    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('Quick dates') }}">
        @foreach (['today' => __('Today'), 'month' => __('This month'), 'last-month' => __('Last month'), 'session' => __('This session'), 'previous-session' => __('Previous session')] as $pick => $label)
            <x-button size="sm" variant="ghost" wire:click="statementQuick('{{ $pick }}')" wire:loading.attr="disabled" wire:target="statementQuick">{{ $label }}</x-button>
        @endforeach
    </div>
</div>
