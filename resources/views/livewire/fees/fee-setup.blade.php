{{--
 | Fee setup (M08-22), designed in docs/design/fees-module.md 3.1.
 |
 | Five steps, and nothing is charged until the last one. The stepper is the
 | same component the admission form uses, so a school that has admitted a
 | student already knows how this screen works.
 |
 | Every table here scrolls sideways inside its own wrapper rather than pushing
 | the page - the amount grid genuinely is a matrix, and ADR-018 allows that
 | deliberately, with the identity column pinned.
--}}
<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Fee setup')"
        :subtitle="__('What the school charges for, when it falls due, and how much for whom. Nothing is charged until you publish.')"
    >
        <x-slot:actions>
            {{-- Always here, not only on a first visit: somebody who dismissed
                 the walk-through six months ago still needs it in September. --}}
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">
                {{ __('Show me how') }}
            </x-button>

            @if ($alreadyLive)
                <span class="t-overline border border-line-soft bg-surface-tint px-3 py-2 text-copper-text">
                    {{ __('Fees already published for this session') }}
                </span>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($errors->any())
        <div class="border-l-[3px] border-l-error bg-error-fill px-6 py-4" role="alert">
            <p class="t-overline text-error">
                {{ trans_choice('{1}1 thing needs attention|[2,*]:count things need attention', $errors->count(), ['count' => $errors->count()]) }}
            </p>
            <ul class="mt-2 flex flex-col gap-1 text-body text-error">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <x-guide :id="'fee-setup-'.$step" :steps="$guide" />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[17.5rem_minmax(0,1fr)] lg:gap-x-(--gutter)">

        <x-form.steps :steps="$steps" :current="$step" :passed="$passed" />

        <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
            <div class="flex flex-col">
                <div class="flex flex-col gap-10 pb-10">

                    {{-- ------------------------------------------------ 1. heads --}}
                    @if ($step === 1)
                        <x-fieldset
                            :title="__('What does the school charge for?')"
                            :note="__('Most schools need two or three. A head charged once a year falls on one instalment — an admission fee. Everything else spreads across the year. An admission fee is for new admissions only; a child who has been here since Nursery does not pay it again.')"
                            :columns="1"
                        >
                            @if ($heads->isEmpty())
                                <div class="flex flex-col items-start gap-4 border border-dashed border-line px-6 py-8">
                                    <p class="text-body text-ink-muted">{{ __('Nothing here yet. Start from the usual three and change them, or add your own below.') }}</p>
                                    <x-button wire:click="suggestHeads" variant="secondary" size="sm">
                                        {{ __('Add the usual fee heads') }}
                                    </x-button>
                                </div>
                            @else
                                {{-- A list of records, so it follows the project's
                                     rule: cards below 768, the head pinned above it. --}}
                                <div class="overflow-x-auto md:-mx-6 md:-mb-6" data-guide="heads">
                                    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
                                        <thead>
                                            <tr class="border-b border-line">
                                                <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Head') }}</th>
                                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Kind') }}</th>
                                                <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Charged') }}</th>
                                                <th class="px-4 py-3 t-overline text-left text-ink-muted" data-guide="heads-who">{{ __('Who pays it') }}</th>
                                                <th class="px-6 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($heads as $head)
                                                <tr class="border-b border-line-soft" wire:key="head-{{ $head->id }}">
                                                    <td data-cell="identity" class="px-6 py-3">
                                                        <span class="font-medium text-ink">{{ $head->name }}</span>
                                                        <span class="t-num ml-2 text-sm text-ink-muted">{{ $head->code }}</span>
                                                    </td>
                                                    <td data-label="{{ __('Kind') }}" class="px-4 py-3 text-ink-soft">{{ $kinds[$head->kind_code] ?? $head->kind_code }}</td>
                                                    <td data-label="{{ __('Charged') }}" class="px-4 py-3 text-ink-soft">
                                                        {{ $head->charge_once ? __('Once a year') : __('Across the year') }}
                                                    </td>
                                                    <td data-label="{{ __('Who pays it') }}" class="px-4 py-3">
                                                        <div class="max-w-[16rem]">
                                                            <x-form.select
                                                                name="head-applies-{{ $head->id }}"
                                                                :label="__('Who pays :head', ['head' => $head->name])"
                                                                hide-label
                                                                :options="$whoPays"
                                                                :selected="$head->applies_to_code"
                                                                :placeholder="__('Every student')"
                                                                wire:change="setHeadAppliesTo({{ $head->id }}, $event.target.value)"
                                                            />
                                                        </div>
                                                    </td>
                                                    <td data-cell="actions" class="px-6 py-3 text-right">
                                                        <x-button wire:click="removeHead({{ $head->id }})" variant="ghost" size="sm">{{ __('Remove') }}</x-button>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </x-fieldset>

                        <x-fieldset :title="__('Add a fee head')" :columns="2" data-guide="add-head">
                            <x-form.field name="newHead.name" :label="__('Name')" wire:model="newHead.name" required />
                            <x-form.field name="newHead.code" :label="__('Short code')" wire:model="newHead.code" :helper="__('How reports name it — TUITION, BUS.')" required />
                            <x-form.select name="newHead.kind_code" :label="__('Kind')" :options="$kinds" wire:model="newHead.kind_code" required />
                            <x-form.select
                                name="newHead.applies_to_code"
                                :label="__('Who pays it')"
                                :options="$whoPays"
                                :placeholder="__('Decide from the kind')"
                                :helper="__('Left blank, an admission fee is for new admissions and everything else for every student.')"
                                wire:model="newHead.applies_to_code"
                            />
                            <div class="flex flex-col justify-end gap-3 pb-1 sm:col-span-2">
                                <x-form.checkbox name="newHead.charge_once" :label="__('Charged once a year, not spread across the instalments')" wire:model="newHead.charge_once" />
                                <x-form.checkbox name="newHead.is_refundable" :label="__('Refundable — a deposit, not a fee')" wire:model="newHead.is_refundable" />
                            </div>
                            <div class="sm:col-span-2">
                                <x-button wire:click="addHead" variant="secondary" size="sm">{{ __('Add head') }}</x-button>
                            </div>
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------- 2. instalments --}}
                    @if ($step === 2)
                        @if ($planBilled)
                            <div class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-4">
                                <p class="text-body text-ink-soft">
                                    {{ __('Students have already been billed on these instalments. A date can still be moved; an instalment cannot be added or taken away, and the cycle stays as it is.') }}
                                </p>
                            </div>
                        @endif

                        <x-fieldset
                            :title="__('How is the year split?')"
                            :note="__('Pick how often, and when the first fee falls due. The other dates follow on their own — change any of them below.')"
                            :columns="2"
                        >
                            @if ($planBilled)
                                <div class="flex flex-col gap-1">
                                    <p class="t-overline text-ink-muted">{{ __('Cycle') }}</p>
                                    <p class="text-body text-ink">{{ $cycles[$plan['cycle']] ?? $plan['cycle'] }}</p>
                                </div>
                            @else
                                <div data-guide="cycle">
                                    <x-form.select name="plan.cycle" :label="__('Cycle')" :options="$cycles" wire:model.live="plan.cycle" dusk="cycle" required />
                                </div>
                                <x-form.date name="plan.first_due_on" :label="__('First fee due on')" :value="$plan['first_due_on']" wire:model.live="plan.first_due_on" required />

                                @if ($plan['cycle'] === \App\Models\FeePlan::CUSTOM)
                                    <x-form.field
                                        name="plan.instalment_count" type="number" :label="__('How many instalments')"
                                        wire:model.live.debounce.500ms="plan.instalment_count" required
                                    />
                                @endif
                            @endif
                        </x-fieldset>

                        <x-fieldset
                            :title="__('The dates')"
                            :note="$planBilled
                                ? trans_choice('{1}One instalment.|[2,*]:count instalments.', count($instalments), ['count' => count($instalments)])
                                : trans_choice('{1}One instalment.|[2,*]:count instalments. Take one out for a month the school charges nothing — June, usually. The year’s fee then splits one fewer way.', count($instalments), ['count' => count($instalments)])"
                            :columns="1"
                        >
                            <div class="flex flex-col gap-4" data-guide="dates">
                                @foreach ($instalments as $seq => $instalment)
                                    <div
                                        class="grid grid-cols-[2rem_minmax(0,1fr)] items-end gap-x-4 gap-y-3 border-b border-line-soft pb-4 sm:grid-cols-[2rem_minmax(0,1fr)_minmax(0,1fr)_auto]"
                                        wire:key="inst-{{ $seq }}-{{ $instalment['due_date'] }}"
                                    >
                                        <p class="t-num row-span-2 self-center text-lead text-ink-muted sm:row-span-1 sm:self-end sm:pb-2">{{ $seq }}</p>
                                        <x-form.field name="instalments.{{ $seq }}.name" :label="__('Name')" wire:model="instalments.{{ $seq }}.name" />
                                        <x-form.date name="instalments.{{ $seq }}.due_date" :label="__('Due on')" :value="$instalment['due_date']" wire:model="instalments.{{ $seq }}.due_date" />
                                        @if (! $planBilled && count($instalments) > 1)
                                            <div class="col-start-2 pb-1 sm:col-start-auto">
                                                <x-button wire:click="removeInstalment({{ $seq }})" variant="ghost" size="sm">{{ __('Take out') }}</x-button>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach

                                @unless ($planBilled)
                                    <div class="flex flex-wrap gap-3">
                                        <x-button wire:click="addInstalment" variant="secondary" size="sm">{{ __('Add an instalment') }}</x-button>
                                        <x-button wire:click="layOutInstalments" variant="ghost" size="sm">{{ __('Start the dates over') }}</x-button>
                                    </div>
                                @endunless
                            </div>
                        </x-fieldset>

                        <x-fieldset :title="__('Late fee')" :columns="1" data-guide="grace">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 text-body text-ink">
                                <span>{{ __('A late fee may start') }}</span>
                                <input
                                    type="number" min="0" max="180"
                                    wire:model.blur="plan.grace_days"
                                    class="u-input w-20 text-right"
                                    aria-label="{{ __('Grace days') }}"
                                />
                                <span>{{ __('days after each due date.') }}</span>
                            </div>
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------ 3. groups --}}
                    @if ($step === 3)
                        <x-fieldset
                            :title="__('Who pays what?')"
                            :note="__('Every class starts in one group. Where the fee changes, split it — press ✂ between two classes. Most schools end up with three or four groups.')"
                            :columns="1"
                        >
                            <div class="flex flex-col gap-4" data-guide="ladder">
                                @foreach ($ladder as $position => $band)
                                    @php($index = $band['index'])
                                    <div class="flex flex-col gap-4 border border-line-soft bg-surface-alt px-5 py-5" wire:key="band-{{ $index }}-{{ implode('.', $groups[$index]['class_ids']) }}" dusk="band-{{ $position }}">
                                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
                                            <x-form.field
                                                name="groups.{{ $index }}.name"
                                                :label="__('Group name')"
                                                wire:model.blur="groups.{{ $index }}.name"
                                                placeholder="{{ __('Junior school') }}"
                                                required
                                            />
                                            @if ($position > 0)
                                                <div class="pb-1">
                                                    <x-button wire:click="mergeUp({{ $index }})" variant="ghost" size="sm">{{ __('Join the group above') }}</x-button>
                                                </div>
                                            @endif
                                        </div>

                                        <div class="flex flex-wrap items-center gap-y-2">
                                            @foreach ($band['classes'] as $class)
                                                <span class="whitespace-nowrap border border-line bg-surface-raised px-3 py-1.5 text-body text-ink" wire:key="b{{ $index }}-c{{ $class->id }}">{{ $class->name }}</span>
                                                @unless ($loop->last)
                                                    <button
                                                        type="button"
                                                        wire:click="splitGroup({{ $index }}, {{ $class->id }})"
                                                        class="mx-0.5 min-h-9 min-w-9 px-2 text-lead text-ink-muted transition-colors hover:text-copper-text focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                                                        title="{{ __('Start a new group after :class', ['class' => $class->name]) }}"
                                                        aria-label="{{ __('Start a new group after :class', ['class' => $class->name]) }}"
                                                        dusk="split-{{ $class->id }}"
                                                        @if ($loop->first && $position === 0) data-guide="split" @endif
                                                    ><span aria-hidden="true">✂</span></button>
                                                @endunless
                                            @endforeach
                                        </div>

                                        @if (($elsewhere[$index] ?? []) !== [])
                                            <div class="max-w-[22rem]" @if ($position === 0) data-guide="add-class" @endif>
                                                <x-form.select
                                                    name="add-class-{{ $index }}"
                                                    :label="__('Add a class')"
                                                    :options="$elsewhere[$index]"
                                                    :placeholder="__('Pick a class…')"
                                                    keyed
                                                    wire:change="addClassTo({{ $index }}, $event.target.value)"
                                                    dusk="add-class-{{ $position }}"
                                                />
                                            </div>
                                        @endif
                                    </div>
                                @endforeach

                                @if ($unclaimed->isNotEmpty())
                                    <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3">
                                        <p class="text-body text-ink-soft">
                                            {{ __('No group covers :classes. A class nobody covers is a class nobody bills.', ['classes' => $unclaimed->pluck('name')->implode(', ')]) }}
                                        </p>
                                        <x-button wire:click="claimUnclaimed" variant="secondary" size="sm">{{ __('Put them in a group') }}</x-button>
                                    </div>
                                @endif
                            </div>
                        </x-fieldset>

                        <x-fieldset
                            data-guide="exceptions"
                            :title="__('Students who pay differently')"
                            :note="__('An exception prices some students of a class apart from the rest — EWS or RTE students, or a stream in Class XI–XII. For those students it takes the place of their class’s group.')"
                            :columns="1"
                        >
                            <div class="flex flex-col gap-6">
                                @foreach ($exceptions as $index)
                                    @php($group = $groups[$index])
                                    <div class="flex flex-col gap-4 border border-line-soft bg-surface-alt px-5 py-5" wire:key="exception-{{ $index }}">
                                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-[minmax(0,1fr)_minmax(0,12rem)_minmax(0,12rem)_auto] xl:items-end">
                                            <x-form.field name="groups.{{ $index }}.name" :label="__('Name')" wire:model.blur="groups.{{ $index }}.name" placeholder="{{ __('Junior school · EWS') }}" required />
                                            <x-form.select
                                                name="groups.{{ $index }}.category_code"
                                                :label="__('Category')"
                                                :options="$categories"
                                                :placeholder="__('Any category')"
                                                wire:model.live="groups.{{ $index }}.category_code"
                                            />
                                            <x-form.select
                                                name="groups.{{ $index }}.stream_code"
                                                :label="__('Stream')"
                                                :options="$streams"
                                                :placeholder="__('Any stream')"
                                                wire:model.live="groups.{{ $index }}.stream_code"
                                            />
                                            <div class="pb-1">
                                                <x-button wire:click="removeGroup({{ $index }})" variant="ghost" size="sm">{{ __('Remove') }}</x-button>
                                            </div>
                                        </div>

                                        <div class="flex flex-col gap-2">
                                            <p class="t-overline text-ink-muted">{{ __('In these classes') }}</p>
                                            <div class="flex flex-wrap gap-x-6 gap-y-2">
                                                @foreach ($classes as $class)
                                                    <label class="flex items-center gap-2 text-body text-ink" wire:key="x{{ $index }}-c{{ $class->id }}">
                                                        <input
                                                            type="checkbox"
                                                            value="{{ $class->id }}"
                                                            wire:model.live="groups.{{ $index }}.class_ids"
                                                            class="h-4 w-4 accent-copper"
                                                        />
                                                        {{ $class->name }}
                                                    </label>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                @endforeach

                                <div>
                                    <x-button wire:click="addException" variant="secondary" size="sm" dusk="add-exception">{{ __('Add an exception') }}</x-button>
                                </div>

                                @if ($addons->isNotEmpty())
                                    <p class="border-l-[3px] border-l-line bg-surface-tint px-4 py-3 text-body text-ink-soft">
                                        {{ __(':names is not grouped here. It is given to a student one at a time, not charged by class — so it is not missing.', ['names' => $addons->implode(', ')]) }}
                                    </p>
                                @endif
                            </div>
                        </x-fieldset>
                    @endif

                    {{-- ----------------------------------------------- 4. amounts --}}
                    @if ($step === 4)
                        <x-fieldset
                            :title="__('How much does each group pay?')"
                            :note="$amountBasis === \App\Livewire\Fees\FeeSetup::PER_YEAR
                                ? __('Type a year’s fee. It splits across the instalments — the odd paisa rides on the first one.')
                                : __('Type what one instalment costs — :per. A head charged once a year is its whole amount either way.', ['per' => $perLabel])"
                            :columns="1"
                        >
                            @if ($groups === [] || $heads->isEmpty())
                                <p class="text-body text-ink-muted">{{ __('Add at least one fee head and one group first.') }}</p>
                            @else
                                @if (count($instalments) > 1)
                                    <div class="flex flex-wrap items-center gap-3" role="group" aria-label="{{ __('Type amounts') }}" data-guide="basis">
                                        <span class="text-body text-ink-soft">{{ __('Type amounts') }}</span>
                                        <x-button
                                            wire:click="setBasis('{{ \App\Livewire\Fees\FeeSetup::PER_YEAR }}')"
                                            variant="ghost" size="sm"
                                            :active="$amountBasis === \App\Livewire\Fees\FeeSetup::PER_YEAR"
                                        >{{ __('For the year') }}</x-button>
                                        <x-button
                                            wire:click="setBasis('{{ \App\Livewire\Fees\FeeSetup::PER_INSTALMENT }}')"
                                            variant="ghost" size="sm"
                                            :active="$amountBasis === \App\Livewire\Fees\FeeSetup::PER_INSTALMENT"
                                            dusk="per-instalment"
                                        >{{ __('For :per', ['per' => $perLabel]) }}</x-button>
                                    </div>
                                @endif

                                {{-- A genuine matrix: it scrolls sideways with the
                                     group name pinned, rather than squeezing a
                                     column per head into 360px (ADR-018). --}}
                                <div class="-mx-2 overflow-x-auto px-2" data-guide="grid">
                                    <table class="w-full min-w-[40rem] border-collapse text-body">
                                        <thead>
                                            <tr class="border-b border-line">
                                                <th class="px-6 py-3 t-overline sticky left-0 z-10 bg-surface-raised text-left text-ink-muted">{{ __('Group') }}</th>
                                                @foreach ($heads as $head)
                                                    <th class="px-4 py-3 t-overline text-right text-ink-muted" wire:key="col-{{ $head->id }}">
                                                        {{ $head->name }}
                                                        <span class="block font-normal normal-case tracking-normal text-ink-muted">
                                                            @if ($head->charge_once)
                                                                {{ __('once') }}
                                                            @elseif ($amountBasis === \App\Livewire\Fees\FeeSetup::PER_INSTALMENT)
                                                                {{ $perLabel }}
                                                            @else
                                                                {{ __('a year') }}
                                                            @endif
                                                            @if ($head->applies_to === \App\Models\FeeHead::FOR_NEW_ADMISSIONS)
                                                                · {{ __('new only') }}
                                                            @elseif ($head->applies_to === \App\Models\FeeHead::FOR_CONTINUING)
                                                                · {{ __('continuing only') }}
                                                            @endif
                                                        </span>
                                                    </th>
                                                @endforeach
                                                <th class="px-6 py-3 t-overline text-right text-ink-muted">{{ __('Year') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($groups as $index => $group)
                                                <tr class="border-b border-line-soft" wire:key="amt-{{ $index }}">
                                                    <th scope="row" class="px-6 py-3 sticky left-0 z-10 bg-surface-raised text-left font-medium text-ink">
                                                        {{ $group['name'] ?: __('Untitled group') }}
                                                        @if ($preview['rows'][$index]['category'] ?? null)
                                                            <span class="t-overline block text-copper-text">{{ $preview['rows'][$index]['category'] }}</span>
                                                        @endif
                                                        @if ($preview['rows'][$index]['stream'] ?? null)
                                                            <span class="t-overline block text-copper-text">{{ $preview['rows'][$index]['stream'] }}</span>
                                                        @endif
                                                    </th>
                                                    @foreach ($heads as $head)
                                                        <td class="px-4 py-3" wire:key="amt-{{ $index }}-{{ $head->id }}">
                                                            <input
                                                                type="number" step="0.01" min="0"
                                                                wire:model.live.debounce.400ms="groups.{{ $index }}.amounts.{{ $head->id }}"
                                                                class="u-input w-28 text-right"
                                                                aria-label="{{ $head->name }} — {{ $group['name'] ?: __('Untitled group') }}"
                                                            />
                                                        </td>
                                                    @endforeach
                                                    <td class="px-6 py-3 t-num text-right text-ink">
                                                        {{ number_format($preview['rows'][$index]['perYear'] ?? 0, 2) }}
                                                        @if (($preview['rows'][$index]['perYearNew'] ?? 0) != ($preview['rows'][$index]['perYear'] ?? 0))
                                                            <span class="block text-sm text-ink-muted">{{ __('new: :amount', ['amount' => number_format($preview['rows'][$index]['perYearNew'], 2)]) }}</span>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                        <tfoot>
                                            <tr>
                                                <td class="px-6 py-3 sticky left-0 z-10 bg-surface-raised"></td>
                                                @foreach ($heads as $head)
                                                    <td class="px-4 py-3 text-right" wire:key="fill-{{ $head->id }}" @if ($loop->first) data-guide="fill-down" @endif>
                                                        <x-button
                                                            wire:click="fillDown({{ $head->id }}, '{{ $groups[0]['amounts'][$head->id] ?? '' }}')"
                                                            variant="ghost" size="sm"
                                                        >{{ __('Same for all') }}</x-button>
                                                    </td>
                                                @endforeach
                                                <td class="px-6 py-3"></td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            @endif
                        </x-fieldset>
                    @endif

                    {{-- ------------------------------------------------ 5. review --}}
                    @if ($step === 5)
                        <x-fieldset :title="__('What this will do')" :columns="1">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3" data-guide="totals">
                                <x-stat
                                    :label="__('Students billed')"
                                    :value="number_format($preview['students'])"
                                    :meta="$preview['newAdmissions'] > 0 ? trans_choice('{1}1 of them a new admission|[2,*]:count of them new admissions', $preview['newAdmissions'], ['count' => $preview['newAdmissions']]) : null"
                                />
                                <x-stat :label="__('For the year')" :value="'₹ ' . number_format($preview['annual'], 2)" />
                                <x-stat
                                    :label="__('First instalment')"
                                    :value="'₹ ' . number_format($preview['first'], 2)"
                                    :meta="$preview['firstDue'] ? __('due :date', ['date' => \Illuminate\Support\Carbon::parse($preview['firstDue'])->format('d M Y')]) : null"
                                />
                            </div>

                            <div class="-mx-2 mt-2 overflow-x-auto px-2">
                                <table class="w-full min-w-[36rem] border-collapse text-body">
                                    <thead>
                                        <tr class="border-b border-line">
                                            <th class="px-6 py-3 t-overline text-left text-ink-muted">{{ __('Group') }}</th>
                                            <th class="px-4 py-3 t-overline text-left text-ink-muted">{{ __('Classes') }}</th>
                                            <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Students') }}</th>
                                            <th class="px-4 py-3 t-overline text-right text-ink-muted">{{ __('Per student, year') }}</th>
                                            <th class="px-6 py-3 t-overline text-right text-ink-muted">{{ __('First instalment') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($preview['rows'] as $row)
                                            <tr class="border-b border-line-soft" wire:key="rev-{{ $loop->index }}">
                                                <td class="px-6 py-3 font-medium text-ink">
                                                    {{ $row['name'] }}
                                                    @if ($row['category'])
                                                        <span class="t-overline ml-2 text-copper-text">{{ $row['category'] }}</span>
                                                    @endif
                                                    @if ($row['stream'])
                                                        <span class="t-overline ml-2 text-copper-text">{{ $row['stream'] }}</span>
                                                    @endif
                                                </td>
                                                <td class="px-4 py-3 text-ink-soft">{{ $row['classes'] ?: '—' }}</td>
                                                <td class="px-4 py-3 t-num text-right text-ink">{{ number_format($row['students']) }}</td>
                                                <td class="px-4 py-3 t-num text-right text-ink">
                                                    {{ number_format($row['perYear'], 2) }}
                                                    @if ($row['perYearNew'] != $row['perYear'])
                                                        <span class="block text-sm text-ink-muted">{{ __('new admission: :amount', ['amount' => number_format($row['perYearNew'], 2)]) }}</span>
                                                    @endif
                                                </td>
                                                <td class="px-6 py-3 t-num text-right text-ink">{{ number_format($row['perFirst'], 2) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            <p class="text-sm text-ink-muted">
                                {{ __('A child admitted part-way through the year is billed from the instalment they join in, so the year’s total above is the most this can come to.') }}
                            </p>
                        </x-fieldset>

                        <x-fieldset data-guide="effective" :title="__('From when')" :note="__('The date this price list takes effect. Raising fees later is a new version from a later date — this one is never edited afterwards.')" :columns="2">
                            <x-form.date name="effectiveFrom" :label="__('Effective from')" :value="$effectiveFrom" wire:model="effectiveFrom" required />
                        </x-fieldset>

                        <div class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-4">
                            <p class="text-body text-ink-soft">
                                {{ __('Publishing writes the price list and lets students be billed on it. Until you press it, nothing here has charged anybody.') }}
                            </p>
                            @if ($alreadyLive)
                                <p class="mt-2 text-body text-ink-soft">
                                    {{ __('These amounts are what the school charges today. Publishing them adds a new version from the date above — the one parents already hold receipts against is left exactly as it is.') }}
                                </p>
                            @endif
                        </div>
                    @endif
                </div>

                {{-- ------------------------------------------------ the bar --}}
                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line-soft pt-6">
                    <x-button wire:click="back" variant="ghost" size="sm" dusk="back" :disabled="$step === 1">{{ __('Back') }}</x-button>

                    @if ($step === count($steps))
                        <x-button wire:click="publish" dusk="publish" data-guide="publish" wire:loading.attr="disabled" wire:target="publish">
                            <span wire:loading.remove wire:target="publish">{{ __('Publish fees') }}</span>
                            <span wire:loading wire:target="publish">{{ __('Publishing…') }}</span>
                        </x-button>
                    @else
                        <x-button wire:click="next" dusk="continue" data-guide="continue">{{ __('Continue') }}</x-button>
                    @endif
                </div>
            </div>
        </x-card>
    </div>
</div>
