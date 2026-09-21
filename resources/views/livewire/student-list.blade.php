<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Students')"
        :subtitle="__('The register for the current academic session.')"
    >
        <x-slot:actions>
            {{-- Every student the filters leave, not only this page, with their
                 parents. Only for roles given students.export. --}}
            @can('students.export')
                <x-button variant="ghost" wire:click="export" wire:loading.attr="disabled" wire:target="export">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endcan
            <x-button href="{{ route('students.create') }}" wire:navigate>{{ __('New admission') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The register is one white card: filters, then the table, then the
         pages - so the list reads as a panel on the tinted canvas. --}}
    <x-card tone="raised" accent="copper">
        {{-- Filters. Every one is in the URL, so this view is shareable. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 lg:flex-row lg:items-end lg:gap-6">
            <div class="lg:max-w-xs lg:flex-1">
                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="__('Name or admission number')"
                    wire:model.live.debounce.300ms="search"
                />
            </div>

            <div class="grid grid-cols-2 gap-4 sm:gap-6 lg:w-auto lg:grid-cols-2">
                <x-form.select
                    name="class"
                    :label="__('Class')"
                    :options="$classes"
                    :placeholder="__('All classes')"
                    class="lg:w-36"
                    wire:model.live="class"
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
            </div>

            <div class="flex items-center gap-4 lg:ml-auto lg:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="search,class,status">
                    {{ trans_choice('{0}No students|{1}1 student|[2,*]:count students', $students->total(), ['count' => $students->total()]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="search,class,status">{{ __('Searching…') }}</p>

                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($students->isEmpty())
            {{-- An empty state says what to do next, not just that nothing matched. --}}
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No students found') }}</p>
                <p class="max-w-prose text-body leading-6 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('Nothing matches these filters. Clear them to see the whole register.') }}
                    @else
                        {{ __('The register is empty. Admit the first student to get started.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @else
                    <x-button size="sm" href="{{ route('students.create') }}" wire:navigate>{{ __('New admission') }}</x-button>
                @endif
            </div>
        @else
            {{-- Wide content scrolls inside its own container; the body never does.
                 From 768 up the table runs to the card's edges; below it the rows
                 stack into cards of their own, so they keep the card's padding. --}}
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $students->hasPages()])>
                {{-- data-stack: one card per student below 768. data-pin="2": on a
                     tablet the number and the name stay put while the rest scrolls,
                     because a row of classes and phone numbers with no name against
                     them is not a register (ADR-018). --}}
                <table
                    class="w-full min-w-[52rem] border-collapse text-body"
                    data-stack
                    data-pin="2"
                    style="--pin-offset: 8.5rem"
                >
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline w-[8.5rem] px-6 py-3 font-medium text-ink-muted">{{ __('Adm. no') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Father / guardian') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Contact') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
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
                                    'bg-surface-tint' => $viewingId === $student->id,
                                ])
                            >
                                <td class="t-num w-[8.5rem] px-6 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Adm. no') }}">{{ $student->admission_no }}</td>

                                <td class="px-4 py-3" data-cell="identity">
                                    {{-- The photograph belongs next to the name, not
                                         only inside the record: recognising a child
                                         is how a clerk knows they opened the right
                                         one out of three similar names. --}}
                                    <span class="flex items-center gap-3">
                                        <x-student-photo :student="$student" size="sm" />

                                        <span class="min-w-0">
                                    <button type="button" wire:click.stop="view({{ $student->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">
                                        {{ $student->fullName() }}
                                    </button>
                                    <span class="block text-sm text-ink-muted">
                                        {{ $student->dob?->format('d/m/Y') }}
                                        @if ($student->is_cwsn) &middot; {{ __('CWSN') }} @endif
                                        @if ($student->is_rte) &middot; {{ __('RTE') }} @endif
                                    </span>
                                        </span>
                                    </span>
                                </td>

                                <td class="px-4 py-3 whitespace-nowrap text-ink" data-label="{{ __('Class') }}">
                                    {{ $student->currentEnrollment?->classLabel() ?? '—' }}
                                </td>

                                <td class="px-4 py-3 text-ink" data-label="{{ __('Father / guardian') }}">{{ $student->father?->name ?? '—' }}</td>

                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Contact') }}">
                                    {{ $student->father?->mobile ?? $student->emergency_mobile ?? '—' }}
                                </td>

                                <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                    {{-- Status colour always ships with its word. --}}
                                    <span @class([
                                        't-overline px-2 py-1',
                                        'bg-success-fill text-success' => $student->status === 'ACTIVE',
                                        'bg-warning-fill text-warning' => $student->status === 'INACTIVE',
                                        'bg-surface-sunk text-ink-muted' => ! in_array($student->status, ['ACTIVE', 'INACTIVE'], true),
                                    ])>{{ $student->lookupLabel('status_code') ?? __($student->status) }}</span>
                                </td>

                                {{-- Clicks here are the buttons', not the row's. --}}
                                <td class="px-6 py-3" data-cell="actions" x-on:click.stop>
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :actions="[
                                            ['label' => __('View'), 'click' => 'view('.$student->id.')'],
                                            ['label' => __('Edit'), 'href' => route('students.edit', $student)],
                                            ['label' => __('Delete'), 'click' => 'confirmDelete('.$student->id.')', 'danger' => true],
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

    {{-- Deleting a student is deliberate: the dialog names them, so nobody
         removes the wrong record from a row of near-identical names. --}}
    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="confirm-title">
                <h2 id="confirm-title" class="t-title text-xl">{{ __('Remove this student?') }}</h2>

                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('This will remove :name (:admission) from the register.', [
                        'name' => $confirming->fullName(),
                        'admission' => $confirming->admission_no,
                    ]) }}
                </p>

                <p class="mt-3 text-sm leading-6 text-ink-muted">
                    {{ __('The record is kept, not erased — a transfer certificate or a receipt may still need to resolve this student years from now. It can be restored.') }}
                </p>

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelDelete">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete" wire:loading.attr="disabled">{{ __('Remove student') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>
