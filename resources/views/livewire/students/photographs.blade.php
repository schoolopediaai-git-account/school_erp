{{--
 | Photographs: a class-section's students in register order, each with
 | their own photograph and their father's and mother's beside it. Picking a
 | file saves it at once; Remove takes one off. A parent's photograph is the
 | family's, and a cell shared with brothers and sisters says so.
--}}
<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Photographs')"
        :subtitle="$readOnly
            ? __('Students and their parents, class by class. You can only look. To add or change a photograph you need Edit on Photographs. A closed session cannot be changed.')
            : __('Students and their parents, class by class. Pick a file under any face and it saves at once. A parent\'s photograph shows for all their children.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="students-photos" :steps="$guide" />

    <x-card tone="raised" accent="copper" :lift="false">
        {{-- Class, section, a name, and whether to see only the gaps. All in the URL. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4 sm:gap-6 lg:w-auto" data-guide="filters">
                <x-form.select
                    name="class"
                    :label="__('Class')"
                    :options="$classes"
                    keyed
                    :placeholder="__('All classes')"
                    class="lg:w-36"
                    wire:model.live="class"
                />

                <x-form.select
                    name="section"
                    :label="__('Section')"
                    :options="$sections"
                    keyed
                    :placeholder="$class ? __('All sections') : __('Pick a class first')"
                    :disabled="! $class"
                    class="lg:w-36"
                    wire:model.live="section"
                />

                <div data-guide="show-missing">
                    <x-form.select
                        name="show"
                        :label="__('Show')"
                        :options="['all' => __('Everyone'), 'missing' => __('No photograph')]"
                        keyed
                        required
                        class="lg:w-48"
                        wire:model.live="show"
                    />
                </div>

                <div data-guide="search">
                    <x-form.field
                        name="search"
                        :label="__('Search')"
                        :placeholder="__('Name or admission number')"
                        wire:model.live.debounce.300ms="search"
                    />
                </div>
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline whitespace-nowrap text-ink-muted" wire:loading.remove wire:target="class,section,search,show">
                    {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $students->total(), ['count' => $students->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="class,section,search,show">{{ __('Searching…') }}</p>

                @if ($class || $search !== '' || $show !== 'all')
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($students->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-success bg-success-fill px-6 py-10">
                @if ($show === 'missing' && $search === '')
                    <p class="t-overline text-success">&check; {{ __('Nothing missing') }}</p>
                    <p class="text-body leading-6 text-ink-soft">{{ __('Every student here, and every parent added, has a photograph.') }}</p>
                @else
                    <p class="text-body leading-6 text-ink-soft">{{ __('No students match these filters.') }}</p>
                @endif
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $students->hasPages()])>
                {{-- data-stack: a card per student below 768, the three faces under the name. --}}
                <table class="w-full min-w-[52rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline w-16 px-6 py-3 text-right font-medium text-ink-muted">{{ __('No.') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink">{{ __('Student\'s photograph') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink">{{ __('Father') }}</th>
                            <th class="t-overline px-6 py-3 font-medium text-ink">{{ __('Mother') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($students as $student)
                            @php $shared = ($children[$student->family_id] ?? 1) > 1; @endphp
                            <tr wire:key="photos-{{ $student->id }}" class="u-row border-b border-line-soft align-top last:border-0">
                                <td class="t-num w-16 px-6 py-4 text-right text-sm text-ink-muted" data-label="{{ __('No.') }}">{{ $students->firstItem() + $loop->index }}</td>

                                <td class="px-4 py-4" data-cell="identity">
                                    <span class="block font-medium text-ink">{{ $student->fullName() }} <x-rte-badge :student="$student" class="ml-1" /></span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $student->admission_no }}</span>
                                    <span class="block text-sm text-ink-soft">
                                        {{ $student->currentEnrollment?->classLabel() ?? '—' }}
                                        @if ($student->currentEnrollment?->roll_no)
                                            · {{ __('Roll :no', ['no' => $student->currentEnrollment->roll_no]) }}
                                        @endif
                                    </span>
                                </td>

                                <td class="px-4 py-4" data-label="{{ __('Student\'s photograph') }}" @if ($loop->first) data-guide="add-photo" @endif>
                                    @include('livewire.students.partials.photo-cell', [
                                        'who' => 'student',
                                        'has' => (bool) $student->photo,
                                        'recorded' => true,
                                        'name' => $student->fullName(),
                                        'shared' => false,
                                        'parent' => null,
                                    ])
                                </td>

                                @foreach (['father' => $student->father, 'mother' => $student->mother] as $who => $parent)
                                    <td @class(['py-4', 'px-4' => $who === 'father', 'px-6' => $who === 'mother']) data-label="{{ $who === 'father' ? __('Father') : __('Mother') }}" @if ($loop->parent->first && $who === 'father') data-guide="parent-photo" @endif>
                                        @include('livewire.students.partials.photo-cell', [
                                            'who' => $who,
                                            'has' => (bool) $parent?->hasPhoto(),
                                            'recorded' => (bool) $parent,
                                            'name' => $parent?->name,
                                            'shared' => $shared,
                                            'parent' => $parent,
                                        ])
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($students->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $students->links() }}</div>
            @endif
        @endif
    </x-card>
</div>
