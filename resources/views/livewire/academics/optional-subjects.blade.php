@php
    // Without the page's Edit (Settings -> Permissions) this is a read-only
    // record of who takes what.
    $canEdit = Gate::allows('academics.optionals:edit');
    $canAssign = $canEdit && $tab === 'assign' && $optional->isNotEmpty();
    $byId = $optional->keyBy('id');
@endphp

<div class="flex flex-col gap-6">
    <x-page-header :title="__('Optional subjects')" :subtitle="__('Pick a class and a section to see its students and the optional subjects they take.')">
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" :href="route('settings.subjects')" wire:navigate data-guide="subjects-link">{{ __('Subjects') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="optional-subjects" :steps="$guide" />

    <div class="-mx-1 overflow-x-auto px-1">
        <div class="flex min-w-max gap-x-6 border-b border-line" role="tablist" aria-label="{{ __('Optional subjects') }}">
            @foreach (['assign' => $canEdit ? __('Assign') : __('Students'), 'list' => __('Assigned list')] as $key => $label)
                <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" wire:click="openTab('{{ $key }}')" data-guide="tab-{{ $key }}" dusk="tab-{{ $key }}" @class([
                    't-label -mb-px border-b-2 pb-2 text-sm whitespace-nowrap transition-colors',
                    'border-copper text-copper-text' => $tab === $key,
                    'border-transparent text-ink-muted hover:text-ink' => $tab !== $key,
                ])>{{ $label }}</button>
            @endforeach
        </div>
    </div>

    {{-- 1. Which class and section, the same for both tabs. --}}
    <section class="flex flex-wrap items-end gap-4 border border-line bg-surface-raised p-4 sm:p-5" aria-label="{{ __('Which class and section') }}" data-guide="pick">
        <div class="w-full sm:w-44">
            <x-form.select name="classId" :label="__('Class')" keyed required wire:model.live="classId" :placeholder="__('Choose a class')" :options="$classOptions" />
        </div>
        <div class="w-full sm:w-44" wire:key="sec-{{ $classId }}-{{ $tab }}">
            <x-form.select name="sectionId" :label="__('Section')" keyed :required="$tab === 'assign'" wire:model.live="sectionId"
                :placeholder="$tab === 'list' ? __('All sections') : __('Choose a section')" :options="$sectionOptions" :disabled="$sectionOptions === []"
                :helper="$ready && $sectionOptions === [] ? __('This class has no sections') : null" />
        </div>
    </section>

    @if (! $ready)
        <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" dusk="pick-first">
            <p class="t-overline text-ink-muted">{{ $class ? __('Pick a section') : __('Pick a class') }}</p>
            <p class="text-ink-soft">{{ $class ? __('Choose a section to see its students.') : ($tab === 'list' ? __('Choose a class to see who has which optional subject.') : __('Choose a class, then a section, to see the students.')) }}</p>
        </div>
    @else
        {{-- 2. Its students. --}}
        <x-card :lift="false" tone="raised" accent="copper" :title="$tab === 'list' ? __('Assigned list') : __('Students')" data-guide="picks" wire:key="list-{{ $tab }}-{{ $classId }}-{{ $sectionId }}">
            @if ($optional->isEmpty())
                <div class="mb-5 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm text-warning" dusk="no-options">
                    {{ $sectionId ? __('This section has no optional subjects.') : __('This class has no optional subjects.') }}
                    @can('subjects.manage')
                        {{ __('On Subjects, edit a subject and pick Optional subject.') }}
                        <a href="{{ route('settings.subjects') }}" wire:navigate class="font-medium underline underline-offset-4">{{ __('Open Subjects') }}</a>
                    @endcan
                </div>
            @elseif ($canAssign)
                <p class="pb-5 text-sm text-ink-muted">{{ __('Open the dropdown beside a student and pick one or more subjects. Each one saves at once.') }}</p>
            @endif

            @if ($roster->isEmpty())
                <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6 text-ink-soft">
                    {{ match (true) {
                        $tab === 'list' => __('No student here has an optional subject yet.'),
                        default => __('No students here yet.'),
                    } }}
                </div>
            @else
                <div class="-mx-6 overflow-x-auto" wire:loading.class="opacity-70" wire:target="classId,sectionId,openTab">
                    <table class="w-full border-collapse">
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline w-16 px-4 py-3 font-medium text-ink-muted">{{ __('Roll') }}</th>
                                <th class="t-overline px-4 py-3 whitespace-nowrap font-medium text-ink-muted">{{ __('Adm. no') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                                @if (! $sectionId)
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Section') }}</th>
                                @endif
                                @if ($showStream)
                                    <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Stream') }}</th>
                                @endif
                                <th class="t-overline w-1/2 px-4 py-3 pr-6 font-medium text-ink-muted">{{ __('Optional subjects') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($roster as $row)
                                @php $student = $row['student']; @endphp
                                <tr wire:key="row-{{ $student->id }}" class="u-row border-b border-line-soft last:border-0">
                                    <td class="t-num px-4 py-3 text-ink-soft">{{ $row['roll'] ?? '—' }}</td>
                                    <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft">{{ $student->admission_no ?? '—' }}</td>
                                    <td class="px-4 py-3">
                                        <span class="flex items-center font-medium text-ink">{{ $student->fullName() }}<x-rte-badge :student="$student" class="ml-1 shrink-0" /></span>
                                    </td>
                                    @if (! $sectionId)
                                        <td class="px-4 py-3 text-ink-soft">{{ $sectionNames[$row['enrollment']->section_id] ?? '—' }}</td>
                                    @endif
                                    @if ($showStream)
                                        <td class="px-4 py-3 whitespace-nowrap text-ink-soft" data-stream>{{ $row['enrollment']->stream?->name ?? '—' }}</td>
                                    @endif
                                    <td class="px-4 py-3 pr-6">
                                        @if ($canAssign)
                                            {{-- The list is fixed to the window, so the table never cuts it off. --}}
                                            <div class="min-w-48" x-data="{
                                                    open: false, at: '',
                                                    show() {
                                                        const box = this.$refs.trigger.getBoundingClientRect();
                                                        const below = window.innerHeight - box.bottom > 280;
                                                        this.at = `left:${box.left}px;width:${box.width}px;` + (below ? `top:${box.bottom + 4}px` : `bottom:${window.innerHeight - box.top + 4}px`);
                                                        this.open = true;
                                                    },
                                                }"
                                                @click.outside="open = false" @keydown.escape.stop="open = false; $refs.trigger.focus()" @scroll.window.passive="open = false" @resize.window="open = false">
                                                <button type="button" x-ref="trigger" @click="open ? open = false : show()" :aria-expanded="open" aria-haspopup="true"
                                                    aria-label="{{ __('Optional subjects of :name', ['name' => $student->fullName()]) }}"
                                                    class="u-input flex h-auto min-h-11 w-full items-center justify-between gap-2 py-1.5 text-left" dusk="subjects-{{ $student->id }}">
                                                    <span class="flex min-w-0 flex-wrap gap-1.5">
                                                        @forelse ($row['taken'] as $id)
                                                            <span class="t-overline bg-copper px-1.5 py-0.5 text-ink-invert">{{ $byId->get($id)?->name }}<x-subject-tag :subject="$byId->get($id)" plain /></span>
                                                        @empty
                                                            <span class="text-line-strong">{{ __('Choose subjects') }}</span>
                                                        @endforelse
                                                    </span>
                                                    <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0 text-ink-muted" aria-hidden="true"><path d="M1 1.5 6 6.5l5-5" /></svg>
                                                </button>
                                                <div x-show="open" x-cloak :style="at" class="fixed z-40 max-h-64 overflow-y-auto border border-line-strong bg-surface-raised py-1" role="group" aria-label="{{ __('Optional subjects') }}">
                                                    @foreach ($optional as $subject)
                                                        @php $on = in_array($subject->id, $row['taken'], true); @endphp
                                                        <label class="flex cursor-pointer items-center gap-3 px-3 py-2.5 text-body text-ink-soft transition-colors hover:bg-surface-sunk hover:text-ink" wire:key="s-{{ $student->id }}-{{ $subject->id }}-{{ $on ? 1 : 0 }}">
                                                            <input type="checkbox" class="h-4 w-4 shrink-0 accent-copper" @checked($on)
                                                                wire:click="setSubject({{ $student->id }}, {{ $subject->id }}, $event.target.checked)" dusk="set-{{ $student->id }}-{{ $subject->id }}">
                                                            <span>
                                                                <span class="block">{{ $subject->name }}</span>
                                                                <x-subject-tag :subject="$subject" />
                                                                @if (filled($subject->pivot->option_group))
                                                                    <span class="block text-sm text-ink-muted">{{ __('Only one from :group', ['group' => $subject->pivot->option_group]) }}</span>
                                                                @endif
                                                            </span>
                                                        </label>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @else
                                            <span class="flex flex-wrap gap-1.5">
                                                @forelse ($row['taken'] as $id)
                                                    <span class="t-overline bg-copper px-1.5 py-0.5 text-ink-invert">{{ $byId->get($id)?->name }}<x-subject-tag :subject="$byId->get($id)" plain /></span>
                                                @empty
                                                    <span class="text-sm text-ink-muted">{{ $optional->isEmpty() ? '—' : __('Not assigned') }}</span>
                                                @endforelse
                                            </span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif
</div>
