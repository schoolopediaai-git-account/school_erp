<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Teacher load')"
        :subtitle="__('Every teacher\'s week as assigned: periods against their limit, and what makes it up. Tap a teacher to set their limits and the periods they are never free.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" :href="route('timetable.setup')" wire:navigate data-guide="tl-setup">{{ __('Timetable setup') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Hidden: the balloons are teleported to <body>; this only keeps the
         wrapper out of the page's gap. --}}
    <div hidden><x-guide id="timetable-teachers" :steps="$guide" /></div>

    @php $tile = 'u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4'; @endphp
    {{-- Each figure opens the teachers it counts: the list below narrowed,
         the staff list for who is on the roll, the set-up for where periods
         are given out. --}}
    <section class="grid grid-cols-2 gap-3 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('Load in numbers') }}" data-guide="tl-stats">
        <x-stat :class="$tile" accent="copper" icon="staff" :label="__('Teachers')" :value="$totals['teachers']" :meta="__('Teaching staff on the roll')"
            :href="Gate::allows('staff.view') ? route('staff.index', ['teaching' => 'yes']) : null"
            :note="__('Teaching staff now working in the school.')" />
        <x-stat :class="$tile" accent="amber" icon="sessions" :label="__('Periods given')" :value="number_format($totals['periods'])" :progress="$totals['capacity'] ? (int) round($totals['periods'] / $totals['capacity'] * 100) : 0" :meta="__('of :n they can take', ['n' => number_format($totals['capacity'])])" :index="1"
            :href="Gate::allows('timetable.setup') ? route('timetable.setup') : null"
            :note="__('Periods a week given to teachers, against their total limit.')" />
        <x-stat :class="$tile" accent="stone" icon="load" :label="__('Over the limit')" :value="$totals['over']" :meta="$totals['over'] ? __('Take periods off them') : __('Nobody')" :status="$totals['over'] ? 'danger' : null"
            :href="route('timetable.teachers', ['show' => 'over'])"
            :click="$show === 'over' ? '$set(\'show\', \'all\')' : '$set(\'show\', \'over\')'" :picked="$show === 'over'"
            :note="__('Teachers given more periods a week than their limit.')" />
        <x-stat :class="$tile" accent="ink" icon="check" :label="__('No periods')" :value="$totals['idle']" :meta="$totals['idle'] ? __('Free to take a subject') : __('Everybody teaches')"
            :href="route('timetable.teachers', ['show' => 'idle'])"
            :click="$show === 'idle' ? '$set(\'show\', \'all\')' : '$set(\'show\', \'idle\')'" :picked="$show === 'idle'"
            :note="__('Teachers with no period given in the week.')" />
    </section>

    @php
        // Where a teacher stands, and what the search box matches - worked
        // out once, for each card and for the "nobody here" line below.
        $stateOf = fn (array $row) => match (true) {
            $row['over'] => 'over',
            $row['periods'] === 0 => 'idle',
            $row['periods'] >= $row['limits']['max_per_week'] - 2 => 'full',
            default => 'room',
        };
        $hayOf = fn (array $row) => mb_strtolower($row['staff']->fullName().' '.$row['staff']->canTeach->map->label()->implode(' ')
            .' '.collect($row['assignments'])->pluck('label')->implode(' '));
    @endphp
    <div
        class="flex flex-col gap-4"
        x-data="{
            q: '',
            // Deferred: a tap filters at once, and the URL catches up on the next request.
            show: $wire.entangle('show'),
            rows: @js($loads->map(fn ($row) => [$hayOf($row), $stateOf($row)])->values()),
            shows(hay, state) {
                return (this.show === 'all' || this.show === state || (this.show === 'room' && state !== 'over' && state !== 'full'))
                    && hay.includes(this.q.trim().toLowerCase());
            },
            get nobody() {
                return ! this.rows.some(([hay, state]) => this.shows(hay, state));
            },
        }"
    >
        <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:gap-3">
            <label class="flex w-full flex-col gap-1 sm:w-64" data-guide="tl-find">
                <span class="t-overline hidden text-ink-muted sm:block">{{ __('Find') }}</span>
                <input type="search" x-model="q" placeholder="{{ __('Find a teacher or subject') }}" aria-label="{{ __('Find a teacher or subject') }}" class="u-input" />
            </label>
            <div class="grid grid-cols-4 gap-1.5 sm:flex" role="group" aria-label="{{ __('Show') }}" data-guide="tl-show">
                @foreach (['all' => __('All'), 'over' => __('Over'), 'room' => __('Has room'), 'idle' => __('No periods')] as $key => $showLabel)
                    <button type="button" x-on:click="show = '{{ $key }}'" :aria-pressed="show === '{{ $key }}'"
                        :class="show === '{{ $key }}' ? 'border-copper bg-copper text-ink-invert' : 'border-line-strong text-ink hover:border-copper hover:bg-surface-tint'"
                        class="t-label h-10 border px-2 text-sm whitespace-nowrap transition-colors duration-200 sm:px-3">{{ $showLabel }}</button>
                @endforeach
            </div>
        </div>

        <ul class="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3" data-guide="tl-list">
            @foreach ($loads as $row)
                @php
                    $t = $row['staff'];
                    $max = $row['limits']['max_per_week'];
                    $pct = $max ? min(100, (int) round($row['periods'] / $max * 100)) : 0;
                    $state = $stateOf($row);
                    $hay = $hayOf($row);
                @endphp
                <li wire:key="t-{{ $t->id }}" x-show="shows(@js($hay), '{{ $state }}')">
                    <button
                        type="button"
                        wire:click="open({{ $t->id }})"
                        data-teacher="{{ $t->id }}"
                        @class([
                            'u-lift u-sheen u-sheen-light flex h-full w-full flex-col gap-3 border border-l-[3px] bg-surface-raised p-4 text-left',
                            'border-line border-l-error' => $state === 'over',
                            'border-line border-l-line-strong' => $state === 'idle',
                            'border-line border-l-copper' => in_array($state, ['room', 'full'], true),
                            'ring-2 ring-copper' => $openId === $t->id,
                        ])
                    >
                        <span class="flex items-start justify-between gap-3">
                            <span class="min-w-0">
                                <span class="block truncate text-body font-medium text-ink">{{ $t->fullName() }}</span>
                                <span class="block truncate text-sm text-ink-muted">{{ $t->postLabel() }}</span>
                            </span>
                            <span class="shrink-0 text-right">
                                <span @class(['t-num block text-xl leading-none font-medium', 'text-error' => $state === 'over', 'text-ink' => $state !== 'over'])>{{ $row['periods'] }}<span class="text-sm text-ink-muted">/{{ $max }}</span></span>
                                <span class="t-overline text-sm text-ink-muted">{{ __('a week') }}</span>
                            </span>
                        </span>

                        <span class="block h-1.5 w-full bg-surface-sunk" role="presentation">
                            <span @class(['u-grow-x block h-full', 'bg-error' => $state === 'over', 'bg-copper' => $state !== 'over']) style="width: {{ $pct }}%; --i: {{ min($loop->index, 12) }}"></span>
                        </span>

                        <span class="flex flex-wrap gap-1.5">
                            @if ($row['class_teacher_of'])
                                <span class="t-overline bg-amber-fill px-1.5 py-0.5 text-sm text-copper-text">{{ __('Class teacher · :section', ['section' => $row['class_teacher_of']]) }}</span>
                            @endif
                            @foreach ($t->canTeach->take(4) as $subject)
                                <span class="t-overline bg-surface-sunk px-1.5 py-0.5 text-sm text-ink-soft">{{ $subject->label() }} <x-subject-tag :subject="$subject" /></span>
                            @endforeach
                            @if ($t->canTeach->isEmpty())
                                <span class="text-sm text-ink-muted">{{ __('No subjects set') }}</span>
                            @endif
                        </span>

                        <span class="line-clamp-2 text-sm leading-5 text-ink-muted">
                            @if ($row['assignments'])
                                {{ collect($row['assignments'])->map(fn ($a) => $a['label'].' '.$a['subject'].' '.$a['periods'])->implode(' · ') }}
                            @else
                                {{ __('Not teaching any section this session.') }}
                            @endif
                        </span>
                    </button>
                </li>
            @endforeach
        </ul>

        {{-- A filter with nobody in it says so, rather than a blank page. --}}
        <div x-show="nobody" x-cloak class="border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6 text-ink-soft" data-nobody>
            <span x-show="q.trim() !== ''">{{ __('No teacher matches that search.') }}</span>
            <span x-show="q.trim() === '' && show === 'over'">{{ __('Nobody is over their limit.') }}</span>
            <span x-show="q.trim() === '' && show === 'idle'">{{ __('Every teacher has periods.') }}</span>
            <span x-show="q.trim() === '' && show === 'room'">{{ __('Nobody has room for more periods.') }}</span>
            <span x-show="q.trim() === '' && show === 'all'">{{ __('No teaching staff on the roll yet.') }}</span>
        </div>
    </div>

    {{-- ------------------------------------------------------ one teacher --}}
    @if ($open)
        @php
            $t = $open['staff'];
            $off = $limits['unavailable'] ?? [];
            // Without Edit the limits are shown, not changed.
            $canEdit = Gate::allows('timetable.teachers:edit');
        @endphp
        <x-drawer wire:key="teacher-drawer" close="close" :label="__('Teacher :name', ['name' => $t->fullName()])">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ $t->postLabel() }}</p>
                <h2 class="truncate pt-1 text-xl leading-7 font-medium text-ink">{{ $t->fullName() }}</h2>
                <p class="t-num pt-2 text-sm text-ink-soft">
                    {{ __(':n of :max periods a week', ['n' => $open['periods'], 'max' => $open['limits']['max_per_week']]) }}
                    @if ($open['class_teacher_of'])
                        · {{ __('class teacher of :section', ['section' => $open['class_teacher_of']]) }}
                    @endif
                </p>
                <div class="pt-3">
                    <x-button @click="$dispatch('guide-start', { id: 'timetable-teachers-teacher' })" variant="ghost" size="sm" dusk="show-me-how-teacher">{{ __('Show me how') }}</x-button>
                    <x-guide id="timetable-teachers-teacher" :steps="$teacherGuide" :only="true" />
                </div>
            </x-slot:header>

            <fieldset @disabled(! $canEdit) class="contents">
                <x-drawer.section :title="__('Limits')" cols="1">
                    <div class="grid grid-cols-3 gap-3" data-guide="tl-limits">
                        <x-form.field name="limits.max_per_day" type="number" :label="__('A day')" wire:model="limits.max_per_day" />
                        <x-form.field name="limits.max_per_week" type="number" :label="__('A week')" wire:model="limits.max_per_week" />
                        <x-form.field name="limits.max_in_a_row" type="number" :label="__('In a row')" wire:model="limits.max_in_a_row" />
                    </div>
                </x-drawer.section>

                <x-drawer.section :title="__('Never free')" cols="1">
                    @if ($canEdit)
                        <p class="text-sm text-ink-soft">{{ __('Tap the periods they cannot teach - office work, another campus. Tap a day to take it all off.') }}</p>
                    @endif
                    <div class="overflow-x-auto" data-guide="tl-never-free">
                        <table class="w-full border-collapse text-center text-sm">
                            {{-- data-plain: period numbers over a grid, not a data table's headings. --}}
                            <thead data-plain>
                                <tr>
                                    <th class="w-12"></th>
                                    @foreach (range(1, $maxPeriods) as $p)
                                        <th class="t-num pb-1 font-normal text-ink-muted">{{ $p }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($weekdays as $d => $day)
                                    <tr>
                                        <th class="pr-1 text-left">
                                            <button type="button" wire:click="toggleDay({{ $d }}, {{ $day['periods'] }})" class="t-label h-9 w-full text-left text-sm text-ink hover:text-copper-text">{{ $day['name'] }}</button>
                                        </th>
                                        @foreach (range(1, $maxPeriods) as $p)
                                            @php $slot = $d.'-'.$p; $isOff = in_array($slot, $off, true); @endphp
                                            <td class="p-0.5">
                                                @if ($p <= $day['periods'])
                                                    <button type="button" wire:click="toggleSlot('{{ $slot }}')" aria-pressed="{{ $isOff ? 'true' : 'false' }}"
                                                        aria-label="{{ $day['name'] }} {{ __('period :n', ['n' => $p]) }}: {{ $isOff ? __('never free') : __('free') }}"
                                                        @class([
                                                            'flex h-9 w-full min-w-7 items-center justify-center border transition-colors',
                                                            'border-error bg-error-fill text-error' => $isOff,
                                                            'border-line bg-surface-raised text-transparent hover:border-copper hover:bg-surface-tint' => ! $isOff,
                                                        ])>{{ $isOff ? '✕' : '·' }}</button>
                                                @else
                                                    <span class="block h-9 bg-line-soft" aria-hidden="true"></span>
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="t-num text-sm text-ink-muted">{{ trans_choice('{0}Free every period.|{1}1 period blocked.|[2,*]:count periods blocked.', count($off), ['count' => count($off)]) }}</p>
                </x-drawer.section>

                <x-drawer.section :title="__('Can teach')" cols="1">
                    <div class="grid grid-cols-2 gap-x-4 gap-y-1" data-guide="tl-can-teach">
                        @foreach ($subjects as $subject)
                            <label wire:key="cap-{{ $subject->id }}" class="flex min-h-10 items-center gap-2 text-body text-ink">
                                <input type="checkbox" value="{{ $subject->id }}" wire:model="limits.subjects" class="h-4 w-4 accent-copper" />
                                <span>{{ $subject->name }} <x-subject-tag :subject="$subject" /></span>
                            </label>
                        @endforeach
                    </div>
                </x-drawer.section>
            </fieldset>

            <x-drawer.section :title="__('This session')" cols="1">
                @if ($open['assignments'])
                    <ul class="flex flex-col border-t border-line-soft" data-guide="tl-this-session">
                        @foreach ($open['assignments'] as $a)
                            <li class="flex items-center justify-between gap-3 border-b border-line-soft py-2 text-body">
                                <span class="text-ink"><span class="t-num text-sm text-ink-muted">{{ $a['label'] }}</span> · {{ $a['subject'] }}</span>
                                <span class="t-num text-sm text-ink-soft">{{ trans_choice('{1}1 period|[2,*]:count periods', $a['periods'], ['count' => $a['periods']]) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="text-sm text-ink-muted" data-guide="tl-this-session">{{ __('No sections yet. Give them a subject on Timetable setup.') }}</p>
                @endif
            </x-drawer.section>

            <x-slot:footer>
                @if ($canEdit)
                    <x-button wire:click="save" wire:loading.attr="disabled" data-guide="tl-save">{{ __('Save') }}</x-button>
                @endif
                <x-button variant="ghost" x-on:click="shut()" data-guide="tl-close">{{ __('Close') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
