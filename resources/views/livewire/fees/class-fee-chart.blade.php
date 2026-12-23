{{--
 | Class fee chart - the first screen of Fee setup (owner, 2026-10-13).
 |
 | The school's paper fee chart on screen: a row per class put on the chart,
 | a column per instalment of every fee head under the head's name, then what
 | an existing and a new student pay in the year. The cells are typed into
 | like a spreadsheet; the grid lives in the browser (resources/js/fee-chart.js)
 | and is drawn there from `rows` and `columns`, so a long chart is not sent
 | as HTML on every request (R-9). It is wire:ignore'd; the wire:key changes
 | when the chart's shape does (a head, an instalment or a class added, a head
 | renamed), which draws it afresh - and fee-chart.js carries what was typed
 | across.
 |
 | Above it, the shortcuts: + Fee head and + Instalment open their drawers by
 | event; Add class is a dropdown of tick boxes and a button. A head's name on
 | the chart opens its drawer; a row's × takes the class off.
 |
 | Each row has a tick box before the class (with Add, in an open session):
 | the classes ticked are the ones "Give fees to N classes" gives to. The
 | ticks live in the browser; the heading box ticks or unticks every row.
 |
 | It is a matrix (ADR-018): it never stacks into cards, it scrolls inside its
 | own box at every width with the class pinned on the left.
 |
 | It shows one fee chart (`$feeChart`): with several, FeeSetup draws the
 | switcher above and mounts this afresh per chart. "+ Fee head" and a head's
 | name tell the head drawer which chart they came from.
 |
 | A class may sit on two charts (owner, 2026-11-01): Add class offers the
 | classes on other charts as "<Class> (also on <chart>)", and the × of a class
 | here as an extra chart takes it off this chart only - its confirm names the
 | other chart (`$alsoOn`). The row itself says nothing more (owner,
 | 2026-11-01: "also on all class wala text hatao confusing hai").
--}}
@php
    use App\Models\FeeHead;
    use App\Support\Fees\Money;

    $readOnly = $closed || ! $canSave;
    // Everything the wire:ignore'd grid draws in its header: a change to any of
    // it - "Who pays" on the head drawer too (owner, 2026-11-18) - draws it afresh.
    $shape = md5(json_encode([$columns, array_column($rows, 'class_id')]));
    $canChangeHeads = ! $closed && ($canSave || $canDelete);
    $canDates = ! $closed && ($canSave || $canAdd);
    // With fees typed and no class yet, the class picker is the page's one job.
    $pickerInCard = $columns !== [] && $rows === [];
    // With no fee head at all, the quick start is the one job: classes come next.
    $showPicker = ! $closed && $canAdd && $addable !== [] && $hasHeads;
    // Ticking classes to give their fees to: the same people who may give them.
    $pickable = ! $closed && $canAdd;
@endphp
<div class="flex flex-col gap-6" data-fee-chart-root>
    @if ($session === null)
        {{-- ================================================== no session --}}
        <x-card tone="raised" accent="copper" :lift="false">
            <div class="flex flex-col items-start gap-2 px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No session') }}</p>
                <p class="text-body leading-6 text-ink-soft">{{ __('There is no current session yet. Start one on Sessions first.') }}</p>
            </div>
        </x-card>
    @else
        {{-- ===================================================== toolbar --}}
        @unless ($closed)
            <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between" data-print-hide data-chart-toolbar>
                <div class="flex flex-wrap items-center gap-3">
                    @if ($canAdd)
                        <x-button size="sm" variant="copper" wire:click="$dispatch('open-fee-head', { chart: {{ $feeChart->id }} })" data-guide="add-head" dusk="add-fee-head">
                            {{ __('+ Fee head') }}
                        </x-button>
                    @endif
                    @if ($canDates && $hasHeads)
                        <x-button size="sm" variant="copper" wire:click="$dispatch('open-instalments')" data-guide="add-instalment" dusk="add-instalment">
                            {{ __('+ Instalment') }}
                        </x-button>
                    @endif
                </div>

                @if ($showPicker && ! $pickerInCard)
                    <div class="flex w-full flex-col gap-3 sm:flex-row sm:items-end lg:w-auto" data-guide="add-class" wire:key="add-class-{{ md5(json_encode(array_keys($addable))) }}">
                        <div class="sm:w-72">
                            <x-form.multi-pick name="adding" :label="__('Add class')" :options="$addable" :placeholder="__('Choose classes')" :all-label="__('Tick every class')" wire:model="adding" dusk="add-class-pick" />
                        </div>
                        <x-button size="sm" wire:click="addClasses" wire:loading.attr="disabled" wire:target="addClasses" dusk="add-class">
                            <span wire:loading.remove wire:target="addClasses">{{ __('Add') }}</span>
                            <span wire:loading wire:target="addClasses">{{ __('Adding…') }}</span>
                        </x-button>
                    </div>
                @endif
            </div>
        @endunless

        @if ($closed)
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft" data-print-hide data-chart-readonly>
                {{ __('The :session session is closed, so its fees cannot change. The chart is read only.', ['session' => $session->name]) }}
            </p>
        @elseif (! $canSave && ! $canAdd)
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-3 text-body text-ink-soft" data-print-hide data-chart-readonly>
                {{ __('You can look at the chart, but changing fees needs the Edit permission on Fee setup.') }}
            </p>
        @endif

        @if ($columns === [] && ! $hasHeads)
            {{-- ======================================= empty: nothing at all --}}
            <x-card tone="raised" accent="copper" :lift="false">
                <div class="flex flex-col gap-6 px-6 py-8 lg:flex-row lg:items-start lg:justify-between lg:gap-10" data-chart-state="empty">
                    @if ($canStart)
                        <div class="flex max-w-prose min-w-0 flex-col gap-3">
                            <p class="t-overline text-copper-text">{{ __('Start like most schools') }}</p>
                            <h2 class="t-title text-2xl">{{ __('Tuition fee in four quarters, admission fee once') }}</h2>
                            <p class="text-body leading-6 text-ink-soft">{{ __('One press sets up what most schools charge, and the chart appears ready to type in:') }}</p>
                            <ul class="flex flex-col gap-2 text-body leading-6 text-ink-soft">
                                <li class="border-l-[3px] border-l-copper pl-4">{{ __('Tuition Fee, for every student, in four quarters: April-June, July-Sept, Oct-Dec, Jan-Mar, due on the 10th of April, July, October and January.') }}</li>
                                <li class="border-l-[3px] border-l-line-strong pl-4">{{ __('Admission Fee, for new admissions only, once, due when the session starts.') }}</li>
                            </ul>
                            <p class="text-sm text-ink-muted">{{ __('You can rename them, change the dates or add more heads later, right here on the chart.') }}</p>
                        </div>
                        <div class="flex shrink-0 flex-col items-start gap-3">
                            @if ($canAdd && ! $closed)
                                <x-button wire:click="askQuickStart" dusk="quick-start">{{ __('Start like most schools') }}</x-button>
                                <button type="button" wire:click="$dispatch('open-fee-head', { chart: {{ $feeChart->id }} })" class="t-label text-sm text-copper-text underline-offset-4 hover:underline" dusk="set-up-yourself">
                                    {{ __('Or add a fee head yourself') }}
                                </button>
                            @elseif ($closed)
                                <p class="text-sm text-ink-muted">{{ __('This session is closed, so its fees cannot change.') }}</p>
                            @else
                                <p class="text-sm text-ink-muted">{{ __('Setting fees up needs the Add permission on Fee setup. Ask the admin.') }}</p>
                            @endif
                        </div>
                    @else
                        <div class="flex max-w-prose min-w-0 flex-col gap-3">
                            <p class="t-overline text-ink-muted">{{ __('Nothing to show yet') }}</p>
                            <p class="text-body leading-6 text-ink-soft">{{ __('No fee head is on the chart yet. Add one with + Fee head.') }}</p>
                        </div>
                    @endif
                </div>
            </x-card>
        @elseif ($columns === [])
            {{-- ======================== empty: heads, but none with dates --}}
            <x-card tone="raised" accent="copper" :lift="false">
                <div class="flex max-w-prose flex-col gap-3 px-6 py-8" data-chart-state="no-columns">
                    <p class="t-overline text-ink-muted">{{ __('Nothing to show yet') }}</p>
                    <p class="text-body leading-6 text-ink-soft">{{ __('No fee head is ready. Press + Instalment to give one its due dates. Heads for picked students only are listed under the chart.') }}</p>
                </div>
            </x-card>
        @elseif ($rows === [])
            {{-- ================================ empty: heads, no classes yet --}}
            <x-card tone="raised" accent="copper" :lift="false">
                <div class="flex flex-col gap-6 px-6 py-8" data-chart-state="no-classes">
                    <div class="flex max-w-prose flex-col gap-3">
                        <p class="t-overline text-copper-text">{{ __('Add your classes') }}</p>
                        <h2 class="t-title text-2xl">{{ __('Which classes go on the chart?') }}</h2>
                        <p class="text-body leading-6 text-ink-soft">{{ __('Tick the classes - P.Group, Nursery, Class I and so on - and press Add. Each gets a row to type its fees in.') }}</p>
                    </div>
                    @if ($showPicker)
                        <div class="flex w-full flex-col gap-3 sm:flex-row sm:items-end" data-guide="add-class" wire:key="add-class-card-{{ md5(json_encode(array_keys($addable))) }}">
                            <div class="sm:w-80">
                                <x-form.multi-pick name="adding" :label="__('Add class')" :options="$addable" :placeholder="__('Choose classes')" :all-label="__('Tick every class')" wire:model="adding" dusk="add-class-pick" />
                            </div>
                            <x-button wire:click="addClasses" wire:loading.attr="disabled" wire:target="addClasses" dusk="add-class">
                                <span wire:loading.remove wire:target="addClasses">{{ __('Add') }}</span>
                                <span wire:loading wire:target="addClasses">{{ __('Adding…') }}</span>
                            </x-button>
                        </div>
                    @elseif ($addable === [] && ! $closed)
                        <p class="text-body text-ink-muted">{{ __('There are no classes yet. Add them on Classes, then come back.') }}</p>
                    @elseif (! $closed)
                        <p class="text-sm text-ink-muted">{{ __('Adding classes needs the Add permission on Fee setup. Ask the admin.') }}</p>
                    @endif
                </div>
            </x-card>
        @endif

        @if ($columns === [] && $rows !== [])
            <p class="text-sm text-ink-muted" data-chart-classes>
                {{ __('Classes on the chart: :list. Their fees can be typed once a fee head has due dates.', ['list' => collect($rows)->pluck('class')->implode(', ')]) }}
            </p>
        @endif

        @if ($columns !== [] && $rows !== [])
            {{-- ======================================================== chart --}}
            <div
                wire:key="chart-{{ $shape }}"
                wire:ignore
                data-fee-chart
                data-guide="chart"
                x-data="feeChart({
                    columns: @js(array_map(fn ($c) => $c + ['label' => $c['instalment'] === null ? $c['head'] : $c['head'].' · '.$c['instalment']], $columns)),
                    rows: @js(array_map(fn ($r) => ['class_id' => $r['class_id'], 'class' => $r['class']], $rows)),
                    values: @js((object) collect($rows)->mapWithKeys(fn ($r) => [$r['class_id'] => (object) $r['values']])->all()),
                    readOnly: @js($readOnly),
                    removable: @js(! $closed && $canDelete),
                    pickable: @js($pickable),
                    giveUrl: @js(route('fees.setup.give')),
                    sessionId: @js((int) $session->id),
                    chartId: @js((int) $feeChart->id),
                    messages: @js([
                        'leaveOne' => __('Leave without saving? The fees you changed for 1 class are not saved.'),
                        'leaveMany' => __('Leave without saving? The fees you changed for :count classes are not saved.'),
                        'giveNone' => __('Assign fees to students'),
                        'giveOne' => __('Assign fees to students'),
                        'giveMany' => __('Assign fees to students'),
                        'tickFirst' => __('Tick the classes first'),
                        'saveFirst' => __('Save the fees first'),
                    ]),
                })"
                x-on:fee-chart-saved.window="saved($event.detail)"
                class="flex flex-col gap-6"
            >
                {{-- On paper only: the school's letterhead (its print header image when it has one) and the session. --}}
                <div data-print-only>
                    <x-print-header data-chart-school />
                    <p class="t-overline mt-1 text-copper-text">{{ __('Fees for session :session', ['session' => $session->name]) }}@if ($manyCharts) · {{ $feeChart->name }}@endif</p>
                </div>

                @unless ($readOnly)
                    <p class="text-sm text-ink-muted" data-print-hide>
                        {{ __('Type the fee in the first instalment; the others follow. Use 0 or leave empty if a class does not pay it. Enter moves down.') }}
                        @if ($canChangeHeads)
                            {{ __('Click a fee head\'s name to change it.') }}
                        @endif
                    </p>
                @endunless

                {{-- A matrix: it scrolls inside this box at every width, class pinned. --}}
                <div class="fc-scroll max-w-full overflow-x-auto border border-line">
                    <table class="u-fee-chart w-full border-collapse text-body">
                        <thead>
                            <tr>
                                <th rowspan="2" scope="col" @class(['fc-pin py-3 text-left align-bottom', 'pr-4 pl-1' => $pickable, 'px-4' => ! $pickable])>
                                    <span class="flex items-center gap-1">
                                        @if ($pickable)
                                            <label class="fc-tick" data-print-hide title="{{ __('Tick every class') }}">
                                                <input
                                                    type="checkbox"
                                                    class="h-4 w-4"
                                                    :checked="allPicked()"
                                                    x-effect="$el.indeterminate = somePicked()"
                                                    x-on:change="toggleAll()"
                                                    aria-label="{{ __('Tick every class') }}"
                                                    dusk="pick-all-classes"
                                                />
                                            </label>
                                        @endif
                                        <span class="t-overline">{{ __('Class') }}</span>
                                    </span>
                                </th>
                                @foreach ($heads as $head)
                                    <th
                                        @if ($head['single']) rowspan="2" @else colspan="{{ $head['span'] }}" @endif
                                        scope="colgroup"
                                        class="border-l px-3 py-2 text-center align-bottom"
                                        data-head="{{ $head['head_id'] }}"
                                    >
                                        <span class="flex items-center justify-center gap-2">
                                            @if ($canChangeHeads)
                                                <button
                                                    type="button"
                                                    x-on:click="$wire.dispatch('open-fee-head', { id: {{ $head['head_id'] }}, chart: {{ $feeChart->id }} })"
                                                    class="t-overline text-inherit underline decoration-dotted underline-offset-4 hover:text-copper-text hover:decoration-solid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                                                    title="{{ __('Change :head', ['head' => $head['head']]) }}"
                                                    dusk="head-{{ $head['head_id'] }}"
                                                >{{ $head['head'] }}</button>
                                            @else
                                                <span class="t-overline">{{ $head['head'] }}</span>
                                            @endif
                                            {{-- × takes the head off this chart only (owner, 2026-11-09);
                                                 its dates stay on + Instalment in the toolbar. --}}
                                            @if (! $closed && $canDelete)
                                                <button
                                                    type="button"
                                                    wire:click="askRemoveHead({{ $head['head_id'] }})"
                                                    class="t-label inline-flex h-6 w-6 shrink-0 items-center justify-center border border-line-strong text-sm hover:border-error hover:bg-error hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                                                    aria-label="{{ __('Take :head off this chart', ['head' => $head['head']]) }}"
                                                    title="{{ __('Take :head off this chart', ['head' => $head['head']]) }}"
                                                    data-print-hide
                                                    dusk="head-remove-{{ $head['head_id'] }}"
                                                >×</button>
                                            @endif
                                        </span>
                                        @if (! empty($head['who_pays']))
                                            {{-- The Who pays list's own name, by the head's id (Settings -> Lists). --}}
                                            <span class="block text-xs normal-case">{{ $head['who_pays'] }}</span>
                                        @endif
                                    </th>
                                @endforeach
                                <th rowspan="2" scope="col" class="border-l px-3 py-3 text-right align-bottom">
                                    <span class="t-overline block">{{ __('Existing student') }}</span>
                                    <span class="block text-xs normal-case">{{ __('a year') }}</span>
                                </th>
                                <th rowspan="2" scope="col" class="border-l px-4 py-3 text-right align-bottom">
                                    <span class="t-overline block">{{ __('New student') }}</span>
                                    <span class="block text-xs normal-case">{{ __('a year') }}</span>
                                </th>
                            </tr>
                            <tr>
                                @foreach ($columns as $column)
                                    @if ($column['instalment'] !== null)
                                        <th scope="col" @class(['px-3 py-2 text-right align-bottom', 'border-l' => $column['seq'] === 1])>
                                            <span class="t-overline whitespace-nowrap">{{ $column['instalment'] }}</span>
                                        </th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="(row, r) in rows" :key="row.class_id">
                                <tr class="border-b border-line-soft" :class="rowHasError(row.class_id) && 'fc-error'" :data-class="row.class">
                                    <th scope="row" @class(['fc-pin py-2 text-left font-medium text-ink', 'pr-4 pl-1' => $pickable, 'px-4' => ! $pickable]) :class="isPicked(row.class_id) && 'fc-picked'">
                                        <span class="flex items-center gap-1">
                                            @if ($pickable)
                                                <label class="fc-tick" data-print-hide>
                                                    <input
                                                        type="checkbox"
                                                        class="h-4 w-4"
                                                        :checked="isPicked(row.class_id)"
                                                        x-on:change="togglePick(row.class_id)"
                                                        :aria-label="@js(__('Tick :class')).replace(':class', row.class)"
                                                        :dusk="'pick-class-' + row.class_id"
                                                    />
                                                </label>
                                            @endif
                                            <span class="mr-auto block whitespace-nowrap" x-text="row.class"></span>
                                            <button
                                                type="button"
                                                x-show="removable"
                                                x-on:click="$wire.askRemoveClass(row.class_id)"
                                                class="t-label inline-flex h-7 w-7 shrink-0 items-center justify-center border border-transparent text-ink-muted hover:border-error hover:text-error focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-copper"
                                                :aria-label="@js(__('Take :class off the chart')).replace(':class', row.class)"
                                                :title="@js(__('Take :class off the chart')).replace(':class', row.class)"
                                                :dusk="'remove-class-' + row.class_id"
                                                data-print-hide
                                            >×</button>
                                        </span>
                                        <span @class(['block text-xs font-normal text-error', 'pl-10' => $pickable]) x-show="rowHasError(row.class_id)" x-cloak>{{ __('Fix the red boxes') }}</span>
                                        <span @class(['block text-xs font-normal text-copper-text', 'pl-10' => $pickable]) x-show="!rowHasError(row.class_id) && changed(row.class_id)" x-cloak data-print-hide>{{ __('Changed') }}</span>
                                    </th>
                                    <template x-for="(col, c) in columns" :key="col.key">
                                        <td class="fc-cell px-2 py-1.5 align-top" :class="col.seq === 1 || col.seq === null ? 'border-l border-line-soft' : ''">
                                            <input
                                                type="text" inputmode="decimal" autocomplete="off" maxlength="12" placeholder="0"
                                                class="u-input fc-box t-num"
                                                :data-cell="r + '-' + c"
                                                :data-key="col.key"
                                                x-model="cells[row.class_id][col.key]"
                                                :aria-label="row.class + ', ' + col.label"
                                                :aria-invalid="error(row.class_id, col) ? 'true' : 'false'"
                                                :title="error(row.class_id, col) || ''"
                                                :readonly="readOnly"
                                                x-on:focus="entered(row.class_id, col); $el.select()"
                                                x-on:input="typed(row.class_id, col)"
                                                x-on:keydown="move($event, r, c)"
                                            />
                                            <button type="button" :hidden="readOnly || !uneven(row.class_id, col)"
                                                x-on:click="sameForAll(row.class_id, col)"
                                                class="t-label mt-1 block text-xs whitespace-nowrap text-copper-text hover:text-copper" data-print-hide>
                                                {{ __('Same for all') }}
                                            </button>
                                        </td>
                                    </template>
                                    <td class="t-num border-l border-line-soft px-3 py-2 text-right whitespace-nowrap text-ink" x-text="money(total(row.class_id, false))" data-total="existing"></td>
                                    <td class="t-num border-l border-line-soft px-4 py-2 text-right font-medium whitespace-nowrap text-ink" x-text="money(total(row.class_id, true))" data-total="new"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                {{-- What to fix, in words - beside the red boxes, never colour alone. --}}
                <div x-show="problems.length" x-cloak class="flex flex-col gap-3 border-l-[3px] border-l-error bg-error-fill px-4 py-4" role="alert" data-chart-problems data-print-hide>
                    <p class="t-overline text-error">
                        <span x-text="problems.length === 1 ? @js(__('1 thing to fix')) : @js(__(':count things to fix')).replace(':count', problems.length)"></span>
                        · {{ __('nothing was saved') }}
                    </p>
                    <ul class="flex flex-col gap-3 text-body">
                        <template x-for="(p, i) in problems" :key="i">
                            <li class="flex flex-col gap-0.5">
                                <span class="text-error" x-text="p.message"></span>
                                <span class="text-sm text-ink-soft" x-text="p.fix"></span>
                            </li>
                        </template>
                    </ul>
                </div>

                {{-- Save, where it stands, and giving the fees out - all from the
                     left. Below lg the help button floats over the bottom right
                     corner, so the bar keeps that corner empty (pr-20 / pr-52). --}}
                @unless ($closed || (! $canSave && ! $canAdd))
                    <div class="sticky bottom-0 z-20 flex flex-wrap items-center gap-x-5 gap-y-3 border border-line bg-surface-raised py-3 pr-20 pl-4 sm:pr-52 sm:pl-5 lg:pr-5" style="padding-bottom: max(0.75rem, env(safe-area-inset-bottom));" data-print-hide>
                        <div class="flex flex-wrap items-center gap-x-5 gap-y-3">
                            @if ($canSave)
                                <div class="flex flex-wrap items-center gap-3">
                                    <x-button x-on:click="save()" x-bind:disabled="checking || changedCount() === 0" data-guide="save" dusk="chart-save">
                                        <span x-show="!checking">{{ __('Save fees') }}</span>
                                        <span x-show="checking" x-cloak>{{ __('Checking…') }}</span>
                                    </x-button>
                                    <x-button variant="ghost" x-show="changedCount() > 0" x-cloak x-on:click="undo()" dusk="chart-undo">{{ __('Undo changes') }}</x-button>
                                </div>
                                <p class="text-body text-ink-soft" aria-live="polite">
                                    <span x-show="changedCount() === 0">{{ __('No changes') }}</span>
                                    <span x-show="changedCount() === 1" x-cloak>{{ __('1 class changed') }}</span>
                                    <span x-show="changedCount() > 1" x-cloak><span class="t-num" x-text="changedCount()"></span> {{ __('classes changed') }}</span>
                                </p>
                            @endif
                        </div>
                        @if ($pickable)
                            {{-- Bills the saved amounts of the ticked classes,
                                 so it waits for a Save and for a tick. --}}
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span class="t-label text-sm text-ink-muted" x-show="giveHint() !== ''" x-text="giveHint()" aria-live="polite" data-give-hint></span>
                                <x-button
                                    variant="copper"
                                    x-on:click="give()"
                                    x-bind:disabled="changedCount() > 0 || picked.length === 0"
                                    x-bind:title="giveHint()"
                                    dusk="open-class-fees"
                                ><span x-text="giveLabel()">{{ __('Assign fees to students') }}</span></x-button>
                            </div>
                        @endif
                    </div>
                @endunless
            </div>
        @endif
    @endif

    {{-- ================================================== confirm: save --}}
    @if ($preview)
        @php
            $changedClasses = collect($preview['classes'])->filter(fn (array $c) => $c['changes'] > 0)->values();
        @endphp
        <x-confirm
            variant="primary"
            :title="__('Save these fees?')"
            :body="trim(
                trans_choice('{1}The fees of 1 class change.|[2,*]The fees of :count classes change.', max(1, $changedClasses->count()), ['count' => max(1, $changedClasses->count())]).' '
                .trans_choice('{0}|{1}1 fee group is made.|[2,*]:count fee groups are made.', $preview['creates'], ['count' => $preview['creates']]).' '
                .trans_choice('{0}|{1}1 fee group is changed.|[2,*]:count fee groups are changed.', $preview['updates'], ['count' => $preview['updates']]).' '
                .(($preview['spread']['changed'] ?? 0) > 0
                    ? trans_choice('{1}The bill of 1 student who already has these fees changes now.|[2,*]The bills of :count students who already have these fees change now.', $preview['spread']['changed'], ['count' => number_format($preview['spread']['changed'])]).' '
                    : '')
                .(($preview['spread']['kept'] ?? 0) > 0
                    ? trans_choice('{1}1 student who already paid that fee keeps their bill as it is.|[2,*]:count students who already paid that fee keep their bill as it is.', $preview['spread']['kept'], ['count' => number_format($preview['spread']['kept'])])
                    : '')
            )"
            :confirm="__('Save fees')"
            action="save"
            cancel="cancelSave"
        >
            @if ($changedClasses->isNotEmpty())
                <ul class="mt-4 flex max-h-56 flex-col divide-y divide-line-soft overflow-y-auto border-y border-line-soft text-body" data-confirm-classes>
                    @foreach ($changedClasses as $class)
                        <li class="flex items-baseline justify-between gap-4 py-2" wire:key="confirm-{{ $class['class_id'] }}">
                            <span class="min-w-0 text-ink">{{ $class['class'] }}</span>
                            <span class="t-num shrink-0 text-sm text-ink-soft">{{ Money::rupees($class['continuing'], false) }} · {{ Money::rupees($class['new'], false) }}</span>
                        </li>
                    @endforeach
                </ul>
                <p class="mt-2 text-xs text-ink-muted">{{ __('A year: existing student · new student') }}</p>
            @endif
        </x-confirm>
    @endif

    {{-- ============================================= confirm: quick start --}}
    @if ($confirmingStart)
        <x-confirm
            variant="primary"
            :title="__('Set up the usual fees?')"
            :body="__('This makes two instalment plans - Quarterly (4 dates) and One time - and two fee heads: Tuition Fee, paid quarterly by every student, and Admission Fee, paid once by new admissions. No student is charged yet.')"
            :confirm="__('Set them up')"
            action="quickStart"
            cancel="cancelQuickStart"
        />
    @endif

    {{-- ========================================= confirm: take a head off --}}
    @if ($removingHead)
        <x-confirm
            :title="__('Take :head off :chart?', ['head' => $removingHead['head'], 'chart' => $feeChart->name])"
            :body="__('Every class on :chart stops paying :head - its amounts here go to 0. It comes off the students who paid nothing on it; those who paid on it keep it. Other fee charts keep :head as they are.', ['head' => $removingHead['head'], 'chart' => $feeChart->name])"
            :confirm="__('Take it off')"
            action="removeHead"
            cancel="cancelRemoveHead"
        />
    @endif

    {{-- ======================================== confirm: take a class off --}}
    @if ($removing)
        @php
            $removingAlso = $alsoOn[$removing['class_id']] ?? null;
        @endphp
        <x-confirm
            :title="__('Take :class off the chart?', ['class' => $removing['class']])"
            :body="$removingAlso !== null
                ? __(':class is taken off this chart only. It stays on :chart, and its students on this chart go back to :chart. If any student of :class was given fees through this chart\'s fee group this session, it cannot be taken off.', ['class' => $removing['class'], 'chart' => $removingAlso])
                : __(':class\'s row and the fee amounts typed for it are removed. Students already billed keep their bill. If any student of :class was given fees through its fee group this session, it cannot be taken off.', ['class' => $removing['class']])"
            :confirm="__('Take it off')"
            action="removeClass"
            cancel="cancelRemoveClass"
        />
    @endif
</div>
