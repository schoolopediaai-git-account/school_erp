<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Classes')"
        :subtitle="__('The class master, and which sections each class runs. Enrolments point at both, so renaming a class here renames it everywhere.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($showClassForm)
                <x-button variant="ghost" wire:click="resetClassForm">{{ __('Close') }}</x-button>
            @else
                @can('classes.manage:add')
                    <x-button wire:click="startAddingClass" data-guide="new-class">{{ __('New class') }}</x-button>
                @endcan
            @endif
            <x-button variant="ghost" href="{{ route('settings.sections') }}" wire:navigate data-guide="sections-link">{{ __('Sections') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="classes" :steps="$guides['page']" />

    {{-- Every section of the page is a white card with a coloured top rule -
         the dashboard's card (x-card tone="raised"), so a page reads as panels
         on the tinted canvas rather than content floating on it. --}}

    {{-- The form opens on demand. Left permanently open it pushed a fifteen-row
         class list off the bottom of a phone screen. --}}
    @if ($showClassForm)
        <x-card :lift="false" :title="$editingClass ? __('Edit class') : __('New class')" tone="raised" accent="copper">
            <x-slot:action>
                <x-button @click="$dispatch('guide-start', { id: 'classes-form' })" variant="ghost" size="sm" dusk="show-me-how-classes-form">{{ __('Show me how') }}</x-button>
            </x-slot:action>
            <x-guide id="classes-form" :steps="$guides['form']" :only="true" />

            <div class="grid grid-cols-1 gap-x-8 gap-y-6 sm:grid-cols-2 xl:grid-cols-4">
                <x-form.field data-guide="cf-code" name="classForm.code" :label="__('Code')" :helper="__('Printed on marksheets — I, VI, XII')" required wire:model="classForm.code" />
                <x-form.field data-guide="cf-name" name="classForm.name" :label="__('Name')" required wire:model="classForm.name" />
                <x-form.field data-guide="cf-order" name="classForm.sequence" :label="__('Order')" inputmode="numeric" :helper="__('Teaching order — Nursery 10, Class I 40')" wire:model="classForm.sequence" />
                <div data-guide="cf-stream">
                    <x-form.select lookup="stream" name="classForm.stream_code" :label="__('Stream')" :options="$streams" keyed :placeholder="__('No stream')" :helper="__('XI and XII only')" wire:model="classForm.stream_code" />
                </div>
            </div>

            <div class="mt-6 flex flex-wrap gap-3" data-guide="cf-save">
                <x-button wire:click="saveClass" wire:loading.attr="disabled">
                    {{ $editingClass ? __('Save changes') : __('Save class') }}
                </x-button>
                <x-button variant="ghost" wire:click="resetClassForm">{{ __('Cancel') }}</x-button>
            </div>
        </x-card>
    @endif

    {{-- One target for the list at every width: the cards below xl and the
         table from xl are both inside it, and only one of them is shown. --}}
    <div data-guide="class-list">
    @if ($classes->isEmpty())
        <x-card :title="__('No classes yet')" tone="raised" accent="stone">
            <div class="flex flex-col items-start gap-4">
                @can('classes.manage:add')
                    <p class="text-body leading-6 text-ink-soft">
                        {{ __('Add the classes this school teaches, in teaching order. Then assign each one its sections.') }}
                    </p>
                    <x-button size="sm" wire:click="startAddingClass">{{ __('Add the first class') }}</x-button>
                @else
                    <p class="text-body leading-6 text-ink-soft">{{ __('No classes have been set up for this school.') }}</p>
                @endcan
            </div>
        </x-card>
    @else
        {{-- ------------------------------------------ phone and tablet: cards --}}
        <div class="flex flex-col gap-4 xl:hidden">
            @foreach ($classes as $class)
                @php $isOpen = $selected === $class->id; @endphp
                <div wire:key="card-{{ $class->id }}" @class([
                    'u-lift border border-t-[3px] border-line-soft bg-surface-raised px-5 py-5',
                    'border-t-copper' => $isOpen,
                    'border-t-line-strong' => ! $isOpen,
                ])>
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="text-xl leading-none font-medium text-ink">{{ $class->name }}</p>
                            <p class="t-num mt-2 text-sm text-ink-muted">{{ $class->code }}</p>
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
                            <p class="t-overline text-ink-muted">{{ $sessionName ? __('Sections this class runs in :session', ['session' => $sessionName]) : __('Sections this class runs') }}</p>

                            @if ($sections->isEmpty())
                                <p class="mt-3 text-body leading-6 text-ink-soft">
                                    {{ __('Sections are a separate master. Add A, B and so on there first.') }}
                                </p>
                                <div class="mt-4">
                                    <x-button size="sm" href="{{ route('settings.sections') }}" wire:navigate>{{ __('Go to sections') }}</x-button>
                                </div>
                            @else
                                {{-- Without Edit the ticks and seats are shown, not changed. --}}
                                <fieldset @disabled(Gate::denies('classes.manage:edit') || $sessionClosed) class="mt-2">
                                    <x-class-sections :school-class="$class" :sections="$sections" :assigned="$assigned" :revision="$assignmentRevision" />
                                </fieldset>

                                <p class="mt-4 text-sm leading-6 text-ink-muted">
                                    {{ __('A section with students already in it cannot be unticked — move them first.') }}
                                </p>
                            @endif
                        </div>
                    @endif

                    <div class="mt-5 grid grid-cols-3 gap-3">
                        @if ($isOpen)
                            <x-button variant="ghost" size="sm" :active="true" wire:click="$set('selected', null)">{{ __('Collapse') }}</x-button>
                        @else
                            <x-button variant="ghost" size="sm" :active="false" wire:click="$set('selected', {{ $class->id }})">{{ __('Sections') }}</x-button>
                        @endif
                        @can('classes.manage:edit')
                            <x-button variant="ghost" size="sm" :active="$editingClass === $class->id" wire:click="editClass({{ $class->id }})">{{ __('Edit') }}</x-button>
                        @endcan
                        @can('classes.manage:delete')
                            <x-button variant="ghost-danger" size="sm" wire:click="$set('confirmingClass', {{ $class->id }})">{{ __('Delete') }}</x-button>
                        @endcan
                    </div>
                </div>
            @endforeach
        </div>

        {{-- ------------------------------------------- desktop: table + panel --}}
        <div class="hidden grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] items-start gap-x-(--gutter) gap-y-8 xl:grid">
            <x-card :title="__('Classes')" tone="raised" accent="copper">
                <x-slot:action>
                    <span class="t-overline text-ink-muted">
                        {{ trans_choice('{0}None|{1}1 class|[2,*]:count classes', $classes->count(), ['count' => $classes->count()]) }}
                        · {{ __('select one to set its sections') }}
                    </span>
                </x-slot:action>

                {{-- The table runs to the card's edges; its heading row is the
                     card's grey band. --}}
                <div class="-mx-6 -mb-6 overflow-x-auto">
                    <table class="w-full border-collapse text-body" data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Code') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Students') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($classes as $class)
                                <tr wire:key="row-{{ $class->id }}" @class([
                                    'u-row cursor-pointer border-b border-line-soft last:border-0',
                                    'bg-surface-tint' => $selected === $class->id,
                                ]) wire:click="$set('selected', {{ $class->id }})">
                                    <td class="t-num px-6 py-3 text-ink">{{ $class->code }}</td>
                                    <td class="px-4 py-3 text-ink">
                                        {{ $class->name }}
                                        @unless ($class->is_active)
                                            <span class="t-overline ml-2 bg-warning-fill px-2 py-1 text-warning">{{ __('Inactive') }}</span>
                                        @endunless
                                    </td>
                                    <td class="t-num px-4 py-3 text-ink-muted">{{ $class->enrollments_count }}</td>
                                    <td class="px-6 py-3">
                                        {{-- The row itself opens the class; the menu must not. --}}
                                        <div class="flex items-center justify-end" x-on:click.stop>
                                            <x-row-actions :actions="[
                                                ['label' => __('Edit'), 'click' => 'editClass('.$class->id.')', 'active' => $editingClass === $class->id, 'can' => 'classes.manage:edit'],
                                                ['label' => __('Delete'), 'click' => '$set(\'confirmingClass\', '.$class->id.')', 'danger' => true, 'can' => 'classes.manage:delete'],
                                            ]" />
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-card>

            <x-card :lift="false"
                :title="$selectedClass ? ($sessionName ? __('Sections run by :class in :session', ['class' => $selectedClass->name, 'session' => $sessionName]) : __('Sections run by :class', ['class' => $selectedClass->name])) : __('Sections for a class')"
                tone="raised" accent="amber" class="xl:sticky xl:top-24"
            >
                <p class="-mt-2 border-b border-line-soft pb-4 text-sm leading-6 text-ink-muted">
                    @can('classes.manage:edit')
                        {{ __('Tick the sections this class runs. Only these are offered when admitting a student into it.') }}
                    @else
                        {{ __('The sections this class runs. Only these are offered when admitting a student into it.') }}
                    @endcan
                    {{ __('Each year has its own sections: these are for the year picked in the top bar.') }}
                    @if ($sessionClosed)
                        <span class="mt-2 block text-ink-soft">{{ __('This year is closed, so its sections are only shown.') }}</span>
                    @endif
                </p>

                @if (! $selectedClass)
                    <p class="py-6 text-body text-ink-muted">{{ __('Pick a class on the left to assign its sections.') }}</p>
                @elseif ($sections->isEmpty())
                    <div class="mt-4 flex flex-col items-start gap-4 bg-surface-sunk px-6 py-8">
                        <p class="t-overline text-ink-muted">{{ __('No sections yet') }}</p>
                        <p class="text-body leading-6 text-ink-soft">
                            {{ __('Sections are a separate master. Add A, B and so on there, then come back and assign them.') }}
                        </p>
                        <x-button size="sm" href="{{ route('settings.sections') }}" wire:navigate>{{ __('Go to sections') }}</x-button>
                    </div>
                @else
                    <fieldset @disabled(Gate::denies('classes.manage:edit') || $sessionClosed) class="contents">
                        <x-class-sections :school-class="$selectedClass" :sections="$sections" :assigned="$assigned" :revision="$assignmentRevision" />
                    </fieldset>

                    <p class="mt-4 border-t border-line-soft pt-4 text-sm leading-6 text-ink-muted">
                        {{ __('A section with students already enrolled in this class cannot be unticked — move them first.') }}
                    </p>
                @endif
            </x-card>
        </div>
    @endif
    </div>

    @if ($confirmingClass)
        <x-confirm
            :title="__('Remove this class?')"
            :body="__('A class with students enrolled against it cannot be removed — mark it inactive instead.')"
            :confirm="__('Remove class')"
            action="deleteClass"
            cancel="$set('confirmingClass', null)"
        >
            <div class="mt-4">
                <x-button @click="$dispatch('guide-start', { id: 'classes-delete' })" variant="ghost" size="sm" dusk="show-me-how-classes-delete">{{ __('Show me how') }}</x-button>
            </div>
            <x-guide id="classes-delete" :steps="$guides['delete']" :only="true" />
        </x-confirm>
    @endif
</div>
