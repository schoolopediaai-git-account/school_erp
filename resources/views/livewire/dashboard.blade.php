<div class="flex flex-col gap-8">
    <x-page-header :title="__('Dashboard')">
        <x-slot:actions>
            {{-- Range filter. wire:loading on every action - a button that says
                 nothing on click gets clicked twice. It scopes the attendance
                 and collection tiles; standing figures do not move with it. --}}
            <div class="flex w-full border border-line-strong bg-surface-raised sm:w-auto" role="group" aria-label="{{ __('Date range') }}">
                @foreach ($ranges as $option)
                    <button
                        type="button"
                        wire:click="setRange('{{ $option }}')"
                        wire:loading.attr="disabled"
                        @class([
                            't-label h-12 flex-1 px-4 transition-colors duration-200 sm:flex-none',
                            'bg-copper text-ink-invert' => $range === $option,
                            'bg-transparent text-ink-muted hover:bg-surface-tint hover:text-ink' => $range !== $option,
                        ])
                        @if ($range === $option) aria-pressed="true" @else aria-pressed="false" @endif
                    >{{ __(ucfirst($option)) }}</button>
                @endforeach
            </div>
        </x-slot:actions>
    </x-page-header>

    {{-- Honest state: every figure below is sample content, and the screen
         says so rather than letting it pass for the school's own numbers. --}}
    <div class="flex flex-col gap-1 border-l-[3px] border-l-warning bg-warning-fill px-5 py-3 sm:flex-row sm:items-baseline sm:gap-4" role="status">
        <p class="t-overline shrink-0 text-warning">{{ __('Design preview') }}</p>
        <p class="text-sm leading-6 text-warning">
            {{ __('The fee collection panel, recent admissions and receipts below are placeholders until the Fees module lands. The four figures above, attendance, to-dos and the notice board are live.') }}
        </p>
    </div>

    {{-- Welcome panel: the same coffee ramp as the sign-in page, so the first
         screen after signing in feels like the same place. --}}
    <section
        class="grid grid-cols-1 gap-8 p-6 text-on-dark sm:p-8 lg:grid-cols-[1.5fr_1fr] lg:gap-12"
        style="background-color: var(--color-surface-dark); background-image: var(--gradient-dark);"
        aria-label="{{ __('Today') }}"
    >
        <div class="flex flex-col gap-5">
            <span class="block h-[3px] w-16" style="background-image: var(--gradient-brand);" aria-hidden="true"></span>
            <p class="t-overline text-on-dark-muted">{{ $today->translatedFormat('l, j F Y') }}</p>
            <h2 class="text-[length:clamp(calc(var(--fs-title)*1.08),3vw,calc(var(--fs-title)*1.5))] leading-tight font-medium tracking-[-0.01em] text-on-dark">
                {{ $greeting }}, {{ auth()->user()?->name }}.
            </h2>
            <p class="max-w-xl text-body-lg leading-7 text-on-dark-muted">
                @if (! $schoolOpen)
                    {{ __('The school is shut today — no attendance to take.') }}
                @elseif ($pendingSections > 0)
                    {{ trans_choice('{1}1 section still has to mark attendance today.|[2,*]:count sections still have to mark attendance today.', $pendingSections, ['count' => $pendingSections]) }}
                @else
                    {{ __('Every section has marked attendance today.') }}
                @endif
                {{ __('23 families are more than 30 days behind on fees.') }}
            </p>
            <div class="flex flex-wrap gap-3 pt-1">
                <x-button :href="route('students.create')" wire:navigate>{{ __('New admission') }}</x-button>
                <x-button variant="invert" :href="route('staff.create')" wire:navigate>{{ __('Add staff') }}</x-button>
            </div>
        </div>

        {{-- The user's own to-do list, today's slice. The time column shows
             the time, or says the item is late - never a blank. --}}
        <div class="flex flex-col lg:border-l lg:border-(--overlay-hairline-invert) lg:pl-12">
            <p class="t-overline pb-3 text-on-dark-muted">{{ __('On your list today') }}</p>

            @if ($todos->isEmpty())
                <p class="max-w-sm pb-4 text-body leading-6 text-on-dark-muted">
                    {{ __('Nothing due today. Add a task, or a task given to you, and it shows up here.') }}
                </p>
            @else
                <ul class="flex flex-col">
                    @foreach ($todos as $todo)
                        <li class="flex items-baseline gap-4 border-t border-(--overlay-hairline-invert) py-3 first:border-t-0 first:pt-0">
                            <span class="t-num w-12 shrink-0 text-sm text-on-dark">
                                @if ($todo->isOverdue())
                                    <span class="t-overline text-on-dark-muted">{{ __('Late') }}</span>
                                @elseif ($todo->due_on && $todo->due_on->isFuture())
                                    {{-- Only a handed-over task can be here with a later date. --}}
                                    {{ $todo->due_on->translatedFormat('j M') }}
                                @else
                                    {{ $todo->time() ?? '—' }}
                                @endif
                            </span>
                            <span class="flex min-w-0 flex-col">
                                <span class="text-body text-on-dark">{{ $todo->title }}</span>
                                @if ($todo->isAssigned())
                                    {{-- A task somebody handed over says who, and whether it has been started. --}}
                                    <span class="truncate text-sm text-on-dark-muted">
                                        <span class="t-overline text-amber">{{ __('From :name', ['name' => app(\App\Services\TaskService::class)->nameOf($todo->assigner)]) }}</span>
                                        @if ($todo->isInProgress()) · {{ __('In progress') }}@endif
                                        @if ($todo->note) · {{ $todo->note }}@endif
                                    </span>
                                @elseif ($todo->note)
                                    <span class="truncate text-sm text-on-dark-muted">{{ $todo->note }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif

            <a
                href="{{ route('todos.index') }}"
                wire:navigate
                class="group mt-auto flex w-fit items-center gap-2 border-b border-(--overlay-hairline-invert) pt-4 pb-1 transition-colors duration-200 hover:border-amber"
            >
                <span class="t-label text-on-dark">{{ __('More') }}<span class="sr-only"> {{ __('in your to-do list') }}</span></span>
                @if ($openTodos > $todos->count())
                    <span class="t-num text-sm text-on-dark-muted">{{ __(':count open', ['count' => $openTodos]) }}</span>
                @endif
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4 text-on-dark transition-transform duration-200 group-hover:translate-x-1" aria-hidden="true">
                    <path d="M3 8h10M9 4l4 4-4 4" />
                </svg>
            </a>
        </div>
    </section>

    {{-- Tonal ladder across the row: amber steps down through copper into
         stone and ink. Positional, so the markup carries no colour decision. --}}
    <section class="grid grid-cols-1 gap-6 sm:grid-cols-2 xl:grid-cols-4" aria-label="{{ __('Key figures') }}" wire:loading.class="opacity-60">
        @foreach ($stats as $stat)
            {{-- Hover: rise, the reference's dot sheet slides in, and a sweep of light. --}}
            <x-stat
                class="u-lift u-art u-sheen u-sheen-bright"
                :accent="$stat['accent']"
                :icon="$stat['icon']"
                :label="$stat['label']"
                :value="$stat['value']"
                :meta="$stat['meta']"
                :progress="$stat['progress']"
                :status="$stat['status'] ?? null"
                :href="$stat['href']"
                :index="$loop->index"
            />
        @endforeach
    </section>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        {{-- Today, class by class (owner, 2026-09-14). One series, so no
             legend: the title names it. Bars start at zero; a class nobody has
             marked has no bar and says so, rather than a zero that reads as
             everybody absent. Every bar opens that class on today's register
             for someone allowed to mark; the value sits in a tooltip and in the
             table twin below. --}}
        @php
            $markedClasses = collect($attendance)->whereNotNull('percent');
            $markedPupils = $markedClasses->sum('marked');
            $average = $markedPupils > 0 ? round($markedClasses->sum(fn ($c) => $c['percent'] * $c['marked']) / $markedPupils, 1) : null;
            $best = $markedClasses->sortByDesc('percent')->first();
        @endphp
        @php
            $isToday = $chartDay->isToday();
            $chartTitle = $isToday
                ? __('Attendance today, by class')
                : __('Attendance on :date, by class', ['date' => $chartDay->translatedFormat('D, j M')]);
        @endphp
        <x-card :title="$chartTitle" tone="raised" accent="copper" class="u-lift xl:col-span-2">
            {{-- Which day the graph reads. Sundays and holidays are painted in
                 the calendar and stay pickable - a closed day can be looked at. --}}
            <div class="-mt-2 flex flex-wrap items-end gap-x-6 gap-y-3 pb-5">
                <div class="w-full sm:w-52" wire:key="chart-day-{{ $chartDay->toDateString() }}">
                    <x-form.date
                        name="day"
                        :label="__('Day')"
                        :value="$chartDay->toDateString()"
                        :min="$sessionStart"
                        :max="now()->toDateString()"
                        :closed="$closedDays"
                        closed-sundays
                        wire:model.live="day"
                    />
                </div>
                @unless ($isToday)
                    <x-button variant="ghost" size="sm" wire:click="today">{{ __('Back to today') }}</x-button>
                @endunless
                <a href="{{ route('reports.attendance.students') }}" wire:navigate class="t-label ml-auto pb-2 text-sm text-copper-text underline-offset-4 hover:underline">{{ __('Attendance report') }} →</a>
            </div>

            <div class="flex flex-wrap items-baseline gap-x-8 gap-y-2 border-t border-line-soft pt-4 pb-6">
                @if ($attendance === [])
                    <p class="text-sm text-ink-muted">{{ __('Nobody is on the roll this session yet.') }}</p>
                @elseif ($average !== null)
                    <p class="text-sm text-ink-muted">{{ __('Average') }} <span class="t-num font-medium text-ink">{{ number_format($average, 1) }}%</span></p>
                    <p class="text-sm text-ink-muted">{{ __('Best') }} <span class="t-num font-medium text-ink">{{ $best['code'] }} {{ number_format($best['percent'], 1) }}%</span></p>
                    <p class="text-sm text-ink-muted">{{ __(':marked of :total classes marked', ['marked' => $markedClasses->count(), 'total' => count($attendance)]) }}</p>
                @elseif ($chartClosed)
                    <p class="text-sm text-ink-muted">{{ __('School closed — :reason', ['reason' => $chartClosed]) }}</p>
                @elseif ($isToday)
                    <p class="text-sm text-ink-muted">{{ trans_choice('{1}Not marked yet today · 1 class to mark|[2,*]Not marked yet today · :count classes to mark', count($attendance), ['count' => count($attendance)]) }}</p>
                @else
                    <p class="text-sm text-ink-muted">{{ __('Nothing was marked on this day.') }}</p>
                @endif
            </div>

            @if ($attendance !== [] && ! ($chartClosed && $average === null))
                {{-- Phone and tablet: a row a class, the bar lying across, so every
                     class is on screen without swiping (owner, 2026-09-14). Each
                     row opens that class's register, like the bars do. --}}
                <ul class="flex flex-col lg:hidden" aria-label="{{ __('Attendance by class') }}">
                    @foreach ($attendance as $row)
                        @php
                            $has = $row['percent'] !== null;
                            $rowTag = $row['url'] ? 'a' : 'div';
                        @endphp
                        <li class="border-b border-line-soft last:border-b-0">
                            <{{ $rowTag }} @if ($row['url'])href="{{ $row['url'] }}" wire:navigate @endif
                                class="group -mx-2 grid grid-cols-[3rem_minmax(0,1fr)_3.75rem] items-center gap-3 px-2 py-2.5 transition-colors hover:bg-surface-tint"
                                aria-label="{{ $row['name'] }}: {{ $has ? number_format($row['percent'], 1).'%, '.__(':present present of :marked marked', ['present' => number_format($row['present']), 'marked' => number_format($row['marked'])]) : __('Not marked') }}"
                            >
                                <span class="text-sm font-medium whitespace-nowrap text-ink">{{ $row['code'] }}</span>
                                <span class="flex min-w-0 flex-col gap-1.5">
                                    <span class="block h-2.5 w-full bg-surface-sunk" aria-hidden="true">
                                        <span class="u-grow-x block h-full bg-copper group-hover:bg-copper-deep" style="width: {{ $row['percent'] ?? 0 }}%; --i: {{ $loop->index }}"></span>
                                    </span>
                                    <span class="t-num truncate text-sm text-ink-muted">
                                        {{-- Short enough for a phone: "20/20 · 19 present". --}}
                                        @if ($has)
                                            {{ $row['marked'] }}/{{ $row['total'] }} · {{ number_format($row['present']) }} {{ __('present') }}
                                        @else
                                            {{ $row['marked'] }}/{{ $row['total'] }} {{ __('marked') }}
                                        @endif
                                    </span>
                                </span>
                                <span @class(['t-num text-right text-sm font-medium', 'text-ink' => $has, 'text-ink-muted' => ! $has])>{{ $has ? number_format($row['percent'], 1).'%' : '—' }}</span>
                            </{{ $rowTag }}>
                        </li>
                    @endforeach
                </ul>

                {{-- From lg: a column a class - the card is wide enough for every
                     one. pt-3 leaves room for the 100% label on the top line. --}}
                <div class="hidden pt-3 lg:block">
                    <div class="grid grid-cols-[2.5rem_1fr] gap-x-2">
                        {{-- Y axis. Hairline grid, one shade off the surface. --}}
                        <div class="relative h-56" aria-hidden="true">
                            @foreach ([100, 75, 50, 25, 0] as $tick)
                                <span class="t-num absolute right-0 -translate-y-1/2 text-sm text-ink-muted" style="top: {{ 100 - $tick }}%">{{ $tick }}%</span>
                            @endforeach
                        </div>

                        <div class="relative h-56">
                            @foreach ([100, 75, 50, 25, 0] as $tick)
                                <span @class(['absolute inset-x-0 h-px', 'bg-line' => $tick === 0, 'bg-line-soft' => $tick !== 0]) style="top: {{ 100 - $tick }}%" aria-hidden="true"></span>
                            @endforeach

                            <div class="absolute inset-0 flex items-end justify-around gap-[2px]">
                                @foreach ($attendance as $row)
                                    @php
                                        $has = $row['percent'] !== null;
                                        $pct = $row['percent'] ?? 0;
                                        $said = $has ? number_format($row['percent'], 1).'%' : __('Not marked');
                                        $barTag = $row['url'] ? 'a' : 'div';
                                    @endphp
                                    <{{ $barTag }} @if ($row['url'])href="{{ $row['url'] }}" wire:navigate @else tabindex="0" @endif
                                        class="group relative flex h-full flex-1 items-end justify-center outline-none"
                                        aria-label="{{ $row['name'] }}: {{ $said }}{{ $has ? ', '.__(':present present of :marked marked', ['present' => number_format($row['present']), 'marked' => number_format($row['marked'])]) : '' }}{{ $row['url'] ? ' — '.($has ? __('open the register') : __('mark it now')) : '' }}"
                                    >
                                        <div
                                            class="u-grow-y w-[clamp(14px,48%,48px)] bg-copper group-hover:bg-copper-deep group-focus-visible:bg-copper-deep"
                                            style="height: {{ $pct }}%; --i: {{ $loop->index }}"
                                        ></div>

                                        @unless ($has)
                                            <span class="u-fade-in t-num absolute text-sm font-medium text-ink-muted group-hover:opacity-0 group-focus-visible:opacity-0" style="bottom: 6px; --i: {{ $loop->index }}" aria-hidden="true">—</span>
                                        @endunless

                                        {{-- Value leads, label follows. --}}
                                        <span class="u-tip absolute left-1/2 z-10 flex flex-col items-start bg-surface-dark px-3 py-2 whitespace-nowrap" style="bottom: calc({{ $pct }}% + 8px)" aria-hidden="true">
                                            <span class="t-num text-sm font-medium text-on-dark">{{ $said }}</span>
                                            <span class="text-sm text-on-dark-muted">{{ $row['name'] }}@if ($has) · {{ number_format($row['present']) }}/{{ number_format($row['marked']) }} {{ __('present') }}@endif</span>
                                            @if ($row['url'])
                                                <span class="t-overline pt-1 text-sm text-on-dark-muted">{{ $has ? __('Open the register') : __('Mark it now') }} →</span>
                                            @endif
                                        </span>
                                    </{{ $barTag }}>
                                @endforeach
                            </div>
                        </div>

                        {{-- X axis: the class, and how much of its roll is marked. --}}
                        <div></div>
                        <div class="flex justify-around gap-[2px] pt-3" aria-hidden="true">
                            @foreach ($attendance as $row)
                                <span class="flex min-w-0 flex-1 flex-col items-center">
                                    <span class="text-sm whitespace-nowrap text-ink-soft">{{ $row['code'] }}</span>
                                    {{-- Past ten classes the counts would run into each
                                         other; they stay in the tooltip and the table. --}}
                                    @if (count($attendance) <= 10)
                                        <span class="t-num text-sm whitespace-nowrap text-ink-muted">{{ $row['marked'] }}/{{ $row['total'] }}</span>
                                    @endif
                                </span>
                            @endforeach
                        </div>
                    </div>
                </div>

                {{-- The table twin: every value on the chart, readable without a
                     pointer. The phone's rows already are that table. --}}
                <details class="group/table mt-6 hidden border-t border-line-soft pt-4 lg:block">
                    <summary class="t-label cursor-pointer text-ink-muted transition-colors hover:text-copper-text">{{ __('Show as table') }}</summary>
                    <div class="overflow-x-auto pt-4">
                        <table class="w-full min-w-[28rem] text-body">
                            <thead>
                                <tr class="bg-surface-tint text-left">
                                    <th class="t-overline px-4 py-2 font-medium text-ink-muted">{{ __('Class') }}</th>
                                    <th class="t-overline px-4 py-2 text-right font-medium text-ink-muted">{{ __('Marked') }}</th>
                                    <th class="t-overline px-4 py-2 text-right font-medium text-ink-muted">{{ __('Present') }}</th>
                                    <th class="t-overline px-4 py-2 text-right font-medium text-ink-muted">{{ __('Attendance') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($attendance as $row)
                                    <tr class="border-b border-line-soft last:border-0">
                                        <td class="px-4 py-2 text-ink">
                                            @if ($row['url'])
                                                <a href="{{ $row['url'] }}" wire:navigate class="underline decoration-line-strong underline-offset-4 hover:decoration-copper">{{ $row['name'] }}</a>
                                            @else
                                                {{ $row['name'] }}
                                            @endif
                                        </td>
                                        <td class="t-num px-4 py-2 text-right text-ink-soft">{{ number_format($row['marked']) }}/{{ number_format($row['total']) }}</td>
                                        <td class="t-num px-4 py-2 text-right text-ink-soft">{{ $row['percent'] !== null ? number_format($row['present']) : '—' }}</td>
                                        <td class="t-num px-4 py-2 text-right text-ink">{{ $row['percent'] !== null ? number_format($row['percent'], 1).'%' : __('Not marked') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </details>
            @endif
        </x-card>

        {{-- The story is one number - collected against billed - so it leads,
             and the breakdown is labelled rows rather than a stacked bar: the
             three state colours cannot be told apart by colour alone. --}}
        <x-card :title="__('Fee collection, this quarter')" tone="raised" accent="amber" class="u-lift">
            <div class="flex flex-col gap-6">
                <div class="flex flex-col gap-2">
                    <p class="t-figure leading-none font-medium tracking-[-0.01em] text-ink">{{ $fees['collected'] }}</p>
                    <p class="text-sm text-ink-muted">{{ __('of :billed billed', ['billed' => $fees['billed']]) }} · <span class="t-num text-ink">{{ $fees['percent'] }}%</span></p>
                    <div class="mt-2 h-2 w-full bg-surface-sunk" role="presentation">
                        <div class="u-grow-x h-full" style="width: {{ $fees['percent'] }}%; background-image: var(--gradient-brand);"></div>
                    </div>
                </div>

                <ul class="flex flex-col gap-4 border-t border-line-soft pt-5">
                    @foreach ($fees['rows'] as $row)
                        <li class="flex flex-col gap-2">
                            <div class="flex items-baseline justify-between gap-3">
                                <span class="text-body text-ink">{{ $row['label'] }}</span>
                                <span class="t-num text-body font-medium text-ink">{{ $row['amount'] }}</span>
                            </div>
                            <div class="flex items-center gap-3">
                                <div class="h-1.5 flex-1 bg-surface-sunk" role="presentation">
                                    <div @class(['u-grow-x h-full', 'bg-error' => $row['overdue'], 'bg-copper' => ! $row['overdue']]) style="width: {{ $row['percent'] }}%; --i: {{ $loop->index + 1 }}"></div>
                                </div>
                                <span class="t-num w-9 text-right text-sm text-ink-muted">{{ $row['percent'] }}%</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>
        </x-card>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2 xl:grid-cols-3">
        {{-- Live: today's day sheet, the ones still to mark first. Each row
             opens that section's marking grid. --}}
        <x-card :title="__('Attendance still to mark')" tone="raised" accent="copper" class="u-lift">
            <x-slot:action>
                @if ($schoolOpen && $pendingSections > 0)
                    <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __(':count pending', ['count' => $pendingSections]) }}</span>
                @elseif ($schoolOpen && $sections !== [])
                    <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('All done') }}</span>
                @endif
            </x-slot:action>

            @if (! $schoolOpen)
                <p class="text-sm text-ink-muted">{{ __('The school is shut today.') }}</p>
            @elseif ($sections === [])
                <p class="text-sm text-ink-muted">{{ __('No section has students on the roll yet.') }}</p>
            @else
                <ul class="-mx-6 flex flex-col">
                    @foreach ($sections as $row)
                        <li class="border-t border-line-soft first:border-t-0">
                            <a href="{{ $row['url'] }}" wire:navigate class="u-row flex items-center justify-between gap-3 px-6 py-3">
                                <span class="flex min-w-0 flex-col">
                                    <span class="text-body font-medium text-ink">{{ $row['section'] }}</span>
                                    <span class="truncate text-sm text-ink-muted">{{ $row['detail'] }}</span>
                                </span>
                                @if ($row['marked'])
                                    <span class="t-overline shrink-0 bg-success-fill px-2 py-1 text-success">{{ __('Marked :time', ['time' => $row['marked']]) }}</span>
                                @else
                                    <span class="t-overline shrink-0 bg-warning-fill px-2 py-1 text-warning">{{ __('Mark now') }} →</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
                <a href="{{ route('attendance.index') }}" wire:navigate class="t-label mt-4 inline-block text-sm text-copper-text underline-offset-4 hover:underline">{{ __('Open the day sheet') }} →</a>
            @endif
        </x-card>

        <x-card :title="__('Recent admissions')" tone="raised" accent="amber" class="u-lift">
            <x-slot:action>
                <x-button variant="ghost" size="sm" :href="route('students.index')" wire:navigate>{{ __('View all') }}</x-button>
            </x-slot:action>

            <ul class="-mx-6 flex flex-col">
                @foreach ($admissions as $row)
                    <li class="flex items-center gap-4 border-t border-line-soft px-6 py-3 transition-colors duration-200 first:border-t-0 hover:bg-surface-alt">
                        <span class="t-label flex h-10 w-10 shrink-0 items-center justify-center bg-surface-tint text-copper-text" aria-hidden="true">
                            {{ \Illuminate\Support\Str::of($row['name'])->explode(' ')->map(fn ($part) => mb_substr($part, 0, 1))->take(2)->implode('') }}
                        </span>
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span class="truncate text-body font-medium text-ink">{{ $row['name'] }}</span>
                            <span class="text-sm text-ink-muted">{{ $row['class'] }}</span>
                        </span>
                        <span class="t-num shrink-0 text-sm text-ink-muted">{{ $row['date'] }}</span>
                    </li>
                @endforeach
            </ul>
        </x-card>

        <x-card :title="__('Coming up')" tone="raised" accent="stone" class="u-lift lg:col-span-2 xl:col-span-1">
            <ul class="flex flex-col gap-4">
                @forelse ($events as $event)
                    <li class="group flex items-center gap-4">
                        <span class="flex h-14 w-14 shrink-0 flex-col items-center justify-center bg-amber-fill transition-colors duration-200 group-hover:bg-surface-tint" aria-hidden="true">
                            <span class="text-xl leading-none font-medium text-ink">{{ $event->event_on->format('d') }}</span>
                            <span class="t-overline text-copper-text">{{ $event->event_on->translatedFormat('M') }}</span>
                        </span>
                        <span class="flex min-w-0 flex-col">
                            <span class="text-body font-medium text-ink">{{ $event->title }}</span>
                            <span class="text-sm text-ink-muted">
                                {{ collect([$event->event_time, $event->venue])->filter()->implode(' · ') ?: $event->audienceLabel() }}
                            </span>
                        </span>
                    </li>
                @empty
                    <li class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-6 text-body text-ink-muted">
                        {{ __('Nothing in the diary. Events put up on the notice board show here.') }}
                    </li>
                @endforelse
            </ul>
        </x-card>
    </div>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <x-card :title="__('Latest fee receipts')" tone="raised" accent="ink" class="u-lift xl:col-span-2">
            <div class="-mx-6 overflow-x-auto">
                <table class="w-full min-w-[40rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="bg-surface-tint text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Receipt') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Mode') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Time') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($receipts as $row)
                            <tr class="border-b border-line-soft last:border-0 u-row">
                                <td class="t-num px-6 py-3 text-sm text-ink-soft" data-label="{{ __('Receipt') }}">{{ $row['receipt'] }}</td>
                                <td class="px-4 py-3" data-cell="identity">
                                    <span class="block text-ink">{{ $row['student'] }}</span>
                                    <span class="block text-sm text-ink-muted">{{ $row['class'] }}</span>
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Mode') }}">
                                    <span class="t-overline bg-surface-sunk px-2 py-1 text-ink-soft">{{ $row['mode'] }}</span>
                                </td>
                                <td class="t-num px-4 py-3 text-sm text-ink-muted" data-label="{{ __('Time') }}">{{ $row['time'] }}</td>
                                <td class="t-num px-6 py-3 text-right font-medium text-ink" data-label="{{ __('Amount') }}">{{ $row['amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-card>

        <x-card :title="__('Notice board')" tone="raised" accent="copper" class="u-lift">
            <ul class="flex flex-col gap-3">
                @forelse ($notices as $notice)
                    <li @class([
                        'border-l-[3px] bg-surface-alt px-4 py-3 transition-colors duration-200 hover:border-l-amber hover:bg-amber-fill',
                        'border-l-error' => $notice->is_pinned,
                        'border-l-line' => ! $notice->is_pinned,
                    ])>
                        <a href="{{ route('notifications.index', ['show' => 'notices', 'notice' => $notice->id]) }}" wire:navigate
                            class="block text-body leading-6 text-ink transition-colors hover:text-copper-text">
                            @if ($notice->is_pinned)
                                <span class="t-overline mr-1 bg-error-fill px-1.5 py-0.5 text-error">{{ __('Pinned') }}</span>
                            @endif
                            {{ $notice->title }}
                        </a>
                        <p class="pt-1 text-sm text-ink-muted">
                            {{ collect([
                                $notice->whenLabel(),
                                $notice->publishedBy?->name,
                                $notice->published_at?->translatedFormat('j M'),
                            ])->filter()->implode(' · ') }}
                        </p>
                    </li>
                @empty
                    <li class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-6 text-body text-ink-muted">
                        {{ __('Nothing on the board today.') }}
                    </li>
                @endforelse
            </ul>
            <a href="{{ route('notifications.index', ['show' => 'notices']) }}" wire:navigate
                class="t-label mt-4 inline-flex items-center gap-2 text-copper-text transition-colors hover:text-copper">
                {{ __('All notices') }} <span aria-hidden="true">&rarr;</span>
            </a>
        </x-card>
    </div>
</div>
