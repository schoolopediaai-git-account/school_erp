<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Students')"
        :subtitle="$isParent
            ? __('Your children.')
            : ($teachesOnly
            ? __('Students of your class only (you are its class teacher), this session. Class teachers are set on Academics → Class teachers.')
            : __('All students of this session.'))"
    >
        <x-slot:actions>
            {{-- The walk-through again, for anyone who closed it once. --}}
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            {{-- Every student the filters leave, not only this page, with their
                 parents. Only for roles given students.export. --}}
            @can('students.export')
                <x-button variant="ghost" wire:click="export" wire:loading.attr="disabled" wire:target="export" data-guide="export">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endcan
            {{-- The details the records still lack, class by class. --}}
            @if (! $isParent && Gate::allows('students.incomplete'))
                <x-button variant="ghost" href="{{ route('students.incomplete') }}" wire:navigate data-guide="incomplete">{{ __('Incomplete data') }}</x-button>
            @endif
            {{-- The export's sheet, read back: adds and changes students, so
                 it needs both Add and Edit, and the whole register. --}}
            @if (! $isParent && ! $teachesOnly && Gate::allows('students.view:add') && Gate::allows('students.view:edit'))
                <x-button variant="ghost" href="{{ route('students.import') }}" wire:navigate data-guide="import">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 10.5v-8M4.5 6 8 2.5 11.5 6M2.5 13.5h11"/></svg>
                    {{ __('Import') }}
                </x-button>
            @endif
            @if (! $isParent && Gate::allows('students.view:add'))
                <x-button href="{{ route('students.create') }}" wire:navigate data-guide="new-admission">{{ __('New admission') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="students-list" :steps="$guide" />

    {{-- The register is one white card: filters, then the table, then the
         pages - so the list reads as a panel on the tinted canvas. --}}
    <x-card tone="raised" accent="copper">
        {{-- Filters. Every one is in the URL, so this view is shareable. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="lg:max-w-xs lg:min-w-48 lg:flex-1" data-guide="search">
                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="__('Name or admission number')"
                    wire:model.live.debounce.300ms="search"
                />
            </div>

            {{-- Five filters: two to a row on a phone, three on a tablet, one line on a laptop. --}}
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 sm:gap-6 lg:flex lg:items-end lg:gap-5" data-guide="filters">
                <x-form.select
                    name="class"
                    :label="__('Class')"
                    :options="$classes"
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

                <x-form.select
                    name="stream"
                    :label="__('Stream')"
                    :options="$streams"
                    keyed
                    :placeholder="__('All streams')"
                    class="lg:w-36"
                    wire:model.live="stream"
                    dusk="filter-stream"
                />

                <x-form.select
                    name="status"
                    :label="__('Status')"
                    :options="$statuses"
                    keyed
                    :placeholder="__('All')"
                    class="lg:w-36"
                    wire:model.live="status"
                />

                <x-form.select
                    name="list"
                    :label="__('Show')"
                    :options="$lists"
                    keyed
                    :placeholder="__('All students')"
                    class="col-span-2 sm:col-span-1 lg:w-48"
                    wire:model.live="list"
                />
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,section,stream,status,list,sortOn">
                    {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $students->total(), ['count' => $students->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,section,stream,status,list,sortOn">{{ __('Searching…') }}</p>

                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif

                {{-- One section at a time: shown once a class and its section
                     are picked, to whoever may edit students. --}}
                @if ($this->canRenumber())
                    <x-button variant="ghost" size="sm" wire:click="confirmRenumber" data-guide="renumber">{{ __('Redo roll numbers') }}</x-button>
                @endif
            </div>
        </div>

        {{-- LWTC students are off this view, not gone: say how many, and how to see them. --}}
        @if ($hiddenLwtc > 0)
            <p class="-mt-2 mb-6 text-sm leading-6 text-ink-muted" data-hidden-lwtc>
                {{ trans_choice('{1}1 student marked LWTC (left without a TC) is not shown here.|[2,*]:count students marked LWTC (left without a TC) are not shown here.', $hiddenLwtc, ['count' => $hiddenLwtc]) }}
                @if ($lwtcStatus)
                    <button type="button" wire:click="showLwtc" class="font-medium text-copper-text underline underline-offset-4 hover:text-copper">{{ __('Show them') }}</button>
                @endif
                @if ($lwtcListUrl)
                    &middot;
                    <a href="{{ $lwtcListUrl }}" wire:navigate class="font-medium text-copper-text underline underline-offset-4 hover:text-copper">{{ __('Student fees → LWTC students') }}</a>
                @endif
            </p>
        @endif

        @if ($students->isEmpty())
            {{-- An empty state says what to do next, not just that nothing matched. --}}
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No students found') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('No student matches these filters. Clear them to see all students.') }}
                    @elseif (! $isParent && Gate::allows('students.view:add'))
                        {{ __('No students yet. Add the first admission to start.') }}
                    @else
                        {{ __('No students yet.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @elseif (! $isParent && Gate::allows('students.view:add'))
                    <x-button size="sm" href="{{ route('students.create') }}" wire:navigate>{{ __('New admission') }}</x-button>
                @endif
            </div>
        @else
            @php
                $pageIds = $students->pluck('id')->all();
                $ticked = array_map('intval', $selected);
                $pageTicked = $pageIds !== [] && array_diff($pageIds, $ticked) === [];
            @endphp

            {{-- Ticked students: marked LWTC, or erased for good by the admin - a
                 page or the whole list at a time; each dialog says who before anything happens. --}}
            @if ($canTick && $ticked !== [])
                <div class="mb-4 flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-sm text-ink">
                        {{ trans_choice('{1}1 student selected|[2,*]:count students selected', count($ticked), ['count' => count($ticked)]) }}
                        @if ($pageTicked && count($ticked) < $students->total())
                            &middot;
                            <button type="button" wire:click="selectAllMatching" class="font-medium text-copper-text underline underline-offset-4 hover:text-copper">
                                {{ __('Select all :count students', ['count' => $students->total()]) }}
                            </button>
                        @endif
                    </p>
                    <div class="flex flex-wrap gap-3">
                        <x-button variant="ghost" size="sm" wire:click="clearSelection">{{ __('Unselect all') }}</x-button>
                        @if ($canMarkLwtc)
                            <x-button variant="copper" size="sm" wire:click="askLwtc" wire:loading.attr="disabled" wire:target="askLwtc" dusk="lwtc-ticked">{{ __('Mark selected as LWTC') }}</x-button>
                        @endif
                        @if ($canErase)
                            {{-- Red, and apart from the rest. --}}
                            <x-button variant="danger" size="sm" class="sm:ml-3" wire:click="askErase">{{ __('Erase selected forever') }}</x-button>
                        @endif
                    </div>
                </div>
            @endif

            {{-- Wide content scrolls inside its own container; the body never does.
                 From 768 up the table runs to the card's edges; below it the rows
                 stack into cards of their own, so they keep the card's padding. --}}
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $students->hasPages()])>
                {{-- data-stack: one card per student below 768. data-pin="2": on a
                     tablet the number and the name stay put while the rest scrolls,
                     because a row of classes and phone numbers with no name against
                     them is not a register (ADR-018). --}}
                <table
                    class="w-full min-w-[56rem] border-collapse text-body"
                    data-stack
                    data-pin="2"
                    style="--pin-offset: {{ $canTick ? '10.5rem' : '8.5rem' }}"
                >
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            {{-- Every heading but Actions sorts the register;
                                 the sort is in the URL with the filters. --}}
                            <x-sort-header column="admission" :label="__('Adm. no')" :sort="$sort" :dir="$dir" class="w-[8.5rem] py-3 pr-3 pl-6 whitespace-nowrap text-ink-muted">
                                @if ($canTick)
                                    <input type="checkbox" class="h-4 w-4 accent-copper" data-guide="tick"
                                        aria-label="{{ __('Select every student on this page') }}"
                                        @checked($pageTicked)
                                        wire:click="togglePage([{{ implode(',', $pageIds) }}])">
                                @endif
                            </x-sort-header>
                            <x-sort-header column="name" :label="__('Student')" :sort="$sort" :dir="$dir" class="px-4 py-3 whitespace-nowrap text-ink-muted" />
                            <x-sort-header column="class" :label="__('Class')" :sort="$sort" :dir="$dir" class="px-3 py-3 whitespace-nowrap text-ink-muted" />
                            <th class="t-overline px-3 py-3 font-medium whitespace-nowrap text-ink-muted">{{ __('Stream') }}</th>
                            <x-sort-header column="roll" :label="__('Roll no')" :sort="$sort" :dir="$dir" class="px-3 py-3 whitespace-nowrap text-ink-muted" />
                            {{-- The contact number sits under the name it belongs to:
                                 its own column cost the Board column its room at
                                 1280 (owner, 2026-10-05). --}}
                            <x-sort-header column="father" :label="__('Father / guardian')" :sort="$sort" :dir="$dir" class="px-4 py-3 whitespace-nowrap text-ink-muted" />
                            <th class="t-overline px-4 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($students as $student)
                            {{-- The whole row opens the side panel; the name is the
                                 keyboard way in. The open row stays tinted so the
                                 eye can find its way back when the panel closes. --}}
                            <tr
                                wire:key="student-{{ $student->id }}"
                                wire:click="view({{ $student->id }})"
                                @class([
                                    'u-row cursor-pointer border-b border-line-soft last:border-0',
                                    'bg-surface-tint' => $viewingId === $student->id || in_array($student->id, $ticked, true),
                                ])
                            >
                                <td class="t-num w-[8.5rem] py-3 pr-3 pl-6 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Adm. no') }}">
                                    @if ($canTick)
                                        {{-- The tick is the box's, not the row's: it does not open the panel. --}}
                                        <span class="inline-flex items-center gap-3">
                                            <input type="checkbox" class="h-4 w-4 accent-copper" value="{{ $student->id }}" wire:model.live="selected" x-on:click.stop
                                                aria-label="{{ __('Select :name', ['name' => $student->fullName()]) }}">
                                            {{ $student->admission_no }}
                                        </span>
                                    @else
                                        {{ $student->admission_no }}
                                    @endif
                                </td>

                                <td class="px-4 py-3" data-cell="identity">
                                    {{-- The photograph belongs next to the name, not
                                         only inside the record: recognising a child
                                         is how a clerk knows they opened the right
                                         one out of three similar names. --}}
                                    <span class="flex items-center gap-3">
                                        <x-student-photo :student="$student" size="sm" />

                                        <span class="min-w-0">
                                    <button type="button" wire:click.stop="view({{ $student->id }})" class="text-left font-medium whitespace-nowrap text-ink transition-colors hover:text-copper-text">
                                        {{ $student->fullName() }}
                                    </button>
                                    {{-- RTE as a badge beside the name, so the list shows it
                                         without the RTE filter (owner, 2026-10-15). --}}
                                    <x-rte-badge :student="$student" class="ml-1" />
                                    {{-- Gender under the name, not a column of its own: the
                                         table has no room for another at 1280. --}}
                                    <span class="block text-sm text-ink-muted">
                                        {{ $student->dob?->format('d/m/Y') }}
                                        @if ($student->lookupLabel('gender'))
                                            @if ($student->dob) &middot; @endif <span data-gender>{{ $student->lookupLabel('gender') }}</span>
                                        @endif
                                        @if ($student->is_cwsn) &middot; {{ __('CWSN') }} @endif
                                    </span>
                                    {{-- Status lost its column to Board (owner, 2026-10-05):
                                         an active student needs no word, anyone else
                                         carries theirs here - colour always with the word. --}}
                                    @if ($student->status !== 'ACTIVE')
                                        <span data-status @class([
                                            't-overline mt-1 inline-block px-2 py-0.5',
                                            'bg-warning-fill text-warning' => $student->status === 'INACTIVE',
                                            // Left without a TC: its own badge (Fees -> LWTC students).
                                            'bg-error-fill text-error' => $student->status === 'LWTC',
                                            'bg-surface-sunk text-ink-muted' => ! in_array($student->status, ['INACTIVE', 'LWTC'], true),
                                        ]) @if ($student->status === 'LWTC') data-lwtc @endif>{{ $student->status === 'LWTC' ? __('LWTC') : ($student->lookupLabel('status_code') ?? __($student->status)) }}</span>
                                    @endif
                                        </span>
                                    </span>
                                </td>

                                <td class="px-3 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">
                                    {{ $student->currentEnrollment?->classLabel() ?? '—' }}
                                </td>

                                {{-- Science / Commerce / Arts, set on the student's class this session. --}}
                                <td class="px-3 py-3 whitespace-nowrap text-ink" data-label="{{ __('Stream') }}" data-stream>{{ $student->currentEnrollment?->stream?->name ?? '—' }}</td>

                                {{-- No Board column: the board is entered, never listed (owner, 2026-11-10). --}}

                                <td class="t-num px-3 py-3 whitespace-nowrap text-ink" data-label="{{ __('Roll no') }}">{{ $student->currentEnrollment?->roll_no ?? '—' }}</td>

                                <td class="px-4 py-3 text-ink" data-label="{{ __('Father / guardian') }}">
                                    {{-- One wrapper: on a phone card the cell is a label and one value. --}}
                                    <span class="block">
                                        {{ $student->father?->name ?? '—' }}
                                        @if ($contact = $student->father?->mobile ?? $student->emergency_mobile)
                                            <span class="t-num block text-sm whitespace-nowrap text-ink-muted" data-contact>{{ $contact }}</span>
                                        @endif
                                    </span>
                                </td>

                                {{-- Clicks here are the buttons', not the row's. --}}
                                <td class="px-4 py-3" data-cell="actions" x-on:click.stop>
                                    <div class="flex items-center justify-end" @if ($loop->first) data-guide="row-actions" @endif>
                                        <x-row-actions :actions="[
                                            ['label' => __('View'), 'click' => 'view('.$student->id.')'],
                                            $canQuickEdit ? ['label' => __('Quick edit'), 'click' => 'openQuickEdit('.$student->id.')'] : null,
                                            ['label' => __('Edit'), 'href' => route('students.edit', $student), 'can' => 'students.view:edit'],
                                            $isParent ? null : ['label' => __('Collect fees'), 'href' => route('fees.collect', ['search' => $student->admission_no, 'student' => $student->id]), 'can' => 'fees.collect', 'target' => '_blank', 'navigate' => false, 'dusk' => 'collect-fees-'.$student->id],
                                            $isParent ? null : ['label' => __('Transfer certificate'), 'href' => route('students.tc', ['student' => $student->id]), 'can' => 'students.tc'],
                                            $isParent ? null : ['label' => __('Character certificate'), 'href' => route('students.character', ['student' => $student->id]), 'can' => 'students.character'],
                                            $canMarkLwtc && ! in_array($student->status, ['LWTC', 'TRANSFERRED'], true) ? ['label' => __('Mark as LWTC'), 'click' => 'askLwtc('.$student->id.')', 'dusk' => 'lwtc-'.$student->id] : null,
                                            $canMarkLwtc && $student->status === 'LWTC' ? ['label' => __('Make active again'), 'click' => 'askReactivateLwtc('.$student->id.')', 'dusk' => 'lwtc-reactivate-'.$student->id] : null,
                                            $isParent ? null : ['label' => __('Delete'), 'click' => 'confirmDelete('.$student->id.')', 'danger' => true, 'can' => 'students.view:delete'],
                                            $canErase ? ['label' => __('Erase forever'), 'click' => 'askErase('.$student->id.')', 'danger' => true] : null,
                                        ]" />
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

    @if ($viewing)
        @include('livewire.partials.student-drawer', ['student' => $viewing])
    @endif

    @if ($quickEditing)
        @include('livewire.partials.student-quick-edit', ['student' => $quickEditing])
    @endif

    {{-- Renumbering rewrites a whole section's roll numbers: the dialog shows
         the new order, old number beside new, before anything is saved. --}}
    @if ($renumberOrder !== null)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="renumber">
            <div class="flex max-h-[90vh] w-full max-w-lg flex-col border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="renumber-title">
                <div class="flex items-start justify-between gap-4">
                    <h2 id="renumber-title" class="t-title text-xl">{{ __('Redo roll numbers?') }}</h2>
                    <x-button @click="$dispatch('guide-start', { id: 'students-list-renumber' })" variant="ghost" size="sm" dusk="show-me-how-renumber">{{ __('Show me how') }}</x-button>
                </div>
                <x-guide id="students-list-renumber" :steps="$renumberGuide" :only="true" />

                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ trans_choice(
                        '{0}There are no students in :class :section.|{1}The one student in :class :section gets roll number 1.|[2,*]The :count students in :class :section get roll numbers 1 to :count, by first name and then surname.',
                        $renumberOrder->count(),
                        ['count' => $renumberOrder->count(), 'class' => $classes[$class] ?? '', 'section' => $sections[$section] ?? ''],
                    ) }}
                </p>
                <p class="mt-3 text-sm leading-6 text-ink-muted">
                    {{ __('Students who have left keep their old number. The new numbers below take the place of the current ones.') }}
                </p>

                @if ($renumberOrder->isNotEmpty())
                    <div class="mt-4 min-h-0 flex-1 overflow-y-auto border border-line-soft" data-guide="renumber-list">
                        <table class="w-full border-collapse text-body">
                            <thead class="sticky top-0">
                                <tr class="bg-surface-sunk text-left">
                                    <th class="t-overline w-20 px-4 py-2 font-medium text-ink-muted">{{ __('New') }}</th>
                                    <th class="t-overline px-4 py-2 font-medium text-ink-muted">{{ __('Student') }}</th>
                                    <th class="t-overline w-20 px-4 py-2 text-right font-medium text-ink-muted">{{ __('Now') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($renumberOrder as $i => $enrollment)
                                    <tr class="border-t border-line-soft" wire:key="renumber-{{ $enrollment->id }}">
                                        <td class="px-4 py-2 font-medium text-ink">{{ $i + 1 }}</td>
                                        <td class="px-4 py-2 text-ink-soft">{{ $enrollment->student->fullName() }}</td>
                                        <td @class(['px-4 py-2 text-right', 'text-ink-muted' => (string) $enrollment->roll_no === (string) ($i + 1), 'text-copper-text' => (string) $enrollment->roll_no !== (string) ($i + 1)])>{{ $enrollment->roll_no ?? '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelRenumber">{{ __('Cancel') }}</x-button>
                    @if ($renumberOrder->isNotEmpty())
                        <x-button wire:click="renumber" wire:loading.attr="disabled" wire:target="renumber" data-guide="renumber-save">{{ __('Save new numbers') }}</x-button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Undo LWTC: a mistake, or the child came back (owner 2026-11-12). --}}
    @if ($reactivateStudent)
        <x-confirm
            :title="__('Make :name active again?', ['name' => $reactivateStudent->fullName()])"
            :body="__('The student goes back on the Students list and on registers, with the status they had before. What was due and the receipts stay on Student fees → LWTC students, under Made active again.')"
            :confirm="__('Make active again')"
            action="reactivateLwtc"
            cancel="cancelReactivateLwtc"
            variant="primary"
        />
    @endif

    {{-- Marking LWTC takes students off this list and the Active list: the
         dialog names them and says where they go, before anything changes. --}}
    @if ($lwtcPlan)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="lwtc">
            <form wire:submit="markLwtc" class="flex max-h-[90vh] w-full max-w-lg flex-col border border-line-strong bg-surface-raised p-6" role="dialog" aria-modal="true" aria-labelledby="lwtc-title">
                <h2 id="lwtc-title" class="t-title text-xl">
                    {{ $lwtcPlan['count'] === 0
                        ? __('Nobody to mark LWTC')
                        : trans_choice('{1}Mark this student as LWTC?|[2,*]Mark :count students as LWTC?', $lwtcPlan['count'], ['count' => $lwtcPlan['count']]) }}
                </h2>

                <div class="mt-4 min-h-0 flex-1 overflow-y-auto">
                    @if ($lwtcPlan['count'] > 0)
                        <p class="text-body leading-6 text-ink-soft">
                            {{ __('LWTC means the student left without a TC. They will leave the Students list and the Active list, and go to Student fees → LWTC students, where you can enter the fees due and take payments.') }}
                        </p>

                        <ul class="mt-3 flex flex-col border border-line-soft" data-lwtc-names>
                            @foreach ($lwtcPlan['students'] as $student)
                                <li class="flex justify-between gap-4 border-t border-line-soft px-4 py-2 first:border-0" wire:key="lwtc-{{ $student->id }}">
                                    <span class="text-ink">{{ $student->fullName() }} <x-rte-badge :student="$student" class="ml-1" /></span>
                                    <span class="t-num text-sm text-ink-muted">{{ $student->admission_no }}</span>
                                </li>
                            @endforeach
                            @if ($lwtcPlan['count'] > $lwtcPlan['students']->count())
                                <li class="border-t border-line-soft px-4 py-2 text-sm text-ink-muted">
                                    {{ trans_choice('{1}and 1 more|[2,*]and :count more', $lwtcPlan['count'] - $lwtcPlan['students']->count(), ['count' => $lwtcPlan['count'] - $lwtcPlan['students']->count()]) }}
                                </li>
                            @endif
                        </ul>
                    @endif

                    @if ($lwtcPlan['already'] > 0)
                        <p @class(['text-sm leading-6 text-ink-muted', 'mt-3' => $lwtcPlan['count'] > 0])>
                            {{ trans_choice('{1}1 selected student is LWTC already, or left with a TC, and stays as it is.|[2,*]:count selected students are LWTC already, or left with a TC, and stay as they are.', $lwtcPlan['already'], ['count' => $lwtcPlan['already']]) }}
                        </p>
                    @endif
                </div>

                {{-- Outside the scrolling part: the date's calendar opens over
                     the box instead of scrolling inside it. --}}
                @if ($lwtcPlan['count'] > 0)
                    <div class="mt-5 flex shrink-0 flex-col gap-5">
                        <x-form.date name="lwtc.marked_on" :label="__('Date marked')" :value="$lwtc['marked_on'] ?? null" range="past" required wire:model="lwtc.marked_on" />
                        <x-form.textarea name="lwtc.note" :label="__('Note (if any)')" rows="2" :helper="__('For example: has not come since July.')" wire:model="lwtc.note" />
                    </div>
                @endif

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button type="button" variant="ghost" wire:click="cancelLwtc" dusk="lwtc-cancel">{{ __('Cancel') }}</x-button>
                    @if ($lwtcPlan['count'] > 0)
                        <x-button type="submit" wire:loading.attr="disabled" wire:target="markLwtc" dusk="lwtc-confirm">
                            <span wire:loading.remove wire:target="markLwtc">{{ __('Mark as LWTC') }}</span>
                            <span wire:loading wire:target="markLwtc">{{ __('Marking…') }}</span>
                        </x-button>
                    @endif
                </div>
            </form>
        </div>
    @endif

    {{-- Erasing for good cannot be undone: the dialog names everyone who will
         go, and everyone who stays because something still points at them. --}}
    @if ($erasePlan)
        @php [$toErase, $toKeep] = [$erasePlan['erase'], $erasePlan['keep']]; @endphp
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="erase">
            <div class="flex max-h-[90vh] w-full max-w-lg flex-col border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="erase-title">
                <div class="flex items-start justify-between gap-4">
                    <h2 id="erase-title" class="t-title text-xl">
                        {{ $toErase->isEmpty()
                            ? __('Nothing can be erased')
                            : trans_choice('{1}Erase this student forever?|[2,*]Erase :count students forever?', $toErase->count(), ['count' => $toErase->count()]) }}
                    </h2>
                    <x-button @click="$dispatch('guide-start', { id: 'students-list-erase' })" variant="ghost" size="sm" dusk="show-me-how-erase">{{ __('Show me how') }}</x-button>
                </div>
                <x-guide id="students-list-erase" :steps="$eraseGuide" :only="true" />

                <div class="mt-4 min-h-0 flex-1 overflow-y-auto">
                    @if ($toErase->isNotEmpty())
                        <p class="text-body leading-6 text-ink-soft">
                            {{ __('The record, its documents and photograph are deleted forever. You cannot undo this or get the student back.') }}
                        </p>
                        <ul class="mt-3 flex flex-col border border-line-soft">
                            @foreach ($toErase as $student)
                                <li class="flex justify-between gap-4 border-t border-line-soft px-4 py-2 first:border-0" wire:key="erase-{{ $student->id }}">
                                    <span class="text-ink">{{ $student->fullName() }}</span>
                                    <span class="t-num text-sm text-ink-muted">{{ $student->admission_no }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif

                    @if ($toKeep->isNotEmpty())
                        <p @class(['text-sm leading-6 text-ink-soft', 'mt-5' => $toErase->isNotEmpty()]) data-guide="erase-keep">
                            {{ trans_choice('{1}This student stays: other records are linked to them. Use Remove instead.|[2,*]These :count students stay: other records are linked to them. Use Remove instead.', $toKeep->count(), ['count' => $toKeep->count()]) }}
                        </p>
                        <ul class="mt-3 flex flex-col border border-line-soft">
                            @foreach ($toKeep as $row)
                                <li class="border-t border-line-soft px-4 py-2 first:border-0" wire:key="keep-{{ $row['student']->id }}">
                                    <span class="flex justify-between gap-4">
                                        <span class="text-ink">{{ $row['student']->fullName() }}</span>
                                        <span class="t-num text-sm text-ink-muted">{{ $row['student']->admission_no }}</span>
                                    </span>
                                    <span class="block text-sm text-ink-muted">{{ __('Has :records', ['records' => implode(', ', $row['held'])]) }}</span>
                                    {{-- Where exactly the student is still linked: each table, and how many rows. --}}
                                    <table class="mt-2 w-full text-sm" data-guide="erase-linked">
                                        <thead>
                                            <tr class="text-left text-ink-muted">
                                                <th class="py-1 pr-3 font-normal">{{ __('Linked record') }}</th>
                                                <th class="py-1 text-right font-normal">{{ __('How many') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($row['rows'] as $link)
                                                <tr class="border-t border-line-soft" wire:key="keep-{{ $row['student']->id }}-{{ $link['table'] }}">
                                                    <td class="py-1 pr-3 text-ink-soft">{{ $link['name'] }}</td>
                                                    <td class="t-num py-1 text-right text-ink">{{ $link['count'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </li>
                            @endforeach
                        </ul>

                        {{-- The super admin may take the linked records too. --}}
                        @if ($canEraseWithLinks)
                            <div class="mt-5 border border-error bg-error-fill p-4" data-guide="erase-with-links">
                                <p class="text-sm leading-6 text-error">
                                    {{ __('Super admin: you can erase these students together with every linked record shown above - fees, receipts and their Accounts entries, attendance, marks, results, certificates, store and library entries. Fee reports and Accounts totals will change. This cannot be undone.') }}
                                </p>
                                <label class="mt-3 flex items-start gap-2 text-sm text-ink">
                                    <input type="checkbox" class="mt-1 h-4 w-4 accent-copper" wire:model.live="eraseLinksConfirmed" dusk="erase-links-confirm">
                                    <span>{{ __('I understand. Delete the linked records and erase the students forever.') }}</span>
                                </label>
                            </div>
                        @endif
                    @endif
                </div>

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelErase">{{ $toErase->isEmpty() ? __('Close') : __('Cancel') }}</x-button>
                    @if ($canEraseWithLinks && $toKeep->isNotEmpty())
                        <x-button variant="danger" wire:click="eraseWithLinks" wire:loading.attr="disabled" wire:target="eraseWithLinks" :disabled="! $eraseLinksConfirmed" dusk="erase-with-links">
                            {{ __('Erase with linked records') }}
                        </x-button>
                    @endif
                    @if ($toErase->isNotEmpty())
                        <x-button variant="danger" wire:click="erase" wire:loading.attr="disabled" wire:target="erase" data-guide="erase-confirm">
                            {{ trans_choice('{1}Erase forever|[2,*]Erase :count forever', $toErase->count(), ['count' => $toErase->count()]) }}
                        </x-button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- Deleting a student is deliberate: the dialog names them, so nobody
         removes the wrong record from a row of near-identical names. --}}
    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="confirm-title">
                <div class="flex items-start justify-between gap-4">
                    <h2 id="confirm-title" class="t-title text-xl">{{ __('Remove this student?') }}</h2>
                    <x-button @click="$dispatch('guide-start', { id: 'students-list-remove' })" variant="ghost" size="sm" dusk="show-me-how-remove">{{ __('Show me how') }}</x-button>
                </div>
                <x-guide id="students-list-remove" :steps="$removeGuide" :only="true" />

                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('This will remove :name (:admission) from the student list.', [
                        'name' => $confirming->fullName(),
                        'admission' => $confirming->admission_no,
                    ]) }}
                </p>

                <p class="mt-3 text-sm leading-6 text-ink-muted">
                    {{ __('The record is kept, not erased. A transfer certificate or a fee receipt may need it years from now. You can bring it back later.') }}
                </p>

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelDelete" data-guide="remove-cancel">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete" wire:loading.attr="disabled" data-guide="remove-confirm">{{ __('Remove student') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>
