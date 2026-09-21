{{--
    Above a marking list: the live tally, a search, a "not present" filter,
    and the two bulk buttons. Needs $codes, $readOnly and an attendanceGrid()
    scope. All of it runs in the browser - no request per tap.

    Phone first: the tally is one row of equal boxes with the code letter
    (P 6, A 1, ...) so all of it fits at 360px without scrolling sideways; the
    word appears from sm up. The three actions share one row.
--}}
@php
    $tallyCols = [5 => 'grid-cols-5', 6 => 'grid-cols-6'][count($codes)] ?? 'grid-cols-5';
@endphp

<div class="flex flex-col gap-3">
    <div class="grid {{ $tallyCols }} gap-1.5 sm:flex sm:flex-wrap sm:gap-2" aria-live="polite">
        @foreach ($codes as $code)
            <span class="flex min-w-0 flex-col items-center justify-center border px-1 py-1.5 sm:flex-row sm:gap-2 sm:px-3 sm:py-2 {{ \App\Support\Attendance\AttendanceStatus::chipClasses($code) }}" title="{{ \App\Support\Attendance\AttendanceStatus::label($code) }}">
                <span class="t-overline leading-4">
                    <span class="sm:hidden">{{ $code }}</span>
                    <span class="hidden sm:inline">{{ \App\Support\Attendance\AttendanceStatus::label($code) }}</span>
                </span>
                <span class="t-num text-base leading-5 font-medium" x-text="count('{{ $code }}')">0</span>
            </span>
        @endforeach
    </div>

    <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between sm:gap-3">
        <label class="flex w-full flex-col gap-1 sm:w-64">
            <span class="t-overline hidden text-ink-muted sm:block">{{ __('Find') }}</span>
            <input type="search" x-model="query" placeholder="{{ __('Find by name or number') }}" aria-label="{{ __('Find by name or number') }}" class="u-input" />
        </label>

        <div class="grid grid-cols-3 gap-2 sm:flex">
            <button
                type="button"
                x-on:click="onlyOff = ! onlyOff"
                :aria-pressed="onlyOff"
                :class="onlyOff ? 'border-copper bg-copper text-ink-invert' : 'border-line-strong text-ink hover:border-copper hover:bg-surface-tint hover:text-copper-text'"
                class="t-label flex h-10 items-center justify-center gap-1.5 border px-2 text-sm whitespace-nowrap transition-colors duration-200 sm:h-9 sm:px-3 sm:text-sm"
            >
                <span class="sm:hidden">{{ __('Not in') }}</span>
                <span class="hidden sm:inline">{{ __('Not present') }}</span>
                <span class="t-num" x-text="offCount">0</span>
            </button>
            @unless ($readOnly)
                <x-button variant="ghost" size="sm" class="px-2 text-sm sm:px-3 sm:text-sm" x-on:click="all('P')">
                    <span class="sm:hidden">{{ __('All P') }}</span><span class="hidden sm:inline">{{ __('All present') }}</span>
                </x-button>
                <x-button variant="ghost-danger" size="sm" class="px-2 text-sm sm:px-3 sm:text-sm" x-on:click="all('A')">
                    <span class="sm:hidden">{{ __('All A') }}</span><span class="hidden sm:inline">{{ __('All absent') }}</span>
                </x-button>
            @endunless
        </div>
    </div>
</div>
