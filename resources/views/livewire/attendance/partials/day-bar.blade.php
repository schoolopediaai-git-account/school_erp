{{--
    The day a marking screen is on, and what kind of day it is.

    Needs $date, $day, $refusal (why it cannot be marked, or null), $holiday
    (the declared Holiday on it, or null) and $closedDays (Y-m-d => reason, for
    the calendar). The component uses PicksADay.

    Sundays and declared holidays are painted in the calendar, so a closed day
    is visible before anybody picks it. A special closure is declared from
    here, with its reason, and applies to every class and the staff - by
    someone with Settings -> Holidays' Add; making it a working day again is
    its Delete. Without them the buttons are not shown.
--}}
<div class="flex flex-col gap-4">
    {{-- Phone: the date field and its arrows share one line, the holiday
         button sits at the end of it. Wider: the day's name joins them. --}}
    <div class="flex flex-wrap items-end gap-2 sm:gap-3">
        <div class="min-w-0 flex-1 sm:w-48 sm:flex-none" wire:key="date-{{ $date }}">
            <x-form.date name="date" :label="__('Date')" :value="$date" range="past" :closed="$closedDays" closed-sundays wire:model.live="date" />
        </div>
        <div class="flex gap-1.5 sm:gap-2" data-guide="day-nav">
            <x-button variant="ghost" size="sm" class="px-2.5" wire:click="shiftDay(-1)" aria-label="{{ __('Previous day') }}">‹<span class="hidden sm:inline"> {{ __('Prev') }}</span></x-button>
            <x-button variant="ghost" size="sm" class="px-2.5" wire:click="shiftDay(1)" :disabled="$day->isToday()" aria-label="{{ __('Next day') }}"><span class="hidden sm:inline">{{ __('Next') }} </span>›</x-button>
            @unless ($day->isToday())
                <x-button variant="ghost" size="sm" class="px-2.5" wire:click="goToday">{{ __('Today') }}</x-button>
            @endunless
        </div>
        <div class="flex items-center gap-3 sm:ml-auto">
            <p class="t-overline hidden text-ink-muted md:block">{{ $day->translatedFormat('l, j F Y') }}</p>
            @if (! $refusal && Gate::allows('settings.holidays:add'))
                <x-button variant="ghost" size="sm" class="px-2.5" wire:click="$set('declaring', true)" :active="$declaring" data-guide="declare-holiday">
                    <span class="sm:hidden">{{ __('Holiday') }}</span><span class="hidden sm:inline">{{ __('Declare holiday') }}</span>
                </x-button>
            @endif
        </div>
    </div>

    @if ($declaring && ! $refusal && Gate::allows('settings.holidays:add'))
        <form wire:submit="declareHoliday" data-guide="holiday-form" class="flex flex-col gap-4 border-l-[3px] border-l-amber bg-amber-fill px-5 py-4">
            <div>
                <p class="t-overline text-copper-text">{{ __('Declare :date a holiday', ['date' => $day->format('d/m/Y')]) }}</p>
                <p class="mt-1 text-sm leading-6 text-ink-soft">{{ __('The whole school shuts — every class and the staff. Nobody is marked on it, and it is left out of every percentage.') }}</p>
            </div>
            <div class="sm:max-w-md">
                <x-form.field name="holidayReason" :label="__('Reason')" :placeholder="__('Heavy rain, local election, Founder’s Day…')" required wire:model="holidayReason" />
            </div>
            <div class="flex flex-wrap gap-3">
                <x-button type="submit" wire:loading.attr="disabled">{{ __('Make it a holiday') }}</x-button>
                <x-button variant="ghost" wire:click="cancelDeclaring">{{ __('Cancel') }}</x-button>
            </div>
        </form>
    @endif

    @if ($refusal)
        <div class="flex flex-col gap-3 border-l-[3px] border-l-warning bg-warning-fill px-5 py-3 sm:flex-row sm:items-center sm:justify-between" role="status">
            <div>
                <p class="t-overline text-warning">{{ $holiday || $day->isSunday() ? __('Holiday — no attendance') : __('No attendance on this day') }}</p>
                <p class="text-sm leading-6 text-warning">{{ $refusal }}</p>
            </div>
            @if ($holiday && Gate::allows('settings.holidays:delete'))
                <x-button variant="ghost" size="sm" wire:click="undoHoliday" data-guide="not-holiday" wire:confirm="{{ __('Make :date a working day again?', ['date' => $day->format('d/m/Y')]) }}" data-confirm-title="{{ __('Not a holiday') }}" data-confirm-label="{{ __('Make it a working day') }}">{{ __('Not a holiday') }}</x-button>
            @endif
        </div>
    @endif
</div>
