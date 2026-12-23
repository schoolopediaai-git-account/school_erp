{{--
 | "Pay monthly" and "Undo monthly" (owner 2026-10-13) - shared by the fee
 | record and the Collect fees side panel, through the SplitsInstalments
 | trait. Needs $split (SplitsInstalments::splitView) and $student.
 |
 | The drawer shows, before anything is saved, each quarter as it is now and
 | the months it would become - the same figures the save writes.
--}}
@php use App\Support\Fees\Money; @endphp

@if ($split['can'] && $splitOpen)
    <x-drawer wire:key="split-drawer" close="closeSplit" :label="__('Pay monthly instead of quarterly')">
        <x-slot:header>
            <p class="t-overline text-ink-muted">{{ $student->fullName() }}</p>
            <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Pay monthly instead of quarterly') }}</h2>
            <p class="pt-2 text-sm text-ink-soft">{{ __('Each instalment is split into one bill per month. The total stays the same, and nothing already paid is touched.') }}</p>
        </x-slot:header>

        @if ($split['options'] === [])
            <p class="py-6 text-body text-ink-muted">{{ __('Nothing to make monthly: every instalment is paid, already monthly, or charged once.') }}</p>
        @else
            <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                <x-form.select
                    name="splitFromSeq"
                    :label="__('Monthly from instalment')"
                    :options="$split['options']"
                    :keyed="true"
                    wire:model.live="splitFromSeq"
                    :helper="__('This instalment and every later one is made monthly.')"
                    required
                />
                <x-form.field
                    name="splitNote"
                    :label="__('Note')"
                    wire:model="splitNote"
                    :helper="__('Why this parent pays monthly. Kept for good, against your name.')"
                    required
                    dusk="split-note"
                />
                @if ($split['siblings'] !== [])
                    <div class="md:col-span-2">
                        <x-form.checkbox
                            name="splitSiblings"
                            wire:model.live="splitSiblings"
                            :label="__('Also for brothers and sisters: :names', ['names' => implode(', ', $split['siblings'])])"
                        />
                    </div>
                @endif
            </div>

            @if ($split['preview'])
                <div wire:loading.class="opacity-60" wire:target="splitFromSeq,splitSiblings" class="flex flex-col gap-6">
                    @foreach ($split['preview']['students'] as $who)
                        <section class="flex flex-col gap-3" wire:key="split-who-{{ $who['student']->id }}">
                            @if (count($split['preview']['students']) > 1)
                                <h3 class="t-label text-sm text-ink">{{ $who['student']->fullName() }}</h3>
                            @endif

                            @if ($who['lines'] === [])
                                <p class="text-body text-ink-muted">{{ __('Nothing to make monthly from this instalment.') }}</p>
                            @else
                                <div class="overflow-x-auto">
                                    <table class="w-full min-w-[36rem] border-collapse text-body" data-stack data-pin="1">
                                        <thead>
                                            <tr class="border-b border-line">
                                                <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Fee') }}</th>
                                                <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Now') }}</th>
                                                <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Monthly') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($who['lines'] as $line)
                                                <tr class="border-b border-line-soft align-top" wire:key="split-line-{{ $line['demand']->id }}">
                                                    <td data-cell="identity" class="px-3 py-3 font-medium text-ink">
                                                        {{ $line['head'] }}
                                                        <span class="t-overline block text-ink-muted">{{ __('Instalment :n · :range', ['n' => $line['instalment'], 'range' => $line['range']]) }}</span>
                                                    </td>
                                                    <td data-label="{{ __('Now') }}" class="px-3 py-3">
                                                        <span class="t-num block text-ink">{{ Money::rupees($line['balance']) }}</span>
                                                        <span class="t-num block text-sm text-ink-muted">{{ __('Due date') }} {{ $line['due_date']->format('d/m/Y') }}</span>
                                                    </td>
                                                    <td data-label="{{ __('Monthly') }}" class="px-3 py-3">
                                                        <ul class="flex flex-col gap-1">
                                                            @foreach ($line['months'] as $month)
                                                                <li class="flex flex-wrap justify-between gap-x-4">
                                                                    <span class="text-ink">{{ $month['month'] }} <span class="t-num text-sm text-ink-muted">{{ $month['due_date']->format('d/m/Y') }}</span></span>
                                                                    <span class="t-num text-ink">{{ Money::rupees($month['amount']) }}</span>
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif

                            @foreach ($who['skipped'] as $why)
                                <p class="border-l-[3px] border-l-amber bg-surface-alt px-4 py-2 text-sm text-ink-soft">{{ $why }}</p>
                            @endforeach
                        </section>
                    @endforeach

                    <p class="text-body text-ink">
                        {{ trans_choice('{0}Nothing will change.|{1}1 instalment (:amount) becomes monthly bills.|[2,*]:count instalments (:amount) become monthly bills.', $split['preview']['lines'], [
                            'count' => $split['preview']['lines'],
                            'amount' => Money::rupees($split['preview']['total']),
                        ]) }}
                    </p>
                </div>
            @endif
        @endif

        <x-slot:footer>
            @if ($split['options'] !== [])
                <x-button wire:click="saveSplit" wire:loading.attr="disabled" wire:target="saveSplit" :disabled="($split['preview']['lines'] ?? 0) === 0" dusk="save-split">
                    <span wire:loading.remove wire:target="saveSplit">{{ __('Save monthly bills') }}</span>
                    <span wire:loading wire:target="saveSplit">{{ __('Saving…') }}</span>
                </x-button>
            @endif
            <x-button variant="ghost" wire:click="closeSplit">{{ __('Cancel') }}</x-button>
        </x-slot:footer>
    </x-drawer>
@endif

@if ($split['undo'])
    <x-confirm
        :title="__('Undo monthly?')"
        :body="__('The :count monthly bills (:amount) are cancelled and each instalment is owed again as one bill.', ['count' => $split['undo']['months'], 'amount' => $split['undo']['total']])"
        :confirm="__('Back to quarterly')"
        action="confirmUndoSplit"
        cancel="cancelUndoSplit"
    >
        <div class="mt-4">
            <x-form.field name="undoReason" :label="__('Reason')" wire:model="undoReason" required />
        </div>
    </x-confirm>
@endif
