{{--
 | What one student can bring back (returnableLines), in a drawer: how many,
 | and money back or another size. Only sizes the service accepts are
 | offered - the same item, and for a sale the same price. A line added to
 | the fees (or an exchange) offers no money back. Expects $student,
 | $returnable, $exchangeOptions, $modes, $stores, $trim.
--}}
@php
    use App\Support\Fees\Money;

    $refundTotal = '0.00';
    foreach ($returnable as $line) {
        $typed = $studentLines[$line['line_id']] ?? ['qty' => '', 'action' => ''];
        if (($typed['action'] ?? '') === 'refund' && ! $line['exchange_only'] && is_numeric($typed['qty'] ?? null) && (float) $typed['qty'] > 0) {
            $refundTotal = bcadd($refundTotal, bcmul((string) $typed['qty'], (string) $line['sale_rate'], 2), 2);
        }
    }
    $refunding = bccomp($refundTotal, '0', 2) > 0;
    $enrollment = $student->enrollments->first();
    $paidAs = fn (?string $p) => match ($p) {
        \App\Models\Inventory\StockEntry::PAY_NOW => __('Paid then'),
        \App\Models\Inventory\StockEntry::PAY_FEE_DUES => __('Added to the fees'),
        \App\Models\Inventory\StockEntry::PAY_EXCHANGE => __('Size exchange'),
        default => __('Sold'),
    };
@endphp

<x-drawer wire:key="returns-student-drawer" close="closeStudent" :label="__('Return from :name', ['name' => $student->fullName()])">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Returns') }} · {{ __('From a student') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $student->fullName() }}</h2>
        <p class="t-num pt-1 text-sm text-ink-muted">{{ $student->admission_no }}@if ($enrollment) · {{ $enrollment->classLabel() }}@endif</p>
    </x-slot:header>

    <form wire:submit="saveStudent" id="returns-student-form" class="flex flex-col gap-8">
        @error('studentForm.refused')
            <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert" dusk="returns-student-refused">{{ $message }}</p>
        @enderror

        @if ($returnable === [])
            <div class="flex flex-col items-start gap-3 border border-line bg-surface-alt px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('Nothing to bring back') }}</p>
                <p class="text-body text-ink-soft">{{ __('Nothing this student bought from the store can come back - it has all come back already, or nothing was sold to them.') }}</p>
            </div>
        @else
            <x-fieldset :title="__('What came back')" :columns="1" :note="__('Put how many against what came back. Money goes back only for things paid for at the counter; something added to the fees can only be exchanged for another size.')">
                <ol class="flex flex-col border-t border-line-soft" aria-label="{{ __('What this student bought') }}">
                    @foreach ($returnable as $line)
                        @php
                            $id = $line['line_id'];
                            $choices = ($line['exchange_only'] ? [] : ['refund' => __('Money back - :rate each', ['rate' => Money::rupees((float) $line['sale_rate'])])]) + ($exchangeOptions[$id] ?? []);
                            $stuck = $choices === [];
                        @endphp
                        <li wire:key="returns-line-{{ $id }}" class="grid grid-cols-2 gap-x-5 gap-y-3 border-b border-line-soft py-4 sm:grid-cols-12 sm:items-start">
                            <div class="col-span-2 min-w-0 sm:col-span-5">
                                <p class="font-medium text-ink">{{ $line['label'] }}</p>
                                <p class="t-num pt-1 text-sm text-ink-muted">{{ $line['number'] }} · {{ \Illuminate\Support\Carbon::parse($line['date'])->format('d/m/Y') }} · {{ __(':n :unit can come back', ['n' => $trim($line['qty_left']), 'unit' => $line['unit']]) }}</p>
                                <p class="pt-2">
                                    <span @class(['t-overline px-2 py-0.5', 'bg-warning-fill text-warning' => $line['exchange_only'], 'bg-surface-sunk text-ink-soft' => ! $line['exchange_only']])>
                                        {{ $paidAs($line['payment']) }}@if ($line['exchange_only']) · {{ __('Exchange only') }}@endif
                                    </span>
                                </p>
                            </div>
                            <div class="col-span-1 sm:col-span-2">
                                <x-form.field name="studentLines.{{ $id }}.qty" :label="__('How many')" inputmode="decimal" autocomplete="off" class="t-num" wire:model.live.debounce.400ms="studentLines.{{ $id }}.qty" :disabled="$stuck" />
                            </div>
                            <div class="col-span-1 sm:col-span-5">
                                @if ($stuck)
                                    <p class="t-overline text-ink-muted">{{ __('What happens') }}</p>
                                    <p class="pt-2 text-sm text-ink-soft">{{ __('No other size sells at the same price. Correct :number on All entries instead.', ['number' => $line['number']]) }}</p>
                                @else
                                    <x-form.select name="studentLines.{{ $id }}.action" :label="__('What happens')" :options="$choices" :keyed="true" :placeholder="$line['exchange_only'] ? __('Choose the new size') : null" wire:model.live="studentLines.{{ $id }}.action" />
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
                @error('studentForm.lines')
                    <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
            </x-fieldset>

            <x-fieldset :title="__('Date and store')" :columns="2">
                <x-form.date name="studentForm.entry_date" range="past" :value="$studentForm['entry_date']" :label="__('Date')" wire:model="studentForm.entry_date" required />
                @if (count($stores) > 1)
                    <x-form.select name="studentForm.store_id" :label="__('Back into store')" :options="$stores" :keyed="true" wire:model.live="studentForm.store_id" required />
                @endif
            </x-fieldset>

            @if ($refunding)
                <x-fieldset :title="__('Money back')" :columns="2">
                    <div class="flex flex-col gap-1 sm:col-span-2" aria-live="polite">
                        <p class="t-overline text-ink-muted">{{ __('To hand back') }}</p>
                        <p class="t-num text-xl font-medium text-ink" dusk="returns-refund-total">{{ Money::rupees((float) $refundTotal) }}</p>
                    </div>
                    <x-form.select name="studentForm.refund_mode_code" :label="__('Handed back as')" :options="$modes" :keyed="true" :placeholder="__('Cash, UPI…')" wire:model="studentForm.refund_mode_code" required />
                    <x-form.field name="studentForm.payment_ref" :label="__('Reference (optional)')" :helper="__('UPI or cheque number')" wire:model="studentForm.payment_ref" autocomplete="off" />
                </x-fieldset>
            @endif

            <x-fieldset :title="__('Note')" :columns="1">
                <x-form.textarea name="studentForm.notes" :label="__('Note (optional)')" :rows="2" wire:model="studentForm.notes" />
            </x-fieldset>
        @endif
    </form>

    <x-slot:footer>
        @if ($returnable !== [])
            <x-button type="submit" form="returns-student-form" wire:loading.attr="disabled" wire:target="saveStudent" dusk="returns-student-save">
                <span wire:loading.remove wire:target="saveStudent">{{ __('Save') }}</span>
                <span wire:loading wire:target="saveStudent">{{ __('Saving…') }}</span>
            </x-button>
        @endif
        <x-button variant="ghost" wire:click="closeStudent">{{ $returnable === [] ? __('Close') : __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
