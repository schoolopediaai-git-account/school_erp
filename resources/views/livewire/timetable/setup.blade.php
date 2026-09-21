@php
    $statusChip = fn (array $r) => match ($r['status']) {
        'ready' => ['bg-success-fill text-success', __('Ready')],
        'over' => ['bg-error-fill text-error', __('Over by :n', ['n' => $r['planned'] - $r['capacity']])],
        'incomplete' => ['bg-warning-fill text-warning', $r['missing_teachers']
            ? trans_choice('{1}1 teacher missing|[2,*]:count teachers missing', $r['missing_teachers'], ['count' => $r['missing_teachers']])
            : trans_choice('{1}1 class teacher missing|[2,*]:count class teachers missing', $r['missing_class_teachers'], ['count' => $r['missing_class_teachers']])],
        default => ['bg-surface-sunk text-ink-muted', __('Not planned')],
    };

    // A teacher picker: who teaches the subject first, the rest only when asked.
    $teacherOptions = function (?int $subjectId, ?\App\Models\Staff $current) use ($teachers, $loads, $allTeachers) {
        $can = $subjectId ? $teachers->filter(fn ($t) => $t->canTeach->contains('id', $subjectId)) : collect();
        $others = $allTeachers || ! $subjectId ? $teachers->reject(fn ($t) => $can->has($t->id)) : collect();

        if ($current && ! $can->has($current->id) && ! $others->has($current->id)) {
            $others->put($current->id, $current);
        }

        $label = fn ($t) => $t->fullName().' · '.($loads[$t->id]['periods'] ?? 0).'/'.($loads[$t->id]['limits']['max_per_week'] ?? 32);

        return ['can' => $can->map($label), 'others' => $others->map($label)];
    };
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Timetable setup')"
        :subtitle="__('For each class: how many periods each subject gets in a week, and who teaches it in each section. Every change saves as you make it.')"
    >
        <x-slot:actions>
            <x-button variant="ghost" :href="route('timetable.teachers')" wire:navigate>{{ __('Teacher load') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The whole school at a glance. --}}
    <section class="grid grid-cols-2 gap-3 sm:gap-6 xl:grid-cols-4" aria-label="{{ __('Readiness') }}">
        <x-stat class="u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4" accent="copper" icon="check" :label="__('Classes ready')" :value="$counts['ready'].' / '.$overview->count()" :progress="$overview->count() ? (int) round($counts['ready'] / $overview->count() * 100) : 0" :meta="__('Periods add up, every subject has a teacher')" />
        <x-stat class="u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4" accent="amber" icon="staff" :label="__('Missing a teacher')" :value="$counts['incomplete']" :meta="$counts['incomplete'] ? __('Classes with a gap') : __('None')" :index="1" />
        <x-stat class="u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4" accent="stone" icon="sessions" :label="__('Over the week')" :value="$counts['over']" :meta="$counts['over'] ? __('More periods than the day holds') : __('Everything fits')" :status="$counts['over'] ? 'danger' : null" />
        <x-stat class="u-lift u-art u-sheen u-sheen-bright max-sm:gap-3 max-sm:px-4 max-sm:py-4" accent="ink" icon="timetable" :label="__('Not planned')" :value="$counts['empty']" :meta="__('No periods set yet')" />
    </section>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[15rem_minmax(0,1fr)] lg:gap-x-(--gutter)">
        {{-- ------------------------------------------------ which class --}}
        <aside class="lg:sticky lg:top-24 lg:self-start">
            {{-- Phone: one picker. --}}
            <div class="lg:hidden" wire:key="class-pick-{{ $classId }}">
                <x-form.select name="classId" :label="__('Class')" keyed wire:model.live="classId"
                    :options="$overview->mapWithKeys(fn ($r) => [$r['class']->id => $r['class']->name.' — '.$statusChip($r)[1]])->all()" />
            </div>

            {{-- Wider: the list, with where each class stands. --}}
            <nav class="u-hover-shadow hidden flex-col border border-line bg-surface-raised lg:flex" aria-label="{{ __('Classes') }}">
                @foreach ($overview as $row)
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
                        <span class="flex items-center justify-between gap-2">
                            <span class="text-body font-medium text-ink">{{ $row['class']->name }}</span>
                            <span class="t-num text-sm text-ink-muted">{{ $row['planned'] }}/{{ $row['capacity'] }}</span>
                        </span>
                        <span class="t-overline w-fit px-1.5 py-0.5 text-sm {{ $chipClass }}">{{ $chipText }}</span>
                    </button>
                @endforeach
            </nav>
        </aside>

        @if ($plan)
            <div class="flex min-w-0 flex-col gap-8" wire:loading.class="opacity-70" wire:target="classId">
                {{-- ------------------------------------------ the week it fits --}}
                @php
                    $free = $plan['capacity'] - $plan['planned'];
                    $pct = $plan['capacity'] ? min(100, (int) round($plan['planned'] / $plan['capacity'] * 100)) : 0;
                @endphp
                <section class="u-hover-shadow flex flex-col gap-4 border border-line border-t-[3px] border-t-copper bg-surface-raised p-4 sm:p-6" aria-label="{{ __('The week') }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="flex min-w-0 flex-col gap-2 sm:flex-row sm:items-center sm:gap-4">
                            <h2 class="t-title text-2xl">{{ $plan['class']->name }}</h2>

                            {{-- Which section, said plainly. "All sections" puts
                                 them side by side for anyone comparing. --}}
                            @if ($plan['sections']->count() > 1)
                                <div class="w-full sm:w-52" wire:key="sec-pick-{{ $plan['class']->id }}-{{ $sectionFilter }}">
                                    <x-form.select
                                        name="sectionFilter"
                                        :label="__('Section')"
                                        hide-label
                                        keyed
                                        :placeholder="__('All sections')"
                                        :options="$plan['sections']->filter(fn ($row) => $row['section'])->mapWithKeys(fn ($row) => [$row['key'] => __('Section :name', ['name' => $row['section']->name])])->all()"
                                        wire:model.live="sectionFilter"
                                    />
                                </div>
                            @endif
                            <p class="mt-1 text-sm text-ink-soft">
                                @if ($plan['schedule'])
                                    {{ __('Runs on the :timing timing: :n teaching periods a week.', ['timing' => $plan['schedule']->name, 'n' => $plan['capacity']]) }}
                                    <a href="{{ route('settings.bell-timings', ['timing' => $plan['schedule']->id]) }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ __('See the bell') }}</a>
                                @else
                                    {{ __('No bell timing yet.') }}
                                    <a href="{{ route('settings.bell-timings') }}" wire:navigate class="text-copper-text underline underline-offset-4">{{ __('Set one up') }}</a>
                                @endif
                            </p>
                        </div>
                        <p class="t-num text-3xl leading-none font-medium text-ink">{{ $plan['planned'] }}<span class="text-lg text-ink-muted"> / {{ $plan['capacity'] }}</span></p>
                    </div>

                    <div class="h-2 w-full bg-surface-sunk" role="presentation">
                        <div @class(['u-grow-x h-full', 'bg-copper' => $free >= 0, 'bg-error' => $free < 0]) style="width: {{ $pct }}%"></div>
                    </div>

                    <p @class([
                        'text-sm',
                        'text-success' => $free === 0,
                        'text-ink-soft' => $free > 0,
                        'font-medium text-error' => $free < 0,
                    ])>
                        @if ($free === 0)
                            {{ __('Fits the week exactly.') }}
                        @elseif ($free > 0)
                            {{ trans_choice('{1}1 period a week is left over - it shows as a free period.|[2,*]:count periods a week are left over - they show as free periods.', $free, ['count' => $free]) }}
                        @else
                            {{ trans_choice('{1}1 period more than the week holds. Take one off a subject, or add a period to the day.|[2,*]:count periods more than the week holds. Take some off, or add periods to the day.', -$free, ['count' => -$free]) }}
                        @endif
                    </p>
                </section>

                {{-- -------------------------------------------------- teachers --}}
                @php
                    $scheduled = $plan['subjects']->filter(fn ($r) => $r['periods'] > 0)->values();
                    // One section, or all of them side by side.
                    $columns = $sectionFilter
                        ? $plan['sections']->where('key', $sectionFilter)->values()
                        : $plan['sections'];
                @endphp
                {{-- A white card with a coloured top rule, like every section of
                     the page. Amber: "The week" above is copper. --}}
                <x-card :lift="false" :title="__('Teachers and rooms')" tone="raised" accent="amber" id="teachers" class="scroll-mt-24" aria-label="{{ __('Teachers') }}">
                <div class="flex flex-col gap-4">
                    <div class="-mt-2 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between sm:gap-3">
                        <p class="text-sm leading-6 text-ink-muted">{{ __('The list shows who teaches the subject, with their periods this week out of their limit.') }}</p>
                        <label class="flex min-h-10 items-center gap-2 text-sm text-ink-soft">
                            <input type="checkbox" wire:model.live="allTeachers" class="h-4 w-4 accent-copper" />
                            {{ __('Show every teacher') }}
                        </label>
                    </div>

                    {{-- Phone: one section at a time. --}}
                    @if ($columns->count() > 1)
                        <div class="grid grid-flow-col gap-2 sm:hidden" role="group" aria-label="{{ __('Section') }}">
                            @foreach ($columns as $sec)
                                <button type="button" wire:click="$set('sectionKey', {{ $sec['key'] }})" aria-pressed="{{ $sectionKey === $sec['key'] ? 'true' : 'false' }}"
                                    @class(['t-label h-10 border text-sm transition-colors', 'border-copper bg-copper text-ink-invert' => $sectionKey === $sec['key'], 'border-line-strong text-ink hover:bg-surface-tint' => $sectionKey !== $sec['key']])>
                                    {{ $sec['section']?->name ?? __('Class') }}
                                    @if ($sec['missing'])<span class="ml-1 text-sm">· {{ $sec['missing'] }}</span>@endif
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <div @class([
                        '-mx-6 overflow-x-auto border-t border-line-soft sm:border-t-0',
                        '-mb-6' => ! ($scheduled->isNotEmpty() && ! $allTeachers),
                    ])>
                        <table class="block w-full border-collapse text-sm sm:table">
                            <thead class="hidden sm:table-header-group">
                                <tr class="bg-surface-sunk">
                                    <th class="t-overline sticky left-0 z-10 min-w-40 bg-surface-sunk px-6 py-3 text-left font-medium text-ink-muted">{{ __('Section') }}</th>
                                    @foreach ($columns as $sec)
                                        <th class="t-overline min-w-60 px-3 py-3 text-left font-medium text-ink last:pr-6">
                                            {{ $sec['section'] ? $plan['class']->code.' / '.$sec['section']->name : $plan['class']->code }}
                                            @if ($sec['missing'])
                                                <span class="ml-1 bg-warning-fill px-1.5 py-0.5 text-sm text-warning">{{ trans_choice('{1}1 missing|[2,*]:count missing', $sec['missing'], ['count' => $sec['missing']]) }}</span>
                                            @endif
                                        </th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="block sm:table-row-group">
                                {{-- Class teacher --}}
                                <tr class="block border-b border-line-soft bg-surface-tint/60 sm:table-row">
                                    <th scope="row" class="sticky left-0 z-10 block bg-surface-tint px-6 pt-3 text-left font-medium text-ink sm:table-cell sm:py-3">
                                        {{ __('Class teacher') }}
                                        <span class="block text-sm font-normal text-ink-muted">{{ __('Takes the first period') }}</span>
                                    </th>
                                    @foreach ($columns as $sec)
                                        <td @class(['px-6 pb-3 sm:table-cell sm:px-3 sm:py-3 sm:last:pr-6', 'hidden' => $columns->count() > 1 && $sectionKey !== $sec['key'], 'block' => $columns->count() === 1 || $sectionKey === $sec['key']]) wire:key="ct-{{ $plan['class']->id }}-{{ $sec['key'] }}">
                                            @php
                                                $inSection = collect($sec['teachers'])->filter()->unique('id');
                                                $classTeacherOptions = $inSection->mapWithKeys(fn ($t) => [$t->id => $t->fullName().' · '.__('teaches this section')])
                                                    ->union($teachers->mapWithKeys(fn ($t) => [$t->id => $t->fullName()]))
                                                    ->all();
                                            @endphp
                                            <x-form.select
                                                :name="'classTeacherOf.'.$sec['key']"
                                                :label="__('Class teacher')"
                                                hide-label
                                                keyed
                                                search-threshold="0"
                                                :placeholder="__('Choose a teacher')"
                                                :options="$classTeacherOptions"
                                                wire:model.live="classTeacherOf.{{ $sec['key'] }}"
                                            />
                                        </td>
                                    @endforeach
                                </tr>

                                {{-- Home room --}}
                                <tr class="block border-b border-line-soft sm:table-row">
                                    <th scope="row" class="sticky left-0 z-10 block bg-surface-raised px-6 pt-3 text-left font-medium text-ink sm:table-cell sm:py-3">
                                        {{ __('Home room') }}
                                        <span class="block text-sm font-normal text-ink-muted">{{ __('Where its periods happen') }}</span>
                                    </th>
                                    @foreach ($columns as $sec)
                                        <td @class(['px-6 pb-3 sm:table-cell sm:px-3 sm:py-3 sm:last:pr-6', 'hidden' => $columns->count() > 1 && $sectionKey !== $sec['key'], 'block' => $columns->count() === 1 || $sectionKey === $sec['key']]) wire:key="room-{{ $plan['class']->id }}-{{ $sec['key'] }}">
                                            @if ($sec['section'])
                                                @php
                                                    $roomOptions = $classrooms->filter(fn ($room) => $room->isClassroom())
                                                        ->filter(fn ($room) => $room->id === $sec['room_id'] || ! in_array($room->id, $taken, true))
                                                        ->mapWithKeys(fn ($room) => [$room->id => $room->name])->all();
                                                @endphp
                                                <x-form.select
                                                    :name="'homeRoomOf.'.$sec['key']"
                                                    :label="__('Home room')"
                                                    hide-label
                                                    keyed
                                                    :placeholder="__('No room')"
                                                    :options="$roomOptions"
                                                    wire:model.live="homeRoomOf.{{ $sec['key'] }}"
                                                />
                                            @else
                                                <span class="text-sm text-ink-muted">{{ __('Add a section to give it a room') }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>

                                {{-- A subject a row --}}
                                @foreach ($scheduled as $row)
                                    @php $s = $row['subject']; @endphp
                                    <tr class="u-row block border-b border-line-soft last:border-0 sm:table-row" wire:key="st-{{ $plan['class']->id }}-{{ $s->id }}">
                                        <th scope="row" class="sticky left-0 z-10 block bg-surface-raised px-6 pt-3 text-left font-normal sm:table-cell sm:py-3">
                                            <span class="block font-medium text-ink">{{ $s->name }}</span>
                                            <span class="t-num block text-sm text-ink-muted">{{ trans_choice('{1}1 period|[2,*]:count periods', $row['periods'], ['count' => $row['periods']]) }}</span>
                                        </th>
                                        @foreach ($columns as $sec)
                                            @php
                                                $current = $sec['teachers'][$s->id] ?? null;
                                                $opts = $teacherOptions($s->id, $current);
                                            @endphp
                                            <td @class(['px-6 pb-3 sm:table-cell sm:px-3 sm:py-2 sm:last:pr-6', 'hidden' => $columns->count() > 1 && $sectionKey !== $sec['key'], 'block' => $columns->count() === 1 || $sectionKey === $sec['key']])>
                                                <div @class(['[&_button]:border-b-warning' => ! $current]) wire:key="tp-{{ $plan['class']->id }}-{{ $sec['key'] }}-{{ $s->id }}-{{ $allTeachers ? 'all' : 'can' }}">
                                                    <x-form.select
                                                        :name="'teacherOf.'.$sec['key'].'.'.$s->id"
                                                        :label="__(':subject teacher', ['subject' => $s->name])"
                                                        hide-label
                                                        keyed
                                                        search-threshold="0"
                                                        :placeholder="__('Nobody yet')"
                                                        :options="$opts['can']->union($opts['others'])->all()"
                                                        wire:model.live="teacherOf.{{ $sec['key'] }}.{{ $s->id }}"
                                                    />
                                                </div>
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    @if ($scheduled->isNotEmpty() && ! $allTeachers)
                        <p class="text-sm text-ink-muted">{{ __('Somebody new for a subject? Tick "Show every teacher". Giving a teacher a subject also marks them as able to teach it.') }}</p>
                    @endif
                </div>
                </x-card>

                {{-- -------------------------------------- periods per week --}}
                <x-card :lift="false" :title="__('Periods per week')" tone="raised" accent="stone" aria-label="{{ __('Periods per week') }}">
                <div class="flex flex-col gap-4">
                    <p class="-mt-2 text-sm leading-6 text-ink-muted">{{ __('0 keeps a subject on the report card but out of the timetable. A double is two periods back to back, for a practical.') }}</p>

                    @if ($plan['subjects']->isEmpty())
                        <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6">
                            <p class="text-body text-ink-soft">{{ __('No subjects on this class are marked for the timetable.') }}</p>
                            <a href="{{ route('settings.subjects') }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ __('Open subjects') }}</a>
                        </div>
                    @else
                        <ul class="grid grid-cols-1 gap-3 2xl:grid-cols-2">
                            @foreach ($plan['subjects'] as $row)
                                @php $s = $row['subject']; $on = $row['periods'] > 0; @endphp
                                <li wire:key="load-{{ $plan['class']->id }}-{{ $s->id }}" @class([
                                    'flex flex-col gap-3 border border-l-[3px] p-4',
                                    'border-line border-l-copper bg-surface-raised' => $on,
                                    'border-line-soft border-l-line-strong bg-surface-alt' => ! $on,
                                ])>
                                    <div class="flex items-center justify-between gap-3">
                                        <div class="min-w-0">
                                            <p @class(['truncate text-body font-medium', 'text-ink' => $on, 'text-ink-muted' => ! $on])>{{ $s->name }}</p>
                                            <p class="text-sm text-ink-muted">{{ $on ? __('Periods a week') : __('Not in the timetable') }}</p>
                                        </div>
                                        <div class="flex items-center">
                                            <button type="button" wire:click="stepPeriods({{ $s->id }}, -1)" class="flex h-10 w-10 items-center justify-center border border-line-strong text-lg text-ink transition-colors hover:border-copper hover:bg-surface-tint disabled:opacity-40" @disabled(! $on) aria-label="{{ __('One period fewer of :subject', ['subject' => $s->name]) }}">−</button>
                                            <span class="t-num flex h-10 w-12 items-center justify-center border-y border-line-strong text-lg font-medium text-ink">{{ $row['periods'] }}</span>
                                            <button type="button" wire:click="stepPeriods({{ $s->id }}, 1)" class="flex h-10 w-10 items-center justify-center border border-line-strong text-lg text-ink transition-colors hover:border-copper hover:bg-surface-tint" aria-label="{{ __('One period more of :subject', ['subject' => $s->name]) }}">+</button>
                                        </div>
                                    </div>

                                    @if ($on)
                                        <p class="flex flex-wrap items-center gap-x-2 gap-y-1 border-t border-line-soft pt-2 text-sm">
                                            @foreach ($columns as $sec)
                                                @php $who = $sec['teachers'][$s->id] ?? null; @endphp
                                                <span class="inline-flex items-center gap-1">
                                                    @if ($plan['sections']->count() > 1)
                                                        <span class="t-overline text-sm text-ink-muted">{{ $sec['section']?->name ?? '—' }}</span>
                                                    @endif
                                                    <span @class(['truncate', 'text-ink-soft' => $who, 'font-medium text-warning' => ! $who])>{{ $who?->fullName() ?? __('nobody yet') }}</span>
                                                </span>
                                                @unless ($loop->last)<span class="text-line-strong">·</span>@endunless
                                            @endforeach
                                            <a href="#teachers" class="t-label text-sm text-copper-text underline underline-offset-2">{{ __('Change') }}</a>
                                        </p>
                                    @endif

                                    @if ($on)
                                        {{-- Phone: the rules fold into one line; wider, they stay open. --}}
                                        <div x-data="{ rules: false }" class="flex flex-col gap-2">
                                        <button type="button" x-on:click="rules = ! rules" :aria-expanded="rules" class="flex items-center justify-between gap-2 border-t border-line-soft pt-2 text-left text-sm text-ink-muted sm:hidden">
                                            <span>
                                                {{ $row['double'] ? trans_choice('{1}1 double|[2,*]:count doubles', $row['double'], ['count' => $row['double']]) : __('No doubles') }}
                                                · {{ __(':n a day', ['n' => $row['max_per_day']]) }}
                                                · {{ $row['room_kind'] ? ($roomKinds[$row['room_kind']] ?? $row['room_kind']) : __('Own classroom') }}
                                                · {{ $preferences[$row['prefer']] ?? $row['prefer'] }}
                                            </span>
                                            <span class="t-label shrink-0 text-sm text-copper-text" x-text="rules ? @js(__('Hide')) : @js(__('Change'))">{{ __('Change') }}</span>
                                        </button>
                                        <div class="grid-cols-2 gap-x-3 gap-y-2 sm:grid sm:grid-cols-4" :class="rules ? 'grid' : 'hidden'">
                                            <x-form.select
                                                name="double-{{ $s->id }}"
                                                :label="__('Doubles')"
                                                :options="collect(range(0, intdiv($row['periods'], 2)))->mapWithKeys(fn (int $n) => [$n => $n === 0 ? __('None') : $n])->all()"
                                                :selected="$row['double']"
                                                keyed
                                                required
                                                wire:change="setRule({{ $s->id }}, 'double_periods', $event.target.value)"
                                            />
                                            <x-form.select
                                                name="max-per-day-{{ $s->id }}"
                                                :label="__('Most a day')"
                                                :options="[1 => 1, 2 => 2, 3 => 3]"
                                                :selected="$row['max_per_day']"
                                                keyed
                                                required
                                                wire:change="setRule({{ $s->id }}, 'max_per_day', $event.target.value)"
                                            />
                                            <x-form.select
                                                name="room-kind-{{ $s->id }}"
                                                :label="__('Room')"
                                                :options="collect($roomKinds)->except('CLASSROOM')->all()"
                                                :selected="$row['room_kind']"
                                                :placeholder="__('Own classroom')"
                                                wire:change="setRule({{ $s->id }}, 'room_kind', $event.target.value)"
                                            />
                                            <x-form.select
                                                name="prefer-{{ $s->id }}"
                                                :label="__('Best time')"
                                                :options="$preferences"
                                                :selected="$row['prefer']"
                                                required
                                                wire:change="setRule({{ $s->id }}, 'prefer', $event.target.value)"
                                            />
                                        </div>
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                </x-card>

            </div>
        @else
            <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                <p class="t-overline text-ink-muted">{{ __('No classes yet') }}</p>
                <a href="{{ route('settings.classes') }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ __('Add classes') }}</a>
            </div>
        @endif
    </div>
</div>
