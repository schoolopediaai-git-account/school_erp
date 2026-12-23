{{--
 | Take back from one holder (staff or a department): their open loans, each
 | with how many came back - all of it to start with; clear a box, or put 0,
 | for something that has not come back. Expects $holders, $holderLoans,
 | $stores, $trim.
--}}
@php
    $today = \Illuminate\Support\Carbon::today();
@endphp

<x-drawer wire:key="returns-take-back-drawer" close="closeTakeBack" :label="__('Take back')">
    <x-slot:header>
        <p class="t-overline text-ink-muted">{{ __('Returns') }} · {{ __('From staff / department') }}</p>
        <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ $holder !== '' ? __('Back from :name', ['name' => $holders[$holder] ?? '']) : __('Take something back') }}</h2>
    </x-slot:header>

    <form wire:submit="saveTakeBack" id="returns-take-back-form" class="flex flex-col gap-8">
        @error('back.refused')
            <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-body text-error" role="alert">{{ $message }}</p>
        @enderror

        <x-fieldset :title="__('Who is giving it back')" :columns="2">
            <x-form.select name="holder" :label="__('Staff or department')" :options="$holders" :keyed="true" :placeholder="__('Choose who has it')" wire:model.live="holder" required />
            <x-form.date name="back.entry_date" range="past" :value="$back['entry_date']" :label="__('Date')" wire:model="back.entry_date" required />
            @if (count($stores) > 1)
                <x-form.select name="back.store_id" :label="__('Back into store')" :options="$stores" :keyed="true" wire:model="back.store_id" required />
            @endif
        </x-fieldset>

        @error('back.store_id')
            @if (count($stores) < 2)
                <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @endif
        @enderror

        @if ($holder === '')
            <p class="border border-dashed border-line px-4 py-5 text-body text-ink-muted">{{ __('Choose who is giving it back. What they still have shows here.') }}</p>
        @elseif ($holderLoans->isEmpty())
            <p class="border border-dashed border-line px-4 py-5 text-body text-ink-muted">{{ __('Nothing is out with them any more.') }}</p>
        @else
            <x-fieldset :title="__('What came back')" :columns="1" :note="__('Each box starts with everything still out. Change it for a part return; clear it for something not back yet.')">
                <ol class="flex flex-col border-t border-line-soft" aria-label="{{ __('Still out with them') }}">
                    @foreach ($holderLoans as $loan)
                        @php $late = $loan->isOverdue($today); @endphp
                        <li wire:key="take-back-{{ $loan->id }}" class="grid grid-cols-2 gap-x-5 gap-y-3 border-b border-line-soft py-4 sm:grid-cols-12 sm:items-start">
                            <div class="col-span-2 min-w-0 sm:col-span-6">
                                <p class="font-medium text-ink">{{ $loan->variant->label() }}</p>
                                <p class="t-num pt-1 text-sm text-ink-muted">
                                    {{ __('Out :out, back :back, still out :left :unit', ['out' => $trim($loan->qty_out), 'back' => $trim($loan->qty_returned), 'left' => $trim($loan->outstanding()), 'unit' => $loan->variant->item->unit->code]) }}
                                </p>
                                <p class="t-num pt-1 text-sm text-ink-muted">
                                    {{ $loan->entry?->number }} · {{ $loan->issued_on->format('d/m/Y') }}
                                    @if ($loan->due_back_date)
                                        · <span @class(['text-error font-medium' => $late])>{{ __('due :date', ['date' => $loan->due_back_date->format('d/m/Y')]) }}</span>
                                        @if ($late)<span class="t-overline ml-1 bg-error-fill px-2 py-0.5 text-error">{{ __('Late') }}</span>@endif
                                    @endif
                                </p>
                            </div>
                            <div class="col-span-1 sm:col-span-3">
                                <x-form.field name="loanQty.{{ $loan->id }}" :label="__('How many came back')" inputmode="decimal" autocomplete="off" class="t-num" wire:model="loanQty.{{ $loan->id }}" />
                            </div>
                            <div class="col-span-1 flex items-end justify-end sm:col-span-3 sm:pt-6">
                                <x-button size="sm" variant="ghost-danger" wire:click="askLost({{ $loan->id }})" wire:loading.attr="disabled" wire:target="askLost({{ $loan->id }})">{{ __('Mark lost') }}</x-button>
                            </div>
                        </li>
                    @endforeach
                </ol>
                @error('back.lines')
                    <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
                @enderror
            </x-fieldset>
        @endif

        <x-fieldset :title="__('Note')" :columns="1">
            <x-form.textarea name="back.notes" :label="__('Note (optional)')" :rows="2" wire:model="back.notes" />
        </x-fieldset>
    </form>

    <x-slot:footer>
        <x-button type="submit" form="returns-take-back-form" wire:loading.attr="disabled" wire:target="saveTakeBack" dusk="returns-take-back-save">
            <span wire:loading.remove wire:target="saveTakeBack">{{ __('Save') }}</span>
            <span wire:loading wire:target="saveTakeBack">{{ __('Saving…') }}</span>
        </x-button>
        <x-button variant="ghost" wire:click="closeTakeBack">{{ __('Cancel') }}</x-button>
    </x-slot:footer>
</x-drawer>
