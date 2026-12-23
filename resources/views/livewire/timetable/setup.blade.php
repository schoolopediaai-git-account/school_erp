{{--
 | Timetable setup, for somebody who has never made a timetable.
 |
 | A guide across the top says where the whole school stands - bell timing,
 | each class, make the timetable. Then one class at a time on one screen: a
 | row per subject with its periods a week and its teacher
 | (partials/setup-class). Room, time of day, double periods and most in one
 | day stay hidden until "More options" is ticked.
--}}
@php
    $statusChip = fn (array $r) => match ($r['status']) {
        'ready' => ['bg-success-fill text-success', '✓ '.__('Done')],
        'over' => ['bg-error-fill text-error', __('Too many periods')],
        'incomplete' => ['bg-warning-fill text-warning', $r['missing_teachers']
            ? trans_choice('{1}1 teacher needed|[2,*]:count teachers needed', $r['missing_teachers'], ['count' => $r['missing_teachers']])
            : trans_choice('{1}Class teacher needed|[2,*]:count class teachers needed', $r['missing_class_teachers'], ['count' => $r['missing_class_teachers']])],
        default => ['bg-surface-sunk text-ink-muted', __('Not started')],
    };

    // Every picker here saves as it changes; without Edit they are shown, locked.
    $canEdit = Gate::allows('timetable.setup:edit');
    $total = $overview->count();
    $allReady = $total > 0 && $counts['ready'] === $total;

    // The three steps across the top: done, doing, or waiting on the one
    // before. ($guide is the "Show me how" walk-through.)
    $roadmap = [
        [
            'title' => __('Bell timing'),
            'text' => __('When the day starts and how many periods.'),
            'done' => $hasBell,
            'meta' => $hasBell ? __('Done') : __('Start here'),
            'href' => route('settings.bell-timings'),
            'link' => $hasBell ? __('Change') : __('Set it up'),
        ],
        [
            'title' => __('Each class'),
            'text' => __('Periods and teachers for every subject.'),
            'done' => $allReady,
            'meta' => __(':n of :total classes done', ['n' => $counts['ready'], 'total' => $total]),
        ],
        [
            'title' => __('Make the timetable'),
            'text' => __('The system does it for you.'),
            'done' => false,
            'meta' => $allReady ? __('Ready to go') : __('After steps 1 and 2'),
            'href' => route('timetable.generate'),
            'link' => __('Make the timetable'),
        ],
    ];
    $guideAt = collect($roadmap)->search(fn ($g) => ! $g['done']);
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Timetable setup')"
        :subtitle="__('Give every subject its periods and a teacher. Then the system makes the timetable. Changes save by themselves.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" :href="route('timetable.teachers')" wire:navigate data-guide="teacher-load">{{ __('Teacher load') }}</x-button>
            @if ($allReady)
                <x-button :href="route('timetable.generate')" wire:navigate>{{ __('Make the timetable') }} &rarr;</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="timetable-setup" :steps="$guide" />

    {{-- --------------------------------------------------------- the guide --}}
    <ol class="grid grid-cols-1 gap-3 sm:grid-cols-3" aria-label="{{ __('Steps') }}" data-guide="steps">
        @foreach ($roadmap as $i => $g)
            @php $isNow = $i === $guideAt; @endphp
            <li @class([
                'flex gap-4 border border-t-[3px] bg-surface-raised p-4',
                'border-line border-t-success' => $g['done'],
                'border-line border-t-copper shadow-sm' => $isNow,
                'border-line-soft border-t-line-strong' => ! $g['done'] && ! $isNow,
            ])>
                <span @class([
                    't-num flex h-9 w-9 shrink-0 items-center justify-center text-body font-medium',
                    'bg-success text-ink-invert' => $g['done'],
                    'bg-copper text-ink-invert' => $isNow,
                    'bg-surface-sunk text-ink-muted' => ! $g['done'] && ! $isNow,
                ])>{!! $g['done'] ? '&check;' : $i + 1 !!}</span>
                <span class="flex min-w-0 flex-col gap-1">
                    <span class="font-medium text-ink">{{ $g['title'] }}</span>
                    <span class="text-sm leading-5 text-ink-soft">{{ $g['text'] }}</span>
                    <span class="flex flex-wrap items-center gap-x-3 pt-1">
                        <span @class(['t-overline text-sm', 'text-success' => $g['done'], 'text-copper-text' => $isNow, 'text-ink-muted' => ! $g['done'] && ! $isNow])>{{ $g['meta'] }}</span>
                        @isset($g['href'])
                            @if ($i !== 2 || $allReady)
                                <a href="{{ $g['href'] }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ $g['link'] }}</a>
                            @endif
                        @endisset
                    </span>
                </span>
            </li>
        @endforeach
    </ol>

    @if (! $hasBell)
        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-warning bg-warning-fill px-6 py-5">
            <p class="font-medium text-ink">{{ __('First, set the bell timing.') }}</p>
            <p class="text-body leading-6 text-ink-soft">{{ __('The system needs to know how many periods there are in a day.') }}</p>
            <x-button size="sm" :href="route('settings.bell-timings')" wire:navigate>{{ __('Set the bell timing') }}</x-button>
        </div>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[15rem_minmax(0,1fr)] lg:gap-x-(--gutter)">
        {{-- ------------------------------------------------ which class --}}
        <aside class="flex flex-col gap-3 lg:sticky lg:top-24 lg:self-start" data-guide="classes">
            <p class="t-overline text-ink-muted">{{ __('Classes') }}</p>

            {{-- Every class, or only the ones still to do. --}}
            <div class="flex flex-wrap gap-1.5" aria-label="{{ __('Show') }}">
                @foreach (['' => __('All'), 'todo' => __('To do')] as $key => $label)
                    @php $n = $key === '' ? $total : $counts['todo']; @endphp
                    <a
                        href="{{ $key === '' ? route('timetable.setup') : route('timetable.setup', ['status' => $key]) }}"
                        wire:navigate
                        @class([
                            'border px-2 py-1 text-sm transition-colors',
                            'border-copper bg-copper text-ink-invert' => $status === $key,
                            'border-line-strong text-ink-soft hover:border-copper hover:text-ink' => $status !== $key,
                        ])
                    >{{ $label }} <span class="t-num">{{ $n }}</span></a>
                @endforeach
            </div>

            {{-- The list is narrowed; say so, and undo it here. --}}
            @if ($status !== '')
                <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-soft" data-filter-note>
                    <span>{{ $counts['todo'] ? __('Only classes still to do') : __('Every class is done') }}</span>
                    <button type="button" wire:click="$set('status', '')" class="t-label text-copper-text underline underline-offset-4 hover:text-copper">{{ __('Show every class') }}</button>
                </p>
            @endif

            @php
                // A done class kept in a "To do" list only because it is open.
                $keptOpen = fn (array $r) => $status !== '' && $r['status'] === 'ready' && $r['class']->id === $classId;
            @endphp

            {{-- Phone: one picker. --}}
            <div class="lg:hidden" wire:key="class-pick-{{ $classId }}-{{ $status }}">
                <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId"
                    :options="$rail->mapWithKeys(fn ($r) => [$r['class']->id => $r['class']->name.' — '.$statusChip($r)[1].($keptOpen($r) ? ' '.__('(open)') : '')])->all()" />
            </div>

            {{-- Wider: the list, with where each class stands. --}}
            <nav class="u-hover-shadow hidden flex-col border border-line bg-surface-raised lg:flex" aria-label="{{ __('Classes') }}">
                @foreach ($rail as $row)
                    @php [$chipClass, $chipText] = $statusChip($row); @endphp
                    <button
                        type="button"
                        wire:click="$set('classId', {{ $row['class']->id }})"
                        wire:key="nav-{{ $row['class']->id }}"
                        aria-current="{{ $classId === $row['class']->id ? 'true' : 'false' }}"
                        @class([
                            'u-sheen u-sheen-light flex flex-col gap-1 border-b border-l-[3px] border-b-line-soft px-4 py-2.5 text-left transition-colors duration-200 last:border-b-0',
                            'border-l-copper bg-surface-tint' => $classId === $row['class']->id,
                            'border-l-transparent hover:bg-surface-alt' => $classId !== $row['class']->id,
                        ])
                    >
                        <span class="text-body font-medium text-ink">
                            {{ $row['class']->name }}
                            @if ($keptOpen($row))
                                <span class="text-sm font-normal text-ink-muted">{{ __('(open)') }}</span>
                            @endif
                        </span>
                        <span class="t-overline w-fit px-1.5 py-0.5 text-sm {{ $chipClass }}">{{ $chipText }}</span>
                    </button>
                @endforeach
            </nav>
        </aside>

        @if ($plan)
            @php
                $free = $plan['capacity'] - $plan['planned'];
                $pct = $plan['capacity'] ? min(100, (int) round($plan['planned'] / $plan['capacity'] * 100)) : 0;
                $periodsOk = $plan['planned'] > 0 && $free >= 0;
                $missingTeachers = $plan['sections']->sum('missing');
                $missingClassTeachers = $plan['sections']->filter(fn ($s) => $s['class_teacher'] === null)->count();
                $classReady = $periodsOk && $missingTeachers === 0 && $missingClassTeachers === 0;
                $manySections = $plan['sections']->count() > 1;
            @endphp

            <div class="flex min-w-0 flex-col gap-6" wire:loading.class="opacity-70" wire:target="classId,nextClass,fillLoads,copyFrom">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="t-title text-2xl">{{ $plan['class']->name }}</h2>
                    @if ($classReady)
                        <span class="t-overline bg-success-fill px-2 py-1 text-success">&check; {{ __('This class is done') }}</span>
                    @endif
                </div>

                @include('livewire.timetable.partials.setup-class')
            </div>
        @else
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No classes yet') }}</p>
                <a href="{{ route('settings.classes') }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ __('Add classes') }}</a>
            </div>
        @endif
    </div>

    {{-- Already class teacher elsewhere: asked first. --}}
    @if ($asking)
        <x-confirm
            :title="__('Class teacher of one more section?')"
            :body="__(':name is already class teacher of :elsewhere. Make them class teacher of :here too?', $asking)"
            :confirm="__('Assign')"
            action="confirmClassTeacher"
            cancel="cancelClassTeacher"
            variant="primary"
        />
    @endif
</div>
