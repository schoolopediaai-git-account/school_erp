{{--
 | Students -> Incomplete data.
 |
 | One table: a row per detail, a column per class, each cell the number of
 | students on this session's roll in that class who lack it - a link to
 | those students, where the gaps are filled in. A Total column and a total
 | row, and "On roll" first, so every number reads against its class size.
 |
 | A matrix (ADR-018): the row across is the information, so it never stacks.
 | It scrolls sideways inside its card at every width, the detail pinned.
--}}
@php
    // A class's number opens that class - and the section, when one is chosen.
    $linkTo = fn (string $field, int $classId) => route('students.incomplete.list', array_filter([
        'field' => $field,
        'class' => $classId,
        'section' => $classId === $class ? $section : null,
    ]));
    $rollTotal = array_sum(array_intersect_key($onRoll, $columns));
    // The walk-through points at the first number that opens students.
    $guideCount = false;
@endphp

<div class="flex flex-col gap-10">
    <x-page-header
        :title="__('Incomplete data')"
        :subtitle="$teachesOnly
            ? __('Details missing for students of your class, this session. Click a number to see those students and fill in what is missing.')
            : __('Details missing for students, class by class, this session. Click a number to see those students and fill in what is missing.')"
    >
        <x-slot:actions>
            <x-button @click="$dispatch('guide-start')" variant="ghost" dusk="show-me-how">{{ __('Show me how') }}</x-button>
            <x-button variant="ghost" href="{{ route('students.index') }}" wire:navigate data-guide="students">{{ __('Students') }}</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-guide id="students-incomplete" :steps="$guide" />

    <x-card tone="raised" accent="copper" :lift="false">
        {{-- Filters: class, then a section of it. In the URL, so a link lands here. --}}
        <div class="mb-6 flex flex-col gap-4 border-b border-line-soft pb-6 sm:flex-row sm:items-end sm:gap-6">
            <div class="grid grid-cols-2 gap-4 sm:gap-6" data-guide="filters">
                <x-form.select
                    name="class"
                    :label="__('Class')"
                    :options="$classes"
                    keyed
                    :placeholder="__('All classes')"
                    class="sm:w-40"
                    wire:model.live="class"
                />

                <x-form.select
                    name="section"
                    :label="__('Section')"
                    :options="$sections"
                    keyed
                    :placeholder="$class ? __('All sections') : __('Pick a class first')"
                    :disabled="! $class"
                    class="sm:w-40"
                    wire:model.live="section"
                />
            </div>

            <div class="flex items-center gap-4 sm:ml-auto sm:pb-1">
                <p class="t-overline text-ink-muted" wire:loading.remove wire:target="class,section">
                    {{ trans_choice('{0}No students on the roll|{1}1 student on the roll|[2,*]:count students on the roll', $rollTotal, ['count' => $rollTotal]) }}
                </p>
                <p class="t-overline text-ink-muted" wire:loading wire:target="class,section">{{ __('Counting…') }}</p>

                @if ($class)
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear') }}</x-button>
                @endif
            </div>
        </div>

        @if ($columns === [] || $rollTotal === 0)
            <div class="flex flex-col items-start gap-4 border-l-[3px] border-l-line-strong bg-surface-sunk px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No students to count') }}</p>
                <p class="text-body leading-6 text-ink-soft">
                    @if ($columns === [] && $teachesOnly)
                        {{ __('You have no class this session. Classes are given on Timetable setup.') }}
                    @elseif ($class)
                        {{ __('This class has no students this session. Clear the filter to see every class.') }}
                    @else
                        {{ __('No students in this session yet. Add admissions, or change to the right session.') }}
                    @endif
                </p>
                @if ($class)
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
            </div>
        @else
            {{-- The matrix scrolls inside the card; the body never does. --}}
            <div class="-mx-6 -mb-6 overflow-x-auto" wire:loading.class="opacity-60" wire:target="class,section">
                <table class="w-full border-collapse text-body">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th scope="col" class="t-overline sticky left-0 z-10 min-w-[11rem] bg-surface-sunk px-6 py-3 font-medium text-ink-muted">{{ __('Detail') }}</th>
                            @foreach ($columns as $classId => $className)
                                <th scope="col" wire:key="head-{{ $classId }}" title="{{ $className }}" class="t-overline px-3 py-3 text-right font-medium whitespace-nowrap text-ink-muted">
                                    <abbr title="{{ $className }}" class="no-underline">{{ $codes[$classId] ?? $className }}</abbr>
                                </th>
                            @endforeach
                            <th scope="col" class="t-overline px-6 py-3 text-right font-medium text-ink">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {{-- What every number below is out of. --}}
                        <tr class="border-b border-line bg-surface-raised" data-guide="table">
                            <th scope="row" class="t-overline sticky left-0 z-10 bg-surface-raised px-6 py-3 text-left font-medium text-ink-muted">{{ __('On roll') }}</th>
                            @foreach ($columns as $classId => $className)
                                <td class="t-num px-3 py-3 text-right text-ink-muted">{{ $onRoll[$classId] ?? 0 }}</td>
                            @endforeach
                            <td class="t-num px-6 py-3 text-right text-ink-muted">{{ $rollTotal }}</td>
                        </tr>

                        @foreach ($fields as $key => $label)
                            @php $rowTotal = array_sum(array_intersect_key($counts[$key] ?? [], $columns)); @endphp
                            <tr wire:key="field-{{ $key }}" class="u-row border-b border-line-soft last:border-0">
                                <th scope="row" class="sticky left-0 z-10 bg-surface-raised px-6 py-3 text-left font-medium whitespace-nowrap text-ink">{{ $label }}</th>

                                @foreach ($columns as $classId => $className)
                                    @php $n = $counts[$key][$classId] ?? 0; @endphp
                                    <td class="t-num px-3 py-3 text-right">
                                        @if ($n > 0)
                                            <a
                                                @if (! $guideCount) data-guide="count" @php $guideCount = true; @endphp @endif
                                                href="{{ $linkTo($key, $classId) }}"
                                                wire:navigate
                                                class="font-medium text-copper-text underline-offset-4 hover:underline"
                                                aria-label="{{ __(':count students in :class without :detail', ['count' => $n, 'class' => $className, 'detail' => mb_strtolower($label)]) }}"
                                            >{{ $n }}</a>
                                        @else
                                            <span class="text-line-strong" aria-label="{{ __('None missing') }}">0</span>
                                        @endif
                                    </td>
                                @endforeach

                                <td class="t-num px-6 py-3 text-right whitespace-nowrap">
                                    @if ($rowTotal > 0)
                                        <a
                                            href="{{ route('students.incomplete.list', array_filter(['field' => $key, 'class' => $class, 'section' => $section])) }}"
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
                            @foreach ($columns as $classId => $className)
                                @php
                                    $gaps = collect($counts)->sum(fn ($byClass) => $byClass[$classId] ?? 0);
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
