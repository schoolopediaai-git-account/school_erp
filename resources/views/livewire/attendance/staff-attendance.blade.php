{{-- Marking is the page's Edit (Settings -> Permissions). With View alone
     the register opens read-only: no status buttons, no times, no save bar. --}}
@php $canMark = Gate::allows('attendance.staff.mark:edit'); @endphp
<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Staff attendance')"
        :subtitle="$canMark
            ? __('Everybody starts present — long leave starts on leave. Every change saves itself.')
            : __('Who was in, day by day.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($canMark)
                <x-button variant="ghost" :href="route('attendance.staff.import')" wire:navigate data-print-hide dusk="import-from-excel">{{ __('Import from Excel') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="staff-attendance" :steps="$guide" />

    {{-- Staff is one register a day: pick the day and mark. --}}
    <section class="u-hover-shadow border border-line border-t-[3px] border-t-copper bg-surface-raised p-3 sm:p-6" aria-label="{{ __('Choose the day') }}" data-guide="day">
        @include('livewire.attendance.partials.day-bar')
    </section>

    @php
        $initialMarks = $roster->mapWithKeys(fn ($r) => [
            $r['staff']->id => $r['mark']?->status
                ?? ($r['leave'] ? ($r['leave']->half_day ? 'H' : 'LV') : ($r['staff']->status === 'ON_LEAVE' ? 'LV' : 'P')),
        ])->all();
        $initialNotes = $roster->mapWithKeys(fn ($r) => [$r['staff']->id => [
            'remark' => $r['mark']?->remark ?? '',
            'check_in' => $r['mark']?->checkIn() ?? '',
            'check_out' => $r['mark']?->checkOut() ?? '',
        ]])->all();
        $alreadyMarked = $roster->filter(fn ($r) => $r['mark'] !== null)->count();
        $readOnly = (bool) $refusal || ! $canMark;
    @endphp

    <section
        wire:key="staff-grid-{{ $date }}"
        x-data="attendanceGrid({ marks: @js((object) $initialMarks), notes: @js((object) $initialNotes), codes: @js($codes), autosave: @js(! $readOnly), marked: @js($alreadyMarked > 0) })"
        data-leave-warning="{{ __('The staff register has changes that are not saved. Leave anyway?') }}"
        class="flex flex-col gap-3"
        aria-label="{{ __('Staff register') }}"
    >
        {{-- The controls and the register are one white card. The save bar
             stays outside it, still inside the attendanceGrid scope, so it keeps
             pinning to the bottom while the list scrolls. --}}
        <x-card :lift="false" :title="__('Staff register')" tone="raised" accent="copper">
            <div class="flex flex-col gap-5">
                <p class="-mt-2 text-sm text-ink-muted">
                    {{ trans_choice('{0}Nobody on the staff roll|{1}1 person on the roll|[2,*]:count people on the roll', $roster->count(), ['count' => $roster->count()]) }}
                    · {{ ! $canMark
                        ? ($alreadyMarked ? __('marked') : __('not marked yet'))
                        : ($alreadyMarked ? __('marked earlier, you are editing') : __('everybody starts present')) }}
                </p>

                @if ($roster->isNotEmpty() && ! $canMark && ! $alreadyMarked)
                    {{-- Read-only and unmarked: a register of "P"s would be one
                         nobody took. Say so instead. --}}
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody has marked the staff register for this day yet.') }}</p>
                @elseif ($roster->isNotEmpty())
                    @include('livewire.attendance.partials.grid-toolbar')

                    {{-- The whole staff's usual times in one go, into empty boxes
                         only - a paper register copied in a minute, and the one who
                         came late keeps their own time. --}}
                    @unless ($readOnly)
                        <div class="flex flex-wrap items-end gap-x-3 gap-y-2 border border-line-soft bg-surface-alt px-3 py-2.5" data-guide="same-times">
                            <p class="t-overline w-full text-ink-muted sm:w-auto sm:pb-2">{{ __('Same time for everyone in') }}</p>
                            @foreach (['bulkIn' => __('In'), 'bulkOut' => __('Out')] as $prop => $bulkLabel)
                                @include('livewire.attendance.partials.clock-field', [
                                    'read' => $prop,
                                    'write' => "{$prop} = v",
                                    'label' => $bulkLabel,
                                ])
                            @endforeach
                            <x-button variant="ghost" size="sm" x-on:click="fillTimes()" x-bind:disabled="! bulkIn && ! bulkOut">{{ __('Fill empty') }}</x-button>
                            <span class="pb-2 text-sm text-ink-muted" x-show="filled !== ''" x-cloak x-text="filled === 0 ? @js(__('Nothing empty to fill')) : filled + ' ' + @js(__('times filled'))"></span>
                        </div>
                    @endunless

                    @unless ($readOnly)
                        <p class="text-sm text-ink-muted sm:text-sm">
                            <span class="sm:hidden">{{ __('Tap a status under each name · OD is on duty · times are optional') }}</span>
                            <span class="hidden sm:inline">{{ __('Click a name to switch present and absent. Keyboard: P A L H V O, and ↑ ↓ to move.') }}</span>
                        </p>
                    @endunless

                    <ol class="-mx-6 flex flex-col border-t border-line-soft" data-guide="register">
                        @foreach ($roster as $row)
                            @php
                                $person = $row['staff'];
                                $id = $person->id;
                                $haystack = mb_strtolower($person->fullName().' '.$person->employee_code.' '.$person->postLabel());
                            @endphp
                            <li
                                wire:key="staff-{{ $id }}"
                                tabindex="0"
                                x-show="visible({{ $id }}, @js($haystack))"
                                x-on:keydown="key($event, {{ $id }})"
                                :class="marks[{{ $id }}] === 'A' ? 'border-l-error' : (isOther({{ $id }}) ? 'border-l-warning' : 'border-l-transparent')"
                                class="u-row flex flex-col gap-2.5 border-b border-l-[3px] border-b-line-soft px-3 py-3 outline-none focus-visible:bg-surface-tint sm:gap-2 sm:px-6"
                            >
                                {{-- Phone: name, the buttons under it across the full
                                     width, then the reason and times. Wider: name and
                                     buttons share a line. --}}
                                <div class="flex flex-col gap-2.5 sm:flex-row sm:items-center sm:gap-3">
                                    <button
                                        type="button"
                                        x-on:click="toggle({{ $id }})"
                                        class="flex min-w-0 flex-1 items-center gap-3 text-left disabled:cursor-default"
                                        aria-label="{{ __('Switch :name between present and absent', ['name' => $person->fullName()]) }}"
                                        @disabled($readOnly)
                                    >
                                        <x-person-photo :person="$person" size="sm" class="hidden sm:block" />
                                        <span class="min-w-0">
                                            <span class="block truncate text-body font-medium" :class="marks[{{ $id }}] === 'A' ? 'text-error' : 'text-ink'">{{ $person->fullName() }}</span>
                                            <span class="block truncate text-sm text-ink-muted">
                                                <span class="t-num">{{ $person->employee_code }}</span> · {{ $person->postLabel() }}
                                                @if ($row['leave']) · <span class="text-warning">{{ $row['leave']->leaveType?->name }} {{ __('approved') }}</span>
                                                @elseif ($person->status === 'ON_LEAVE') · {{ __('On long leave') }} @endif
                                            </span>
                                        </span>
                                    </button>

                                    {{-- Attendance by location: how the day was made, and
                                         the day's ins and outs in a drawer. --}}
                                    @php $sent = $eventCounts[$id] ?? 0; @endphp
                                    @if ($sent > 0 || in_array($row['mark']?->source, [\App\Models\StaffAttendance::SOURCE_LOCATION, \App\Models\StaffAttendance::SOURCE_FACE], true) || $row['mark']?->check_out_auto)
                                        <div class="flex flex-wrap items-center gap-2 sm:shrink-0" data-location="{{ $id }}">
                                            @include('livewire.attendance.partials.location-badges', ['mark' => $row['mark'], 'timings' => $timings])
                                            @if ($sent > 0)
                                                <x-button
                                                    variant="ghost" size="sm" type="button"
                                                    x-on:click.stop="$dispatch('show-staff-day-locations', { staffId: {{ $id }}, date: '{{ $day->toDateString() }}' })"
                                                    aria-label="{{ __('In / out list of :name', ['name' => $person->fullName()]) }}"
                                                    dusk="in-out-{{ $id }}"
                                                >{{ __('In / out (:n)', ['n' => $sent]) }}</x-button>
                                            @endif
                                        </div>
                                    @endif

                                    @include('livewire.attendance.partials.status-picker', ['id' => $id, 'name' => $person->fullName()])
                                </div>

                                {{-- Under the buttons: the times for anybody who came in,
                                     and a reason for anything but a plain present. --}}
                                <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:pl-[3.75rem]">
                                    <div class="sm:order-2 sm:max-w-sm sm:flex-1" x-show="marks[{{ $id }}] !== 'P'" x-cloak>
                                        <input
                                            type="text"
                                            maxlength="120"
                                            x-model="notes[{{ $id }}].remark"
                                            placeholder="{{ __('Reason (optional)') }}"
                                            aria-label="{{ __('Reason for :name', ['name' => $person->fullName()]) }}"
                                            class="u-input py-1.5 text-sm"
                                            @disabled($readOnly)
                                        />
                                    </div>

                                    {{-- Typed times with a "Now" beside each, one line
                                         on a phone too - no clock wheel to spin. --}}
                                    <div class="flex flex-wrap items-end gap-x-4 gap-y-2 sm:order-1" x-show="! ['A', 'LV'].includes(marks[{{ $id }}])">
                                        @include('livewire.attendance.partials.time-field', ['field' => 'check_in', 'label' => __('In')])
                                        @include('livewire.attendance.partials.time-field', ['field' => 'check_out', 'label' => __('Out')])
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ol>

                    <p class="text-sm text-ink-muted" x-show="filtered" x-cloak>
                        {{ __('Filtered — the rows hidden are still saved with the rest.') }}
                    </p>
                @endif
            </div>
        </x-card>

        @if ($roster->isNotEmpty())
            @unless ($readOnly)
                @include('livewire.attendance.partials.save-bar', ['readyLabel' => __('Save the register as shown')])
            @endunless
        @endif
    </section>

    {{-- One person's ins and outs for the day, opened from a row. --}}
    <livewire:attendance.staff-day-locations wire:key="staff-day-locations" />
</div>
