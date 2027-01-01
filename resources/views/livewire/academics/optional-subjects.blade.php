@php
    // Without the page's Edit (Settings -> Permissions) this is a read-only
    // record of who takes what.
    $canEdit = Gate::allows('academics.optionals:edit');
    $canAssign = $canEdit && $tab === 'assign' && $optional->isNotEmpty();
    $canNormal = $canEdit && $tab === 'assign';
@endphp

<div class="flex flex-col gap-6">
    <x-page-header :title="__('Optional subjects')" :subtitle="__('Pick a class and a section to see its students, their normal subjects and their optional subjects.')">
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
            <x-form.select name="classId" :label="__('Class')" keyed required wire:model.live="classId" :placeholder="__('Select class')" :options="$classOptions" />
        </div>
        <div class="w-full sm:w-44" wire:key="sec-{{ $classId }}-{{ $tab }}">
            <x-form.select name="sectionId" :label="__('Section')" keyed :required="$tab === 'assign'" wire:model.live="sectionId"
                :placeholder="$tab === 'list' ? __('All sections') : __('Select section')" :options="$sectionOptions" :disabled="$sectionOptions === []"
                :helper="$ready && $sectionOptions === [] ? __('This class has no sections') : null" />
        </div>
    </section>

    @if (! $ready)
        <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8" dusk="pick-first">
            <p class="t-overline text-ink-muted">{{ $class ? __('Select section') : __('Select class') }}</p>
            <p class="text-ink-soft">{{ $class ? __('Choose a section to see its students.') : ($tab === 'list' ? __('Choose a class to see who has which optional subject.') : __('Choose a class, then a section, to see the students.')) }}</p>
        </div>
    @else
        {{-- 2. Its students. --}}
        <x-card :lift="false" tone="raised" accent="copper" :title="$tab === 'list' ? __('Assigned list') : __('Students')" data-guide="picks" wire:key="list-{{ $tab }}-{{ $classId }}-{{ $sectionId }}">
            <div class="flex flex-col gap-1 pb-5 text-sm text-ink-muted">
                @if ($canNormal)
                    <p>{{ __('Normal subjects are taken by every student. Untick one to take it off a single student. Each change saves at once.') }}</p>
                @endif
                @if ($optional->isEmpty())
                    <p dusk="no-options">
                        {{ $sectionId ? __('This section has no optional subjects.') : __('This class has no optional subjects.') }}
                        @can('subjects.manage')
                            {{ __('On Subjects, edit a subject and pick Optional subject.') }}
                            <a href="{{ route('settings.subjects') }}" wire:navigate class="font-medium underline underline-offset-4">{{ __('Open Subjects') }}</a>
                        @endcan
                    </p>
                @elseif ($canAssign)
                    <p>{{ __('Optional subjects: open the dropdown beside a student and pick one or more.') }}</p>
                @endif
            </div>

            @if ($roster->isEmpty())
                <div class="border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-6 text-ink-soft">
                    {{ match (true) {
                        $tab === 'list' && $optional->isNotEmpty() => __('No student here has an optional subject yet.'),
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
                                <th class="t-overline w-2/5 px-4 py-3 font-medium text-ink-muted">{{ __('Normal subjects') }}</th>
                                @if ($optional->isNotEmpty())
                                    <th class="t-overline w-1/4 px-4 py-3 pr-6 font-medium text-ink-muted">{{ __('Optional subjects') }}</th>
                                @endif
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
                                    <td class="px-4 py-3 align-top" data-normal>
                                        {{-- A whole class: each student's own section's subjects. --}}
                                        @include('livewire.academics.partials.subject-picks', ['subjects' => $normal->whereIn('id', [...$row['normal'], ...$row['dropped']])->values(), 'taken' => $row['normal'], 'editable' => $canNormal, 'normal' => true])
                                    </td>
                                    @if ($optional->isNotEmpty())
                                        <td class="px-4 py-3 pr-6 align-top">
                                            @include('livewire.academics.partials.subject-picks', ['subjects' => $optional, 'taken' => $row['taken'], 'editable' => $canAssign, 'normal' => false])
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-card>
    @endif

    @if ($dropConfirm)
        <x-confirm
            :title="$dropConfirm['title']"
            :body="$dropConfirm['body']"
            :confirm="__('Take it off')"
            action="confirmDrop"
            cancel="cancelDrop"
            variant="primary"
            dusk="drop-confirm"
        />
    @endif
</div>
