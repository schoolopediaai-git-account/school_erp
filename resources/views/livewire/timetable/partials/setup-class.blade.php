{{--
 | Timetable setup for the open class, on one screen (setup.blade.php): how
 | its week is used, a Quick start (fill the periods evenly, or copy another
 | class), the section's class teacher and classroom, and a row per subject
 | with its periods a week and its teacher. Room, time of day, double periods
 | and most in one day show as columns only when "More options" is ticked.
 |
 | Teachers are chosen right here by somebody who may edit Class teachers
 | ($canPickTeachers); everybody else sees the names.
--}}
@php
    $sec = $open;
    $sectionName = $sec['section'] ? __('Section :name', ['name' => $sec['section']->name]) : $plan['class']->name;
    $teachersPage = Gate::allows('academics.teachers')
        ? route('academics.teachers', ['class' => $plan['class']->id, 'section' => $sec['key']])
        : null;
    // Only the subjects this section is taught: Biology shows on XI Science,
    // not on XI Arts. Periods a week stay the class's own.
    $rows = $plan['subjects']->filter(fn ($row) => in_array($row['subject']->id, $sec['subject_ids'], true))->values();
    // The week box reads the open section's own periods when sections differ.
    $given = $sec['planned'];
    $free = $plan['capacity'] - $given;
    $pct = $plan['capacity'] ? min(100, (int) round($given / $plan['capacity'] * 100)) : 0;
    // "Show me how" points at the teacher of the first subject with periods.
    $firstOn = $rows->first(fn ($row) => $row['periods'] > 0)['subject']->id ?? null;
    $defaultMax = \App\Models\TeacherLimit::defaults()['max_per_week'];

    // Teachers who already teach a subject first, marked.
    $optionsFor = function (int $subjectId) use ($teachers) {
        [$can, $rest] = $teachers->partition(fn ($t) => $t->canTeach->contains('id', $subjectId));

        return $can->mapWithKeys(fn ($t) => [$t->id => $t->fullName().' — '.__('teaches it')])
            ->union($rest->mapWithKeys(fn ($t) => [$t->id => $t->fullName()]))
            ->all();
    };
    $columns = $advanced ? 7 : 3;
@endphp

{{-- ------------------------------------------------ the week it fits --}}
<div class="u-hover-shadow flex flex-col gap-3 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-6" data-guide="week">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <p class="text-body leading-6 text-ink-soft">
            @if ($plan['schedule'])
                {!! __('This class has :n periods a week. Given out: :given. Free: :free.', [
                    'n' => '<strong class="t-num text-ink">'.$plan['capacity'].'</strong>',
                    'given' => '<strong class="t-num text-ink">'.$given.'</strong>',
                    'free' => '<strong class="t-num text-ink">'.max(0, $free).'</strong>',
                ]) !!}
                <a href="{{ route('settings.bell-timings', ['timing' => $plan['schedule']->id]) }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ __('See bell timing') }}</a>
            @else
                {{ __('No bell timing yet, so the system cannot tell how many periods fit a week.') }}
                <a href="{{ route('settings.bell-timings') }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ __('Set one up') }}</a>
            @endif
        </p>
        <p class="t-num text-3xl leading-none font-medium text-ink" title="{{ __('Periods given out of periods in the week') }}">{{ $given }}<span class="text-lg text-ink-muted"> / {{ $plan['capacity'] }}</span></p>
    </div>

    <div class="h-2 w-full bg-surface-sunk" role="presentation">
        <div @class(['u-grow-x h-full', 'bg-copper' => $free > 0, 'bg-success' => $free === 0, 'bg-error' => $free < 0]) style="width: {{ $pct }}%"></div>
    </div>

    @if ($free < 0)
        <p class="text-sm font-medium text-error">{{ __('Too many by :n. Take some off.', ['n' => -$free]) }}</p>
    @elseif ($plan['schedule'] && $given === 0 && $canEdit)
        <p class="text-sm text-ink-soft">{{ __('Nothing given out yet. Use Quick start below, or press + beside a subject.') }}</p>
    @endif
</div>

{{-- A head start: an even share of the week, or the same as a class already done. --}}
@if ($canEdit && $rows->isNotEmpty())
    <div x-data="{ from: '' }" data-guide="quick-start" class="flex flex-col gap-4 border border-dashed border-line-strong px-4 py-4 sm:px-6">
        <div class="flex flex-col gap-1">
            <p class="font-medium text-ink">{{ __('Quick start') }}</p>
            <p class="text-sm text-ink-muted">{{ __('Fill the periods in one go, then change only what is different.') }}</p>
        </div>
        <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end sm:gap-4">
            <x-button
                variant="ghost"
                dusk="fill-periods"
                wire:loading.attr="disabled"
                wire:target="fillLoads"
                x-on:click="appConfirm({ title: {{ Js::from(__('Fill periods for me?')) }}, message: {{ Js::from(__('The :n periods of the week are shared evenly between the subjects of :class. Periods already set here are replaced.', ['n' => $plan['capacity'], 'class' => $plan['class']->name])) }}, confirmLabel: {{ Js::from(__('Fill periods')) }}, element: $el }).then((ok) => ok && $wire.fillLoads())"
            >{{ __('Fill periods for me') }}</x-button>

            @if ($otherClasses)
                <span class="t-label text-sm text-ink-muted sm:pb-3">{{ __('or') }}</span>
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <select x-model="from" aria-label="{{ __('Copy from class') }}" class="h-12 border border-line-strong bg-surface-raised px-3 text-body text-ink sm:w-48">
                        <option value="">{{ __('Same as class…') }}</option>
                        @foreach ($otherClasses as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    <x-button
                        variant="ghost"
                        x-bind:disabled="! from"
                        x-on:click="if (from) appConfirm({ message: {{ Js::from(__('Copy the periods of the chosen class onto :class? Periods already set here are replaced.', ['class' => $plan['class']->name])) }}, element: $el }).then((ok) => ok && $wire.copyFrom(from))"
                    >{{ __('Copy') }}</x-button>
                </div>
            @endif
        </div>
    </div>
@endif

{{-- ------------------------------------------------ which section --}}
@if ($manySections)
    <div class="flex flex-col gap-2">
        <p class="t-overline text-ink-muted">{{ __('Section') }}</p>
        <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Section') }}">
            @foreach ($plan['sections'] as $row)
                @php
                    $gaps = $row['missing'] + ($row['class_teacher'] ? 0 : 1);
                    $isOpen = $sec['key'] === $row['key'];
                @endphp
                <button type="button" wire:click="$set('sectionKey', {{ $row['key'] }})" aria-pressed="{{ $isOpen ? 'true' : 'false' }}"
                    title="{{ $gaps ? trans_choice('{1}1 teacher needed|[2,*]:count teachers needed', $gaps, ['count' => $gaps]) : __('Done') }}"
                    @class(['t-label flex h-10 min-w-16 items-center justify-center gap-2 border px-4 text-sm transition-colors', 'border-copper bg-copper text-ink-invert' => $isOpen, 'border-line-strong text-ink hover:bg-surface-tint' => ! $isOpen])>
                    {{ $row['section']?->name ?? __('Class') }}
                    @if ($gaps)
                        <span @class(['px-1 text-sm', 'bg-warning-fill text-warning' => ! $isOpen])>{{ $gaps }}</span>
                    @else
                        <span>&check;</span>
                    @endif
                </button>
            @endforeach
        </div>
    </div>
@endif

{{-- ------------------------------------ class teacher and classroom --}}
<div class="grid grid-cols-1 gap-4 border border-line bg-surface-raised p-4 sm:grid-cols-2 sm:p-6" data-guide="head" wire:key="head-{{ $plan['class']->id }}-{{ $sec['key'] }}">
    <div class="flex flex-col gap-1">
        @if ($canPickTeachers)
            <div @class(['[&_button]:border-b-warning' => ! $sec['class_teacher']])>
                <x-form.select
                    name="classTeacher"
                    :label="$manySections ? __('Class teacher of :section', ['section' => $sectionName]) : __('Class teacher')"
                    keyed
                    search-threshold="0"
                    :placeholder="__('Choose a teacher')"
                    :options="$teachers->mapWithKeys(fn ($t) => [$t->id => isset($classTeacherOf[$t->id]) && $t->id !== $sec['class_teacher']?->id
                        ? $t->fullName().' — '.__('already class teacher of :section', ['section' => $classTeacherOf[$t->id]])
                        : $t->fullName()])->all()"
                    wire:model.live="classTeacher"
                />
            </div>
        @else
            <span class="t-overline text-ink-muted">{{ $manySections ? __('Class teacher of :section', ['section' => $sectionName]) : __('Class teacher') }}</span>
            <p class="py-2">
                @if ($sec['class_teacher'])
                    <span class="font-medium text-ink">{{ $sec['class_teacher']->fullName() }}</span>
                @else
                    <span class="font-medium text-warning">{{ __('Not chosen yet') }}</span>
                @endif
            </p>
        @endif
        <p class="text-sm text-ink-muted">
            {{ __('Takes the first period each day.') }}
            @if ($teachersPage)
                <a href="{{ $teachersPage }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ __('Open Class teachers page') }}</a>
            @endif
        </p>
    </div>
    <div class="flex flex-col gap-1">
        @if ($sec['section'])
            @php
                $roomOptions = $classrooms->filter(fn ($room) => $room->isClassroom())
                    ->filter(fn ($room) => $room->id === $sec['room_id'] || ! in_array($room->id, $taken, true))
                    ->mapWithKeys(fn ($room) => [$room->id => $room->name])->all();
            @endphp
            <x-form.select
                :name="'homeRoomOf.'.$sec['key']"
                :label="__('Classroom (optional)')"
                keyed
                :placeholder="__('No room')"
                :options="$roomOptions"
                :disabled="! $canEdit"
                wire:model.live="homeRoomOf.{{ $sec['key'] }}"
            />
            <p class="text-sm text-ink-muted">{{ __('The room this section sits in.') }}</p>
        @else
            <p class="text-sm text-ink-muted">{{ __('Add a section to give it a room') }}</p>
        @endif
    </div>
</div>

{{-- ----------------------------------------------- a row per subject --}}
@if ($rows->isEmpty())
    <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6">
        <p class="text-body text-ink-soft">{{ $plan['subjects']->isEmpty() ? __('No subjects on this class are marked for the timetable.') : __('No subjects of this class are taught in this section.') }}</p>
        <a href="{{ route('settings.subjects') }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ __('Open subjects') }}</a>
    </div>
@else
    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap items-center gap-x-6 gap-y-1">
            <label class="flex min-h-10 items-center gap-2 text-sm text-ink-soft" data-guide="more">
                <input type="checkbox" wire:model.live="advanced" class="h-4 w-4 accent-copper" />
                {{ __('More options') }}
            </label>
        </div>

        <div class="overflow-x-auto border border-line bg-surface-raised">
            {{-- data-stack: a card per subject below 768, each picker under the name. --}}
            <table class="w-full border-collapse text-body" data-stack>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted sm:px-6">{{ __('Subject') }}</th>
                        <th class="t-overline px-3 py-3 font-medium text-ink-muted">{{ __('Periods a week') }}</th>
                        <th class="t-overline min-w-56 px-3 py-3 font-medium text-ink-muted">{{ $manySections ? __('Teacher — :section', ['section' => $sectionName]) : __('Teacher') }}</th>
                        @if ($advanced)
                            <th class="t-overline min-w-44 px-3 py-3 font-medium text-ink-muted">{{ __('Room') }}</th>
                            <th class="t-overline min-w-36 px-3 py-3 font-medium text-ink-muted">{{ __('Time of day') }}</th>
                            <th class="t-overline min-w-32 px-3 py-3 font-medium text-ink-muted">{{ __('Double periods') }}</th>
                            <th class="t-overline min-w-28 px-3 py-3 pr-6 font-medium text-ink-muted">{{ __('Most in one day') }}</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php
                            $s = $row['subject'];
                            $on = $row['periods'] > 0;
                            $current = $sec['teachers'][$s->id] ?? null;
                        @endphp
                        <tr wire:key="subj-{{ $plan['class']->id }}-{{ $sec['key'] }}-{{ $s->id }}" @class(['u-row border-b border-line-soft align-top last:border-0', 'bg-surface-alt' => ! $on])>
                            <td class="px-4 py-3 sm:px-6" data-cell="identity">
                                <span @class(['block font-medium', 'text-ink' => $on, 'text-ink-muted' => ! $on])>{{ $s->name }}</span>
                                <x-subject-tag :subject="$s" />
                                @unless ($on)
                                    <span class="block text-sm text-ink-muted">{{ __('Not in the timetable') }}</span>
                                @endunless
                            </td>

                            <td class="px-3 py-2" data-label="{{ __('Periods a week') }}" @if ($loop->first) data-guide="periods" @endif>
                                @if ($canEdit)
                                    <div class="flex items-center">
                                        <button type="button" wire:click="stepPeriods({{ $s->id }}, -1)" class="flex h-10 w-10 items-center justify-center border border-line-strong text-lg text-ink transition-colors hover:border-copper hover:bg-surface-tint disabled:opacity-40" @disabled(! $on) aria-label="{{ __('One period fewer of :subject', ['subject' => $s->name]) }}">−</button>
                                        <span class="t-num flex h-10 w-12 items-center justify-center border-y border-line-strong text-lg font-medium text-ink">{{ $row['periods'] }}</span>
                                        <button type="button" wire:click="stepPeriods({{ $s->id }}, 1)" class="flex h-10 w-10 items-center justify-center border border-line-strong text-lg text-ink transition-colors hover:border-copper hover:bg-surface-tint" aria-label="{{ __('One period more of :subject', ['subject' => $s->name]) }}">+</button>
                                    </div>
                                @else
                                    <span class="t-num flex h-10 w-12 items-center justify-center border border-line-strong text-lg font-medium text-ink">{{ $row['periods'] }}</span>
                                @endif
                            </td>

                            @if ($on)
                                <td class="px-3 py-2" data-label="{{ __('Teacher') }}" @if ($s->id === $firstOn) data-guide="teacher" @endif>
                                    @if ($canPickTeachers)
                                        <div @class(['[&_button]:border-b-warning' => ! $current])>
                                            <x-form.select
                                                :name="'teacherOf.'.$s->id"
                                                :label="__(':subject teacher', ['subject' => $s->name])"
                                                hide-label
                                                keyed
                                                search-threshold="0"
                                                :placeholder="__('Choose a teacher')"
                                                :options="$optionsFor($s->id)"
                                                wire:model.live="teacherOf.{{ $s->id }}"
                                            />
                                        </div>
                                    @elseif ($current)
                                        <span class="block py-1 text-ink">{{ $current->fullName() }}</span>
                                    @else
                                        <span class="block py-1 font-medium text-warning">{{ __('Not chosen yet') }}</span>
                                    @endif
                                    @if ($current)
                                        <span class="t-num block pt-1 text-sm text-ink-muted">{{ __(':n of :max periods', ['n' => $loads[$current->id]['periods'] ?? 0, 'max' => $loads[$current->id]['limits']['max_per_week'] ?? $defaultMax]) }}</span>
                                    @endif
                                </td>

                                @if ($advanced)
                                    <td class="px-3 py-2" data-label="{{ __('Room') }}">
                                        <x-form.select
                                            name="room-kind-{{ $s->id }}"
                                            :label="__('Room for :subject', ['subject' => $s->name])"
                                            hide-label
                                            :options="collect($roomKinds)->except('CLASSROOM')->all()"
                                            :selected="$row['room_kind']"
                                            :placeholder="__('Own classroom')"
                                            :disabled="! $canEdit"
                                            wire:change="setRule({{ $s->id }}, 'room_kind', $event.target.value)"
                                        />
                                    </td>
                                    <td class="px-3 py-2" data-label="{{ __('Time of day') }}">
                                        <x-form.select
                                            name="prefer-{{ $s->id }}"
                                            :label="__('Time of day for :subject', ['subject' => $s->name])"
                                            hide-label
                                            :options="$preferences"
                                            :selected="$row['prefer']"
                                            required
                                            :disabled="! $canEdit"
                                            wire:change="setRule({{ $s->id }}, 'prefer', $event.target.value)"
                                        />
                                    </td>
                                    <td class="px-3 py-2" data-label="{{ __('Double periods') }}">
                                        <x-form.select
                                            name="double-{{ $s->id }}"
                                            :label="__('Double periods of :subject', ['subject' => $s->name])"
                                            hide-label
                                            :options="collect(range(0, intdiv($row['periods'], 2)))->mapWithKeys(fn (int $n) => [$n => $n === 0 ? __('None') : $n])->all()"
                                            :selected="$row['double']"
                                            keyed
                                            required
                                            :disabled="! $canEdit"
                                            wire:change="setRule({{ $s->id }}, 'double_periods', $event.target.value)"
                                        />
                                    </td>
                                    <td class="px-3 py-2 pr-6" data-label="{{ __('Most in one day') }}">
                                        <x-form.select
                                            name="max-per-day-{{ $s->id }}"
                                            :label="__('Most periods of :subject in one day', ['subject' => $s->name])"
                                            hide-label
                                            :options="[1 => 1, 2 => 2, 3 => 3]"
                                            :selected="$row['max_per_day']"
                                            keyed
                                            required
                                            :disabled="! $canEdit"
                                            wire:change="setRule({{ $s->id }}, 'max_per_day', $event.target.value)"
                                        />
                                    </td>
                                @endif
                            @else
                                {{-- No periods: nothing to teach or place yet. --}}
                                <td colspan="{{ $columns - 2 }}" class="px-3 py-3 text-sm text-ink-muted" data-label="{{ __('Teacher') }}">{{ $canEdit ? __('Press + to give it periods.') : __('No periods yet.') }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="text-sm text-ink-muted">
            {{ __('Under a teacher\'s name: their periods in a week, out of the most they can take. A subject with 0 periods stays on the report card but not in the timetable.') }}
            @if ($advanced)
                {{ __('Double periods: two periods one after the other, for a practical. Most in one day: 1 spreads the subject over the week.') }}
            @endif
        </p>
    </div>
@endif

{{-- ----------------------------- where this class stands, what next --}}
<div data-guide="next" @class([
    'flex flex-col gap-3 border-l-[3px] px-5 py-4 sm:flex-row sm:items-center sm:justify-between',
    'border-l-success bg-success-fill' => $classReady,
    'border-l-warning bg-warning-fill' => ! $classReady,
])>
    <p class="text-body text-ink">
        @if ($classReady && $allReady)
            &check; {{ __('Every class is done — make the timetable now.') }}
        @elseif ($classReady)
            &check; {{ __(':class is done.', ['class' => $plan['class']->name]) }}
        @else
            {{ __('Still needed for :class:', ['class' => $plan['class']->name]) }}
            {{ collect([
                $plan['planned'] === 0 ? __('periods for the subjects') : null,
                $plan['capacity'] - $plan['planned'] < 0 ? __('fewer periods') : null,
                $missingTeachers ? trans_choice('{1}1 subject teacher|[2,*]:count subject teachers', $missingTeachers, ['count' => $missingTeachers]) : null,
                $missingClassTeachers ? trans_choice('{1}1 class teacher|[2,*]:count class teachers', $missingClassTeachers, ['count' => $missingClassTeachers]) : null,
            ])->filter()->join(', ', ' '.__('and').' ') }}.
        @endif
    </p>
    <div class="flex shrink-0 flex-wrap gap-2">
        @if ($allReady)
            <x-button :href="route('timetable.generate')" wire:navigate>{{ __('Make the timetable') }} &rarr;</x-button>
        @elseif ($classReady)
            <x-button wire:click="nextClass" wire:loading.attr="disabled" wire:target="nextClass">{{ __('Next class') }} &rarr;</x-button>
        @endif
    </div>
</div>
