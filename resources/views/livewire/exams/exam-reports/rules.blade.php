<div class="flex flex-col gap-6">
    <p class="text-body text-ink-soft">
        {{ __('How every report works out a division, a pass and a rank. Each starts at the usual school practice; change one and every sheet and card follows from the next time it is opened.') }}
    </p>

    {{-- ======================================================= the rules --}}
    <x-card :title="__('Result rules')" tone="raised" :lift="false" accent="amber">
        <div class="flex flex-col gap-6">
            <fieldset class="flex flex-col gap-3">
                <legend class="t-overline mb-1 text-ink-muted">{{ __('Divisions') }}</legend>
                <p class="text-sm text-ink-muted">{{ __('A student with this percentage or more gets the division. Below the lowest there is none.') }}</p>

                <div class="flex flex-col gap-2 sm:max-w-md">
                    @foreach ($rules['divisions'] ?? [] as $i => $band)
                        <div class="grid grid-cols-[minmax(0,1fr)_7rem_auto] items-end gap-3" wire:key="div-{{ $i }}">
                            <x-form.field name="rules.divisions.{{ $i }}.label" wire:model="rules.divisions.{{ $i }}.label" maxlength="20"
                                :label="__('Division')" :hide-label="$i > 0" />
                            <x-form.field name="rules.divisions.{{ $i }}.min" wire:model="rules.divisions.{{ $i }}.min" inputmode="decimal" maxlength="6" class="t-num"
                                :label="__('From %')" :hide-label="$i > 0" />
                            <button type="button" wire:click="removeDivision({{ $i }})" class="t-label h-10 px-2 text-sm text-error hover:underline"
                                aria-label="{{ __('Remove :label', ['label' => $band['label'] ?: __('this division')]) }}">{{ __('Remove') }}</button>
                        </div>
                    @endforeach
                </div>
                @error('rules.divisions') <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p> @enderror
                <button type="button" wire:click="addDivision" class="t-label self-start text-sm text-copper-text hover:text-copper">+ {{ __('Add a division') }}</button>
            </fieldset>

            <div class="grid grid-cols-1 gap-5 border-t border-line-soft pt-5 sm:grid-cols-2 xl:grid-cols-4">
                <x-form.field name="rules.theory_pass_percent" wire:model="rules.theory_pass_percent" inputmode="decimal" maxlength="6" class="t-num"
                    :label="__('Theory pass mark (%)')" :helper="__('Of each subject’s theory, rounded down: 33 of 70 is 23. Empty: no such rule.')" />
                <x-form.field name="rules.ranked" wire:model="rules.ranked" inputmode="numeric" maxlength="3" class="t-num"
                    :label="__('How many get a rank')" :helper="__('The old sheets ranked the top 3. 0: everybody.')" />
                <x-form.radio-group name="rules.rank_style" wire:model="rules.rank_style" :label="__('Rank written as')"
                    :options="['roman' => __('I, II, III'), 'number' => __('1, 2, 3')]" />
                <x-form.radio-group name="rules.carried_rounding" wire:model="rules.carried_rounding" :label="__('A mark worked out from tests')"
                    :options="['up' => __('Round up'), 'half' => __('Round half up'), 'one' => __('One decimal'), 'none' => __('Two decimals')]"
                    :helper="__('The periodic test from the best of earlier tests. Rounded up is the usual practice. One decimal: 10.67 is 10.7.')" />
                <x-form.radio-group name="rules.absent_tests" wire:model="rules.absent_tests" :label="__('A test the student was absent for')"
                    :options="['zero' => __('Counted as 0'), 'skip' => __('Left out (best of the rest)')]"
                    :helper="__('In a mark worked out from earlier tests. Left out of the only test, the mark stays empty.')" />
                <x-form.radio-group name="rules.round_before_grade" wire:model="rules.round_before_grade" :label="__('Round the percentage before grading')"
                    :options="['no' => __('No'), 'yes' => __('Yes')]"
                    :helper="__('Yes: 90.6 % is read as 91 and gets A1. No: 90.6 % is below 91 and gets A2.')" />
            </div>

            <p class="border-l-[3px] border-l-copper bg-surface-sunk px-4 py-3 text-sm leading-6 text-ink-soft">
                {{ __('Never changed here: a subject’s total is the plain sum of its parts; AB in any part leaves the subject’s total and grade out; grades come from Grade scales. A student with an AB, a theory below the pass mark, or a mark still missing gets no percentage, division or rank.') }}
            </p>

            <div class="flex flex-wrap gap-3">
                <x-button wire:click="saveRules" wire:loading.attr="disabled" wire:target="saveRules">
                    <span wire:loading.remove wire:target="saveRules">{{ __('Save rules') }}</span>
                    <span wire:loading wire:target="saveRules">{{ __('Saving…') }}</span>
                </x-button>
            </div>
        </div>
    </x-card>
</div>
