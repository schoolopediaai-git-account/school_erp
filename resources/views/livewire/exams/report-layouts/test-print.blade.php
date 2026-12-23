{{-- A real student's card with the guides drawn and the picture under it -
     held against the paper, it shows what is out of place. --}}
<x-card id="test-print" :title="__('Test print')" tone="raised" :lift="false" class="scroll-mt-24">
    <div class="flex flex-col gap-5">
        <p class="-mt-2 text-body text-ink-soft">
            {{ __('Prints one student’s card from the layout as last saved, with each box outlined and the uploaded picture under it. Exam 1 is what the layout’s “Exam 1” values show, Exam 2 its “Exam 2” values, and so on.') }}
        </p>

        @if ($test['classes'] === [])
            <p class="border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-body text-ink">
                {{ __('Give this layout a class first — the test print uses one of its students.') }}
            </p>
        @else
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-3">
                <div wire:key="tp-class-{{ $testClassId }}">
                    <x-form.select name="testClassId" :label="__('Class')" keyed required wire:model.live="testClassId" :placeholder="__('Pick a class')" :options="$test['classes']" />
                </div>
                <div wire:key="tp-section-{{ $testClassId }}-{{ $testSectionId }}">
                    <x-form.select name="testSectionId" :label="__('Section')" keyed required wire:model.live="testSectionId"
                        :placeholder="$testClassId ? ($test['sections'] === [] ? __('Nobody in this class') : __('Pick a section')) : __('Pick a class first')"
                        :disabled="$test['sections'] === []" :options="$test['sections']" />
                </div>
                <div wire:key="tp-student-{{ $testClassId }}-{{ $testSectionId }}-{{ $testStudentId }}">
                    <x-form.select name="testStudentId" :label="__('Student')" keyed required wire:model.live="testStudentId"
                        :placeholder="$testSectionId !== null ? __('Pick a student') : __('Pick a section first')"
                        :disabled="$test['students'] === []" :options="$test['students']" />
                </div>
            </div>

            <div class="grid grid-cols-1 gap-5 sm:grid-cols-3">
                @foreach ([0, 1, 2] as $slot)
                    @php
                        $taken = array_values(array_diff($testExamIds, [$testExamIds[$slot] ?? null]));
                        $offer = array_diff_key($test['exams'], array_flip($taken));
                        $open = $slot <= count($testExamIds);
                    @endphp
                    <div wire:key="tp-exam-{{ $slot }}-{{ implode('-', $testExamIds) }}-{{ $testClassId }}">
                        <x-form.select name="testExam{{ $slot }}" :label="__('Exam :n', ['n' => $slot + 1])" keyed :required="$slot === 0"
                            :selected="$testExamIds[$slot] ?? null"
                            :placeholder="! $testClassId ? __('Pick a class first') : ($open ? ($slot === 0 ? __('Pick an exam') : __('None')) : __('Pick Exam :n first', ['n' => $slot]))"
                            :disabled="! $open || $offer === []"
                            x-on:change="$wire.setTestExam({{ $slot }}, $event.target.value)"
                            :options="$offer" />
                    </div>
                @endforeach
            </div>

            <div class="flex flex-col gap-3 border-t border-line-soft pt-5 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm text-ink-muted">{{ __('Save the layout before a test print — unsaved moves do not print.') }}</p>
                @if ($test['link'])
                    <x-button :href="$test['link']" target="_blank" rel="noopener" data-test-print>{{ __('Test print') }} ↗</x-button>
                @else
                    <x-button disabled>{{ __('Test print') }}</x-button>
                @endif
            </div>
        @endif
    </div>
</x-card>
