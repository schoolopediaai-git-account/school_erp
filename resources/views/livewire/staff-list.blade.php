<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Staff')"
        :subtitle="__('Everyone on the roll — teaching and non-teaching. The personal file each of them needs at inspection lives on their record.')"
    >
        <x-slot:actions>
            <x-button href="{{ route('staff.create') }}" wire:navigate>{{ __('Add staff') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    {{-- The directory is one white card: filters, then the table, then the
         pages - so the list reads as a panel on the tinted canvas. --}}
    <x-card tone="raised" accent="copper">
        {{-- Filters. Every one of them is in the URL, so a shared link opens the
             same list somebody was looking at. --}}
        <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4">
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

                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        </div>

        @if ($people->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('Nothing here') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">
                    @if ($this->hasFilters())
                        {{ __('Nobody matches these filters. Clear them to see everyone.') }}
                    @else
                        {{ __('No staff on the roll yet. Add the principal first — everybody else can report to somebody after that.') }}
                    @endif
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @else
                    <x-button size="sm" href="{{ route('staff.create') }}" wire:navigate>{{ __('Add staff') }}</x-button>
                @endif
            </div>
        @else
            {{-- Wide content scrolls inside its own container; the body never does.
                 From 768 up the table runs to the card's edges; below it the rows
                 stack into cards of their own, so they keep the card's padding. --}}
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $people->hasPages()])>
                {{-- data-stack: one card per person below 768. data-pin="2": on a
                     tablet the code and the name stay put while the rest scrolls
                     (ADR-018). --}}
                <table
                    class="w-full min-w-[46rem] border-collapse text-body"
                    data-stack
                    data-pin="2"
                    style="--pin-offset: 8.5rem"
                >
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline w-[8.5rem] px-6 py-3 font-medium text-ink-muted">{{ __('Code') }}</th>
                            {{-- Held to a width: "TGT - Trained graduate teacher"
                                 under the name would otherwise take a third of the
                                 table and push Actions off the right edge. --}}
                            <th class="t-overline w-[16rem] px-4 py-3 font-medium text-ink-muted">{{ __('Name') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Joined') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Contact') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Status') }}</th>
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
                                    'bg-surface-tint' => $viewingId === $person->id,
                                ])
                            >
                                <td class="t-num w-[8.5rem] px-6 py-3 text-sm whitespace-nowrap text-ink-muted" data-label="{{ __('Code') }}">
                                    {{ $person->employee_code }}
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

                                {{-- Clicks here are the buttons', not the row's. --}}
                                <td class="px-6 py-3" data-cell="actions" x-on:click.stop>
                                    <div class="flex items-center justify-end">
                                        <x-row-actions :actions="[
                                            ['label' => __('View'), 'click' => 'view('.$person->id.')'],
                                            ['label' => __('Edit'), 'href' => route('staff.edit', $person)],
                                            ['label' => __('Delete'), 'click' => 'confirmDelete('.$person->id.')', 'danger' => true],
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
</div>
