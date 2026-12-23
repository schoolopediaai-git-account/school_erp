{{--
    The step-by-step progress inside <x-busy-overlay> (owner, 2026-11-12):
    "Step 2 of 4", the running step, "120 of 450 rows", one bar for the
    whole action, and the list of steps. $source is the Alpine expression
    with the message ({steps, step, count, note, percent, finished}) or null;
    busyOverlay() supplies stepOf(), title() and the words.

    A percent of null (work on the queue with nothing to count, such as the
    AI reading a form) shows a bar that moves without a number.

    Only the step line and title speak to a screen reader as they change;
    the count and the percent would chatter, so they are aria-live off and
    the bar carries the number.
--}}
<div
    x-show="{{ $source }}"
    x-cloak
    x-data="{ get v() { return {{ $source }} || { steps: [], step: 0, count: null, note: null, percent: 0, finished: false } } }"
    data-busy-steps
    class="flex min-w-0 flex-col gap-1.5"
>
    <p x-show="v.steps.length > 1" class="t-label text-sm text-ink-muted" x-text="stepOf(v)" data-busy-step-of></p>
    <p class="t-title text-lg text-ink" x-text="title(v)" data-busy-title></p>
    <p x-show="v.count" aria-live="off" class="t-num text-sm text-ink-soft" x-text="v.count" data-busy-count></p>
    <p x-show="v.note" aria-live="off" class="truncate text-sm text-ink-muted" x-text="v.note"></p>

    <div class="mt-1 flex items-center gap-3">
        <div class="h-1.5 flex-1 overflow-hidden bg-surface-sunk" role="progressbar" x-bind:aria-label="title(v)" aria-valuemin="0" aria-valuemax="100" x-bind:aria-valuenow="v.percent">
            <div class="h-full bg-copper transition-[width] duration-300 ease-out motion-reduce:transition-none"
                x-bind:class="v.percent === null ? 'u-busy-sweep w-1/3' : ''"
                x-bind:style="v.percent === null ? '' : `width: ${v.percent}%`"></div>
        </div>
        <span x-show="v.percent !== null" aria-live="off" class="t-num w-12 text-right text-sm text-ink-soft" x-text="`${v.percent}%`" data-busy-percent>0%</span>
    </div>

    <ol x-show="v.steps.length > 1" class="mb-2 mt-2 flex flex-col gap-2 border-t border-line pt-3" data-busy-list>
        <template x-for="(label, i) in v.steps" x-bind:key="i">
            <li class="flex min-w-0 items-center gap-2.5 text-sm"
                x-bind:class="stepState(v, i) === 'now' ? 'font-semibold text-ink' : (stepState(v, i) === 'done' ? 'text-ink-soft' : 'text-ink-muted')"
                x-bind:data-state="stepState(v, i)"
                x-bind:aria-current="stepState(v, i) === 'now' ? 'step' : null">
                {{-- Done: a tick. Running: a spinner. Still to come: an empty square. --}}
                <svg x-show="stepState(v, i) === 'done'" viewBox="0 0 24 24" class="h-4 w-4 shrink-0 text-copper" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path d="M4 12.5l5 5L20 6.5" /></svg>
                <svg x-show="stepState(v, i) === 'now'" viewBox="0 0 24 24" class="h-4 w-4 shrink-0 {{ $spinner }}" fill="none" stroke="currentColor" stroke-width="3" aria-hidden="true"><path d="M12 3a9 9 0 1 0 9 9" /></svg>
                <span x-show="stepState(v, i) === 'later'" class="h-4 w-4 shrink-0 p-[3px]" aria-hidden="true"><span class="block h-full w-full border border-line-strong"></span></span>
                <span class="min-w-0 truncate" x-text="label"></span>
                <span class="sr-only" x-text="stepState(v, i) === 'done' ? words.done : (stepState(v, i) === 'now' ? words.now : '')"></span>
            </li>
        </template>
    </ol>
</div>
