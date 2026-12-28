<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Staff')"
        :subtitle="__('Everyone on the roll — teaching and non-teaching. The personal file each of them needs at inspection lives on their record.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            {{-- Everybody the filters leave, not only this page. Only for
                 roles given staff.export. --}}
            @can('staff.export')
                <x-button variant="ghost" wire:click="export" wire:loading.attr="disabled" wire:target="export" data-guide="export">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            @endcan
            {{-- The export's sheet, read back: adds and changes staff, so it
                 needs both Add and Edit. --}}
            @if (Gate::allows('staff.view:add') && Gate::allows('staff.view:edit'))
                <x-button variant="ghost" href="{{ route('staff.import') }}" wire:navigate data-guide="import">
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 10.5v-8M4.5 6 8 2.5 11.5 6M2.5 13.5h11"/></svg>
                    {{ __('Import') }}
                </x-button>
            @endif
            @can('staff.view:add')
                <x-button href="{{ route('staff.create') }}" wire:navigate data-guide="add-staff">{{ __('Add staff') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    <x-guide id="staff-directory" :steps="$guide" />

    {{-- The directory is one white card: filters, then the table, then the
         pages - so the list reads as a panel on the tinted canvas. --}}
    <x-card tone="raised" accent="copper">
        {{-- Filters. Every one of them is in the URL, so a shared link opens the
             same list somebody was looking at. --}}
        <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4" data-guide="filters">
                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="__('Name, employee code or mobile')"
                    wire:model.live.debounce.400ms="search"
                />

                <x-form.select
                    name="department"
                    :label="__('Department')"
                    :options="$departments"
                    :placeholder="__('All departments')"
                    wire:model.live="department"
                />

                <x-form.select
                    name="teaching"
                    :label="__('Kind')"
                    :options="['yes' => __('Teaching'), 'no' => __('Non-teaching')]"
                    :placeholder="__('All staff')"
                    wire:model.live="teaching"
                />

                <x-form.select
                    name="status"
                    :label="__('Status')"
                    :options="$statuses"
                    keyed
                    :placeholder="__('All')"
                    wire:model.live="status"
                />
            </div>

            <div class="flex flex-wrap items-center justify-between gap-4">
                <p class="t-overline text-ink-muted">
                    {{ trans_choice('{0}No staff|{1}1 person|[2,*]:count people', $people->total(), ['count' => $people->total()]) }}
                </p>

                <div class="flex flex-wrap items-center gap-3">
                    {{-- Listed in the staff order (Staff -> Staff order) until a heading is pressed. --}}
                    @if ($sort !== 'order')
                        <x-button variant="ghost" size="sm" wire:click="sortByOrder" dusk="sort-by-order">{{ __('Back to staff order') }}</x-button>
                    @endif
                    @can('staff.order')
                        <x-button variant="ghost" size="sm" href="{{ route('staff.order') }}" wire:navigate>{{ __('Staff order') }}</x-button>
                    @endcan
                    @if ($this->hasFilters())
                        <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                    @endif
                </div>
            </div>
        </div>

        @if ($people->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('Nobody matches these filters. Clear them to see everyone.') }}
                    @elseif (Gate::allows('staff.view:add'))
                        {{ __('No staff on the roll yet. Add the principal first — everybody else can report to somebody after that.') }}
                    @else
                        {{ __('No staff on the roll yet.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @else
                    @can('staff.view:add')
                        <x-button size="sm" href="{{ route('staff.create') }}" wire:navigate>{{ __('Add staff') }}</x-button>
                    @endcan
                @endif
            </div>
        @else
            @php
                // Only people who can be removed are ticked: a class or subject
                // teacher of this session has no box to tick.
                $pageIds = $people->pluck('id')->reject(fn ($id) => isset($blocks[$id]))->values()->all();
                $ticked = array_map('intval', $selected);
                $pageTicked = $pageIds !== [] && array_diff($pageIds, $ticked) === [];
            @endphp

            {{-- Ticked staff: removed together, after a dialog that names them. --}}
            @if ($canRemove && $ticked !== [])
                <div class="mb-4 flex flex-col gap-3 border-l-[3px] border-l-copper bg-surface-tint px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-sm text-ink">
                        {{ trans_choice('{1}1 person selected|[2,*]:count people selected', count($ticked), ['count' => count($ticked)]) }}
                        @if ($pageTicked && $people->hasPages())
                            &middot;
                            <button type="button" wire:click="selectAllMatching" class="font-medium text-copper-text underline underline-offset-4 hover:text-copper">
                                {{ __('Select everyone on every page') }}
                            </button>
                        @endif
                    </p>
                    <div class="flex flex-wrap gap-3">
                        <x-button variant="ghost" size="sm" wire:click="clearSelection">{{ __('Unselect all') }}</x-button>
                        {{-- Red, and apart from the rest. --}}
                        <x-button variant="danger" size="sm" class="sm:ml-3" wire:click="askRemoveTicked" dusk="remove-ticked">{{ __('Remove selected staff') }}</x-button>
                    </div>
                </div>
            @endif

            {{-- Wide content scrolls inside its own container; the body never does.
                 From 768 up the table runs to the card's edges; below it the rows
                 stack into cards of their own, so they keep the card's padding. --}}
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $people->hasPages()])>
                {{-- data-stack: one card per person below 768. data-pin="2": on a
                     tablet the code and the name stay put while the rest scrolls
                     (ADR-018). --}}
                <table
                    @class(['w-full border-collapse text-body', 'min-w-[46rem]' => ! $canSeePay, 'min-w-[54rem]' => $canSeePay])
                    data-stack
                    data-pin="2"
                    style="--pin-offset: {{ $canRemove ? '10.5rem' : '8.5rem' }}"
                >
                    <thead>
                        <tr class="bg-surface-sunk text-left" data-guide="sort">
                            <x-sort-header column="code" :label="__('Code')" :sort="$sort" :dir="$dir" class="w-[8.5rem] py-3 pr-3 pl-6 whitespace-nowrap text-ink-muted">
                                @if ($canRemove)
                                    <input type="checkbox" class="h-4 w-4 accent-copper" data-guide="tick"
                                        aria-label="{{ __('Select everyone on this page') }}"
                                        @checked($pageTicked)
                                        @disabled($pageIds === [])
                                        wire:click="togglePage([{{ implode(',', $pageIds) }}])">
                                @endif
                            </x-sort-header>
                            {{-- Held to a width: "TGT - Trained graduate teacher"
                                 under the name would otherwise take a third of the
                                 table and push Actions off the right edge. --}}
                            <x-sort-header column="name" :label="__('Name')" :sort="$sort" :dir="$dir" class="w-[16rem] px-4 py-3 text-ink-muted" />
                            <x-sort-header column="joined" :label="__('Joined')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Contact') }}</th>
                            <x-sort-header column="status" :label="__('Status')" :sort="$sort" :dir="$dir" class="px-4 py-3 text-ink-muted" />
                            @if ($canSeePay)
                                <th class="t-overline px-4 py-3 text-right font-medium whitespace-nowrap text-ink-muted">{{ __('Monthly salary') }}</th>
                            @endif
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($people as $person)
                            {{-- The whole row opens the side panel; the name is the
                                 keyboard way in. --}}
                            <tr
                                wire:key="staff-{{ $person->id }}"
                                wire:click="view({{ $person->id }})"
                                @class([
                                    'u-row cursor-pointer border-b border-line-soft last:border-0',
                                    'bg-surface-tint' => $viewingId === $person->id || in_array($person->id, $ticked, true),
                                ])
                            >
                                <td class="t-num w-[8.5rem] py-3 pr-3 pl-6 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Code') }}">
                                    @if ($canRemove)
                                        {{-- The tick is the box's, not the row's: it does not open the panel. --}}
                                        <span class="inline-flex items-center gap-3">
                                            @if (isset($blocks[$person->id]))
                                                <input type="checkbox" class="h-4 w-4 cursor-not-allowed opacity-40" disabled x-on:click.stop
                                                    title="{{ __('Cannot be removed: :why', ['why' => $blocks[$person->id]]) }}"
                                                    aria-label="{{ __(':name cannot be removed: :why', ['name' => $person->fullName(), 'why' => $blocks[$person->id]]) }}">
                                            @else
                                                <input type="checkbox" class="h-4 w-4 accent-copper" value="{{ $person->id }}" wire:model.live="selected" x-on:click.stop
                                                    aria-label="{{ __('Select :name', ['name' => $person->fullName()]) }}">
                                            @endif
                                            {{ $person->employee_code }}
                                        </span>
                                    @else
                                        {{ $person->employee_code }}
                                    @endif
                                </td>

                                <td class="w-[16rem] px-4 py-3" data-cell="identity">
                                    {{-- The photograph belongs next to the name
                                         (standing rule 6). --}}
                                    <span class="flex items-center gap-3">
                                        <x-person-photo :person="$person" size="sm" />

                                        <span class="min-w-0">
                                            <button type="button" wire:click.stop="view({{ $person->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">
                                                {{ $person->fullName() }}
                                            </button>
                                            {{-- The post, not the system role. They
                                                 are different questions - what
                                                 somebody does here, and what they may
                                                 open - and showing both put "Vice
                                                 principal" on the row twice and
                                                 pushed Actions off the edge. The role
                                                 is on their record. --}}
                                            <span class="block truncate text-sm text-ink-muted" title="{{ $person->postLabel() }}">
                                                {{ $person->postLabel() }}
                                                @unless ($person->is_teaching) &middot; {{ __('Non-teaching') }} @endunless
                                            </span>
                                        </span>
                                    </span>
                                </td>

                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Joined') }}">
                                    {{ $person->joined_on?->format('d/m/Y') }}
                                    <span class="block">{{ __(':years yrs', ['years' => $person->serviceYears()]) }}</span>
                                </td>

                                <td class="t-num px-4 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Contact') }}">
                                    {{ $person->mobile }}
                                </td>

                                <td class="px-4 py-3" data-label="{{ __('Status') }}">
                                    {{-- Status colour always ships with its word. --}}
                                    <span @class([
                                        't-overline px-2 py-1 whitespace-nowrap',
                                        'bg-success-fill text-success' => $person->status === 'ACTIVE',
                                        'bg-warning-fill text-warning' => $person->status === 'ON_LEAVE',
                                        'bg-surface-sunk text-ink-muted' => ! in_array($person->status, ['ACTIVE', 'ON_LEAVE'], true),
                                    ])>{{ $person->statusLabel() }}</span>
                                </td>

                                @if ($canSeePay)
                                    <td class="t-num px-4 py-3 text-right text-sm whitespace-nowrap text-ink" data-label="{{ __('Monthly salary') }}">
                                        @if (isset($salaries[$person->id]))
                                            {{ \App\Support\Fees\Money::rupees((float) $salaries[$person->id], ! str_ends_with($salaries[$person->id], '.00')) }}
                                        @else
                                            <span class="text-ink-muted" title="{{ __('No salary set') }}">—</span>
                                        @endif
                                    </td>
                                @endif

                                {{-- Clicks here are the buttons', not the row's. --}}
                                <td class="px-6 py-3" data-cell="actions" x-on:click.stop>
                                    <div class="flex items-center justify-end" @if ($loop->first) data-guide="row-actions" @endif>
                                        <x-row-actions :actions="[
                                            ['label' => __('View'), 'click' => 'view('.$person->id.')'],
                                            ['label' => __('Edit'), 'href' => route('staff.edit', $person), 'can' => 'staff.view:edit'],
                                            $canSetSalary ? ['label' => __('Salary setup'), 'href' => route('staff.edit', ['staff' => $person, 'step' => \App\Livewire\StaffForm::salaryStep()])] : null,
                                            $canManageLogins ? ['label' => $person->user_id ? __('Login access') : __('Give login'), 'href' => route('staff.login', $person)] : null,
                                            in_array($person->status, ['ACTIVE', 'ON_LEAVE'], true) ? ['label' => __('Staff left'), 'click' => 'askLeft('.$person->id.')', 'can' => 'staff.view:edit'] : null,
                                            isset($blocks[$person->id]) ? null : ['label' => __('Remove'), 'click' => 'confirmDelete('.$person->id.')', 'danger' => true, 'can' => 'staff.view:delete'],
                                        ]" />
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($people->hasPages())
                <div class="mt-6 border-t border-line-soft pt-5">{{ $people->links() }}</div>
            @endif
        @endif
    </x-card>

    @if ($viewing)
        @include('livewire.partials.staff-drawer', ['person' => $viewing])
    @endif

    {{-- Staff left (owner, 2026-12-12): resigned, retired or terminated,
         the day and why. Their login is blocked. --}}
    @if ($leaving)
        <x-confirm
            :title="__('Mark :name as left?', ['name' => $leaving->fullName()])"
            :body="__('They go off the staff roll, so payroll and attendance leave them out. Their record is kept. Their login is blocked and signed out.')"
            :confirm="__('Save')"
            action="markLeft"
            cancel="cancelLeft"
        >
            <div class="mt-4 flex flex-col gap-4">
                <x-form.select name="leftStatus" :label="__('How did they leave?')" :options="$leavingOptions" keyed :placeholder="__('Pick one')" wire:model="leftStatus" required />
                <x-form.date name="leftOn" :label="__('Date of leaving')" :value="$leftOn" range="past" wire:model="leftOn" required />
                <x-form.textarea name="leftReason" :label="__('Reason')" rows="3" wire:model="leftReason" required />
            </div>
        </x-confirm>
    @endif

    {{-- Removing a person is deliberate: the dialog names them, so nobody
         removes the wrong record from a row of near-identical names. --}}
    @if ($confirming)
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-{{ $confirming->id }}">
            <div class="w-full max-w-md border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="confirm-title">
                <h2 id="confirm-title" class="t-title text-xl">{{ __('Remove this person?') }}</h2>

                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('This removes :name (:code) from the directory. Their record is kept, because a payslip or an experience certificate may still need to resolve it.', [
                        'name' => $confirming->fullName(),
                        'code' => $confirming->employee_code,
                    ]) }}
                </p>

                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelDelete">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete">{{ __('Remove') }}</x-button>
                </div>
            </div>
        </div>
    @endif

    {{-- Removing ticked staff: the dialog names every one of them first. --}}
    @if ($removingTicked && $tickedPeople->isNotEmpty())
        <div class="fixed inset-0 z-50 flex items-end justify-center p-4 sm:items-center" style="background-color: var(--overlay-scrim);" wire:key="confirm-ticked">
            <div class="flex max-h-[90vh] w-full max-w-md flex-col border border-line-strong bg-surface-raised p-6" role="alertdialog" aria-modal="true" aria-labelledby="confirm-ticked-title">
                <h2 id="confirm-ticked-title" class="t-title text-xl">
                    {{ trans_choice('{1}Remove 1 person?|[2,*]Remove :count people?', $tickedPeople->count(), ['count' => $tickedPeople->count()]) }}
                </h2>

                <p class="mt-4 text-body leading-6 text-ink-soft">
                    {{ __('They go off the staff list. Their records are kept, because a payslip or an experience certificate may still need them.') }}
                </p>

                <ul class="mt-4 min-h-0 flex-1 overflow-y-auto border-y border-line-soft py-2 text-sm">
                    @foreach ($tickedPeople as $person)
                        <li class="flex justify-between gap-3 py-1">
                            <span class="text-ink">{{ $person->fullName() }}</span>
                            <span class="t-num text-ink-muted">{{ $person->employee_code }}</span>
                        </li>
                    @endforeach
                </ul>

                <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-end">
                    <x-button variant="ghost" wire:click="cancelDelete">{{ __('Cancel') }}</x-button>
                    <x-button variant="danger" wire:click="delete" wire:loading.attr="disabled" wire:target="delete">{{ __('Remove all') }}</x-button>
                </div>
            </div>
        </div>
    @endif
</div>
