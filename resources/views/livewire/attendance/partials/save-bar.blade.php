{{--
    Pinned to the bottom while the list scrolls. There is no Save button:
    every change saves itself a moment after the last tap, and this bar says
    where that stands - saving, saved at what time, or failed with a retry.

    One slim line on a phone (counts left, state right) so it never sits over
    more than one row; the one button it can show wraps onto its own line.

    The one thing a teacher may still need to press: on a day nobody has
    marked yet, "everyone present" - an untouched sheet sends nothing, and a
    section where all are present would otherwise stay "pending" all day.

    Needs $readyLabel (that button's words) and an attendanceGrid() scope.
--}}
<div data-guide="save-bar" class="sticky bottom-0 z-20 -mx-1 flex flex-wrap items-center justify-between gap-x-3 gap-y-2 border border-line bg-surface-raised px-3 py-2 sm:mx-0 sm:px-5 sm:py-3" style="padding-bottom: max(0.5rem, env(safe-area-inset-bottom));">
    <p class="t-num flex items-center gap-3 text-sm">
        <span class="text-success"><span class="font-medium" x-text="count('P') + count('L') + count('OD') + count('PL')">0</span> {{ __('in') }}</span>
        <span class="text-error"><span class="font-medium" x-text="count('A')">0</span> {{ __('absent') }}</span>
    </p>

    {{-- Where the saving stands. aria-live so a screen reader hears "Saved". --}}
    <div class="flex items-center gap-2" aria-live="polite">
        <span x-show="status === 'pending'" x-cloak class="flex items-center gap-2 text-sm text-ink-muted sm:text-sm">
            <span class="h-2 w-2 bg-warning" aria-hidden="true"></span>{{ __('Waiting…') }}
        </span>

        <span x-show="status === 'saving'" x-cloak class="flex items-center gap-2 text-sm text-ink-muted sm:text-sm">
            <svg viewBox="0 0 16 16" class="h-4 w-4 animate-spin motion-reduce:animate-none" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M8 2a6 6 0 1 0 6 6" /></svg>
            {{ __('Saving…') }}
        </span>

        <span x-show="status === 'saved'" x-cloak class="t-label flex items-center gap-1.5 bg-success-fill px-2.5 py-1.5 text-sm text-success sm:text-sm">
            <svg viewBox="0 0 16 16" class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m3 8.5 3.25 3.25L13 5" /></svg>
            <span>{{ __('Saved') }} <span class="t-num" x-text="savedAt"></span></span>
        </span>

        <span x-show="status === 'error'" x-cloak class="flex items-center gap-2">
            <span class="text-sm text-error sm:text-sm">
                <span class="sm:hidden">{{ __('Not saved') }}</span>
                <span class="hidden sm:inline">{{ __('Could not save — your marks are kept here.') }}</span>
            </span>
            <x-button variant="ghost-danger" size="sm" x-on:click="save()">{{ __('Retry') }}</x-button>
        </span>

        <span x-show="status === 'idle' && marked" x-cloak class="text-sm text-ink-muted sm:text-sm">
            <span class="sm:hidden">{{ __('Saved earlier') }}</span>
            <span class="hidden sm:inline">{{ __('Saved earlier · changes save by themselves') }}</span>
        </span>
    </div>

    <x-button class="w-full sm:w-auto" x-show="status === 'idle' && ! marked" x-cloak x-on:click="save()">{{ $readyLabel }}</x-button>
</div>
