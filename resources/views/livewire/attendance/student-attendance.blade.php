{{-- Marking is the page's Edit (Settings -> Permissions). With View alone
     the registers open read-only: no status buttons, no bulk buttons, no
     save bar, and the words never ask anyone to mark. --}}
@php $canMark = Gate::allows('attendance.mark:edit'); @endphp
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Student attendance')"
        :subtitle="$canMark
            ? __('Everybody starts present — tap only who is not. Every change saves itself.')
            : __('Who was present, class by class and day by day.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            {{-- Bringing in attendance kept in Excel writes the register: the page's Edit. --}}
            @if ($canMark)
                <x-button variant="ghost" :href="route('attendance.import')" wire:navigate data-print-hide dusk="import-attendance">{{ __('Import from Excel') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    {{-- One walk-through for picking a section, another for the register
         itself: each shows once, the second on the first section opened. --}}
    <x-guide :id="$guideId" :steps="$guide" />

    {{-- Three choices, in the order a teacher thinks them: which class,
         which section, which day. The list to mark appears under them.

         On a phone, once a section is open the choices fold into one line
         (class · date · Change), so the list starts near the top of the
         screen instead of below a card. Never folded on a closed day: the
         holiday banner inside must stay in view. --}}
    <section
        wire:key="chooser-{{ $class?->id ?? 'none' }}-{{ $section?->id ?? 0 }}-{{ $date }}"
        x-data="{ open: @js(! $class || (bool) $refusal) }"
        class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-3 sm:gap-5 sm:p-6"
        aria-label="{{ __('Choose what to mark') }}"
    >
        @if ($class)
            <div class="flex items-center justify-between gap-3 sm:hidden" x-show="! open">
                <p class="min-w-0 truncate text-body">
                    <span class="font-medium text-ink">{{ $label }}</span>
                    <span class="t-num text-ink-muted"> · {{ $day->format('d/m') }}{{ $day->isToday() ? ' · '.__('today') : '' }}</span>
                </p>
                <x-button variant="ghost" size="sm" x-on:click="open = true">{{ __('Change') }}</x-button>
            </div>
        @endif

        <div :class="open ? 'flex' : 'hidden sm:flex'" class="flex-col gap-4 sm:gap-5">
        <div class="grid grid-cols-2 gap-3 sm:gap-5 lg:max-w-2xl" data-guide="pick">
            <x-form.select
                name="classId"
                :label="__('Class')"
                :options="$classOptions"
                keyed
                :placeholder="__('Choose a class')"
                wire:model.live="classId"
            />
            <div wire:key="sections-{{ $classId ?? 'none' }}">
                <x-form.select
                    name="sectionId"
                    :label="__('Section')"
                    :options="$sectionOptions"
                    keyed
                    :placeholder="$classId ? __('Choose a section') : __('Choose a class first')"
                    wire:model.live="sectionId"
                />
            </div>
        </div>

        <div data-guide="day">
            @include('livewire.attendance.partials.day-bar')
        </div>
        </div>
    </section>

    @if (! $class)
        {{-- ------------------------------------------------ the day sheet --}}
        @php
            $totalSections = $sheet->count();
            $doneSections = $sheet->filter(fn ($row) => $row['marked'] >= $row['total'])->count();
            $marked = $sheet->sum('marked');
            $percentAll = $marked > 0 ? round($sheet->sum(fn ($row) => ($row['percent'] ?? 0) * $row['marked']) / $marked, 1) : null;
        @endphp

        @if ($classId)
            <p class="border-l-[3px] border-l-copper bg-surface-tint px-5 py-3 text-body text-ink-soft">{{ $canMark ? __('Now choose the section to mark.') : __('Now choose the section.') }}</p>
        @endif

        {{-- A white card with a coloured top rule, like every section of the
             page. Amber: the chooser above is copper. Where the day stands
             is its first line; the list below is the detail. --}}
        <x-card :title="__('Or pick from the day’s list')" tone="raised" accent="amber" data-guide="day-list">
            <p class="-mt-2 mb-5 text-sm text-ink-muted">
                <span class="t-num font-medium text-ink">{{ $doneSections }} / {{ $totalSections }}</span> {{ __('sections marked') }}
                @if ($percentAll !== null) · <span class="t-num font-medium text-ink">{{ number_format($percentAll, 1) }}%</span> {{ __('attendance') }} @endif
            </p>

        @if ($sheet->isEmpty())
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('Nobody to mark') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    {{ Gate::allows('students.view:add')
                        ? __('No student is enrolled in a class this session. Admit students and put them in a section, and their sections appear here.')
                        : __('No student is enrolled in a class this session.') }}
                </p>
            </div>
        @else
            {{-- Phone: one line per section - which, how many, done or not -
                 and the whole line opens it. Thirty labelled cards were a
                 minute of scrolling to find Class VII B. --}}
            <ul class="-mx-6 -mb-6 flex flex-col border-t border-line-soft sm:hidden">
                @foreach ($sheet as $row)
                    @php $done = $row['marked'] >= $row['total']; @endphp
                    <li wire:key="sheet-m-{{ $row['class']->id }}-{{ $row['section']?->id ?? 0 }}" class="border-b border-line-soft last:border-b-0">
                        <button type="button" wire:click="open({{ $row['class']->id }}, {{ $row['section']?->id ?? 0 }})" class="u-row flex w-full items-center justify-between gap-3 px-6 py-3 text-left">
                            <span class="min-w-0">
                                <span class="block font-medium text-ink">{{ $row['class']->code }}{{ $row['section'] ? ' / '.$row['section']->name : '' }}</span>
                                <span class="block truncate text-sm text-ink-muted">
                                    {{ $row['class']->name }} · {{ trans_choice('{1}1 on roll|[2,*]:count on roll', $row['total'], ['count' => $row['total']]) }}
                                    @if ($row['percent'] !== null) · <span class="t-num">{{ number_format($row['percent'], 1) }}%</span> @endif
                                </span>
                            </span>
                            @if ($done)
                                <span class="t-overline shrink-0 bg-success-fill px-2 py-1 text-success">{{ __('Done') }}@if ($row['counts']['A']) · {{ $row['counts']['A'] }} A @endif</span>
                            @elseif ($refusal || ! $canMark)
                                <span class="t-overline shrink-0 text-ink-muted">{{ __('View') }} ›</span>
                            @else
                                <span class="t-overline shrink-0 bg-warning-fill px-2 py-1 text-warning">{{ $row['marked'] > 0 ? __(':n of :t', ['n' => $row['marked'], 't' => $row['total']]) : __('Mark') }} ›</span>
                            @endif
                        </button>
                    </li>
                @endforeach
            </ul>

            <div class="hidden overflow-x-auto sm:block md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[44rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('On roll') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Present') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Absent') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Attendance') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sheet as $row)
                            @php
                                $done = $row['marked'] >= $row['total'];
                                $args = $row['class']->id.', '.($row['section']?->id ?? 0);
                            @endphp
                            <tr wire:key="sheet-{{ $row['class']->id }}-{{ $row['section']?->id ?? 0 }}" wire:click="open({{ $args }})" class="u-row cursor-pointer border-b border-line-soft last:border-0">
                                <td class="px-6 py-3 font-medium text-ink" data-cell="identity">
                                    {{ $row['class']->code }}{{ $row['section'] ? ' / '.$row['section']->name : '' }}
                                    <span class="block text-sm font-normal text-ink-muted">{{ $row['class']->name }}</span>
                                </td>
                                <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('On roll') }}">{{ $row['total'] }}</td>
                                <td class="px-4 py-3" data-label="{{ __('State') }}">
                                    @if ($done)
                                        <span class="t-overline bg-success-fill px-2 py-1 text-success">{{ __('Marked') }}@if ($row['updated_at']) · {{ \Illuminate\Support\Carbon::parse($row['updated_at'])->format('H:i') }}@endif</span>
                                    @elseif ($row['marked'] > 0)
                                        <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __(':n of :t', ['n' => $row['marked'], 't' => $row['total']]) }}</span>
                                    @else
                                        <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Pending') }}</span>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 text-ink" data-label="{{ __('Present') }}">{{ $row['marked'] ? $row['counts']['P'] + $row['counts']['L'] + $row['counts']['PL'] : '—' }}</td>
                                <td class="t-num px-4 py-3" data-label="{{ __('Absent') }}">
                                    <span @class(['text-error font-medium' => $row['counts']['A'] > 0, 'text-ink-muted' => $row['counts']['A'] === 0])>{{ $row['marked'] ? $row['counts']['A'] : '—' }}</span>
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Attendance') }}">
                                    @if ($row['percent'] !== null)
                                        <span class="flex items-center gap-3">
                                            <span class="h-1.5 w-20 bg-surface-sunk" role="presentation">
                                                <span class="u-grow-x block h-full bg-copper" style="width: {{ $row['percent'] }}%; --i: {{ $loop->index }}"></span>
                                            </span>
                                            <span class="t-num text-sm text-ink">{{ number_format($row['percent'], 1) }}%</span>
                                        </span>
                                    @else
                                        <span class="text-ink-muted">—</span>
                                    @endif
                                </td>
                                <td class="px-6 py-3" data-cell="actions" x-on:click.stop>
                                    <div class="flex justify-end">
                                        <x-button :variant="$done || ! $canMark ? 'ghost' : 'primary'" size="sm" wire:click="open({{ $args }})">
                                            {{ ! $canMark || ($refusal && ! $done) ? __('View') : ($done ? __('Edit') : __('Mark')) }}
                                        </x-button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        </x-card>
    @else
        {{-- ------------------------------------------- the marking grid --}}
        @php
            // A child whose parent's leave note is approved for the day starts
            // on Leave, not Present - the same default the save uses
            // (AttendanceService::studentDefault).
            $initialMarks = $roster->mapWithKeys(fn ($r) => [$r['enrollment']->student_id => $r['mark']?->status ?? ($r['leave'] ? \App\Support\Attendance\AttendanceStatus::LEAVE : 'P')])->all();
            $initialNotes = $roster->mapWithKeys(fn ($r) => [$r['enrollment']->student_id => ['remark' => $r['mark']?->remark ?? ($r['leave'] ? __('Leave note from parent') : '')]])->all();
            $alreadyMarked = $roster->filter(fn ($r) => $r['mark'] !== null)->count();
            $readOnly = (bool) $refusal || ! $canMark;
        @endphp

        <section
            data-guide="mark"
            wire:key="grid-{{ $date }}-{{ $class->id }}-{{ $section?->id ?? 0 }}"
            x-data="attendanceGrid({ marks: @js((object) $initialMarks), notes: @js((object) $initialNotes), codes: @js($codes), autosave: @js(! $readOnly), marked: @js($alreadyMarked > 0) })"
            data-leave-warning="{{ __('This section has changes that are not saved. Leave anyway?') }}"
            class="flex flex-col gap-6"
            aria-label="{{ __('Mark :class', ['class' => $label]) }}"
        >
            {{-- The register is a white card like every section; the save bar
                 stays outside it so it can pin to the bottom of the screen. --}}
            <x-card :lift="false" tone="raised" accent="copper">
            <div class="flex flex-col gap-6">
            <div class="flex items-start gap-3">
                <x-button variant="ghost" size="sm" wire:click="close" aria-label="{{ __('Back to all sections') }}" data-guide="back">‹ <span class="hidden sm:inline">{{ __('All sections') }}</span></x-button>
                <div class="min-w-0">
                    <h2 class="t-title text-lg leading-6 sm:text-xl sm:leading-7">{{ $class->name }}{{ $section ? ' · '.__('Section :s', ['s' => $section->name]) : '' }}</h2>
                    <p class="text-sm text-ink-muted">
                        {{ trans_choice('{1}1 student|[2,*]:count students', $roster->count(), ['count' => $roster->count()]) }}
                        · {{ ! $canMark
                            ? ($alreadyMarked ? __('marked') : __('not marked yet'))
                            : ($alreadyMarked ? __('marked earlier, you are editing') : __('everybody starts present')) }}
                    </p>
                </div>
            </div>

            @if ($roster->isEmpty())
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody is enrolled in this section this session.') }}</p>
            @elseif (! $canMark && ! $alreadyMarked)
                {{-- Read-only and unmarked: a list of forty "P"s would be a
                     register nobody took. Say so instead. --}}
                <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody has marked this section for this day yet.') }}</p>
            @else
                <div data-guide="bulk">
                    @include('livewire.attendance.partials.grid-toolbar')
                </div>

                {{-- How to use it, said once, in the words a teacher uses. --}}
                @unless ($readOnly)
                    <p class="text-sm text-ink-muted sm:text-sm">
                        <span class="sm:hidden">{{ __('Tap a status under each name · a reason box opens for anyone not present') }}</span>
                        <span class="hidden sm:inline">{{ __('Click a name to switch present and absent. Keyboard: P A L H V R, and ↑ ↓ to move.') }}</span>
                    </p>
                @endunless

                {{-- The roster runs to the card's edges. --}}
                <ol class="-mx-6 flex flex-col border-t border-t-line" data-guide="register">

                    @foreach ($roster as $row)
                        @php
                            $student = $row['enrollment']->student;
                            $id = $student->id;
                            $haystack = mb_strtolower($student->fullName().' '.$student->admission_no.' '.$row['enrollment']->roll_no);
                        @endphp
                        {{-- The left edge carries the state at a glance: red for
                             absent, amber for late / half day / leave. --}}
                        <li
                            wire:key="student-{{ $id }}"
                            tabindex="0"
                            x-show="visible({{ $id }}, @js($haystack))"
                            x-on:keydown="key($event, {{ $id }})"
                            :class="marks[{{ $id }}] === 'A' ? 'border-l-error' : (isOther({{ $id }}) ? 'border-l-warning' : 'border-l-transparent')"
                            class="u-row flex flex-col gap-2.5 border-b border-l-[3px] border-b-line-soft px-5 py-3 outline-none last:border-b-0 focus-visible:bg-surface-tint sm:gap-2 sm:px-6"
                        >
                            {{-- Phone: name, then the buttons under it across the
                                 full width, then the reason - a card read top to
                                 bottom. Wider: name and buttons share a line. --}}
                            <div class="flex flex-col gap-2.5 sm:flex-row sm:items-center sm:gap-3">
                                {{-- The whole name block also flips present and
                                     absent, for the teacher who taps the name. --}}
                                <button
                                    type="button"
                                    x-on:click="toggle({{ $id }})"
                                    class="flex min-w-0 flex-1 items-center gap-3 text-left disabled:cursor-default"
                                    aria-label="{{ __('Switch :name between present and absent', ['name' => $student->fullName()]) }}"
                                    @disabled($readOnly)
                                >
                                    <span class="t-num w-6 shrink-0 text-sm text-ink-muted">{{ $row['enrollment']->roll_no ?? '·' }}</span>
                                    <x-student-photo :student="$student" size="sm" class="hidden sm:block" />
                                    <span class="min-w-0">
                                        <span class="flex min-w-0 items-center"><span class="truncate text-body font-medium" :class="marks[{{ $id }}] === 'A' ? 'text-error' : 'text-ink'">{{ $student->fullName() }}</span><x-rte-badge :student="$student" class="ml-1 shrink-0" /></span>
                                        <span class="t-num block truncate text-sm text-ink-muted">{{ $student->admission_no }}@if ($row['leave']) · <span class="font-sans">{{ __('Leave note approved') }}</span>@endif</span>
                                    </span>
                                </button>

                                @include('livewire.attendance.partials.status-picker', ['id' => $id, 'name' => $student->fullName()])
                            </div>

                            {{-- A reason, under the buttons, when there is
                                 something to explain. --}}
                            <div class="sm:pl-[4.5rem]" x-show="marks[{{ $id }}] !== 'P'" x-cloak>
                                <input
                                    type="text"
                                    maxlength="120"
                                    x-model="notes[{{ $id }}].remark"
                                    placeholder="{{ __('Reason (optional)') }}"
                                    aria-label="{{ __('Reason for :name', ['name' => $student->fullName()]) }}"
                                    class="u-input py-1.5 text-sm sm:max-w-sm"
                                    @disabled($readOnly)
                                />
                            </div>
                        </li>
                    @endforeach
                </ol>

                <p class="-mt-6 border-t border-line pt-4 text-sm text-ink-muted" x-show="filtered" x-cloak>
                    {{ __('Filtered — the rows hidden are still saved with the rest.') }}
                </p>
            @endif
            </div>
            </x-card>

            @unless ($roster->isEmpty() || $readOnly)
                @include('livewire.attendance.partials.save-bar', ['readyLabel' => __('Everyone present — save')])
            @endunless
        </section>
    @endif
</div>
