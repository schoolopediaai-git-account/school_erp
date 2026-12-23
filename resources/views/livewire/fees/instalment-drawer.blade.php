{{--
 | "+ Instalment" on the class fee chart: a fee head's instalments in this
 | session as rows - name, due date, grace - added, taken out and moved, then
 | saved at once. The plan is shared by every head on it, and says so.
--}}
<div class="contents">
    @if ($open)
        @php
            $locked = $readOnly || $lockedBy->isNotEmpty();
            $canChange = ! $locked && ($canEdit || $canAdd || $canDelete);
            $canGrow = ! $locked && $canAdd;
            $canShrink = ! $locked && $canDelete && count($rows) > 1;
        @endphp
        <x-drawer wire:key="instalment-drawer" close="close" :label="__('Instalments')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Instalments and due dates') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink" dusk="instalment-title">
                    {{ $head ? $head->name : __('Pick a fee head') }}
                    @if ($plan)
                        <span class="text-ink-muted">· {{ $plan->name }}</span>
                    @endif
                </h2>
                <p class="pt-2 text-sm text-ink-soft">{{ __('Each instalment is a column on the chart. A class\'s yearly fee is split evenly over them.') }}</p>
                @if ($guide !== [])
                    <div class="mt-3">
                        <x-button @click="$dispatch('guide-start', { id: 'instalment-drawer' })" variant="ghost" size="sm" dusk="show-me-how-instalments">{{ __('Show me how') }}</x-button>
                    </div>
                @endif
            </x-slot:header>

            {{-- Only its own button starts it, never the page's (InstalmentDrawer::guideSteps). --}}
            <x-guide id="instalment-drawer" :steps="$guide" :only="true" />

            <div class="w-full sm:w-96" data-guide="instalment-head">
                <x-form.select
                    name="headId"
                    :label="__('Fee head')"
                    :options="$heads"
                    :keyed="true"
                    :placeholder="__('Pick a fee head')"
                    wire:model.live="headId"
                    dusk="instalment-head"
                />
            </div>

            @if ($heads === [])
                <p class="text-body text-ink-muted">{{ __('There is no fee head with an instalment plan yet. Add one with + Fee head.') }}</p>
            @elseif ($head && ! $plan)
                <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" dusk="instalment-no-plan">
                    {{ __(':head has no instalment plan yet. Click its name to pick one.', ['head' => $head->name]) }}
                </p>
            @elseif ($plan)
                @if ($readOnly)
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">{{ __('This session is closed. Its instalment dates are shown as they stand and cannot change.') }}</p>
                @elseif ($lockedBy->isNotEmpty())
                    <div class="flex flex-col gap-3 border-l-[3px] border-l-error bg-error-fill px-5 py-4" role="note" dusk="plan-locked">
                        <p class="text-body text-ink">
                            {{ trans_choice(
                                '{1}Fees have been collected on this plan, so it is locked - nothing on it can change. To change it, cancel the receipt below with a reason on the fee record of that student, then come back.|[2,*]Fees have been collected on this plan (:count receipts), so it is locked - nothing on it can change. To change it, cancel the receipts below with a reason on the fee record of each student, then come back.',
                                $lockedBy->count(),
                                ['count' => $lockedBy->count()],
                            ) }}
                        </p>
                        <ul class="flex flex-wrap gap-x-5 gap-y-2">
                            @foreach ($lockedBy->take(8) as $receipt)
                                <li>
                                    <a href="{{ route('fees.student', $receipt->student_id) }}" wire:navigate class="t-label text-sm text-copper-text underline decoration-1 underline-offset-4 hover:text-copper-deep">{{ $receipt->receipt_no }} · {{ $receipt->student?->fullName() }}</a>
                                </li>
                            @endforeach
                            @if ($lockedBy->count() > 8)
                                <li class="text-sm text-ink-muted">{{ __('and :count more', ['count' => $lockedBy->count() - 8]) }}</li>
                            @endif
                        </ul>
                    </div>
                @elseif ($billed)
                    <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 text-body text-ink-soft" dusk="plan-billed">
                        {{ __('Students have already been billed on these instalments. Changing the instalments works their bills out again; the yearly total stays the same.') }}
                    </p>
                @endif

                @if ($shared !== [])
                    <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink" dusk="plan-shared">
                        {{ __('This also changes :heads - they fall due on the same plan.', ['heads' => implode(', ', $shared)]) }}
                    </p>
                @endif

                <fieldset @disabled(! $canChange) class="flex max-w-4xl flex-col gap-4" data-instalment-rows data-guide="instalment-rows">
                    <legend class="sr-only">{{ __('Instalments') }}</legend>
                    @forelse ($rows as $i => $row)
                        <div
                            class="grid grid-cols-[2rem_minmax(0,1fr)] items-end gap-x-4 gap-y-3 border-b border-line-soft pb-4 sm:grid-cols-[2rem_minmax(0,1.4fr)_minmax(0,1fr)_7rem_auto]"
                            wire:key="inst-{{ $headId }}-{{ $i }}-{{ count($rows) }}"
                            dusk="instalment-row-{{ $i }}"
                        >
                            <p class="t-num row-span-3 self-center text-lead text-ink-muted sm:row-span-1 sm:self-end sm:pb-2">{{ $i + 1 }}</p>
                            {{-- A name is a label: a receipt copies what it printed, so a billed one may be renamed too. --}}
                            <x-form.field name="rows.{{ $i }}.name" :label="__('Name')" wire:model="rows.{{ $i }}.name" dusk="instalment-name-{{ $i }}" />
                            <x-form.date name="rows.{{ $i }}.due_date" :label="__('Due on')" :value="$row['due_date']" wire:model="rows.{{ $i }}.due_date" />
                            <x-form.field name="rows.{{ $i }}.grace_days" type="number" min="0" max="180" :label="__('Grace days')" wire:model="rows.{{ $i }}.grace_days" />
                            <div class="col-start-2 pb-1 sm:col-start-auto">
                                @if ($canShrink)
                                    <button
                                        type="button"
                                        wire:click="removeRow({{ $i }})"
                                        class="t-label inline-flex h-9 w-9 items-center justify-center border border-line-strong text-ink-muted transition-colors hover:border-error hover:text-error focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                                        aria-label="{{ __('Take :name out', ['name' => $row['name']]) }}"
                                        title="{{ __('Take it out') }}"
                                        dusk="instalment-remove-{{ $i }}"
                                    >×</button>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="text-body text-ink-muted" dusk="instalment-none">{{ __('No dates in this session yet. Add the first instalment.') }}</p>
                    @endforelse

                    @if ($canGrow)
                        <div>
                            <x-button variant="ghost" size="sm" wire:click="addRow" data-guide="instalment-add" dusk="instalment-add"><span aria-hidden="true">+</span> {{ __('Add instalment') }}</x-button>
                        </div>
                    @endif
                    <p class="text-sm text-ink-muted">{{ __('Grace days: how long after the due date before the late fee starts.') }}</p>
                </fieldset>
            @endif

            <x-slot:footer>
                @if ($plan && $canChange)
                    <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save" data-guide="instalment-save" dusk="instalment-save">
                        <span wire:loading.remove wire:target="save">{{ __('Save dates') }}</span>
                        <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                    </x-button>
                @endif
                <x-button variant="ghost" x-on:click="shut()" data-guide="instalment-cancel" dusk="instalment-cancel">{{ $plan && $canChange ? __('Cancel') : __('Close') }}</x-button>
            </x-slot:footer>
        </x-drawer>

        {{-- An instalment added or taken out of a billed plan: said plainly before any bill changes. --}}
        @if ($confirming)
            <x-confirm
                :title="__('Work out the bills again?')"
                :body="trans_choice(
                    '{1}One student\'s bill on this plan will be worked out again over :to instalments (it was :from).|[2,*]:students students\' bills on this plan will be worked out again over :to instalments (it was :from).',
                    $confirming['students'],
                    ['students' => $confirming['students'], 'to' => $confirming['to'], 'from' => $confirming['from']],
                )"
                :confirm="__('Save and bill again')"
                action="confirmSave"
                cancel="cancelConfirm"
                variant="primary"
            >
                <p class="mt-3 text-body leading-6 text-ink-soft" dusk="rebill-heads">{{ __('Fees on this plan: :heads.', ['heads' => implode(', ', $confirming['heads'])]) }}</p>
                <p class="mt-3 text-sm leading-6 text-ink-muted">{{ __('The total for the year stays the same. Nothing collected is touched. The old bill and its reversal stay on each student\'s fee record.') }}</p>
            </x-confirm>
        @endif
    @endif
</div>
