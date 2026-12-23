{{--
 | Class teachers: one section at a time, its class teacher and a teacher
 | for each subject. The list on the left is every section of the school
 | with what it still lacks; the dropdowns above it do the same on a phone.
 | The dropdowns only pick; Save at the foot keeps the whole section.
--}}
@php
    $canEdit = ! $readOnly;
    $total = $overview->count();
    $gapsOf = fn (array $r) => $r['missing'] + ($r['class_teacher'] ? 0 : 1);
    $sectionLabel = fn (array $r) => $r['section'] ? $r['class']->name.' '.$r['section']->name : $r['class']->name;

    // A subject's picker: who already teaches the subject first, then everyone else.
    $optionsFor = function (int $subjectId) use ($teachers) {
        [$can, $rest] = $teachers->partition(fn ($t) => $t->canTeach->contains('id', $subjectId));

        return $can->mapWithKeys(fn ($t) => [$t->id => $t->fullName().' — '.__('teaches it')])
            ->union($rest->mapWithKeys(fn ($t) => [$t->id => $t->fullName()]))
            ->all();
    };
@endphp

{{-- Closing the tab with picks not saved: the browser's own prompt (the one native dialog allowed). --}}
<div class="flex flex-col gap-8" x-data data-unsaved="{{ $unsaved }}" x-on:beforeunload.window="if (Number($el.dataset.unsaved) > 0) { $event.preventDefault(); $event.returnValue = ''; }">
    <x-page-header
        :title="__('Class teachers')"
        :subtitle="__('Pick a section, then choose its class teacher and a teacher for each subject. Nothing is kept until you press Save. The timetable, marks entry and each teacher\'s own classes all follow what is set here.')"
    >
        <x-slot:actions>
            @if ($canEditLimit)
                <x-button variant="ghost" wire:click="openLimit" dusk="class-teacher-settings">{{ __('Settings') }}</x-button>
            @endif
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="class-teachers" :steps="$guide" />

    {{-- How far the school has got. --}}
    <div class="flex flex-col gap-2">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <p class="text-body text-ink">
                {!! __(':done of :total sections have every teacher.', ['done' => '<strong class="t-num">'.$done.'</strong>', 'total' => '<span class="t-num">'.$total.'</span>']) !!}
            </p>
            @if ($total && $done === $total)
                <span class="t-overline bg-success-fill px-2 py-1 text-success">&check; {{ __('All done') }}</span>
            @endif
        </div>
        <div class="h-2 w-full bg-surface-sunk" role="presentation">
            <div @class(['h-full', 'bg-success' => $total && $done === $total, 'bg-copper' => ! ($total && $done === $total)]) style="width: {{ $total ? round($done / $total * 100) : 0 }}%"></div>
        </div>
    </div>

    @if ($overview->isEmpty())
        <div class="flex flex-col items-start gap-3 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
            <p class="t-overline text-ink-muted">{{ __('No classes yet') }}</p>
            <a href="{{ route('settings.classes') }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ __('Add classes') }}</a>
        </div>
    @else
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-[16rem_minmax(0,1fr)] lg:gap-x-(--gutter)">
            {{-- ------------------------------------------ which section --}}
            <aside class="flex flex-col gap-4 lg:sticky lg:top-24 lg:self-start">
                <div class="grid grid-cols-2 gap-4" data-guide="pick">
                    <x-form.select name="class" :label="__('Class')" keyed required :options="$classes" wire:model.live="class" />
                    <x-form.select
                        name="section"
                        :label="__('Section')"
                        keyed
                        required
                        :options="$sectionOptions"
                        :placeholder="$sectionOptions ? __('Pick a section') : __('No sections')"
                        :disabled="! $sectionOptions"
                        wire:model.live="section"
                    />
                </div>

                {{-- Every section, with what it still lacks. --}}
                <p class="hidden text-sm text-ink-muted lg:block">{{ __('Beside each section: how many teachers are still to choose.') }}</p>
                <nav class="u-hover-shadow hidden max-h-[60vh] flex-col overflow-y-auto border border-line bg-surface-raised lg:flex" aria-label="{{ __('Sections') }}" data-guide="sections">
                    @foreach ($overview->groupBy(fn ($r) => $r['class']->id) as $rows)
                        <div class="flex flex-col gap-2 border-b border-line-soft px-4 py-3 last:border-b-0">
                            <span class="text-sm font-medium text-ink">{{ $rows->first()['class']->name }}</span>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach ($rows as $row)
                                    @php
                                        $gaps = $gapsOf($row);
                                        $isOpen = $row['class']->id === $class && $row['key'] === (int) $section;
                                    @endphp
                                    <button
                                        type="button"
                                        wire:click="open({{ $row['class']->id }}, {{ $row['key'] }})"
                                        wire:key="nav-{{ $row['class']->id }}-{{ $row['key'] }}"
                                        aria-current="{{ $isOpen ? 'true' : 'false' }}"
                                        title="{{ $gaps ? trans_choice('{1}1 still to choose|[2,*]:count still to choose', $gaps, ['count' => $gaps]) : __('Every teacher chosen') }}"
                                        @class([
                                            't-label flex h-8 min-w-10 items-center justify-center gap-1 border px-2 text-sm transition-colors',
                                            'border-copper bg-copper text-ink-invert' => $isOpen,
                                            'border-success bg-success-fill text-success' => ! $isOpen && ! $gaps,
                                            'border-line-strong text-ink hover:border-copper' => ! $isOpen && $gaps,
                                        ])
                                    >
                                        {{ $row['section']?->name ?? __('All') }}
                                        @if ($gaps)
                                            <span @class(['text-sm', 'text-warning' => ! $isOpen])>{{ $gaps }}</span>
                                        @else
                                            <span>&check;</span>
                                        @endif
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </nav>
            </aside>

            {{-- ------------------------------------------ the section open --}}
            @if ($sheet)
                @php
                    $gaps = $gapsOf($here);
                    $manySections = $sections->count() > 1;
                    // "Show me how" points at the first "Same for every section".
                    $spreadMarked = false;
                @endphp
                <div class="flex min-w-0 flex-col gap-6" wire:loading.class="opacity-70" wire:target="class,section,open,nextSection">
                    <x-card :lift="false" tone="raised" accent="copper" :title="$sectionLabel($here)" wire:key="sheet-{{ $class }}-{{ $section }}">
                        <x-slot:action>
                            @if ($unsaved)
                                <span class="t-overline border border-copper px-2 py-1 text-copper-text" dusk="unsaved">{{ trans_choice('{1}1 change not saved|[2,*]:count changes not saved', $unsaved, ['count' => $unsaved]) }}</span>
                            @elseif ($gaps)
                                <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ trans_choice('{1}1 still to choose|[2,*]:count still to choose', $gaps, ['count' => $gaps]) }}</span>
                            @else
                                <span class="t-overline bg-success-fill px-2 py-1 text-success">&check; {{ __('Every teacher chosen') }}</span>
                            @endif
                        </x-slot:action>

                        @php $canArrange = $canEdit && $sheet['subjects']->count() > 1; @endphp
                        @if ($canArrange)
                            <p class="text-sm text-ink-muted">{{ __('Drag a subject by its name to change the order. The order is for this page only, and is the same in every section of this class.') }}</p>
                        @endif

                        {{-- Drag to arrange (resources/js/sort-grid.js), saved on drop. --}}
                        <dl class="flex flex-col" @if ($canArrange) x-data="sortGrid({ method: 'arrangeSubjects' })" @endif>
                            {{-- Class teacher --}}
                            <div class="grid grid-cols-1 gap-2 border-b border-line py-4 sm:grid-cols-[14rem_minmax(0,1fr)] sm:items-center sm:gap-4" data-guide="class-teacher">
                                <dt>
                                    <span class="block font-medium text-ink">{{ __('Class teacher') }}</span>
                                    <span class="block text-sm text-ink-muted">{{ __('Looks after this section; takes attendance') }}</span>
                                    @if ($classTeacherLimit > 1)
                                        <span class="block text-sm text-ink-muted" dusk="class-teacher-limit">{{ __('One teacher can look after up to :count sections.', ['count' => $classTeacherLimit]) }}</span>
                                    @endif
                                </dt>
                                <dd @class(['[&_button]:border-b-warning' => $classTeacher === ''])>
                                    <x-form.select
                                        name="classTeacher"
                                        :label="__('Class teacher')"
                                        hide-label
                                        keyed
                                        search-threshold="0"
                                        :placeholder="__('Choose a teacher')"
                                        :options="$teachers->mapWithKeys(fn ($t) => [$t->id => isset($classTeacherOf[$t->id]) && $t->id !== $sheet['class_teacher']?->id
                                            ? $t->fullName().' — '.__('already class teacher of :section', ['section' => $classTeacherOf[$t->id]])
                                            : $t->fullName()])->all()"
                                        :disabled="! $canEdit"
                                        wire:model.live="classTeacher"
                                    />
                                </dd>
                            </div>

                            {{-- A subject a row --}}
                            @forelse ($sheet['subjects'] as $row)
                                @php
                                    $s = $row['subject'];
                                    $current = $row['teacher'];
                                    // Somebody here, and not the same somebody in every other section.
                                    $canSpread = $canEdit && $manySections && $current;
                                @endphp
                                <div class="u-row grid grid-cols-1 gap-2 border-b border-line-soft py-3 last:border-b-0 sm:grid-cols-[14rem_minmax(0,1fr)] sm:items-center sm:gap-4" wire:key="subj-{{ $class }}-{{ $section }}-{{ $s->id }}" @if ($canArrange) data-sort-id="{{ $s->id }}" @endif @if ($loop->first) data-guide="subjects" @endif>
                                    <dt @class(['flex items-center gap-3', 'cursor-grab select-none [-webkit-touch-callout:none] active:cursor-grabbing' => $canArrange])>
                                        @if ($canArrange)
                                            {{-- The handle: drag it, or focus it and press the up or down arrow. --}}
                                            <button type="button" class="grid h-8 w-6 shrink-0 cursor-grab place-items-center text-ink-muted active:cursor-grabbing"
                                                title="{{ __('Drag to change the order') }}"
                                                aria-label="{{ __('Move :subject: drag it, or press the up or down arrow', ['subject' => $s->name]) }}"
                                                wire:keydown.up.prevent="moveSubject({{ $s->id }}, -1)"
                                                wire:keydown.down.prevent="moveSubject({{ $s->id }}, 1)"
                                                @if ($loop->first) data-guide="arrange" @endif
                                                dusk="arrange-{{ $s->id }}">
                                                <svg viewBox="0 0 16 16" fill="currentColor" class="h-4 w-4" aria-hidden="true"><circle cx="6" cy="3.5" r="1.2"/><circle cx="10" cy="3.5" r="1.2"/><circle cx="6" cy="8" r="1.2"/><circle cx="10" cy="8" r="1.2"/><circle cx="6" cy="12.5" r="1.2"/><circle cx="10" cy="12.5" r="1.2"/></svg>
                                            </button>
                                        @endif
                                        <span class="min-w-0">
                                            <span class="block font-medium text-ink">{{ $s->name }}</span>
                                            <x-subject-tag :subject="$s" />
                                            <span class="block text-sm text-ink-muted">
                                                {{ $row['periods'] ? trans_choice('{1}1 period a week|[2,*]:count periods a week', $row['periods'], ['count' => $row['periods']]) : __('Not in the timetable') }}
                                            </span>
                                        </span>
                                    </dt>
                                    <dd @if ($canArrange) data-sort-ignore @endif class="flex flex-col gap-1.5 sm:flex-row sm:items-center sm:gap-4">
                                        <div @class(['min-w-0 sm:flex-1', '[&_button]:border-b-warning' => ($teacherOf[$s->id] ?? '') === ''])>
                                            <x-form.select
                                                :name="'teacherOf.'.$s->id"
                                                :label="__(':subject teacher', ['subject' => $s->name])"
                                                hide-label
                                                keyed
                                                search-threshold="0"
                                                :placeholder="__('Choose a teacher')"
                                                :options="$optionsFor($s->id)"
                                                :disabled="! $canEdit"
                                                wire:model.live="teacherOf.{{ $s->id }}"
                                            />
                                        </div>
                                        @if ($canSpread)
                                            <button type="button" wire:click="spread({{ $s->id }})" @unless ($spreadMarked) data-guide="spread-one" @endunless class="t-label shrink-0 self-start text-sm text-copper-text underline-offset-4 hover:underline sm:self-center">
                                                {{ __('Same for every section') }}
                                            </button>
                                            @php $spreadMarked = true; @endphp
                                        @endif
                                    </dd>
                                </div>
                            @empty
                                <div class="flex flex-col items-start gap-2 py-6">
                                    <p class="text-body text-ink-soft">{{ __('This class has no subjects yet.') }}</p>
                                    <a href="{{ route('settings.subjects') }}" wire:navigate class="t-label text-sm text-copper-text underline underline-offset-4">{{ __('Open subjects') }}</a>
                                </div>
                            @endforelse
                        </dl>

                        @if ($canEdit)
                            <div class="flex flex-col gap-3 border-t border-line pt-4 sm:flex-row sm:items-center sm:justify-end">
                                <p class="text-sm text-ink-muted sm:mr-auto">
                                    {{ $unsaved ? __('Press Save to keep these teachers.') : __('Everything here is saved.') }}
                                </p>
                                <x-button
                                    wire:click="save"
                                    wire:loading.attr="disabled"
                                    wire:target="save,confirmClassTeacher"
                                    :disabled="! $unsaved"
                                    data-guide="save"
                                    dusk="save-teachers"
                                >{{ __('Save') }}</x-button>
                            </div>
                        @endif
                    </x-card>

                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <p class="text-sm text-ink-muted">
                            {{ __('Somebody missing from the list? Only teaching staff on the roll are shown — tick "Teaching staff" on their staff record.') }}
                        </p>
                        <div class="flex shrink-0 flex-wrap gap-2">
                            @if ($canEdit && $manySections && $sheet['subjects']->contains(fn ($r) => $r['teacher']))
                                <x-button
                                    variant="ghost"
                                    data-guide="copy"
                                    wire:click="spread(null)"
                                    wire:confirm="{{ __('Give every subject teacher of :section to the other sections of :class too?', ['section' => $sectionLabel($here), 'class' => $here['class']->name]) }}"
                                    data-confirm-title="{{ __('Copy to the other sections') }}"
                                    data-confirm-label="{{ __('Copy') }}"
                                >{{ __('Copy to the other sections') }}</x-button>
                            @endif
                            @if ($done < $total)
                                <x-button variant="ghost" wire:click="nextSection" data-guide="next">{{ __('Next section') }} &rarr;</x-button>
                            @endif
                        </div>
                    </div>
                </div>
            @else
                {{-- A new class starts with no section picked: say what to do next. --}}
                <div class="flex flex-col items-start gap-3 self-start border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" dusk="pick-a-section">
                    <p class="t-overline text-ink-muted">{{ __('Pick a section') }}</p>
                    <p class="text-sm text-ink-muted">{{ __('Choose a section of this class to set its class teacher and subject teachers.') }}</p>
                </div>
            @endif
        </div>
    @endif
    {{-- Already class teacher elsewhere: asked first (owner, 2026-10-16). --}}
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

    {{-- Leaving a section with picks not saved: asked first. --}}
    @if ($leaving)
        <x-confirm
            :title="__('Leave without saving?')"
            :body="trans_choice('{1}1 change on this section is not saved. Leave it and lose the change?|[2,*]:count changes on this section are not saved. Leave it and lose them?', $unsaved, ['count' => $unsaved])"
            :confirm="__('Leave without saving')"
            action="discardAndLeave"
            cancel="stay"
            dusk="leave-unsaved"
        />
    @endif

    {{-- Settings: how many sections one teacher may look after. --}}
    @if ($limitOpen)
        <x-drawer wire:key="class-teacher-settings" close="closeLimit" :label="__('Class teacher settings')">
            <x-slot:header>
                <p class="t-overline text-ink-muted">{{ __('Class teachers') }}</p>
                <h2 class="pt-1 text-xl leading-7 font-medium text-ink">{{ __('Settings') }}</h2>
            </x-slot:header>

            <form wire:submit="saveLimit" id="class-teacher-limit-form" class="flex flex-col gap-7">
                <x-form.field
                    name="limit"
                    type="number"
                    min="1"
                    :max="\App\Models\School::MAX_CLASS_TEACHER_LIMIT"
                    :label="__('Sections one teacher can be class teacher of')"
                    :helper="__('1 means one teacher looks after one section only. Make it 2 to let a teacher be class teacher of two sections. Lowering it takes nobody off a section; it only stops new ones.')"
                    wire:model="limit"
                    required
                />
            </form>

            <x-slot:footer>
                <x-button type="submit" form="class-teacher-limit-form" wire:loading.attr="disabled" wire:target="saveLimit" dusk="save-class-teacher-limit">{{ __('Save') }}</x-button>
                <x-button variant="ghost" wire:click="closeLimit">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-drawer>
    @endif
</div>
