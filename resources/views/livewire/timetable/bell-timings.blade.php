@php
    // The day in time order, for the week card's "from – to" per weekday.
    $sorted = collect($form['slots'])->sortBy('starts_at')->values();
    $periodRows = $sorted->where('kind', \App\Models\BellSlot::PERIOD)->values();
    $isDefault = $current?->is_default ?? ($schedules->isEmpty());
    // Saving this form is an Edit of the timing open, or an Add for a new
    // one. Without it the timing is shown read-only, with nothing to press.
    $canWrite = Gate::allows($scheduleId ? 'settings.bell-timings:edit' : 'settings.bell-timings:add');
    $hm = fn (?string $t) => $t && preg_match('/^\d\d:\d\d$/', $t) ? \Illuminate\Support\Carbon::createFromFormat('H:i', $t)->format('g:i a') : '';
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Bell timings')"
        :subtitle="__('When the school day starts and ends: assembly, periods and breaks, and how many periods each day runs. The timetable is built on these.')"
    />

    {{-- The timings. Most schools have one; a pre-primary wing on a shorter
         day has a second. --}}
    <nav class="-mb-px flex flex-wrap gap-2" aria-label="{{ __('Timings') }}">
        @foreach ($schedules as $schedule)
            <button
                type="button"
                wire:click="select({{ $schedule->id }})"
                wire:key="timing-{{ $schedule->id }}"
                aria-pressed="{{ $scheduleId === $schedule->id ? 'true' : 'false' }}"
                @class([
                    'u-sheen u-sheen-light flex items-center gap-2 border px-4 py-2.5 text-left transition-colors duration-200',
                    'border-copper bg-copper text-ink-invert' => $scheduleId === $schedule->id,
                    'border-line-strong text-ink hover:border-copper hover:bg-surface-tint' => $scheduleId !== $schedule->id,
                ])
            >
                <span class="text-body font-medium">{{ $schedule->name }}</span>
                @if ($schedule->is_default)
                    <span @class(['t-overline px-1.5 py-0.5 text-sm', 'bg-surface-raised text-copper-text' => $scheduleId === $schedule->id, 'bg-amber-fill text-copper-text' => $scheduleId !== $schedule->id])>{{ __('Default') }}</span>
                @else
                    <span class="t-num text-sm opacity-80">{{ trans_choice('{0}no classes|{1}1 class|[2,*]:count classes', $schedule->classes_count, ['count' => $schedule->classes_count]) }}</span>
                @endif
            </button>
        @endforeach
        @can('settings.bell-timings:add')
            <button
                type="button"
                wire:click="startNew"
                @class([
                    't-label flex items-center gap-1.5 border border-dashed px-4 py-2.5 text-sm transition-colors duration-200',
                    'border-copper bg-surface-tint text-copper-text' => $scheduleId === null,
                    'border-line-strong text-ink-muted hover:border-copper hover:text-copper-text' => $scheduleId !== null,
                ])
            >+ {{ __('New timing') }}</button>
        @endcan
    </nav>

    @if ($schedules->isEmpty() && ! $canWrite)
        <p class="border border-dashed border-line bg-surface-raised px-5 py-8 text-body text-ink-muted">{{ __('No bell timing has been set up yet.') }}</p>
    @else
    <div class="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_22rem] lg:gap-x-(--gutter)">
        {{-- ------------------------------------------------------- the day --}}
        <section class="u-hover-shadow flex flex-col gap-6 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-6" aria-label="{{ __('The day') }}">
            <fieldset @disabled(! $canWrite) class="contents">
            <div class="max-w-sm">
                <x-form.field name="form.name" :label="__('Name of this timing')" :placeholder="__('Main school')" required wire:model.blur="form.name" />
            </div>

            <div class="flex flex-col gap-1">
                <p class="t-overline text-ink-muted">{{ __('The day, top to bottom') }}</p>
                @if ($canWrite)
                    <p class="text-sm text-ink-soft">{{ __('Tap a time to set it on the clock. Rows sort themselves by start time when you save.') }}</p>
                @endif
            </div>

            <ol class="flex flex-col border-t border-line-soft">
                @foreach ($form['slots'] as $i => $row)
                    @php
                        $mins = $minutes($row);
                        $isPeriod = ($row['kind'] ?? '') === \App\Models\BellSlot::PERIOD;
                    @endphp
                    <li
                        wire:key="row-{{ $i }}-{{ count($form['slots']) }}"
                        @class([
                            'grid grid-cols-[2.5rem_minmax(0,1fr)_auto] items-end gap-x-3 gap-y-3 border-b border-line-soft py-3 sm:grid-cols-[2.5rem_8rem_minmax(0,1fr)_auto_auto_3.5rem_auto] sm:items-center',
                            'bg-surface-alt' => ! $isPeriod,
                        ])
                    >
                        {{-- Period number, or a mark for a break. --}}
                        <span @class([
                            't-num flex h-10 w-10 items-center justify-center text-sm font-medium',
                            'bg-copper text-ink-invert' => $isPeriod,
                            'bg-amber-fill text-copper-text' => ! $isPeriod,
                        ]) aria-hidden="true">{{ $isPeriod ? $numbers[$i] : '—' }}</span>

                        <x-form.select
                            name="form.slots.{{ $i }}.kind"
                            :label="__('Kind')"
                            :options="$kinds"
                            required
                            wire:model.live="form.slots.{{ $i }}.kind"
                        />

                        @if ($canWrite)
                            <button type="button" wire:click="removeRow({{ $i }})" class="t-label flex h-10 w-10 items-center justify-center self-end text-ink-muted transition-colors hover:bg-error-fill hover:text-error sm:order-last" aria-label="{{ __('Remove this row') }}">&times;</button>
                        @else
                            {{-- Keeps the row's grid in step without the button. --}}
                            <span class="h-10 w-10 sm:order-last" aria-hidden="true"></span>
                        @endif

                        <label class="col-span-3 flex flex-col gap-1 sm:col-span-1">
                            <span class="t-overline text-sm text-ink-muted sm:sr-only">{{ __('Name (optional)') }}</span>
                            <input type="text" wire:model.blur="form.slots.{{ $i }}.label" maxlength="40" class="u-input h-10" placeholder="{{ $isPeriod ? __('Period :n', ['n' => $numbers[$i]]) : ($kinds[$row['kind']] ?? '') }}" aria-label="{{ __('Name (optional)') }}" />
                        </label>

                        <div class="col-span-3 flex items-end gap-4 sm:col-span-3">
                            @include('livewire.attendance.partials.clock-field', [
                                'read' => "\$wire.form.slots[{$i}].starts_at",
                                'write' => "\$wire.set('form.slots.{$i}.starts_at', v)",
                                'label' => __('Starts'),
                                'readOnly' => ! $canWrite,
                            ])
                            @include('livewire.attendance.partials.clock-field', [
                                'read' => "\$wire.form.slots[{$i}].ends_at",
                                'write' => "\$wire.set('form.slots.{$i}.ends_at', v)",
                                'label' => __('Ends'),
                                'readOnly' => ! $canWrite,
                            ])
                            <span @class([
                                't-num mb-2 text-sm whitespace-nowrap',
                                'text-ink-muted' => $mins !== null && $mins > 0,
                                'font-medium text-error' => $mins !== null && $mins <= 0,
                            ])>{{ $mins !== null ? ($mins > 0 ? __(':n min', ['n' => $mins]) : __('ends too early')) : '' }}</span>
                        </div>
                    </li>
                @endforeach
            </ol>

            @if ($canWrite)
                <div class="grid grid-cols-3 gap-2 sm:flex">
                    <x-button variant="ghost" size="sm" wire:click="addRow('PERIOD')">+ {{ __('Period') }}</x-button>
                    <x-button variant="ghost" size="sm" wire:click="addRow('BREAK')">+ {{ __('Break') }}</x-button>
                    <x-button variant="ghost" size="sm" wire:click="addRow('ASSEMBLY')">+ {{ __('Assembly') }}</x-button>
                </div>
            @endif

            @error('form')
                <p class="border-l-[3px] border-l-error bg-error-fill px-4 py-3 text-sm text-error" role="alert">{{ $message }}</p>
            @enderror

            <div class="flex flex-col-reverse gap-3 border-t border-line-soft pt-5 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm text-ink-muted">{{ trans_choice('{0}No teaching periods yet.|{1}1 teaching period a day, at most.|[2,*]:count teaching periods a day, at most.', $periodCount, ['count' => $periodCount]) }}</p>
                @if ($canWrite)
                    <x-button wire:click="save" wire:loading.attr="disabled">{{ $scheduleId ? __('Save timing') : __('Create timing') }}</x-button>
                @endif
            </div>
            </fieldset>
        </section>

        {{-- ------------------------------------------------------ the week --}}
        <aside class="flex flex-col gap-6 lg:sticky lg:top-24 lg:self-start">
            <x-card :lift="false" :title="__('The week')" tone="raised" accent="amber">
                <x-slot:action>
                    <span class="t-overline bg-amber-fill px-2 py-1 text-copper-text">{{ trans_choice('{1}1 period|[0,*]:count periods', $weekPeriods, ['count' => $weekPeriods]) }}</span>
                </x-slot:action>

                <p class="mb-3 text-sm text-ink-soft">{{ __('Periods each day. A short Saturday runs the same bell and stops early; 0 shuts the day.') }}</p>

                <ul class="-mx-6 flex flex-col">
                    @foreach ($weekdays as $d => $dayName)
                        @php
                            $n = min((int) ($form['days'][$d] ?? 0), $periodCount);
                            $end = $n > 0 ? ($periodRows[$n - 1]['ends_at'] ?? null) : null;
                        @endphp
                        <li wire:key="day-{{ $d }}" class="flex items-center gap-3 border-t border-line-soft px-6 py-2.5">
                            <span class="min-w-0 flex-1">
                                <span @class(['block text-body', 'font-medium text-ink' => $n > 0, 'text-ink-muted' => $n === 0])>{{ $dayName }}</span>
                                <span class="t-num block text-sm text-ink-muted">{{ $n > 0 ? $hm($sorted->first()['starts_at'] ?? null).' – '.$hm($end) : __('Shut') }}</span>
                            </span>
                            <span class="flex items-center">
                                @if ($canWrite)
                                <button type="button" wire:click="stepDay({{ $d }}, -1)" class="flex h-9 w-9 items-center justify-center border border-line-strong text-ink transition-colors hover:border-copper hover:bg-surface-tint disabled:opacity-40" @disabled($n === 0) aria-label="{{ __('One period fewer on :day', ['day' => $dayName]) }}">−</button>
                                <span class="t-num flex h-9 w-10 items-center justify-center border-y border-line-strong text-body font-medium text-ink">{{ $n }}</span>
                                <button type="button" wire:click="stepDay({{ $d }}, 1)" class="flex h-9 w-9 items-center justify-center border border-line-strong text-ink transition-colors hover:border-copper hover:bg-surface-tint disabled:opacity-40" @disabled($n >= $periodCount) aria-label="{{ __('One period more on :day', ['day' => $dayName]) }}">+</button>
                                @else
                                <span class="t-num flex h-9 w-10 items-center justify-center text-body font-medium text-ink">{{ $n }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </x-card>

            <x-card :lift="false" :title="__('Classes on this timing')" tone="raised" accent="stone">
                @if ($isDefault)
                    <p class="text-sm leading-6 text-ink-soft">
                        {{ __('This is the school default: every class without a timing of its own follows it.') }}
                        <span class="font-medium text-ink">{{ trans_choice('{0}No class does right now.|{1}1 class does right now.|[2,*]:count classes do right now.', $followingDefault, ['count' => $followingDefault]) }}</span>
                    </p>
                @else
                    <p class="mb-3 text-sm text-ink-soft">{{ $canWrite ? __('Tick the classes that run on this timing. The rest follow the default.') : __('The classes that run on this timing. The rest follow the default.') }}</p>
                    <div class="grid grid-cols-2 gap-x-4 gap-y-1 sm:grid-cols-3 lg:grid-cols-2">
                        @foreach ($classes as $class)
                            <label wire:key="cls-{{ $class->id }}" class="flex min-h-10 items-center gap-2 text-body text-ink">
                                <input type="checkbox" value="{{ $class->id }}" wire:model="form.classes" class="h-4 w-4 accent-copper" @disabled(! $canWrite) />
                                <span>{{ $class->name }}</span>
                                @if ($class->bell_schedule_id && $class->bell_schedule_id !== $scheduleId)
                                    <span class="t-overline text-sm text-ink-muted">· {{ __('other') }}</span>
                                @endif
                            </label>
                        @endforeach
                    </div>
                    @if ($canWrite)
                        <p class="mt-3 text-sm text-ink-muted">{{ __('Saved with the timing.') }}</p>
                    @endif
                @endif
            </x-card>

            @if ($current && ! $current->is_default)
                @canany(['settings.bell-timings:edit', 'settings.bell-timings:delete'])
                    <div class="flex flex-col gap-2 sm:flex-row lg:flex-col">
                        @can('settings.bell-timings:edit')
                            <x-button variant="ghost" wire:click="makeDefault">{{ __('Make this the default') }}</x-button>
                        @endcan
                        @can('settings.bell-timings:delete')
                            <x-button variant="ghost-danger" wire:click="$set('confirmingDelete', true)">{{ __('Remove this timing') }}</x-button>
                        @endcan
                    </div>
                @endcanany
            @endif
        </aside>
    </div>
    @endif

    @if ($confirmingDelete && $current)
        <x-confirm
            :title="__('Remove :name?', ['name' => $current->name])"
            :body="__('Its classes go back to the default timing (:default).', ['default' => $default?->name ?? __('none')])"
            :confirm="__('Remove timing')"
            action="delete"
            cancel="$set('confirmingDelete', false)"
        />
    @endif
</div>
