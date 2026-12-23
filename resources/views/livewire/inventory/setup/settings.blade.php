{{-- Inventory setup: the Settings tab (M19-19) - only with inventory.settings. --}}
@php
    use App\Support\Fees\Money;

    $yesNo = fn (bool $on) => $on ? __('Yes') : __('No');
    $rows = [
        [__('Damaged or lost above this must be passed'), Money::rupees((float) $settings->writeoff_approval_limit)],
        [__('Orders above this need to be passed'), Money::rupees((float) $settings->order_approval_limit)],
        [__('Several stores'), $yesNo($settings->multiple_stores)],
        [__('Usual store'), $settings->defaultStore?->name ?? __('None')],
        [__('Sells to students'), $yesNo($settings->sells_to_students)],
        [__('A sale can go on the student’s fees'), $yesNo($settings->allow_sale_to_fee_dues)],
        [__('Sells uniforms'), $yesNo($settings->sells_uniforms)],
        [__('Hand over only when fully paid'), $yesNo($settings->handover_needs_full_payment)],
        [__('Staff can ask for items'), $yesNo($settings->staff_requests)],
    ];
    $prefixes = [
        __('Stock in') => $settings->receive_prefix,
        __('Stock out') => $settings->issue_prefix,
        __('Move between stores') => $settings->transfer_prefix,
        __('Starting stock') => $settings->opening_prefix,
        __('Correction') => $settings->reversal_prefix,
        __('Sale to a student') => $settings->sale_prefix,
        __('Return') => $settings->return_prefix,
        __('Damaged or lost') => $settings->writeoff_prefix,
        __('Count difference') => $settings->adjustment_prefix,
        __('Handed over (paid through fees)') => $settings->handover_prefix,
        __('Order to a shop') => $settings->order_prefix,
        __('Ask for items') => $settings->request_prefix,
    ];
@endphp

<div class="grid grid-cols-1 gap-(--gutter) xl:grid-cols-2">
    <x-card :title="__('How the store works here')" tone="raised" accent="copper" :lift="false">
        <dl class="flex flex-col">
            @foreach ($rows as [$label, $value])
                <div class="flex flex-col gap-1 border-b border-line-soft py-3 last:border-0 sm:flex-row sm:items-baseline sm:justify-between sm:gap-6">
                    <dt class="text-body text-ink-soft">{{ $label }}</dt>
                    <dd class="t-num text-body font-medium text-ink sm:text-right">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    </x-card>

    <x-card :title="__('Entry numbers')" tone="raised" accent="stone" :lift="false">
        <p class="-mt-2 mb-4 text-sm leading-6 text-ink-muted">{{ __('Each kind of entry, order and request is numbered on its own, starting with these letters.') }}</p>
        <dl class="flex flex-col">
            @foreach ($prefixes as $label => $prefix)
                <div class="flex items-baseline justify-between gap-6 border-b border-line-soft py-3 last:border-0">
                    <dt class="text-body text-ink-soft">{{ $label }}</dt>
                    <dd class="t-num text-body font-medium text-ink">{{ $prefix }}</dd>
                </div>
            @endforeach
        </dl>
    </x-card>
</div>
