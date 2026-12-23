@php
    $classColours = ['bg-amber-fill', 'bg-surface-tint', 'bg-success-fill', 'bg-surface-sunk', 'bg-warning-fill', 'bg-error-fill'];
    // One tint a class, so a mixed hall shows at a glance that no two sit together.
    $tintOf = fn (int $classId) => $classColours[$classId % count($classColours)];
    // Without Edit the rooms and seats are shown, never changed.
    $canEdit = Gate::allows('exams.seating:edit');
@endphp

<div class="flex flex-col gap-5 sm:gap-8">
    <x-page-header
        :title="__('Seat plan')"
        :subtitle="__('Where every student sits on an exam day. Pick the rooms, seat everybody, then print it for the hall doors.')"
        data-print-hide
    />

    @if ($exams->isEmpty())
        <div class="flex flex-col items-start gap-3 border border-dashed border-line bg-surface-raised px-5 py-10">
            <p class="text-body text-ink-muted">{{ __('Seats are planned once an exam’s date sheet is out, and no exam this session has one yet.') }}</p>
        </div>
    @else
        <section data-print-hide class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:flex-row sm:items-end sm:gap-6 sm:p-5" aria-label="{{ __('Which exam and day') }}">
            <div class="sm:max-w-md sm:flex-1" wire:key="seat-exam-{{ $examId }}">
                <x-form.select name="examId" :label="__('Exam')" keyed wire:model.live="examId"
                    :options="$exams->mapWithKeys(fn ($e) => [$e->id => $e->name.' — '.$e->dateLabel()])->all()" />
            </div>
            @if ($days->isNotEmpty())
                <div class="sm:w-64" wire:key="seat-day-{{ $examId }}">
                    <x-form.select name="day" :label="__('Day')" keyed wire:model.live="day"
                        :options="$days->mapWithKeys(fn ($d) => [$d => $seating->dayLabel($d)])->all()" />
                </div>
            @endif
            @if ($day !== '')
                <p class="text-body text-ink-soft sm:ml-auto sm:pb-2">
                    <span class="t-num text-heading text-ink">{{ $needed }}</span> {{ __('students sit a paper') }}
                    @if ($layout)
                        <span class="block text-sm {{ $layout['seated'] === $needed ? 'text-success' : 'text-warning' }}">
                            {{ __(':seated seated', ['seated' => $layout['seated']]) }}
                        </span>
                    @endif
                </p>
            @endif
        </section>

        @if ($days->isEmpty())
            <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('No paper in :exam has a date yet.', ['exam' => $exam?->name]) }}</p>
        @else
            <div data-print-hide class="flex w-full border border-line-strong bg-surface-raised sm:w-fit" role="tablist">
                @foreach (['rooms' => __('Rooms'), 'seats' => __('Seats'), 'classes' => __('Class-wise')] as $key => $text)
                    <button type="button" role="tab" wire:click="setView('{{ $key }}')" aria-selected="{{ $view === $key ? 'true' : 'false' }}"
                        @class([
                            't-label flex h-11 flex-1 items-center justify-center px-5 transition-colors sm:flex-none',
                            'bg-copper text-ink-invert' => $view === $key,
                            'text-ink-muted hover:bg-surface-tint hover:text-ink' => $view !== $key,
                        ])>{{ $text }}</button>
                @endforeach
            </div>

            {{-- ================================================== rooms --}}
            @if ($view === 'rooms')
                <x-card :lift="false" tone="raised" accent="amber" :title="__('Rooms for this day')">
                    <div class="flex flex-col gap-5">
                        <p class="-mt-2 text-sm leading-6 text-ink-muted">{{ __('Tick the rooms in the order they fill. Rows run front to back; columns across. Rooms come from Timetable → Rooms.') }}</p>

                        @if ($rooms->isEmpty())
                            <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm text-warning">{{ __('No rooms yet. Add the halls and classrooms on Timetable → Rooms first.') }}</p>
                        @else
                            <fieldset @disabled(! $canEdit) class="contents">
                                <div class="overflow-x-auto md:-mx-6">
                                    <table class="w-full border-collapse text-body md:min-w-[40rem]" data-stack data-pin="1">
                                        <thead>
                                            <tr class="bg-surface-sunk text-left">
                                                <th class="t-overline px-6 py-2 font-medium text-ink-muted">{{ __('Room') }}</th>
                                                <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Rows') }}</th>
                                                <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Columns') }}</th>
                                                <th class="t-overline px-3 py-2 font-medium text-ink-muted">{{ __('Seats') }}</th>
                                                <th class="t-overline px-6 py-2 font-medium text-ink-muted">{{ __('Invigilator') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($roomsForm as $roomId => $form)
                                                @php $room = $rooms->get($roomId); @endphp
                                                @continue(! $room)
                                                <tr wire:key="room-{{ $roomId }}" @class(['border-b border-line-soft', 'bg-surface-tint' => $form['on']]) @unless ($form['on']) data-collapsed @endunless>
                                                    <td class="px-6 py-2" data-cell="identity">
                                                        <label class="flex cursor-pointer items-center gap-3">
                                                            <input type="checkbox" wire:model.live="roomsForm.{{ $roomId }}.on" class="h-4 w-4 accent-copper" />
                                                            <span>
                                                                <span class="block font-medium text-ink">{{ $room->name }}</span>
                                                                <span class="block text-sm text-ink-muted">{{ $room->kindLabel() }}@if ($room->capacity) · {{ trans_choice('{1}1 seat|[2,*]:count seats', $room->capacity, ['count' => $room->capacity]) }}@endif</span>
                                                            </span>
                                                        </label>
                                                        @error("rooms.$roomId") <p class="mt-1 text-sm text-error">{{ $message }}</p> @enderror
                                                    </td>
                                                    <td class="px-3 py-2" data-label="{{ __('Rows') }}"><input type="number" min="1" max="30" wire:model.live.debounce.400ms="roomsForm.{{ $roomId }}.rows" @disabled(! $form['on']) class="u-input t-num h-10 w-20" aria-label="{{ __('Rows in :room', ['room' => $room->name]) }}" /></td>
                                                    <td class="px-3 py-2" data-label="{{ __('Columns') }}"><input type="number" min="1" max="30" wire:model.live.debounce.400ms="roomsForm.{{ $roomId }}.columns" @disabled(! $form['on']) class="u-input t-num h-10 w-20" aria-label="{{ __('Columns in :room', ['room' => $room->name]) }}" /></td>
                                                    <td class="t-num px-3 py-2 text-ink-soft" data-label="{{ __('Seats') }}">{{ $form['on'] ? (int) $form['rows'] * (int) $form['columns'] : '—' }}</td>
                                                    <td class="px-6 py-2" data-label="{{ __('Invigilator') }}">
                                                        <div class="md:min-w-[12rem]">
                                                            <x-form.select
                                                                name="roomsForm.{{ $roomId }}.invigilator_id"
                                                                :label="__('Invigilator for :room', ['room' => $room->name])"
                                                                hide-label
                                                                :options="$staff"
                                                                keyed
                                                                :placeholder="__('Not named')"
                                                                :disabled="! $canEdit || ! $form['on']"
                                                                wire:model="roomsForm.{{ $roomId }}.invigilator_id"
                                                            />
                                                        </div>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>

                                <div class="flex flex-col gap-4 border-t border-line-soft pt-5 lg:flex-row lg:items-end lg:justify-between">
                                    <x-form.radio-group name="mode" :label="__('How to seat them')" wire:model="mode" :options="[
                                        'MIX' => __('Mixed — no two of a class side by side or one behind the other'),
                                        'CLASS' => __('Class by class, in roll order'),
                                    ]" />
                                    <div class="flex flex-col items-start gap-2 lg:items-end">
                                        <p @class(['text-body', 'text-success' => $chosenSeats >= $needed, 'text-error' => $chosenSeats < $needed])>
                                            {{ __(':seats seats for :needed students', ['seats' => $chosenSeats, 'needed' => $needed]) }}
                                        </p>
                                        @error('rooms') <p class="text-sm text-error">{{ $message }}</p> @enderror
                                        @if ($canEdit)
                                        <div class="flex flex-wrap gap-3">
                                            <x-button variant="ghost" wire:click="saveRooms" wire:loading.attr="disabled">{{ __('Save rooms') }}</x-button>
                                            @if ($layout && $layout['seated'])
                                                <x-button wire:click="generate" wire:loading.attr="disabled" wire:target="generate"
                                                    wire:confirm="{{ __('Seat everybody again? Seats already given, and any swaps, are replaced.') }}">
                                                    {{ __('Seat again') }}
                                                </x-button>
                                            @else
                                                <x-button wire:click="generate" wire:loading.attr="disabled" wire:target="generate">{{ __('Seat everybody') }}</x-button>
                                            @endif
                                        </div>
                                        @endif
                                    </div>
                                </div>
                            </fieldset>
                        @endif
                    </div>
                </x-card>
            @endif

            {{-- ================================================== seats --}}
            @if ($view === 'seats')
                @if (! $layout || $layout['rooms']->isEmpty() || ! $layout['seated'])
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ $canEdit ? __('Nobody is seated yet. Pick the rooms and seat everybody first.') : __('Nobody is seated yet.') }}</p>
                @else
                    <div data-print-hide class="flex flex-wrap items-center justify-between gap-3">
                        <p class="text-sm text-ink-muted">
                            @if ($picked)
                                <span class="font-medium text-copper-text">{{ __('Now click the seat to swap with.') }}</span>
                                <button type="button" wire:click="cancelPick" class="t-label ml-2 text-ink-muted hover:text-ink">{{ __('Cancel') }}</button>
                            @elseif ($canEdit)
                                {{ __('Click a seat, then another, to swap them — or an empty seat to move the student there.') }}
                            @endif
                        </p>
                        <x-button variant="ghost" size="sm" x-on:click="window.print()">{{ __('Print') }}</x-button>
                    </div>

                    @if ($layout['unseated']->isNotEmpty())
                        <p data-print-hide class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm text-warning">
                            {{ trans_choice('{1}1 student has no seat — the list changed after seating. Seat everybody again.|[2,*]:count students have no seat — the list changed after seating. Seat everybody again.', $layout['unseated']->count(), ['count' => $layout['unseated']->count()]) }}
                        </p>
                    @endif

                    @foreach ($layout['rooms'] as $entry)
                        @php $pr = $entry['room']; @endphp
                        <x-card data-print-page :lift="false" tone="raised" accent="copper" :title="$pr->room->name" wire:key="grid-{{ $pr->id }}">
                            <x-slot:action>
                                <span class="text-sm text-ink-muted">
                                    {{ $exam->name }} · {{ $seating->dayLabel($day) }}
                                    · {{ __(':used of :seats seats', ['used' => $entry['used'], 'seats' => $pr->capacity()]) }}
                                    @if ($pr->invigilator) · {{ __('Invigilator: :name', ['name' => $pr->invigilator->fullName()]) }} @endif
                                </span>
                            </x-slot:action>

                            <x-print-header :title="__('Seat plan — :room', ['room' => $pr->room->name])" />
                            <p class="t-overline -mt-2 mb-3 text-center text-ink-muted">{{ __('Front — board and invigilator') }}</p>
                            <div class="overflow-x-auto">
                                <div class="grid gap-1.5" style="grid-template-columns: repeat({{ $pr->columns }}, minmax(6.5rem, 1fr)); min-width: {{ $pr->columns * 6.75 }}rem;">
                                    @foreach ($entry['grid'] as $r => $cols)
                                        @foreach ($cols as $c => $seat)
                                            @php $isPicked = $picked === [$pr->id, $r, $c]; @endphp
                                            {{-- A seat is a button only for someone who may swap it. --}}
                                            <{{ $canEdit ? 'button' : 'div' }} @if ($canEdit) type="button" wire:click="pick({{ $pr->id }}, {{ $r }}, {{ $c }})" aria-pressed="{{ $isPicked ? 'true' : 'false' }}" @else role="group" @endif
                                                wire:key="seat-{{ $pr->id }}-{{ $r }}-{{ $c }}"
                                                aria-label="{{ __('Seat :seat', ['seat' => \App\Models\ExamSeatPlanRoom::label($r, $c)]) }}{{ $seat ? ' — '.$seat->student->fullName() : ' — '.__('empty') }}"
                                                @class([
                                                    'flex min-h-16 flex-col items-start border px-2 py-1.5 text-left transition-colors',
                                                    'border-copper ring-2 ring-copper' => $isPicked,
                                                    'border-line' => ! $isPicked,
                                                    'hover:border-copper' => $canEdit && ! $isPicked,
                                                    $seat ? $tintOf($seat->school_class_id) : 'border-dashed bg-surface-raised',
                                                ])>
                                                <span class="t-num text-sm text-ink-muted">{{ \App\Models\ExamSeatPlanRoom::label($r, $c) }}</span>
                                                @if ($seat)
                                                    <span class="w-full truncate text-sm font-medium text-ink">{{ $seat->student->fullName() }}</span>
                                                    <span class="w-full truncate text-sm text-ink-soft">{{ $seat->schoolClass->code }}{{ $seat->section ? ' '.$seat->section->name : '' }} · {{ $seat->paper?->subject?->label() }} <x-subject-tag :subject="$seat->paper?->subject" /></span>
                                                @endif
                                            </{{ $canEdit ? 'button' : 'div' }}>
                                        @endforeach
                                    @endforeach
                                </div>
                            </div>
                        </x-card>
                    @endforeach
                @endif
            @endif

            {{-- ================================================ classes --}}
            @if ($view === 'classes')
                @if ($byClass->isEmpty())
                    <p class="border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-4 text-body text-ink-soft">{{ __('Nobody is seated yet.') }}</p>
                @else
                    <x-card data-print-page :lift="false" tone="raised" accent="copper" :title="__('Where each class sits')">
                        <x-slot:action>
                            <span class="flex items-center gap-3">
                                <span class="text-sm text-ink-muted">{{ $exam->name }} · {{ $seating->dayLabel($day) }}</span>
                                <x-button data-print-hide variant="ghost" size="sm" x-on:click="window.print()">{{ __('Print') }}</x-button>
                            </span>
                        </x-slot:action>
                        <x-print-header :title="__('Seating — :exam, :day', ['exam' => $exam->name, 'day' => $seating->dayLabel($day)])" />
                        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                            <table class="w-full border-collapse text-body" data-stack>
                                <thead>
                                    <tr class="bg-surface-sunk text-left">
                                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Room') }}</th>
                                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Seats') }}</th>
                                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Students') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($byClass as $group)
                                        @foreach ($group['rooms'] as $i => $in)
                                            <tr class="border-b border-line-soft" wire:key="bc-{{ $loop->parent->index }}-{{ $i }}">
                                                <td class="px-6 py-3 font-medium text-ink" data-cell="identity">{{ $i === 0 ? $group['label'] : '' }}</td>
                                                <td class="px-4 py-3" data-label="{{ __('Room') }}">{{ $in['room'] }}</td>
                                                <td class="t-num px-4 py-3" data-label="{{ __('Seats') }}">{{ $in['from'] }}{{ $in['from'] !== $in['to'] ? ' – '.$in['to'] : '' }}</td>
                                                <td class="t-num px-6 py-3 text-ink-soft" data-label="{{ __('Students') }}">{{ $in['count'] }}</td>
                                            </tr>
                                        @endforeach
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-card>
                @endif
            @endif
        @endif
    @endif
</div>
