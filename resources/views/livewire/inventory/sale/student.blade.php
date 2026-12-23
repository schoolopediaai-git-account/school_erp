{{--
 | Who is buying (Sale). Chosen: the photo, name, admission number, class
 | and section, with "Change". Not yet: Class, then Section - always two
 | dropdowns - which list the students; or a name / admission number typed
 | straight in. Up/Down walk the list, Enter chooses.
--}}
<x-fieldset :title="__('Student')" :columns="1">
    @if ($card)
        <div class="flex flex-wrap items-center gap-4 border border-line-soft bg-surface-sunk px-4 py-3" dusk="sale-student">
            <x-student-photo :student="$card['student']" size="sm" />
            <div class="min-w-0 flex-1">
                <p class="truncate font-medium text-ink">{{ $card['name'] }}</p>
                <p class="t-num text-sm text-ink-muted">
                    {{ __('Adm. no :no', ['no' => $card['admission_no']]) }} · {{ $card['class'] }}@if ($card['section'] !== '') · {{ __('Section :name', ['name' => $card['section']]) }}@endif
                </p>
            </div>
            <x-button size="sm" variant="ghost" wire:click="changeStudent" dusk="sale-student-change">{{ __('Change') }}</x-button>
        </div>
    @else
        <div class="grid grid-cols-1 gap-5 sm:grid-cols-2" x-data>
            <x-form.select name="classId" :label="__('Class')" :options="$classes" :keyed="true" :placeholder="__('Choose the class')" wire:model.live="classId" dusk="sale-class" />
            <x-form.select
                name="sectionId"
                :label="__('Section')"
                :options="$sections"
                :keyed="true"
                :placeholder="$classId !== '' ? __('All sections') : __('Choose the class first')"
                :disabled="$classId === ''"
                wire:model.live="sectionId"
                dusk="sale-section"
            />

            <div class="flex flex-col gap-2 sm:col-span-2">
                <label for="sale-student-search" class="t-overline text-ink-muted">{{ __('Or find by name or admission number') }}</label>
                <input
                    id="sale-student-search"
                    type="text"
                    inputmode="search"
                    role="searchbox"
                    autocomplete="off"
                    autofocus
                    wire:model.live.debounce.300ms="studentSearch"
                    placeholder="{{ __('Type two letters of the name, or the admission number…') }}"
                    x-on:keydown.down.prevent="$el.closest('div').parentElement.querySelector('[data-student]')?.focus()"
                    x-on:keydown.enter.prevent="$el.closest('div').parentElement.querySelector('[data-student]')?.click()"
                    @error('form.student_id') aria-invalid="true" @enderror
                    class="u-input"
                    dusk="sale-student-search"
                />
            </div>

            @if ($classId !== '' || mb_strlen(trim($studentSearch)) >= 2)
                <div class="border border-line-soft sm:col-span-2" wire:loading.class="opacity-60" wire:target="studentSearch, classId, sectionId">
                    @if ($matches !== [])
                        <ul class="flex max-h-80 flex-col overflow-y-auto" role="list" aria-label="{{ __('Students') }}">
                            @foreach ($matches as $match)
                                <li wire:key="sale-student-{{ $match['id'] }}" class="border-b border-line-soft last:border-b-0">
                                    <button
                                        type="button"
                                        data-student
                                        wire:click="pickStudent({{ $match['id'] }})"
                                        x-on:keydown.down.prevent="$el.closest('li').nextElementSibling?.querySelector('button')?.focus()"
                                        x-on:keydown.up.prevent="($el.closest('li').previousElementSibling?.querySelector('button') ?? document.getElementById('sale-student-search')).focus()"
                                        class="flex w-full items-center gap-3 px-3 py-2.5 text-left transition-colors hover:bg-surface-alt focus-visible:bg-surface-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-copper"
                                        dusk="sale-student-{{ $match['id'] }}"
                                    >
                                        <span class="min-w-0 flex-1">
                                            <span class="flex min-w-0 items-center"><span class="truncate font-medium text-ink">{{ $match['name'] }}</span><x-rte-badge :rte="(bool) ($match['rte'] ?? false)" class="ml-1 shrink-0" /></span>
                                            <span class="t-num block truncate text-sm text-ink-muted">
                                                {{ $match['admission_no'] }} · {{ $match['class'] }}@if ($match['section'] !== '') · {{ $match['section'] }}@endif
                                            </span>
                                        </span>
                                        <span class="t-label shrink-0 text-sm text-copper-text" aria-hidden="true">{{ __('Choose') }}</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @elseif (mb_strlen(trim($studentSearch)) >= 2)
                        <p class="px-3 py-3 text-body text-ink-muted">{{ __('No student this session matches “:term”.', ['term' => trim($studentSearch)]) }}</p>
                    @else
                        <p class="px-3 py-3 text-body text-ink-muted">{{ __('No students in this class this session.') }}</p>
                    @endif
                </div>
            @endif
        </div>
    @endif

    @error('form.student_id')
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
    @enderror
</x-fieldset>
