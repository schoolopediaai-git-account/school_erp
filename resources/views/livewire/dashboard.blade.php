<div class="flex flex-col gap-8">
    <x-page-header :title="__('Dashboard')">
        @if ($rangeShown || $companyOptions !== [])
        <x-slot:actions>
            {{-- The Company filter (multi-company plan §6): the money and fee
                 figures follow it; only for somebody who may open more than
                 one accounts company. Blank is all of theirs added up. --}}
            @if ($companyOptions !== [])
                <div class="w-full sm:w-96" dusk="dashboard-company">
                    <x-form.select name="company" :label="__('Company')" hide-label :options="$companyOptions" :keyed="true"
                        :placeholder="__('All companies')" wire:model.live="company" />
                </div>
            @endif
            @if ($rangeShown)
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
            @endif
        </x-slot:actions>
        @endif
    </x-page-header>

    @php
        // The sections this person sees (Support\Dashboard\DashboardSections):
        // each ticked on Settings -> Permissions, and each only with the page
        // behind it. A hidden one is not drawn - and was not computed either.
        $shows = fn (string $section) => in_array($section, $visible, true);
        $welcome = $shows('dashboard.welcome');
        $todosShown = $shows('dashboard.todos');
    @endphp

    @if ($welcome || $todosShown)
    {{-- Welcome panel: the same coffee ramp as the sign-in page, so the first
         screen after signing in feels like the same place. --}}
    <section
        @class(['grid grid-cols-1 gap-8 p-6 text-on-dark sm:p-8', 'lg:grid-cols-[1.5fr_1fr] lg:gap-12' => $welcome && $todosShown])
        style="background-color: var(--color-surface-dark); background-image: var(--gradient-dark);"
        aria-label="{{ __('Today') }}"
    >
        @if ($welcome)
        <div class="flex flex-col gap-5" data-section="dashboard.welcome">
            <span class="block h-[3px] w-16" style="background-image: var(--gradient-brand);" aria-hidden="true"></span>
            <p class="t-overline text-on-dark-muted">{{ $today->translatedFormat('l, j F Y') }}</p>
            <h2 class="text-[length:clamp(calc(var(--fs-title)*1.08),3vw,calc(var(--fs-title)*1.5))] leading-tight font-medium tracking-[-0.01em] text-on-dark">
                {{ $greeting }}, {{ auth()->user()?->name }}.
            </h2>
            {{-- Who they are here: designation, and the sections they are class teacher of. --}}
            @if (($post['designation'] ?? null) || ($post['classes'] ?? null))
                <p class="-mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-body leading-6 text-on-dark">
                    @if ($post['designation'])
                        <span class="font-medium">{{ $post['designation'] }}</span>
                    @endif
                    @if ($post['designation'] && $post['classes'])
                        <span class="text-on-dark-muted" aria-hidden="true">&middot;</span>
                    @endif
                    @if ($post['classes'])
                        <span>{{ __('Class teacher of :classes', ['classes' => $post['classes']]) }}</span>
                    @endif
                </p>
            @endif
            <p class="max-w-xl text-body-lg leading-7 text-on-dark-muted">
                @if (! $attendanceLine)
                    {{-- Not an attendance dashboard: no attendance sentence. --}}
                @elseif (! $schoolOpen)
                    {{ __('The school is shut today — no attendance to take.') }}
                @elseif ($pendingSections > 0)
                    {{ trans_choice('{1}1 section still has to mark attendance today.|[2,*]:count sections still have to mark attendance today.', $pendingSections, ['count' => $pendingSections]) }}
                @else
                    {{ __('Every section has marked attendance today.') }}
                @endif
                {{-- A fee figure belongs to the fee section: off with it. --}}
                @if ($shows('dashboard.fees') && ($fees['late_students'] ?? 0) > 0)
                    {{ trans_choice('{1}1 student is more than 30 days behind on fees.|[2,*]:count students are more than 30 days behind on fees.', $fees['late_students'], ['count' => $fees['late_students']]) }}
                @endif
            </p>
            {{-- Only the buttons this person could follow. --}}
            @if (auth()->user()?->can('students.view:add') || auth()->user()?->can('staff.view:add'))
                <div class="flex flex-wrap gap-3 pt-1">
                    @can('students.view:add')
                        <x-button :href="route('students.create')" wire:navigate>{{ __('New admission') }}</x-button>
                    @endcan
                    @can('staff.view:add')
                        <x-button variant="invert" :href="route('staff.create')" wire:navigate>{{ __('Add staff') }}</x-button>
                    @endcan
                </div>
            @endif
        </div>
        @endif

        @if ($todosShown)
        {{-- The user's own to-do list, today's slice. The time column shows
             the time, or says the item is late - never a blank. --}}
        <div @class(['flex flex-col', 'lg:border-l lg:border-(--overlay-hairline-invert) lg:pl-12' => $welcome]) data-section="dashboard.todos">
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
        @endif
    </section>
    @endif

    {{-- Tonal ladder across the row: amber steps down through copper into
         stone and ink. Positional, so the markup carries no colour decision. --}}
    {{-- Each tile is a section of its own (DashboardSections::FIGURES). --}}
    @if ($stats !== [])
    {{-- The row is as wide as the tiles that are on (Settings -> Permissions
         can take any of them off): three tiles make three columns, not four
         with a hole. Class names written out whole, for Tailwind to find. --}}
    <section @class([
        'grid grid-cols-1 gap-6',
        match (count($stats)) {
            1 => '',
            2 => 'sm:grid-cols-2',
            3 => 'sm:grid-cols-3',
            4 => 'sm:grid-cols-2 xl:grid-cols-4',
            6 => 'sm:grid-cols-2 lg:grid-cols-3',
            default => 'sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5',
        },
    ]) aria-label="{{ __('Key figures') }}" wire:loading.class="opacity-60">
        @php
            // One plain line under each figure saying what it counts (owner,
            // 2026-12-13). Notes only: these tiles open other pages, there is
            // no list on the dashboard for them to narrow.
            $statNotes = [
                'dashboard.figure-students' => __('Students on the roll this session.'),
                'dashboard.figure-attendance' => $range === 'today' ? __('Share of students marked present today.') : __('Average share of students present on the days marked.'),
                'dashboard.figure-staff-attendance' => $range === 'today' ? __('Share of staff marked present today.') : __('Average share of staff present on the days marked.'),
                'dashboard.figure-leave' => __('Staff leave applications waiting for a decision.'),
                'dashboard.leave-notes' => __('Parents’ leave notes waiting for your answer.'),
                'dashboard.figure-enquiries' => __('Admission enquiries with a follow-up call due today.'),
            ];
        @endphp
        @foreach ($stats as $stat)
            {{-- Hover: rise, the reference's dot sheet slides in, and a sweep of light. --}}
            <x-stat
                class="u-lift u-art u-sheen u-sheen-bright"
                data-section="{{ $stat['section'] }}"
                :accent="$stat['accent']"
                :icon="$stat['icon']"
                :label="$stat['label']"
                :value="$stat['value']"
                :meta="$stat['meta']"
                :progress="$stat['progress']"
                :status="$stat['status'] ?? null"
                :href="$stat['href']"
                :index="$loop->index"
                :note="$statNotes[$stat['section']] ?? null"
            />
        @endforeach
    </section>
    @endif

    @if ($money)
    {{-- Collection and expenses, from the books (DashboardMoneyService). Every
         income and expense figure is the Income & Expenditure report's own,
         so the dashboard and the report never disagree. Each tile opens the
         accounts page behind it, for someone allowed to open that page. --}}
    <section class="flex flex-col gap-6" aria-labelledby="money-heading">
        <div class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
            <h2 id="money-heading" class="t-title text-xl">{{ __('Collection and expenses') }}</h2>
            <p class="t-overline text-ink-muted">{{ $money['month'] }}</p>
        </div>

        @if ($money['empty'])
            <p class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-3 text-sm leading-6 text-ink-soft" role="status">
                {{ __('Nothing is in the books yet. Fee receipts appear here as they are collected; record other income and expenses on Accounts → Entry, and the figures and the chart fill in.') }}
            </p>
        @endif

        @if ($money['tiles'] !== [])
        @php
            // Columns follow how many money tiles are on, so turning one off
            // closes the gap instead of leaving it. An odd tile left over on
            // two columns takes the whole last row.
            $moneyCount = count($money['tiles']);
        @endphp
        <div @class([
            'grid grid-cols-1 gap-6',
            match ($moneyCount) {
                1 => '',
                2 => 'sm:grid-cols-2',
                3 => 'sm:grid-cols-3',
                4 => 'sm:grid-cols-2 xl:grid-cols-4',
            6 => 'sm:grid-cols-2 lg:grid-cols-3',
                5 => 'sm:grid-cols-2 xl:grid-cols-5',
                default => 'sm:grid-cols-2 xl:grid-cols-3',
            },
        ])>
            @php
                // Accounts words are fine here: the figures come from the books.
                $moneyNotes = [
                    'dashboard.money-fee-today' => __('Fee receipts posted in the books today.'),
                    'dashboard.money-fee-month' => __('Fee income posted in the books this month.'),
                    'dashboard.money-other-income' => __('Income other than fees posted this month.'),
                    'dashboard.money-expenses' => __('All expense vouchers posted this month.'),
                    'dashboard.money-surplus' => __('This month’s income minus this month’s expenses.'),
                    'dashboard.money-cash-bank' => __('Cash-in-hand and bank ledger balances right now.'),
                ];
            @endphp
            @foreach ($money['tiles'] as $tile)
                <x-stat
                    @class(['u-lift', 'sm:col-span-2 xl:col-span-1' => $moneyCount === 5 && $loop->last])
                    data-section="{{ $tile['section'] }}"
                    :accent="$tile['accent']"
                    :icon="$tile['icon']"
                    :label="$tile['label']"
                    :value="$tile['value']"
                    :meta="$tile['meta']"
                    :status="$tile['status'] ?? null"
                    :href="$tile['href']"
                    :index="$loop->index"
                    :note="$moneyNotes[$tile['section']] ?? null"
                />
            @endforeach
        </div>
        @endif

        @php
            $waiting = $money['pending'] !== null || $money['vendors'] !== null;
            $hasChart = $money['chart'] !== null;
        @endphp
        @if ($waiting || $hasChart)
        <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
            @if ($hasChart)
            <x-chart key="dashboard-money" kind="bars" :spec="$money['chart']" :height="280"
                data-section="dashboard.money-chart"
                @class(['xl:col-span-2' => $waiting, 'xl:col-span-3' => ! $waiting])
                :title="__('Income and expense, last six months')"
                :caption="__('From the Income & Expenditure report; this month so far.')"
                :empty="__('Nothing posted in these six months yet.')" />
            @endif

            @if ($waiting)
            <x-card :title="__('Waiting on the books')" tone="raised" accent="stone" @class(['xl:col-span-3' => ! $hasChart])>
                <ul class="flex flex-col">
                    @if ($money['pending'] !== null)
                        @php $p = $money['pending']; @endphp
                        <li data-section="dashboard.money-approvals" class="flex flex-col gap-1 border-b border-line-soft py-4 first:pt-0 last:border-0 last:pb-0">
                            <span class="t-overline text-ink-muted">{{ __('Vouchers waiting for approval') }}</span>
                            <span class="flex items-baseline justify-between gap-3">
                                <span class="t-figure leading-none font-medium text-ink">{{ number_format($p['count']) }}</span>
                                @if ($p['href'] && $p['count'] > 0)
                                    <x-button variant="ghost" size="sm" :href="$p['href']" wire:navigate>{{ __('Review') }}</x-button>
                                @endif
                            </span>
                            <span @class(['text-sm', 'text-warning' => $p['count'] > 0, 'text-ink-muted' => $p['count'] === 0])>
                                {{ $p['count'] > 0 ? __('Not in the books until approved.') : __('Nothing waiting.') }}
                            </span>
                        </li>
                    @endif
                    @if ($money['vendors'] !== null)
                        @php $v = $money['vendors']; @endphp
                        <li data-section="dashboard.money-vendors" class="flex flex-col gap-1 border-b border-line-soft py-4 first:pt-0 last:border-0 last:pb-0">
                            <span class="t-overline text-ink-muted">{{ __('Vendor bills to pay') }}</span>
                            <span class="flex items-baseline justify-between gap-3">
                                <span class="t-num text-xl font-medium text-ink">{{ $v['due'] }}</span>
                                @if ($v['href'])
                                    <x-button variant="ghost" size="sm" :href="$v['href']" wire:navigate>{{ __('Vendors') }}</x-button>
                                @endif
                            </span>
                            @if ($v['has_overdue'])
                                <span class="t-overline inline-flex w-fit items-center bg-warning-fill px-2 py-1 text-warning">{{ __(':amount over 30 days old', ['amount' => $v['overdue']]) }}</span>
                            @else
                                <span class="text-sm text-ink-muted">{{ __('None over 30 days old.') }}</span>
                            @endif
                        </li>
                    @endif
                </ul>
            </x-card>
            @endif
        </div>
        @endif
    </section>
    @endif

    @if ($shows('dashboard.payroll'))
    {{-- This month's salary (payroll design §10): the latest sheet, its
         status in words beside its colour, net pay and head count, and the
         sheet itself one click away. --}}
    @php
        $payStatus = [
            'draft' => [__('Draft'), 'bg-warning-fill text-warning', __('Being prepared - figures can still change')],
            'approved' => [__('Approved'), 'bg-surface-tint text-copper-text', __('Approved, waiting to be paid')],
            'paid' => [__('Paid'), 'bg-success-fill text-success', __('Paid')],
        ];
    @endphp
    <x-card :title="__('This month’s salary')" tone="raised" accent="copper" data-section="dashboard.payroll">
        <div class="flex flex-col gap-5 px-6 pb-6">
            @if ($payroll === null)
                <p class="text-body text-ink-soft">{{ __('No salary sheet has been built yet.') }}</p>
                @can('payroll.view')
                    <a href="{{ route('payroll.index') }}" wire:navigate class="t-label w-fit text-copper-text underline underline-offset-4">{{ __('Open salary sheets') }}</a>
                @endcan
            @else
                @php [$payLabel, $payBadge, $payMeta] = $payStatus[$payroll['status']] ?? [$payroll['status'], '', '']; @endphp
                <div class="grid grid-cols-1 gap-5 sm:grid-cols-3 sm:items-end">
                    <div class="flex flex-col gap-2">
                        <p class="t-overline text-ink-muted">{{ $payroll['label'] }}</p>
                        <span class="t-overline w-fit px-2 py-1 {{ $payBadge }}">{{ $payLabel }}</span>
                        <p class="text-sm text-ink-muted">{{ $payroll['status'] === 'paid' && $payroll['paid_on'] ? __('Paid on :date', ['date' => \Illuminate\Support\Carbon::parse($payroll['paid_on'])->format('d/m/Y')]) : $payMeta }}</p>
                    </div>
                    <div class="flex flex-col gap-1">
                        <p class="t-overline text-ink-muted">{{ __('Net pay') }}</p>
                        <p class="t-num t-title text-2xl text-ink">{{ \App\Support\Fees\Money::rupees((float) $payroll['net']) }}</p>
                    </div>
                    <div class="flex flex-col gap-1">
                        <p class="t-overline text-ink-muted">{{ __('Staff') }}</p>
                        <p class="t-num t-title text-2xl text-ink">{{ number_format($payroll['staff']) }}</p>
                    </div>
                </div>
                @can('payroll.view')
                    <a href="{{ route('payroll.run', $payroll['run_id']) }}" wire:navigate class="t-label w-fit text-copper-text underline underline-offset-4">{{ __('Open the :month sheet', ['month' => $payroll['label']]) }}</a>
                @endcan
            @endif
        </div>
    </x-card>
    @endif

    @if ($library !== null)
        @include('livewire.dashboard.library', ['library' => $library])
    @endif

    @if ($lowStock !== null)
        @include('livewire.dashboard.inventory', ['lowStock' => $lowStock])
    @endif

    @if ($storeWaiting !== null)
        @include('livewire.dashboard.store-waiting', ['storeWaiting' => $storeWaiting])
    @endif

    @if ($appointments !== null)
        @include('livewire.dashboard.appointments', ['appointments' => $appointments])
    @endif

    @if ($shows('dashboard.attendance-chart') || $shows('dashboard.fees'))
    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        @if ($shows('dashboard.attendance-chart'))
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
        <x-card :title="$chartTitle" tone="raised" accent="copper" @class(['u-lift', 'xl:col-span-2' => $shows('dashboard.fees'), 'xl:col-span-3' => ! $shows('dashboard.fees')]) data-section="dashboard.attendance-chart">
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
                @can('reports.attendance.students')
                    <a href="{{ route('reports.attendance.students') }}" wire:navigate class="t-label ml-auto pb-2 text-sm text-copper-text underline-offset-4 hover:underline">{{ __('Attendance report') }} →</a>
                @endcan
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


                        @php
                            $longestCode = max(array_map(fn ($r) => mb_strlen((string) $r['code']), $attendance));
                            $tiltLabels = count($attendance) > 8 && $longestCode > 4;
                        @endphp
                        <div></div>
                        <div class="flex justify-around gap-[2px] pt-3" aria-hidden="true">
                            @foreach ($attendance as $row)
                                <span class="flex min-w-0 flex-1 flex-col items-center">
                                    @if ($tiltLabels)
                                        <span class="relative block w-full" style="height: {{ round($longestCode * 0.42 + 1, 2) }}rem">
                                            <span class="absolute top-0 right-1/2 text-sm whitespace-nowrap text-ink-soft" style="transform: rotate(-45deg); transform-origin: 100% 0" title="{{ $row['name'] }}">{{ $row['code'] }}</span>
                                        </span>
                                    @else
                                        <span class="text-sm whitespace-nowrap text-ink-soft">{{ $row['code'] }}</span>
                                    @endif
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
        @endif

        @if ($shows('dashboard.fees'))
        {{-- The story is one number - collected against billed - so it leads,
             and the breakdown is labelled rows rather than a stacked bar: the
             three state colours cannot be told apart by colour alone. --}}
        <x-card :title="__('Fee collection, this session')" tone="raised" accent="amber" class="u-lift" data-section="dashboard.fees">
            @if ($fees['href'])
                <x-slot:action>
                    <x-button variant="ghost" size="sm" :href="$fees['href']" wire:navigate>{{ __('Fee dues') }}</x-button>
                </x-slot:action>
            @endif
            @if ($fees['empty'])
                <p class="text-sm leading-6 text-ink-muted">{{ __('No fee is billed for this session yet. Assign fees on Fees → Setup and the collection shows here.') }}</p>
            @else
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
            @endif
        </x-card>
        @endif
    </div>
    @endif

    @php
        // Still to mark, admissions and coming up share a row; it has as many
        // columns as cards that are on, so one card alone is full width.
        $lowerCount = collect(['dashboard.to-mark', 'dashboard.admissions', 'dashboard.events'])->filter($shows)->count();
    @endphp
    @if ($lowerCount > 0)
    <div @class([
        'grid grid-cols-1 gap-6',
        'lg:grid-cols-2' => $lowerCount === 2,
        'lg:grid-cols-2 xl:grid-cols-3' => $lowerCount === 3,
    ])>
        @if ($shows('dashboard.to-mark'))
        {{-- Live: today's day sheet, the ones still to mark first. Each row
             opens that section's marking grid. --}}
        <x-card :title="__('Attendance still to mark')" tone="raised" accent="copper" class="u-lift" data-section="dashboard.to-mark">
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
        @endif

        @if ($shows('dashboard.admissions'))
        <x-card :title="__('Recent admissions')" tone="raised" accent="amber" class="u-lift" data-section="dashboard.admissions">
            <x-slot:action>
                <x-button variant="ghost" size="sm" :href="route('students.index')" wire:navigate>{{ __('View all') }}</x-button>
            </x-slot:action>

            <p class="-mt-2 mb-3 text-sm text-ink-muted">
                {{ __(':count admitted this session', ['count' => $admissions['session'] ?? 0]) }}
                · {{ __(':count this month', ['count' => $admissions['thisMonth'] ?? 0]) }}
            </p>

            <ul class="-mx-6 flex flex-col">
                @forelse ($admissions['rows'] ?? [] as $row)
                    <li class="border-t border-line-soft first:border-t-0">
                        <a @if ($row['url']) href="{{ $row['url'] }}" wire:navigate @endif class="flex items-center gap-4 px-6 py-3 transition-colors duration-200 hover:bg-surface-alt">
                            <x-person-photo :person="$row['student']" size="sm" />
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate text-body font-medium text-ink">{{ $row['name'] }}</span>
                                <span class="text-sm text-ink-muted">{{ $row['class'] ?: __('No class yet') }}</span>
                            </span>
                            <span class="t-num shrink-0 text-sm text-ink-muted">{{ $row['date'] }}</span>
                        </a>
                    </li>
                @empty
                    <li class="px-6 py-3 text-sm text-ink-muted">{{ __('Nobody has been admitted this session yet.') }}</li>
                @endforelse
            </ul>
        </x-card>
        @endif

        @if ($shows('dashboard.events'))
        {{-- Third of three: on two columns it takes the whole last row. --}}
        <x-card :title="__('Coming up')" tone="raised" accent="stone" @class(['u-lift', 'lg:col-span-2 xl:col-span-1' => $lowerCount === 3]) data-section="dashboard.events">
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
        @endif
    </div>
    @endif

    @if ($shows('dashboard.receipts') || $shows('dashboard.notices'))
    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        @if ($shows('dashboard.receipts'))
        <x-card :title="__('Latest fee receipts')" tone="raised" accent="ink" @class(['u-lift', 'xl:col-span-2' => $shows('dashboard.notices'), 'xl:col-span-3' => ! $shows('dashboard.notices')]) data-section="dashboard.receipts">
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
                        @forelse ($receipts as $row)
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
                        @empty
                            <tr>
                                <td colspan="5" class="px-6 py-6 text-sm text-ink-muted">{{ __('No fee receipt yet this session. Receipts show here as fees are collected.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
        @endif

        @if ($shows('dashboard.notices'))
        <x-card :title="__('Notice board')" tone="raised" accent="copper" @class(['u-lift', 'xl:col-span-3' => ! $shows('dashboard.receipts')]) data-section="dashboard.notices">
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
                        <x-attachment-links :item="$notice" :url="$noticeFiles[$notice->id] ?? null" :empty="null" class="pt-2" />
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
        @endif
    </div>
    @endif

    @if ($visible === [])
        {{-- Never a blank page: say why, and who can change it. --}}
        <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-4 py-6 text-body text-ink-muted" role="status">
            {{ __('Nothing is switched on for your dashboard. The school office can turn its sections on in Settings → Permissions.') }}
        </p>
    @endif
</div>
