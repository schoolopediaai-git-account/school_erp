{{--
 | "+ Fee head" on the class fee chart, and a head's drawer when its name is
 | clicked. Four answers, each from the school's own lists; a new plan can be
 | made in the same press from the quick choices under the plan list.
--}}
<div class="contents">
    @if ($open)
        @php
            $locked = $readOnly || ! $canSave;
        @endphp
        <x-drawer wire:key="fee-head-drawer" close="close" :label="$headId ? __('Fee head') : __('Add a fee head')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $headId ? __('Fee head') : __('Add a fee head') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium break-words text-ink" dusk="head-drawer-title">{{ $headId ? $head?->name : __('What does the school charge for?') }}</h2>
                {{-- Which fee chart the new head is made for (owner, 2026-11-09). --}}
                @if ($existingChart)
                    <p class="pt-2 text-sm text-ink-soft" dusk="head-drawer-chart">
                        {{ __('Fee chart:') }} <span class="font-medium text-copper-text">{{ $existingChart }}</span>
                    </p>
                @elseif ($headId)
                    {{-- The charts this head is linked to (owner, 2026-11-18). --}}
                    <p class="pt-2 text-sm text-ink-soft" dusk="head-drawer-charts">
                        {{ trans_choice('{0}Fee charts:|{1}Fee chart:|[2,*]Fee charts:', count($linkedCharts)) }}
                        <span class="font-medium text-copper-text">{{ $linkedCharts !== [] ? implode(' · ', $linkedCharts) : __('none yet - add it on a chart') }}</span>
                    </p>
                @endif
                <p class="pt-2 text-sm text-ink-soft">
                    {{ $headId
                        ? __('A change applies to fees given from now on. Students already billed keep their bill.')
                        : __('Tuition, computer, exam, development - each fee head becomes a group of columns on the chart.') }}
                </p>
                @if ($guide !== [])
                    <div class="mt-3">
                        <x-button @click="$dispatch('guide-start', { id: 'fee-head-drawer' })" variant="ghost" size="sm" dusk="show-me-how-head">{{ __('Show me how') }}</x-button>
                    </div>
                @endif
            </x-slot:header>

            {{-- Only its own button starts it, never the page's (FeeHeadDrawer::guideSteps). --}}
            <x-guide id="fee-head-drawer" :steps="$guide" :only="true" />

            @if ($readOnly)
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft">{{ __('This session is closed, so its fees cannot change.') }}</p>
            @endif

            <fieldset @disabled($locked) class="grid max-w-3xl grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
                <legend class="sr-only">{{ __('Fee head') }}</legend>

                <div class="sm:col-span-2" data-guide="head-name">
                    <x-form.field name="form.name" :label="__('Name')" :placeholder="__('e.g. Computer Fee')" wire:model.blur="form.name" :helper="__('The name on receipts and on the Excel sheet. Two heads cannot have the same name.')" required dusk="head-name" autofocus />
                </div>

                <div data-guide="head-kind">
                    <x-form.select lookup="fee_head_kind" name="form.kind_code" :label="__('Kind')" :options="$kinds" :keyed="true" wire:model.live="form.kind_code" required dusk="head-kind" />
                </div>

                <div data-guide="head-who-pays">
                    <x-form.select
                        name="form.applies_to_code"
                        :label="__('Who pays')"
                        :options="$whoPays"
                        :keyed="true"
                        wire:model.live="form.applies_to_code"
                        :helper="$chosen ? __('Not on the chart: you pick the students next.') : __('An admission fee is usually for new students only.')"
                        required
                        dusk="head-who-pays"
                    />
                </div>

                {{-- For one board's students only (owner, 2026-12-08): a CBSE
                     registration fee is never billed to an RBSE student. --}}
                <div data-guide="head-board">
                    <x-form.select
                        name="form.board_code"
                        :label="__('Board')"
                        :options="['' => __('Every board')] + $boards"
                        :keyed="true"
                        wire:model.live="form.board_code"
                        :helper="__('Pick a board to charge this fee only to that board\'s students, like a CBSE registration fee.')"
                        dusk="head-board"
                    />
                </div>

                <div class="flex flex-col gap-3 sm:col-span-2" data-head-plan data-guide="head-plan">
                    {{-- Keyed on the answer: a quick choice adds an option, and the
                         searchable select reads its options when it starts. --}}
                    <div wire:key="head-plan-{{ $form['plan'] }}-{{ count($planOptions) }}">
                    <x-form.select
                        name="form.plan"
                        :label="__('When it falls due')"
                        :options="$planOptions"
                        :keyed="true"
                        :placeholder="__('Pick an instalment plan')"
                        :selected="$form['plan']"
                        :disabled="$billed || $locked"
                        wire:model.live="form.plan"
                        required
                        dusk="head-plan"
                    />
                    </div>
                    @if ($billed)
                        <p class="text-sm text-ink-muted" dusk="head-plan-locked">{{ __('Already billed, so the plan stays. The name can change.') }}</p>
                    @elseif ($quickCycles !== [] && ! $locked)
                        {{-- The ready-made plans the school does not have yet: one
                             press, and it is made on Save with sensible dates. --}}
                        <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('Or make a new plan') }}">
                            <span class="t-overline mr-1 text-ink-muted">{{ __('Or a new plan:') }}</span>
                            @foreach ($quickCycles as $cycle => $q)
                                <x-button
                                    variant="ghost"
                                    size="sm"
                                    :active="$quick === $cycle"
                                    wire:click="pickQuick('{{ $cycle }}')"
                                    wire:key="quick-{{ $cycle }}"
                                    dusk="quick-plan-{{ $cycle }}"
                                >{{ $q['label'] }} <span class="t-num text-xs">{{ trans_choice('{1}1 date|[2,*]:count dates', $q['dates'], ['count' => $q['dates']]) }}</span></x-button>
                            @endforeach
                        </div>
                        <p class="text-sm text-ink-muted">{{ __('A new plan gets due dates on the 10th of each period. Change them afterwards with + Instalment.') }}</p>
                    @endif
                    @if ($shared !== [])
                        <p class="border-l-[3px] border-l-copper bg-surface-tint px-4 py-2 text-sm text-ink-soft" dusk="head-plan-shared">
                            {{ __('Also falls due on this plan: :heads.', ['heads' => implode(', ', $shared)]) }}
                        </p>
                    @endif
                </div>

                @if ($chartChoices !== [] && ! $chosen)
                    {{-- The fee charts it is on (owner, 2026-11-18): ticked, by
                         foreign key - no "every chart". Each chart's classes
                         have their own amount on that chart. --}}
                    <fieldset class="flex flex-col gap-2 sm:col-span-2" data-guide="head-show-on" dusk="head-charts">
                        <legend class="t-overline text-ink-muted">{{ __('Fee charts') }} <span class="text-error">*</span></legend>
                        <div class="flex flex-wrap gap-x-6 gap-y-2 pt-1">
                            @foreach ($chartChoices as $chartId => $chartName)
                                <label class="inline-flex items-center gap-2 text-body text-ink" wire:key="head-chart-{{ $chartId }}">
                                    <input type="checkbox" class="h-5 w-5 accent-copper md:h-4 md:w-4" value="{{ $chartId }}" wire:model="form.charts" dusk="head-chart-{{ $chartId }}" />
                                    {{ $chartName }}
                                </label>
                            @endforeach
                        </div>
                        <p class="text-sm text-ink-muted">{{ __('Its columns show on the ticked charts. Type each class\'s amount on that chart; a class with 0 does not pay it.') }}</p>
                        @error('form.charts') <p class="text-sm text-error" role="alert">{{ $message }}</p> @enderror
                    </fieldset>
                @endif

                @if ($chosen)
                    <div class="sm:col-span-1">
                        <x-form.money
                            name="form.amount"
                            :label="__('Amount')"
                            :suffix="$form['charge_once'] ? __('once') : __('/ year')"
                            :helper="__('What each picked student pays. Can be set later.')"
                            wire:model="form.amount"
                            dusk="head-amount"
                        />
                    </div>
                @endif

                @if ($manyDates)
                    <div class="sm:col-span-2">
                        <x-form.checkbox
                            name="form.charge_once"
                            :label="__('Charged once a year, on the first date - not spread across the instalments')"
                            wire:model.live="form.charge_once"
                            :disabled="$billed"
                            dusk="head-charge-once"
                        />
                    </div>
                @endif
            </fieldset>

            {{-- The heads already made: open one to change it, or delete it. --}}
            @if ($existing->isNotEmpty())
                <section class="mt-10 max-w-3xl border-t border-line-soft pt-6" data-guide="head-existing" dusk="head-existing">
                    <h3 class="t-overline text-ink-muted">{{ $existingChart ? __('Fee heads on :chart', ['chart' => $existingChart]) : __('Fee heads already made') }}</h3>
                    <ul class="mt-3 flex flex-col">
                        @foreach ($existing as $item)
                            <li class="flex flex-wrap items-center justify-between gap-3 border-b border-line-soft py-3" wire:key="head-existing-{{ $item->id }}">
                                <span class="min-w-0">
                                    <span class="block font-medium text-ink">{{ $item->name }}</span>
                                    <span class="block text-sm text-ink-muted">{{ $item->plan?->name ?? __('No instalment plan yet') }}</span>
                                </span>
                                <span class="flex gap-2">
                                    <x-button variant="ghost" size="sm" wire:click="openHead({{ $item->id }})" dusk="head-edit-{{ $item->id }}">{{ $readOnly || ! \Illuminate\Support\Facades\Gate::allows('fees.setup:edit') ? __('View') : __('Edit') }}</x-button>
                                    @if ($canDelete && ! $readOnly)
                                        <x-button variant="ghost-danger" size="sm" wire:click="askRemoveFor({{ $item->id }})" dusk="head-delete-{{ $item->id }}">{{ __('Delete') }}</x-button>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            {{-- Heads made for other charts, or taken off this one by their ×:
                 Add to <chart> draws them here too (owner, 2026-11-09). --}}
            @if ($otherHeads->isNotEmpty())
                <section class="mt-8 max-w-3xl border-t border-line-soft pt-6" dusk="head-others">
                    <h3 class="t-overline text-ink-muted">{{ __('Other fee heads') }}</h3>
                    <p class="mt-1 text-sm text-ink-muted">{{ __('Made for another chart or taken off this one. Add one here instead of making it again.') }}</p>
                    <ul class="mt-3 flex flex-col">
                        @foreach ($otherHeads as $item)
                            <li class="flex flex-wrap items-center justify-between gap-3 border-b border-line-soft py-3" wire:key="head-other-{{ $item->id }}">
                                <span class="min-w-0">
                                    <span class="block font-medium text-ink">{{ $item->name }}</span>
                                    <span class="block text-sm text-ink-muted">{{ $item->chart ? __('On :chart', ['chart' => $item->chart->name]) : __('Taken off this chart') }}</span>
                                </span>
                                @if (! $readOnly && \Illuminate\Support\Facades\Gate::allows('fees.setup:edit'))
                                    <x-button variant="ghost" size="sm" wire:click="addToChart({{ $item->id }})" dusk="head-add-to-chart-{{ $item->id }}">{{ __('Add to :chart', ['chart' => $existingChart]) }}</x-button>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <x-slot:footer>
                <div class="flex w-full flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap gap-3">
                        @unless ($locked)
                            <x-button wire:click="save" wire:loading.attr="disabled" wire:target="save" data-guide="head-save" dusk="head-save">
                                <span wire:loading.remove wire:target="save">{{ $headId ? __('Save') : __('Add fee head') }}</span>
                                <span wire:loading wire:target="save">{{ __('Saving…') }}</span>
                            </x-button>
                        @endunless
                        <x-button variant="ghost" x-on:click="shut()" dusk="head-cancel">{{ $locked ? __('Close') : __('Cancel') }}</x-button>
                    </div>
                    @if ($headId && $canDelete && ! $readOnly)
                        <x-button variant="ghost-danger" wire:click="askRemove" data-guide="head-remove" dusk="head-remove">{{ __('Remove') }}</x-button>
                    @endif
                </div>
            </x-slot:footer>
        </x-drawer>

        @if ($confirmingRemove && $head)
            <x-confirm
                :title="__('Remove :head?', ['head' => $head->name])"
                :body="$billed
                    ? __(':head comes off the chart and out of every fee group. Students have been billed for it, so it is kept for their receipts and bills, which stand as they are.', ['head' => $head->name])
                    : __(':head comes off the chart and out of every fee group, with its amounts. Nobody has been billed for it.', ['head' => $head->name])"
                :confirm="__('Remove')"
                action="remove"
                cancel="cancelRemove"
            />
        @endif
    @endif
</div>
