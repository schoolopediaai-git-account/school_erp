{{--
 | Staff -> Incomplete data.
 |
 | One table: a row per detail, a column per designation, each cell the
 | number of staff on the roll with that designation who lack it - a link to
 | those people, where the gaps are filled in. A Total column and a total
 | row, and "On roll" first, so every number reads against its size. The
 | staff twin of Students -> Incomplete data.
 |
 | A matrix (ADR-018): the row across is the information, so it never stacks.
 | It scrolls sideways inside its card at every width, the detail pinned.
--}}
@php
    // A designation's number opens that designation; "No designation" opens
    // everybody, as there is no filter for nobody.
    $linkTo = fn (string $field, string $code) => route('staff.incomplete.list', array_filter([
        'field' => $field,
        'designation' => $code !== '' ? $code : null,
        'teaching' => $teaching,
    ]));
    $rollTotal = array_sum(array_intersect_key($onRoll, $columns));
    // The walk-through points at the first number that opens people.
    $guideCount = false;
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Staff incomplete data')"
        :subtitle="__('Details missing from staff records, designation by designation. Click a number to see those staff and fill in what is missing.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            @can('staff.view')
                <x-button variant="ghost" href="{{ route('staff.index') }}" wire:navigate data-guide="staff">{{ __('Staff directory') }}</x-button>
            @endcan
        </x-slot:actions>
    </x-page-header>

    <x-guide id="staff-incomplete" :steps="$guide" />

    <x-card tone="raised" accent="copper" :lift="false">
        {{-- Filters: a designation, and teaching or not. In the URL, so a link lands here. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 sm:flex-row sm:items-end sm:gap-6">
            <div class="grid grid-cols-2 gap-4 sm:gap-6" data-guide="filters">
                <x-form.select
                    name="designation"
                    :label="__('Designation')"
                    :options="$designations"
                    keyed
                    :placeholder="__('All designations')"
                    class="sm:w-48"
                    wire:model.live="designation"
                />

                <x-form.select
                    name="teaching"
                    :label="__('Teaching')"
                    :options="$teachingOptions"
                    keyed
                    :placeholder="__('All staff')"
                    class="sm:w-40"
                    wire:model.live="teaching"
                />
            </div>

            <div class="flex items-center gap-4 sm:ml-auto sm:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="designation,teaching">
                    {{ trans_choice('{0}No staff on the roll|{1}1 member of staff on the roll|[2,*]:count staff on the roll', $rollTotal, ['count' => $rollTotal]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="designation,teaching">{{ __('Counting…') }}</p>

                @if ($designation !== '' || $teaching !== '')
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($columns === [] || $rollTotal === 0)
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No staff to count') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($designation !== '' || $teaching !== '')
                        {{ __('Nobody on the roll matches these filters. Clear them to see all staff.') }}
                    @else
                        {{ __('No staff on the roll yet. Add them on the Staff directory.') }}
                    @endif
                </p>
                @if ($designation !== '' || $teaching !== '')
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            {{-- The matrix scrolls inside the card; the body never does. --}}
            <div class="-mx-6 -mb-6 overflow-x-auto" wire:loading.class="opacity-60" wire:target="designation,teaching">
                <table class="w-full border-collapse text-body">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th scope="col" class="t-overline sticky left-0 z-10 min-w-[11rem] bg-surface-sunk px-6 py-3 font-medium text-ink-muted">{{ __('Detail') }}</th>
                            @foreach ($columns as $designationId => $column)
                                <th scope="col" wire:key="head-{{ $designationId }}" class="t-overline max-w-[8rem] min-w-[5rem] px-3 py-3 text-right align-bottom font-medium text-ink-muted">
                                    {{ $column['label'] }}
                                </th>
                            @endforeach
                            <th scope="col" class="t-overline px-6 py-3 text-right align-bottom font-medium text-ink">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {{-- What every number below is out of. --}}
                        <tr class="border-b border-line bg-surface-raised" data-guide="table">
                            <th scope="row" class="t-overline sticky left-0 z-10 bg-surface-raised px-6 py-3 text-left font-medium text-ink-muted">{{ __('On roll') }}</th>
                            @foreach ($columns as $designationId => $column)
                                <td class="t-num px-3 py-3 text-right text-ink-muted">{{ $onRoll[$designationId] ?? 0 }}</td>
                            @endforeach
                            <td class="t-num px-6 py-3 text-right text-ink-muted">{{ $rollTotal }}</td>
                        </tr>

                        @foreach ($fields as $key => $label)
                            @php $rowTotal = array_sum(array_intersect_key($counts[$key] ?? [], $columns)); @endphp
                            <tr wire:key="field-{{ $key }}" class="u-row border-b border-line-soft last:border-0">
                                <th scope="row" class="sticky left-0 z-10 bg-surface-raised px-6 py-3 text-left font-medium whitespace-nowrap text-ink">{{ $label }}</th>

                                @foreach ($columns as $designationId => $column)
                                    @php $n = $counts[$key][$designationId] ?? 0; @endphp
                                    <td class="t-num px-3 py-3 text-right">
                                        @if ($n > 0)
                                            <a
                                                @if (! $guideCount) data-guide="count" @php $guideCount = true; @endphp @endif
                                                href="{{ $linkTo($key, $column['code']) }}"
                                                wire:navigate
                                                class="font-medium text-copper-text underline-offset-4 hover:underline"
                                                aria-label="{{ __(':count staff (:designation) without :detail', ['count' => $n, 'designation' => $column['label'], 'detail' => mb_strtolower($label)]) }}"
                                            >{{ $n }}</a>
                                        @else
                                            <span class="text-line-strong" aria-label="{{ __('None missing') }}">0</span>
                                        @endif
                                    </td>
                                @endforeach

                                <td class="t-num px-6 py-3 text-right whitespace-nowrap">
                                    @if ($rowTotal > 0)
                                        <a
                                            href="{{ route('staff.incomplete.list', array_filter(['field' => $key, 'designation' => $designation, 'teaching' => $teaching])) }}"
                                            wire:navigate
                                            class="font-semibold text-copper-text underline-offset-4 hover:underline"
                                        >{{ $rowTotal }}</a>
                                    @else
                                        {{-- A finished row says so in words, not only in colour. --}}
                                        <span class="t-overline bg-success-fill px-2 py-1 text-success">&check; {{ __('Complete') }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        @php $allGaps = 0; @endphp
                        <tr class="border-t border-line-strong bg-surface-sunk">
                            <th scope="row" class="t-overline sticky left-0 z-10 bg-surface-sunk px-6 py-3 text-left font-medium text-ink">{{ __('Total missing') }}</th>
                            @foreach ($columns as $designationId => $column)
                                @php
                                    $gaps = collect($counts)->sum(fn ($byDesignation) => $byDesignation[$designationId] ?? 0);
                                    $allGaps += $gaps;
                                @endphp
                                <td class="t-num px-3 py-3 text-right font-medium text-ink">{{ $gaps }}</td>
                            @endforeach
                            <td class="t-num px-6 py-3 text-right font-semibold text-ink">{{ $allGaps }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </x-card>
</div>
