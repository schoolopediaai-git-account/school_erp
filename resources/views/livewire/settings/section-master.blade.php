@php
    // Fifteen class codes on one row is noise at every width and a wall at 360.
    // Show enough to recognise the pattern, then a count that expands.
    $chipLimit = 6;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Sections')"
        :subtitle="__('One list for the whole school. Which classes run a section is set on the class screen.')"
    >
        <x-slot:actions>
            @if ($showForm)
                <x-button variant="ghost" size="sm" wire:click="resetForm">{{ __('Close') }}</x-button>
            @else
                <x-button size="sm" wire:click="startAdding">{{ __('New section') }}</x-button>
            @endif
            <x-button variant="ghost" size="sm" href="{{ route('settings.classes') }}" wire:navigate>{{ __('Classes') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The form opens on demand rather than sitting above the list forever.
         On a phone that is the difference between seeing your sections and
         scrolling past a form to reach them. --}}
    {{-- Every section of the page is a white card with a coloured top rule -
         the dashboard's card (x-card tone="raised"). --}}
    @if ($showForm)
        <x-card :lift="false" :title="$editing ? __('Edit section') : __('New section')" tone="raised" accent="amber">
            <div class="flex flex-col gap-5 sm:flex-row sm:items-end sm:gap-6">
                <div class="sm:w-48">
                    <x-form.field name="form.name" :label="__('Section name')" :helper="__('A, B, Blue, Rose')" required wire:model="form.name" />
                </div>

                <div class="sm:pb-2">
                    <x-form.checkbox
                        name="form.is_active"
                        :label="__('Active')"
                        :helper="__('Inactive keeps history but is not offered for new admissions')"
                        wire:model="form.is_active"
                    />
                </div>

                <div class="flex flex-wrap gap-3 sm:ml-auto sm:shrink-0">
                    <x-button wire:click="save" wire:loading.attr="disabled">{{ $editing ? __('Save changes') : __('Save section') }}</x-button>
                    <x-button variant="ghost" wire:click="resetForm">{{ __('Cancel') }}</x-button>
                </div>
            </div>
        </x-card>
    @endif

    @if ($sections->isEmpty())
        <x-card :title="__('No sections yet')" tone="raised" accent="stone">
            <div class="flex flex-col items-start gap-4">
                <p class="max-w-prose text-body leading-6 text-ink-soft">
                    {{ __('Add A, B, C and so on. Then assign them to classes — a class only offers the sections it runs.') }}
                </p>
                <x-button size="sm" wire:click="startAdding">{{ __('Add the first section') }}</x-button>
            </div>
        </x-card>
    @else
        {{-- ------------------------------------------------ phone: one card per section --}}
        <div class="flex flex-col gap-4 md:hidden">
            @foreach ($sections as $section)
                <div wire:key="card-{{ $section->id }}" class="u-lift border border-t-[3px] border-line-soft border-t-copper bg-surface-raised px-5 py-5" x-data="{ open: false }">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-2xl leading-none font-medium text-ink">{{ $section->name }}</p>
                            <p class="mt-2 text-sm text-ink-muted">
                                {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $section->enrollments_count, ['count' => $section->enrollments_count]) }}
                            </p>
                        </div>

                        <span @class([
                            't-overline shrink-0 px-2 py-1',
                            'bg-success-fill text-success' => $section->is_active,
                            'bg-warning-fill text-warning' => ! $section->is_active,
                        ])>{{ $section->is_active ? __('Active') : __('Inactive') }}</span>
                    </div>

                    <div class="mt-5 border-t border-line pt-4">
                        <p class="t-overline text-ink-muted">{{ __('Run by') }}</p>

                        @if ($section->school_classes_count === 0)
                            <p class="mt-2 text-body text-ink-muted">{{ __('Not assigned to any class') }}</p>
                        @else
                            <div class="mt-2 flex flex-wrap gap-1.5">
                                @foreach ($section->schoolClasses->take($chipLimit) as $class)
                                    <span class="t-overline border border-line px-2 py-1 text-ink-muted">{{ $class->code }}</span>
                                @endforeach

                                @if ($section->school_classes_count > $chipLimit)
                                    <button type="button" @click="open = ! open" class="t-overline border border-line-strong px-2 py-1 text-copper-text">
                                        <span x-show="! open">+{{ $section->school_classes_count - $chipLimit }}</span>
                                        <span x-show="open" x-cloak>{{ __('Less') }}</span>
                                    </button>
                                @endif
                            </div>

                            @if ($section->school_classes_count > $chipLimit)
                                <div x-show="open" x-cloak x-collapse class="mt-1.5 flex flex-wrap gap-1.5">
                                    @foreach ($section->schoolClasses->skip($chipLimit) as $class)
                                        <span class="t-overline border border-line px-2 py-1 text-ink-muted">{{ $class->code }}</span>
                                    @endforeach
                                </div>
                            @endif
                        @endif
                    </div>

                    {{-- Actions on their own row, edge to edge - no reaching for
                         a button that sits off the side of a scrolling table. --}}
                    <div class="mt-5 grid grid-cols-2 gap-3">
                        <x-button variant="ghost" size="sm" :active="$editing === $section->id" wire:click="edit({{ $section->id }})">{{ __('Edit') }}</x-button>
                        <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingDelete', {{ $section->id }})">{{ __('Delete') }}</x-button>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- ------------------------------------------------ tablet and up: table --}}
        <x-card :title="__('Sections')" tone="raised" accent="copper" class="hidden md:block">
        <div class="-mx-6 -mb-6 overflow-x-auto">
            <table class="w-full border-collapse text-body" data-pin>
                <thead>
                    <tr class="bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Section') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Run by') }}</th>
                        <th class="t-overline px-4 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Students') }}</th>
                        <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('State') }}</th>
                        <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($sections as $section)
                        <tr wire:key="row-{{ $section->id }}" class="border-b border-line-soft last:border-0 u-row" x-data="{ open: false }">
                            <td class="px-6 py-4 align-top">
                                <span class="text-lg font-medium text-ink">{{ $section->name }}</span>
                            </td>

                            <td class="px-4 py-4 align-top">
                                @if ($section->school_classes_count === 0)
                                    <span class="text-ink-muted">{{ __('Not assigned') }}</span>
                                @else
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        @foreach ($section->schoolClasses->take($chipLimit) as $class)
                                            <span class="t-overline border border-line px-2 py-1 text-ink-muted">{{ $class->code }}</span>
                                        @endforeach

                                        @if ($section->school_classes_count > $chipLimit)
                                            <button type="button" @click="open = ! open" class="t-overline border border-line-strong px-2 py-1 text-copper-text">
                                                <span x-show="! open">+{{ $section->school_classes_count - $chipLimit }} {{ __('more') }}</span>
                                                <span x-show="open" x-cloak>{{ __('Show less') }}</span>
                                            </button>
                                        @endif
                                    </div>

                                    @if ($section->school_classes_count > $chipLimit)
                                        <div x-show="open" x-cloak x-collapse class="mt-1.5 flex flex-wrap gap-1.5">
                                            @foreach ($section->schoolClasses->skip($chipLimit) as $class)
                                                <span class="t-overline border border-line px-2 py-1 text-ink-muted">{{ $class->code }}</span>
                                            @endforeach
                                        </div>
                                    @endif
                                @endif
                            </td>

                            <td class="t-num px-4 py-4 align-top text-ink-muted">{{ $section->enrollments_count }}</td>

                            <td class="px-4 py-4 align-top">
                                <span @class([
                                    't-overline px-2 py-1 whitespace-nowrap',
                                    'bg-success-fill text-success' => $section->is_active,
                                    'bg-warning-fill text-warning' => ! $section->is_active,
                                ])>{{ $section->is_active ? __('Active') : __('Inactive') }}</span>
                            </td>

                            <td class="px-6 py-4 align-top">
                                <div class="flex items-center justify-end">
                                    <x-row-actions :actions="[
                                        ['label' => __('Edit'), 'click' => 'edit('.$section->id.')', 'active' => $editing === $section->id],
                                        ['label' => __('Delete'), 'click' => '$set(\'confirmingDelete\', '.$section->id.')', 'danger' => true],
                                    ]" />
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        </x-card>
    @endif

    {{-- The explanation is worth having, but not worth a third of the screen
         every visit. --}}
    <x-card tone="raised" accent="stone">
        <details>
            <summary class="t-overline cursor-pointer text-ink-muted hover:text-ink">{{ __('How the class link works') }}</summary>
            <p class="mt-3 max-w-2xl text-body leading-6 text-ink-soft">
                {{ __('A section belongs to the school, not to a class. Assigning it to a class creates the link, and every enrolment points at both — so a section with students in it cannot be unassigned or removed. Mark it inactive instead and it stops being offered for new admissions.') }}
            </p>
        </details>
    </x-card>

    @if ($confirming)
        <x-confirm
            :title="__('Remove section :name?', ['name' => $confirming->name])"
            :body="$confirming->enrollments_count > 0
                ? __('This section has :count students in it, so it cannot be removed — their enrolments point at it. Mark it inactive instead.', ['count' => $confirming->enrollments_count])
                : __('It will be removed from the :count classes that run it. No student is enrolled in it, so nothing is lost.', ['count' => $confirming->school_classes_count])"
            :confirm="__('Remove section')"
            action="delete"
            cancel="$set('confirmingDelete', null)"
        />
    @endif
</div>
