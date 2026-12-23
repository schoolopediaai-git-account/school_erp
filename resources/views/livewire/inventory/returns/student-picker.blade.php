{{--
 | From a student: Class, then Section (two dropdowns), or a name or
 | admission number. A class on its own lists that class to walk down.
 | Choosing a student opens what they can bring back. Expects $classes,
 | $sections, $matches.
--}}
<x-card :lift="false" tone="raised" accent="copper">
    <div class="flex flex-col gap-5">
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4 lg:items-start">
            <div class="sm:col-span-2">
                <x-form.field name="studentSearch" type="search" :label="__('Find the student')" :helper="__('Name or admission number')" wire:model.live.debounce.350ms="studentSearch" autocomplete="off" dusk="returns-student-search" />
            </div>
            <x-form.select name="class" :label="__('Class')" :options="$classes" :keyed="true" :placeholder="__('All classes')" wire:model.live="class" />
            <x-form.select
                name="section"
                :label="__('Section')"
                :options="$sections"
                :keyed="true"
                :placeholder="$class ? __('All sections') : __('Pick a class first')"
                :disabled="! $class"
                wire:model.live="section"
            />
        </div>

        <div wire:loading.delay wire:target="studentSearch,class,section" class="t-overline text-ink-muted">{{ __('Loading…') }}</div>

        @if ($matches->isNotEmpty())
            <ul class="flex flex-col border-t border-line-soft" role="list" aria-label="{{ __('Students') }}">
                @foreach ($matches as $match)
                    @php $enrollment = $match->enrollments->first(); @endphp
                    <li wire:key="returns-student-{{ $match->id }}" class="border-b border-line-soft last:border-b-0">
                        <button
                            type="button"
                            wire:click="pickStudent({{ $match->id }})"
                            wire:loading.attr="disabled"
                            wire:target="pickStudent({{ $match->id }})"
                            class="flex w-full items-center gap-4 px-2 py-3 text-left transition-colors hover:bg-surface-alt focus-visible:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper"
                            dusk="returns-pick-student-{{ $match->id }}"
                        >
                            <span class="min-w-0 flex-1">
                                <span class="block font-medium text-ink">{{ $match->fullName() }} <x-rte-badge :student="$match" class="ml-1" /></span>
                                <span class="t-num block text-sm text-ink-muted">
                                    {{ $match->admission_no }}@if ($enrollment) · {{ $enrollment->classLabel() }}@endif
                                </span>
                            </span>
                            <span class="t-label shrink-0 text-sm text-copper-text" aria-hidden="true">{{ __('Choose') }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        @elseif (mb_strlen(trim($studentSearch)) >= 2)
            <p class="border-t border-line-soft pt-4 text-body text-ink-muted">{{ __('Nobody matches “:term”.', ['term' => trim($studentSearch)]) }}</p>
        @elseif ($class)
            <p class="border-t border-line-soft pt-4 text-body text-ink-muted">{{ __('No students in this class this session.') }}</p>
        @else
            <p class="border-t border-line-soft pt-4 text-body text-ink-muted">{{ __('Choose the class and section, or type two letters of the name.') }}</p>
        @endif
    </div>
</x-card>
