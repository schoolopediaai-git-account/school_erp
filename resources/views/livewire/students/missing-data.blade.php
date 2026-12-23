{{--
 | Incomplete data, one detail: the students who lack it, each with an input
 | for that detail and nothing else. A cell saves as it changes - text when
 | the clerk leaves it, a list or a date the moment it is picked - and the row
 | turns green with a tick. It stays on the list until the page is opened
 | again, so nothing moves while the clerk works down it.
 |
 | Tab order runs down the inputs, so a class's blood groups are typed as one
 | column: pick, Tab, pick.
--}}
@php
    $editor = $spec['editor'];
    $columnLabel = $spec['label'];
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Missing data: :detail', ['detail' => $columnLabel])"
        :subtitle="$readOnly
            ? __('Students of this session who do not have this detail. You can only read the list. To fill it in you need Edit on Incomplete data. A closed session cannot be changed.')
            : __('Students of this session who do not have this detail. Each entry saves by itself when you move to the next. A saved row turns green and stays until you open the page again.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" size="sm" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @can('students.export')
                <x-button variant="ghost" wire:click="export" wire:loading.attr="disabled" wire:target="export" data-guide="export">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endcan
            <x-button variant="ghost" href="{{ route('students.incomplete', array_filter(['class' => $class, 'section' => $section])) }}" wire:navigate data-guide="all-details">
                {{ __('All details') }}
            </x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- Hidden: the balloons are teleported to <body>; this only keeps the
         wrapper out of the page's gap. --}}
    <div hidden><x-guide id="students-missing-data" :steps="$guide" /></div>

    <x-card tone="raised" accent="copper" :lift="false">
        {{-- Which detail, which class, which section - and a name. All in the URL. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-4 sm:gap-6 lg:w-auto" data-guide="filters">
                <div class="col-span-2 sm:col-span-1" data-guide="detail">
                    <x-form.select
                        name="field"
                        :label="__('Detail')"
                        :options="$fields"
                        keyed
                        required
                        class="lg:w-56"
                        wire:model.live="field"
                    />
                </div>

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

                <div class="col-span-2 sm:col-span-1" data-guide="search">
                    <x-form.field
                        name="search"
                        :label="__('Search')"
                        :placeholder="__('Name or admission number')"
                        wire:model.live.debounce.300ms="search"
                    />
                </div>
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline whitespace-nowrap text-ink-muted" wire:loading.remove wire:target="field,class,section,search">
                    {{ trans_choice('{0}Nobody missing it|{1}1 student|[2,*]:count students', $students->total(), ['count' => $students->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="field,class,section,search">{{ __('Searching…') }}</p>

                @if ($class || $search !== '')
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($students->isEmpty())
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-success bg-success-fill px-6 py-10" data-guide="nothing-missing">
                <p class="t-overline text-success">&check; {{ __('Nothing missing') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($search !== '')
                        {{ __('Nobody by that name is missing this detail.') }}
                    @else
                        {{ __('Every student on this list has their :detail filled in. Pick another detail, or go back to all details.', ['detail' => mb_strtolower($columnLabel)]) }}
                    @endif
                </p>
                <x-button variant="ghost" size="sm" href="{{ route('students.incomplete', array_filter(['class' => $class, 'section' => $section])) }}" wire:navigate>{{ __('All details') }}</x-button>
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $students->hasPages()]) data-guide="missing-table">
                {{-- data-stack: a card per student below 768, the input under the name. --}}
                <table
                    class="w-full min-w-[46rem] border-collapse text-body"
                    data-stack
                    data-pin="2"
                    style="--pin-offset: 4rem"
                >
                    <thead>
                        <tr class="bg-surface-sunk text-left" data-guide="sort">
                            <th class="t-overline w-16 px-6 py-3 text-right font-medium text-ink-muted">{{ __('No.') }}</th>
                            <x-sort-header column="name" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="admission" :label="__('Adm. no')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <x-sort-header column="roll" :label="__('Roll no')" :sort="$sort" :dir="$dir" class="px-4 py-3 whitespace-nowrap text-ink-muted" />
                            <th class="t-overline min-w-[16rem] px-6 py-3 font-medium text-ink">{{ $columnLabel }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($students as $student)
                            @php
                                $id = $student->id;
                                $blank = \App\Support\Students\MissingFields::isBlank($student, $field);
                                $noParent = ($field === 'father_mobile' && ! $student->father)
                                    || ($field === 'mother_mobile' && ! $student->mother)
                                    || ($field === 'parent_email' && ! $student->father && ! $student->mother);
                            @endphp
                            {{-- Green once filled, with the word as well as the colour. --}}
                            <tr
                                wire:key="missing-{{ $field }}-{{ $id }}"
                                @if (! $blank) data-done @endif
                                @class([
                                    'border-b border-line-soft last:border-0',
                                    'u-row' => $blank,
                                    'bg-success-fill' => ! $blank,
                                ])
                            >
                                <td class="t-num w-16 px-6 py-3 text-right text-sm text-ink-muted" data-label="{{ __('No.') }}">{{ $students->firstItem() + $loop->index }}</td>

                                <td class="px-4 py-3" data-cell="identity">
                                    <span class="flex items-center gap-3">
                                        <x-student-photo :student="$student" size="sm" />
                                        <span class="min-w-0">
                                            <span class="block font-medium text-ink">{{ $student->fullName() }} <x-rte-badge :student="$student" class="ml-1" /></span>
                                            @if (! $blank)
                                                <span class="t-overline text-success">&check; {{ __('Saved') }}</span>
                                            @endif
                                        </span>
                                    </span>
                                </td>

                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Adm. no') }}">{{ $student->admission_no }}</td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">{{ $student->currentEnrollment?->classLabel() ?? '—' }}</td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Roll no') }}">{{ $student->currentEnrollment?->roll_no ?: '—' }}</td>

                                <td class="px-6 py-2" data-label="{{ $columnLabel }}">
                                    <div @class([
                                        'border-l-[3px] pl-3',
                                        'border-l-error' => $blank,
                                        'border-l-success' => ! $blank,
                                    ])>
                                        @if ($noParent)
                                            {{-- Nobody to give the number to: a parent is added with a name. --}}
                                            <p class="py-2 text-sm leading-5 text-ink-soft">
                                                {{ $field === 'mother_mobile' ? __('No mother added.') : ($field === 'father_mobile' ? __('No father added.') : __('No parent added.')) }}
                                                @can('parents.view')
                                                    <a href="{{ route('parents.index', ['parent' => $student->family_id]) }}" wire:navigate class="text-copper-text underline-offset-4 hover:underline">{{ __('Add on Parents') }}</a>
                                                @endcan
                                            </p>
                                        @elseif ($field === 'aadhaar' && ! $blank)
                                            {{-- Never shown in full on a list (DPDP, 8.9). --}}
                                            <p class="t-num py-2 text-ink">{{ \App\Support\Privacy\Mask::aadhaar($student->aadhaar) }}</p>
                                        @elseif ($readOnly)
                                            <p class="py-2 text-sm text-ink-muted">{{ $blank ? __('Missing') : __('Recorded') }}</p>
                                        @elseif ($editor === 'photo')
                                            <div class="flex flex-col gap-2 py-1">
                                                <input
                                                    type="file"
                                                    wire:model="photos.{{ $id }}"
                                                    accept=".jpg,.jpeg,.png,.webp,.gif,.bmp,.avif"
                                                    aria-label="{{ __('Photograph of :name', ['name' => $student->fullName()]) }}"
                                                    class="max-w-full text-body file:mr-3 file:border file:border-line-strong file:bg-transparent file:px-3 file:py-1.5 file:font-mono file:text-sm file:tracking-[0.04em] file:text-ink file:uppercase"
                                                />
                                                <p class="font-mono text-sm tracking-[0.06em] text-ink-muted" wire:loading wire:target="photos.{{ $id }}">{{ __('Uploading…') }}</p>
                                                @error("photos.{$id}")
                                                    <p class="font-mono text-sm tracking-[0.06em] text-error">{{ $message }}</p>
                                                @enderror
                                            </div>
                                        @elseif ($editor === 'select')
                                            <x-form.select
                                                name="values.{{ $id }}.value"
                                                :label="__(':detail of :name', ['detail' => $columnLabel, 'name' => $student->fullName()])"
                                                hide-label
                                                :options="$options"
                                                keyed
                                                required
                                                wire:model.live="values.{{ $id }}.value"
                                            />
                                        @elseif ($editor === 'date')
                                            <x-form.date
                                                name="values.{{ $id }}.value"
                                                :label="__(':detail of :name', ['detail' => $columnLabel, 'name' => $student->fullName()])"
                                                hide-label
                                                range="lifetime"
                                                :value="$values[$id]['value'] ?? null"
                                                wire:model.live="values.{{ $id }}.value"
                                            />
                                        @elseif ($editor === 'phone')
                                            <x-form.phone
                                                name="values.{{ $id }}.value"
                                                :label="__(':detail of :name', ['detail' => $columnLabel, 'name' => $student->fullName()])"
                                                hide-label
                                                wire:model.blur="values.{{ $id }}.value"
                                            />
                                        @elseif ($editor === 'address')
                                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-[1fr_7rem]">
                                                <x-form.field
                                                    name="values.{{ $id }}.address"
                                                    :label="__('Permanent address of :name', ['name' => $student->fullName()])"
                                                    hide-label
                                                    :placeholder="__('House, street, area')"
                                                    maxlength="500"
                                                    wire:model.blur="values.{{ $id }}.address"
                                                />
                                                <x-form.field
                                                    name="values.{{ $id }}.pin"
                                                    :label="__('PIN code of :name', ['name' => $student->fullName()])"
                                                    hide-label
                                                    :placeholder="__('PIN')"
                                                    inputmode="numeric"
                                                    maxlength="6"
                                                    class="t-num"
                                                    wire:model.blur="values.{{ $id }}.pin"
                                                />
                                            </div>
                                        @else
                                            <x-form.field
                                                name="values.{{ $id }}.value"
                                                :label="__(':detail of :name', ['detail' => $columnLabel, 'name' => $student->fullName()])"
                                                hide-label
                                                :type="$editor === 'email' ? 'email' : 'text'"
                                                :placeholder="match ($field) {
                                                    'aadhaar' => __('12 digits'),
                                                    'parent_email' => __('name@example.com'),
                                                    default => null,
                                                }"
                                                :inputmode="$editor === 'digits' ? 'numeric' : null"
                                                :maxlength="match ($field) { 'aadhaar' => 12, 'roll_no' => 10, 'parent_email' => 255, default => 30 }"
                                                @class(['t-num' => $editor === 'digits'])
                                                wire:model.blur="values.{{ $id }}.value"
                                            />
                                        @endif
                                    </div>
                                </td>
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
