{{--
    Above a marking list: the live tally (each box a filter - press Absent to
    see only the absent, press it again to see everybody), a search, a
    "not present" filter,
    and the bulk buttons (all present, all absent, and all preparation
    leave where the register has it). Needs $codes, $readOnly and an attendanceGrid()
    scope. All of it runs in the browser - no request per tap.

    Phone first: the tally is one row of equal boxes with the code letter
    (P 6, A 1, ...) so all of it fits at 360px without scrolling sideways; the
    word appears from sm up. The actions share one row.
--}}
@php
    $tallyCols = [5 => 'grid-cols-5', 6 => 'grid-cols-6'][count($codes)] ?? 'grid-cols-5';
    // Before a board exam a whole class goes on preparation leave together.
    $hasPrep = in_array(\App\Support\Attendance\AttendanceStatus::PREP_LEAVE, $codes, true);
@endphp

<div class="flex flex-col gap-3">
    <div class="grid {{ $tallyCols }} gap-1.5 sm:flex sm:flex-wrap sm:gap-2" aria-live="polite" data-guide="tally">
        @foreach ($codes as $code)
            @php $codeLabel = \App\Support\Attendance\AttendanceStatus::label($code); @endphp
            <button
                type="button"
                x-on:click="showOnly('{{ $code }}')"
                :aria-pressed="onlyCode === '{{ $code }}'"
                :class="onlyCode === '{{ $code }}' ? 'ring-2 ring-copper ring-offset-1 ring-offset-surface-raised' : (onlyCode !== '' ? 'opacity-60' : '')"
                class="flex min-w-0 cursor-pointer flex-col items-center justify-center border px-1 py-1.5 transition hover:opacity-100 hover:brightness-110 sm:flex-row sm:gap-2 sm:px-3 sm:py-2 {{ \App\Support\Attendance\AttendanceStatus::chipClasses($code) }}"
                title="{{ __('Show only :status', ['status' => $codeLabel]) }}"
                dusk="tally-{{ $code }}"
            >
                <span class="t-overline leading-4">
                    <span class="sm:hidden">{{ $code }}</span>
                    <span class="hidden sm:inline">{{ $codeLabel }}</span>
                </span>
                <span class="t-num text-base leading-5 font-medium" x-text="count('{{ $code }}')">0</span>
            </button>
        @endforeach
    </div>

    <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between sm:gap-3">
        <label class="flex w-full flex-col gap-1 sm:w-64">
            <span class="t-overline hidden text-ink-muted sm:block">{{ __('Find') }}</span>
            <input type="search" data-guide="find" x-model="query" placeholder="{{ __('Find by name or number') }}" aria-label="{{ __('Find by name or number') }}" class="u-input" />
        </label>

        <div class="grid {{ $hasPrep && ! $readOnly ? 'grid-cols-4' : 'grid-cols-3' }} gap-2 sm:flex">
            <button
                type="button"
                data-guide="not-present"
                x-on:click="toggleOff()"
                :aria-pressed="onlyOff"
                :class="onlyOff ? 'border-copper bg-copper text-ink-invert' : 'border-line-strong text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text'"
                class="t-label flex h-10 items-center justify-center gap-1.5 border px-2 text-sm whitespace-nowrap transition-colors duration-200 sm:h-9 sm:px-3 sm:text-sm"
            >
                <span class="sm:hidden">{{ __('Not in') }}</span>
                <span class="hidden sm:inline">{{ __('Not present') }}</span>
                <span class="t-num" x-text="offCount">0</span>
            </button>
            @unless ($readOnly)
                <x-button variant="ghost" size="sm" class="px-2 text-sm sm:px-3 sm:text-sm" x-on:click="all('P')" data-guide="all-present">
                    <span class="sm:hidden">{{ __('All P') }}</span><span class="hidden sm:inline">{{ __('All present') }}</span>
                </x-button>
                @if ($hasPrep)
                    <x-button variant="ghost" size="sm" class="px-2 text-sm sm:px-3 sm:text-sm" x-on:click="all('PL')" data-guide="all-prep">
                        <span class="sm:hidden">{{ __('All PL') }}</span><span class="hidden sm:inline">{{ __('All preparation leave') }}</span>
                    </x-button>
                @endif
                <x-button variant="ghost-danger" size="sm" class="px-2 text-sm sm:px-3 sm:text-sm" x-on:click="all('A')" data-guide="all-absent">
                    <span class="sm:hidden">{{ __('All A') }}</span><span class="hidden sm:inline">{{ __('All absent') }}</span>
                </x-button>
            @endunless
        </div>
    </div>
</div>
