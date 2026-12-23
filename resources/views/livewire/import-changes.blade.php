@php
    $isStaff = $register === \App\Models\SheetImportChange::STAFF;
    $canStudents = in_array(\App\Models\SheetImportChange::STUDENTS, $registers, true);
    $canStaff = in_array(\App\Models\SheetImportChange::STAFF, $registers, true);
    $blank = fn ($value) => $value === null || trim((string) $value) === '' ? '—' : (string) $value;
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Changes made by imports')"
        :subtitle="__('Whose details each imported sheet added or changed, and what changed - the value before and the value after.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @if ($canStudents)
                <x-button variant="ghost" href="{{ route('students.import') }}" wire:navigate data-guide="back">{{ __('Back to Import students') }}</x-button>
            @endif
            @if ($canStaff)
                <x-button variant="ghost" href="{{ route('staff.import') }}" wire:navigate :data-guide="$canStudents ? null : 'back'">{{ __('Back to Import staff') }}</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-guide id="import-changes" :steps="$guide" />

    <x-card tone="raised" accent="copper" :lift="false">
        {{-- Filters. All of them are in the URL, so a link from an import
             opens on that import (?register=staff&import=12). --}}
        <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
            @if (count($registers) > 1)
                <div class="flex flex-wrap gap-x-6 gap-y-2 border-b border-line" role="tablist" aria-label="{{ __('Imports of') }}" data-guide="registers">
                    @foreach ([\App\Models\SheetImportChange::STUDENTS => __('Students'), \App\Models\SheetImportChange::STAFF => __('Staff')] as $key => $label)
                        <button type="button" role="tab" aria-selected="{{ $register === $key ? 'true' : 'false' }}" wire:click="switchTo('{{ $key }}')" data-register="{{ $key }}" @class([
                            't-label -mb-px border-b-2 pb-2 text-sm transition-colors',
                            'border-copper text-copper-text' => $register === $key,
                            'border-transparent text-ink-muted hover:text-ink' => $register !== $key,
                        ])>{{ $label }}</button>
                    @endforeach
                </div>
            @endif

            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3" data-guide="filters">
                <x-form.select
                    name="import"
                    :label="__('Import')"
                    :options="$imports"
                    keyed
                    :placeholder="__('All imports')"
                    wire:model.live="import"
                    wire:key="import-select-{{ $register }}"
                />

                <x-form.field
                    name="search"
                    :label="__('Search')"
                    :placeholder="$isStaff ? __('Name or employee code') : __('Name or admission number')"
                    wire:model.live.debounce.400ms="search"
                />

                <x-form.select
                    name="show"
                    :label="__('Show')"
                    :options="['changes' => __('Added or changed'), 'updated' => __('Changed only'), 'added' => __('Added only'), 'all' => __('Everything, even no change')]"
                    keyed
                    :placeholder="__('Added or changed')"
                    wire:model.live="show"
                />
            </div>

            <div class="flex flex-wrap items-center justify-between gap-4">
                <p class="t-overline text-ink-muted" wire:loading.class="opacity-50">
                    {{ trans_choice('{0}No rows|{1}1 row|[2,*]:count rows', $lines->total(), ['count' => $lines->total()]) }}
                </p>
                @if ($this->hasFilters())
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        </div>

        <div data-guide="lines" wire:loading.class="opacity-50" wire:target="switchTo,import,search,show,clearFilters,gotoPage,nextPage,previousPage">
            @if ($untracked)
                {{-- Lines built afterwards for an import from before 1.17.0. --}}
                <p class="mb-4 border-l-[3px] border-l-warning bg-warning-fill px-4 py-3 text-sm text-ink-soft" data-untracked-note>
                    {{ __('This sheet was imported before changes were tracked (:date). The values before an update were not saved.', ['date' => \Carbon\CarbonImmutable::parse(\App\Services\Imports\SheetImporter::CHANGES_TRACKED_SINCE)->format('d/m/Y')]) }}
                </p>
            @endif
            @if ($lines->isEmpty())
                <div class="flex flex-col items-start gap-2 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-8">
                    @if ($this->hasFilters())
                        <p class="t-overline text-ink-muted">{{ __('Nothing matches') }}</p>
                        <p class="text-body leading-6 text-ink-soft">{{ __('No row matches these filters. Pick Everything under Show, or press Clear filters.') }}</p>
                    @else
                        <p class="t-overline text-ink-muted">{{ __('No changes yet') }}</p>
                        <p class="text-body leading-6 text-ink-soft">
                            {{ $isStaff
                                ? __('When a staff sheet is imported, every person it adds or changes shows here.')
                                : __('When a student sheet is imported, every student it adds or changes shows here.') }}
                        </p>
                    @endif
                </div>
            @else
                <ul class="flex flex-col divide-y divide-line-soft">
                    @foreach ($lines as $line)
                        @php
                            $record = $line->record_id ? $records->get($line->record_id) : null;
                            $changes = is_array($line->changes) ? $line->changes : [];
                            $state = $line->outcome === 'created' ? 'added' : ($changes === [] ? 'same' : 'updated');
                        @endphp
                        <li class="flex flex-col gap-3 py-4" wire:key="line-{{ $line->id }}" data-line="{{ $line->id }}" data-state="{{ $state }}"
                            @if ($state === 'added') x-data="{ open: false }" @endif>
                            <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                                <span class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-1">
                                    @if ($record)
                                        <a href="{{ $isStaff ? route('staff.edit', $record) : route('students.edit', $record) }}" wire:navigate
                                            class="font-medium text-ink underline-offset-4 hover:text-copper-text hover:underline">{{ $line->who ?: __('No name') }}</a>
                                        @unless ($isStaff)
                                            <x-rte-badge :student="$record" />
                                        @endunless
                                    @else
                                        <span class="font-medium text-ink">{{ $line->who ?: __('No name') }}</span>
                                        @if ($line->record_id)
                                            <span class="text-sm text-ink-muted">({{ __('removed since') }})</span>
                                        @endif
                                    @endif
                                </span>
                                <span class="flex shrink-0 flex-wrap items-center gap-3">
                                    <span class="t-num text-sm text-ink-muted">{{ __('Sheet row :row', ['row' => $line->row_number + 1]) }}</span>
                                    <span @class([
                                        't-label px-2 py-1',
                                        'bg-success-fill text-success' => $state === 'added',
                                        'bg-warning-fill text-warning' => $state === 'updated',
                                        'bg-surface-sunk text-ink-muted' => $state === 'same',
                                    ])>{{ match ($state) { 'added' => __('Added'), 'updated' => __('Updated'), default => __('No change') } }}</span>
                                </span>
                            </div>

                            @if ($state === 'same')
                                <p class="text-sm text-ink-muted">{{ __('This row matched a person already here, and nothing in it was different.') }}</p>
                            @elseif ($changes !== [])
                                @if ($state === 'added')
                                    <div>
                                        <x-button variant="ghost" size="sm" x-on:click="open = ! open" x-bind:aria-expanded="open ? 'true' : 'false'">
                                            <span x-show="! open">{{ __('Show details') }} · <span class="t-num">{{ count($changes) }}</span></span>
                                            <span x-show="open" x-cloak>{{ __('Hide details') }}</span>
                                        </x-button>
                                    </div>
                                @endif

                                <div class="overflow-x-auto" @if ($state === 'added') x-show="open" x-cloak @endif>
                                    <table class="w-full min-w-[18rem] table-fixed border-collapse text-sm">
                                        <thead>
                                            <tr class="bg-surface-sunk text-left">
                                                <th scope="col" class="t-overline w-1/3 px-3 py-2 text-ink-muted">{{ __('Column') }}</th>
                                                @if ($state === 'added')
                                                    <th scope="col" class="t-overline px-3 py-2 text-ink-muted">{{ __('Value') }}</th>
                                                @else
                                                    <th scope="col" class="t-overline w-1/3 px-3 py-2 text-ink-muted">{{ __('Before') }}</th>
                                                    <th scope="col" class="t-overline w-1/3 px-3 py-2 text-ink-muted">{{ __('After') }}</th>
                                                @endif
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-line-soft">
                                            @foreach ($changes as $change)
                                                <tr class="align-top">
                                                    <th scope="row" class="px-3 py-2 text-left font-normal break-words text-ink-soft">{{ $change['column'] ?? '' }}</th>
                                                    @if ($state === 'added')
                                                        <td class="px-3 py-2 break-words text-ink">{{ $blank($change['new'] ?? null) }}</td>
                                                    @else
                                                        <td @class(['px-3 py-2 break-words text-ink-muted', 'italic' => ! empty($change['not_recorded'])])>{{ $blank($change['old'] ?? null) }}</td>
                                                        <td class="px-3 py-2 break-words text-ink">{{ $blank($change['new'] ?? null) }}</td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>

                @if ($lines->hasPages())
                    <div class="mt-6 border-t border-line-soft pt-5">{{ $lines->links() }}</div>
                @endif
            @endif
        </div>
    </x-card>
</div>
