<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Classes')"
        :subtitle="__('The class master, and which sections each class runs. Enrolments point at both, so renaming a class here renames it everywhere.')"
    >
        <x-slot:actions>
            @if ($showClassForm)
                <x-button variant="ghost" size="sm" wire:click="resetClassForm">{{ __('Close') }}</x-button>
            @else
                <x-button size="sm" wire:click="startAddingClass">{{ __('New class') }}</x-button>
            @endif
            <x-button variant="ghost" size="sm" href="{{ route('settings.sections') }}" wire:navigate>{{ __('Sections') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The form opens on demand. Left permanently open it pushed a fifteen-row
         class list off the bottom of a phone screen. --}}
    @if ($showClassForm)
        <div class="border-l-[3px] border-l-copper bg-surface-sunk px-5 py-5 sm:px-6">
            <p class="t-overline text-copper-text">{{ $editingClass ? __('Edit class') : __('New class') }}</p>

            <div class="mt-5 grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2 xl:grid-cols-4">
                <x-form.field name="classForm.code" :label="__('Code')" :helper="__('Printed on marksheets — I, VI, XII')" required wire:model="classForm.code" />
                <x-form.field name="classForm.name" :label="__('Name')" required wire:model="classForm.name" />
                <x-form.field name="classForm.sequence" :label="__('Order')" inputmode="numeric" :helper="__('Teaching order — Nursery 10, Class I 40')" wire:model="classForm.sequence" />
                <x-form.select name="classForm.stream_code" :label="__('Stream')" :options="['SCI' => __('Science'), 'COM' => __('Commerce'), 'HUM' => __('Humanities')]" :helper="__('XI and XII only')" wire:model="classForm.stream_code" />
            </div>

            <div class="mt-6 flex flex-wrap gap-3">
                <x-button wire:click="saveClass" wire:loading.attr="disabled">
                    {{ $editingClass ? __('Save changes') : __('Save class') }}
                </x-button>
                <x-button variant="ghost" wire:click="resetClassForm">{{ __('Cancel') }}</x-button>
            </div>
        </div>
    @endif

    @if ($classes->isEmpty())
        <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-5 py-10 sm:px-6">
            <p class="t-overline text-ink-muted">{{ __('No classes yet') }}</p>
            <p class="max-w-prose text-[15px] leading-6 text-ink-soft">
                {{ __('Add the classes this school teaches, in teaching order. Then assign each one its sections.') }}
            </p>
            <x-button size="sm" wire:click="startAddingClass">{{ __('Add the first class') }}</x-button>
        </div>
    @else
        {{-- ------------------------------------------ phone and tablet: cards --}}
        <div class="flex flex-col gap-4 xl:hidden">
            @foreach ($classes as $class)
                @php $isOpen = $selected === $class->id; @endphp
                <div wire:key="card-{{ $class->id }}" @class([
                    'border-t-[3px] px-5 py-5',
                    'border-t-copper bg-surface-tint' => $isOpen,
                    'border-t-line-strong bg-surface-sunk' => ! $isOpen,
                ])>
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="text-xl leading-none font-medium text-ink">{{ $class->name }}</p>
                            <p class="t-num mt-2 text-xs text-ink-muted">{{ $class->code }}</p>
                        </div>

                        <div class="flex shrink-0 flex-col items-end gap-2">
                            <span class="text-sm text-ink-muted">
                                {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $class->enrollments_count, ['count' => $class->enrollments_count]) }}
                            </span>
                            @unless ($class->is_active)
                                <span class="t-overline bg-warning-fill px-2 py-1 text-warning">{{ __('Inactive') }}</span>
                            @endunless
                        </div>
                    </div>

                    {{-- The assignment lives inside the class here. A panel below
                         a fifteen-row table meant scrolling past every other
                         class to tick a section on this one. --}}
                    @if ($isOpen)
                        <div class="mt-5 border-t border-line pt-4">
                            <p class="t-overline text-ink-muted">{{ __('Sections this class runs') }}</p>

                            @if ($sections->isEmpty())
                                <p class="mt-3 text-[15px] leading-6 text-ink-soft">
                                    {{ __('Sections are a separate master. Add A, B and so on there first.') }}
                                </p>
                                <div class="mt-4">
                                    <x-button size="sm" href="{{ route('settings.sections') }}" wire:navigate>{{ __('Go to sections') }}</x-button>
                                </div>
                            @else
                                <div class="mt-2">
                                    <x-class-sections :school-class="$class" :sections="$sections" :assigned="$assigned" :revision="$assignmentRevision" />
                                </div>

                                <p class="mt-4 text-sm leading-6 text-ink-muted">
                                    {{ __('A section with students already in it cannot be unticked — move them first.') }}
                                </p>
                            @endif
                        </div>
                    @endif

                    <div class="mt-5 grid grid-cols-3 gap-3">
                        @if ($isOpen)
                            <x-button variant="ghost" size="sm" wire:click="$set('selected', null)">{{ __('Collapse') }}</x-button>
                        @else
                            <x-button variant="ghost" size="sm" wire:click="$set('selected', {{ $class->id }})">{{ __('Sections') }}</x-button>
                        @endif
                        <x-button variant="ghost" size="sm" wire:click="editClass({{ $class->id }})">{{ __('Edit') }}</x-button>
                        <x-button variant="ghost" size="sm" wire:click="$set('confirmingClass', {{ $class->id }})">{{ __('Delete') }}</x-button>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- ------------------------------------------- desktop: table + panel --}}
        <div class="hidden grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] gap-12 xl:grid">
            <section class="flex flex-col gap-4">
                <div class="flex items-end justify-between gap-4">
                    <span class="t-overline text-ink-muted">{{ trans_choice('{0}None|{1}1 class|[2,*]:count classes', $classes->count(), ['count' => $classes->count()]) }}</span>
                    <span class="t-overline text-ink-muted">{{ __('Select a class to set its sections') }}</span>
                </div>

                <div class="overflow-x-auto border-t-[3px] border-t-ink">
                    <table class="w-full border-collapse text-[15px]" data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Code') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Students') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($classes as $class)
                                <tr wire:key="row-{{ $class->id }}" @class([
                                    'cursor-pointer border-b border-line-soft last:border-0',
                                    'bg-surface-tint' => $selected === $class->id,
                                    'hover:bg-surface-alt' => $selected !== $class->id,
                                ]) wire:click="$set('selected', {{ $class->id }})">
                                    <td class="t-num px-4 py-3 text-ink">{{ $class->code }}</td>
                                    <td class="px-4 py-3 text-ink">
                                        {{ $class->name }}
                                        @unless ($class->is_active)
                                            <span class="t-overline ml-2 bg-warning-fill px-2 py-1 text-warning">{{ __('Inactive') }}</span>
                                        @endunless
                                    </td>
                                    <td class="t-num px-4 py-3 text-ink-muted">{{ $class->enrollments_count }}</td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center justify-end gap-2">
                                            <x-button variant="ghost" size="sm" wire:click.stop="editClass({{ $class->id }})">{{ __('Edit') }}</x-button>
                                            <x-button variant="ghost" size="sm" wire:click.stop="$set('confirmingClass', {{ $class->id }})">{{ __('Delete') }}</x-button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="flex flex-col gap-6 xl:sticky xl:top-24 xl:self-start">
                <div class="flex flex-col gap-2 border-b border-line pb-4">
                    <h2 class="t-title text-xl">
                        {{ $selectedClass ? __('Sections run by :class', ['class' => $selectedClass->name]) : __('Sections for a class') }}
                    </h2>
                    <p class="text-sm leading-6 text-ink-muted">
                        {{ __('Tick the sections this class runs. Only these are offered when admitting a student into it.') }}
                    </p>
                </div>

                @if (! $selectedClass)
                    <p class="py-6 text-[15px] text-ink-muted">{{ __('Pick a class on the left to assign its sections.') }}</p>
                @elseif ($sections->isEmpty())
                    <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                        <p class="t-overline text-ink-muted">{{ __('No sections yet') }}</p>
                        <p class="max-w-prose text-[15px] leading-6 text-ink-soft">
                            {{ __('Sections are a separate master. Add A, B and so on there, then come back and assign them.') }}
                        </p>
                        <x-button size="sm" href="{{ route('settings.sections') }}" wire:navigate>{{ __('Go to sections') }}</x-button>
                    </div>
                @else
                    <x-class-sections :school-class="$selectedClass" :sections="$sections" :assigned="$assigned" :revision="$assignmentRevision" />

                    <p class="text-sm leading-6 text-ink-muted">
                        {{ __('A section with students already enrolled in this class cannot be unticked — move them first.') }}
                    </p>
                @endif
            </section>
        </div>
    @endif

    @if ($confirmingClass)
        <x-confirm
            :title="__('Remove this class?')"
            :body="__('A class with students enrolled against it cannot be removed — mark it inactive instead.')"
            :confirm="__('Remove class')"
            action="deleteClass"
            cancel="$set('confirmingClass', null)"
        />
    @endif
</div>
