@props([
    // The slow Livewire actions of the page, each with what to say while it
    // runs: ['check' => __('Checking the file…'), 'import' => __('Importing…')].
    // A key may name several actions at once ('sample,badLines'), and actions
    // with the same words share one line.
    'targets' => [],
    // What to say while a file uploads, or null when the page uploads nothing
    // (or its upload is quick enough not to need the cover).
    'upload' => null,
    // The second line under every message.
    'hint' => null,
    // Work of this page running on the queue after the button press, as the
    // page's poll sees it: the message BackgroundProgress builds (steps,
    // step, count, note, percent, finished), or null when nothing runs.
    'background' => null,
])

@php
    $hint ??= __('Please wait. Do not close this page.');

    // message => "action,action" - one line per message, so two actions that
    // run in one request and say the same thing never show it twice.
    $lines = [];
    foreach ($targets as $actions => $message) {
        foreach (array_filter(array_map('trim', explode(',', (string) $actions))) as $action) {
            $lines[$message][] = $action;
        }
    }
    $lines = array_map(fn (array $actions): string => implode(',', array_unique($actions)), $lines);
    $all = implode(',', array_unique(explode(',', implode(',', $lines))));

    $scrim = 'fixed inset-0 z-[70] cursor-wait items-end justify-center p-4 sm:items-center';
    $card = 'flex w-full max-w-md items-start gap-4 border border-line-strong border-t-[3px] border-t-copper bg-surface-raised px-5 py-5 sm:px-6';
    $spinner = 'animate-spin text-copper motion-reduce:animate-none';

    $words = [
        'stepOf' => __('Step :step of :count'),
        'finishing' => __('Finishing…'),
        'done' => __('done'),
        'now' => __('now'),
        'uploading' => $upload ?? __('Uploading the file…'),
        'uploaded' => __('File uploaded'),
        'checking' => __('Checking the file…'),
    ];
@endphp

{{--
    Covers the whole page while a slow step of an import page runs (owner,
    2026-11-12): what is happening, and nothing behind it can be pressed - the
    cover takes every click, and busyOverlay() stops Tab, Enter, Space and
    Escape. Livewire's wire:loading shows it for exactly as long as the request
    runs, with the line of the action that is running.

    Put it once inside the Livewire component's root (not inside a drawer:
    a drawer's slide would hold a fixed panel to the drawer). Above everything -
    drawers, the chat, a confirm box still open over the step it started (z-60).

    REAL PROGRESS, STEP BY STEP (owner, 2026-11-12). A page whose action
    reports its steps shows them here instead of the plain line: the steps
    (done ones ticked, the running one bold with a spinner, later ones
    muted), "Step 2 of 4", "120 of 450 rows", and one bar for the whole
    action. One bar rather than a bar per step, because a bar that empties at
    every step reads as going backwards; the list says which step it is.
    Until the first message arrives - or where the host holds the stream back
    (docs/DEPLOY.md) - the plain line and spinner show, exactly as before.

    To adopt it on a page that already has this cover - nothing changes here:
      1. `use ReportsProgress;` on the component (App\Livewire\Concerns).
      2. At the start of the slow action: $this->progressSteps([__('Reading the file'),
         ['label' => __('Checking the rows'), 'unit' => __('rows'), 'weight' => 3]]);
      3. Hand the service $this->progressReporter(2) (or ['phase' => step]); the
         service takes `?callable $onProgress = null` and calls $onProgress($done, $total).
      4. $this->progress(3) when a step starts outside a service; $this->progressDone() at the end.
    The messages come down the running request (Livewire's stream(), see
    App\Support\Progress\ProgressStream) as JSON, picked up by
    resources/js/busy-overlay.js. No wire:stream element is needed.

    The upload: the bar fills as the file goes up; at 100% it does not just
    vanish - "File uploaded" is ticked and "Checking the file…" runs until
    the server has taken the file.

    WORK ON THE QUEUE (owner, 2026-11-13). Where the button only starts the
    work and a queued job does it (a sheet import saving its rows, the AI
    reading a scanned form), the page polls while it runs. Pass the poll's
    view of it as :background="$background" (ImportsASheet's
    sheetImportProgress / checkedImportProgress, ShowsScanReading) and the
    same card shows - the steps, "717 of 3,623 rows", the bar - updated on
    every poll, and the page is blocked the same way. Null hides it: nothing
    running, a sheet waiting in preview for Save, or the run done or failed.
    The message rides on data-background; busyOverlay() reads it again
    whenever Livewire's morph changes it. A percent of null is a step with
    nothing to count: the bar moves without a number.
--}}
<div
    x-data="busyOverlay(@js($words))"
    x-on:livewire-upload-start.window="uploadStarted($event)"
    x-on:livewire-upload-progress.window="uploadProgressed($event)"
    x-on:livewire-upload-finish.window="uploadEnded($event)"
    x-on:livewire-upload-error.window="uploadEnded($event)"
    x-on:livewire-upload-cancel.window="uploadEnded($event)"
    x-on:keydown.window.capture="guardKeys($event)"
    x-on:beforeunload.window="guardUnload($event)"
    data-busy-overlay
    data-background="{{ $background ? json_encode($background, JSON_UNESCAPED_UNICODE) : '' }}"
    {{-- No box of its own: the panels are fixed, so a flex or grid parent
         gives this no gap. --}}
    class="contents"
>
    @if ($all !== '')
        <div wire:loading.flex wire:target="{{ $all }}" data-busy-panel class="{{ $scrim }}" style="background-color: var(--overlay-scrim);">
            <div role="status" aria-live="assertive" aria-busy="true" class="{{ $card }}">
                {{-- Before the action says its steps: the spinner and its line. --}}
                <svg x-show="! run" viewBox="0 0 24 24" class="mt-0.5 h-7 w-7 shrink-0 {{ $spinner }}" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M12 3a9 9 0 1 0 9 9" /></svg>
                <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                    <div x-show="! run" class="flex min-w-0 flex-col gap-1.5">
                        @foreach ($lines as $message => $actions)
                            <p wire:loading.block wire:target="{{ $actions }}" data-busy-line="{{ $actions }}" class="t-title text-lg text-ink">{{ $message }}</p>
                        @endforeach
                    </div>

                    @include('components.busy-overlay-steps', ['source' => 'run', 'spinner' => $spinner])

                    <p class="t-label text-sm text-ink-muted">{{ $hint }}</p>
                </div>
            </div>
        </div>
    @endif

    {{-- The queued work of the page, as its poll sees it. --}}
    <div x-show="background && ! uploading" x-cloak data-busy-panel="background" class="{{ $scrim }} flex" style="background-color: var(--overlay-scrim);">
        <div role="status" aria-live="assertive" aria-busy="true" class="{{ $card }}">
            <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                @include('components.busy-overlay-steps', ['source' => 'background', 'spinner' => $spinner])

                <p class="t-label text-sm text-ink-muted">{{ $hint }}</p>
            </div>
        </div>
    </div>

    @if ($upload)
        <div x-show="uploading" x-cloak data-busy-panel="upload" class="{{ $scrim }} flex" style="background-color: var(--overlay-scrim);">
            <div role="status" aria-live="assertive" aria-busy="true" class="{{ $card }}">
                <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                    @include('components.busy-overlay-steps', ['source' => 'uploadRun()', 'spinner' => $spinner])

                    <p class="t-label text-sm text-ink-muted">{{ $hint }}</p>
                </div>
            </div>
        </div>
    @endif
</div>
