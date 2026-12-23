<?php

use Laravel\Dusk\Browser;

/*
| <x-busy-overlay> on the import pages (owner, 2026-11-12): while a slow step
| runs or the file uploads, the page is covered with what is happening, and
| nothing behind it can be clicked or pressed from the keyboard.
|
| Read-only: nothing is imported. The cover is shown the way Livewire shows
| it (the panel's display), and the upload one through the same browser
| events Livewire fires - no file goes to the server.
*/

const BUSY_BASE = 'http://localhost:8001';

/** Shows the step panel with one line, as wire:loading would. */
function showBusyStep(Browser $browser, string $line): void
{
    $browser->script(<<<JS
        const panel = document.querySelector('[data-busy-overlay] > [data-busy-panel]');
        panel.style.display = 'flex';
        panel.querySelectorAll('[data-busy-line]').forEach((p) => {
            p.style.display = p.dataset.busyLine.split(',').includes('{$line}') ? 'block' : 'none';
        });
    JS);
}

function hideBusyStep(Browser $browser): void
{
    $browser->script("document.querySelector('[data-busy-overlay] > [data-busy-panel]').style.display = 'none';");
}

it('covers the import page while a step runs, and takes every click and key', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web')
            ->visit(BUSY_BASE.'/students/import')
            ->waitFor('[data-busy-overlay]', 10)
            ->pause(500);

        // Hidden until something runs.
        expect($browser->script("return document.querySelector('[data-busy-overlay] > [data-busy-panel]').getClientRects().length;")[0])->toBe(0);

        foreach ([[1280, 900, 'desktop'], [768, 1024, 'tablet'], [360, 780, 'phone']] as [$w, $h, $name]) {
            $browser->resize($w, $h)->pause(300);
            showBusyStep($browser, 'import');
            $browser->pause(200)->screenshot("busy-overlay-step-{$name}");

            // The page under it cannot be clicked: whatever is at the Back
            // button's middle is the cover, not the button.
            $hit = $browser->script(<<<'JS'
                const b = document.querySelector('[data-guide="template"]');
                b.scrollIntoView({ block: 'center' });
                const r = b.getBoundingClientRect();
                const at = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                return !!at.closest('[data-busy-panel]');
            JS)[0];
            expect($hit)->toBeTrue();

            // The cover adds no sideways scroll of its own.
            $withCover = $browser->script('return document.documentElement.scrollWidth;')[0];
            hideBusyStep($browser);
            expect($withCover)->toBe($browser->script('return document.documentElement.scrollWidth;')[0]);
        }

        // Tab and Enter do nothing while it shows, and come back after.
        showBusyStep($browser, 'import');
        $blocked = $browser->script(<<<'JS'
            const e = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
            document.body.dispatchEvent(e);
            return e.defaultPrevented;
        JS)[0];
        hideBusyStep($browser);
        $free = $browser->script(<<<'JS'
            const e = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
            document.body.dispatchEvent(e);
            return e.defaultPrevented;
        JS)[0];
        expect($blocked)->toBeTrue()->and($free)->toBeFalse();

        // Dark mode, from the same tokens.
        $browser->resize(1280, 900)->script("document.documentElement.dataset.mode = 'dark';");
        showBusyStep($browser, 'template');
        $browser->pause(200)->screenshot('busy-overlay-step-dark');
        hideBusyStep($browser);
        $browser->script('delete document.documentElement.dataset.mode;');
    });
});

it('shows the upload with how much has gone, only for its own file box', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web')
            ->visit(BUSY_BASE.'/students/import')
            ->waitFor('#import-file', 10)
            ->pause(500);

        $browser->script(<<<'JS'
            const input = document.getElementById('import-file');
            input.dispatchEvent(new CustomEvent('livewire-upload-start', { bubbles: true }));
            input.dispatchEvent(new CustomEvent('livewire-upload-progress', { bubbles: true, detail: { progress: 40 } }));
        JS);
        $browser->pause(300)->screenshot('busy-overlay-upload-desktop');

        expect($browser->script("return document.querySelector('[data-busy-panel=\"upload\"]').getClientRects().length > 0;")[0])->toBeTrue()
            ->and($browser->text('[data-busy-panel="upload"] [role="progressbar"] + span'))->toBe('40%');

        $browser->resize(360, 780)->pause(300)->screenshot('busy-overlay-upload-phone');

        $browser->script("document.getElementById('import-file').dispatchEvent(new CustomEvent('livewire-upload-finish', { bubbles: true }));");
        $browser->pause(300);
        expect($browser->script("return document.querySelector('[data-busy-panel=\"upload\"]').getClientRects().length;")[0])->toBe(0);
    });
});

it('shows the real cover while the empty sheet is made', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web')
            ->visit(BUSY_BASE.'/students/import')
            ->waitFor('[data-guide="template"]', 10)
            ->pause(500);

        // Watch the panel from the moment the request starts.
        $browser->script(<<<'JS'
            window.__busySeen = [];
            const panel = document.querySelector('[data-busy-overlay] > [data-busy-panel]');
            new MutationObserver(() => {
                if (panel.getClientRects().length) {
                    const line = [...panel.querySelectorAll('[data-busy-line]')].find((p) => p.getClientRects().length);
                    window.__busySeen.push(line ? line.textContent.trim() : '');
                }
            }).observe(panel, { attributes: true, attributeFilter: ['style'] });
        JS);

        $browser->script("document.querySelector('[data-guide=\"template\"]').click();");
        $browser->waitUntil("document.querySelector('[data-busy-overlay] > [data-busy-panel]').getClientRects().length === 0", 30);

        $seen = $browser->script('return window.__busySeen;')[0];
        expect($seen)->toContain('Making the file to download…');
        expect($browser->script("return document.querySelector('[data-busy-overlay] > [data-busy-panel]').getClientRects().length;")[0])->toBe(0);
    });
});

it('has the cover on every import page', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web');

        foreach ([
            '/students/import', '/staff/import', '/attendance/import', '/attendance/staff/import',
            '/library/books/import', '/fees/setup/import', '/fees/import', '/inventory/opening-stock',
            '/admissions/scan', '/settings/subjects', '/accounts/bank', '/settings/bot-training',
        ] as $path) {
            $browser->visit(BUSY_BASE.$path)->waitFor('[data-busy-overlay]', 15);

            // Nothing covers the page while it is idle.
            $shown = $browser->script("return [...document.querySelectorAll('[data-busy-panel]')].filter((p) => p.getClientRects().length).length;")[0];
            expect($shown)->toBe(0, $path);
        }

        // One application to review, if the school has any.
        $browser->visit(BUSY_BASE.'/admissions')->pause(800);
        $review = $browser->script("const a = [...document.querySelectorAll('a[href]')].find((e) => /\/admissions\/\d+$/.test(e.getAttribute('href'))); return a ? a.getAttribute('href') : null;")[0];
        if ($review) {
            $browser->visit(str_starts_with($review, 'http') ? $review : BUSY_BASE.$review)->waitFor('[data-busy-overlay]', 15);
        }
    });
});

/** A progress message as ProgressTracker builds it. */
function busyMessage(array $steps, int $step, ?string $count, int $percent, bool $finished = false): string
{
    return (string) json_encode(['steps' => $steps, 'step' => $step, 'count' => $count, 'note' => null, 'percent' => $percent, 'finished' => $finished]);
}

/** Hands a message to the page's cover, the way Livewire's stream hook does. */
function sendBusyMessage(Browser $browser, string $message): void
{
    $browser->script("Alpine.\$data(document.querySelector('[data-busy-overlay]')).receive(".json_encode($message).');');
}

it('shows the steps, the count and a real bar while an action streams its progress', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web')
            ->visit(BUSY_BASE.'/fees/import')
            ->waitFor('[data-busy-overlay]', 10)
            ->pause(500);

        $steps = ['Reading the file', 'Adding previous year dues', 'Checking the rows', 'Writing the receipts', 'Making the report'];
        $panel = '[data-busy-overlay] > [data-busy-panel]';

        // Before any message: the plain line, as before.
        showBusyStep($browser, 'import');
        expect($browser->script("return document.querySelector('{$panel} [data-busy-steps]').getClientRects().length;")[0])->toBe(0);

        sendBusyMessage($browser, busyMessage($steps, 3, '120 of 450 rows', 42));
        $browser->pause(500);

        expect($browser->text("{$panel} [data-busy-step-of]"))->toBe('STEP 3 OF 5')
            ->and($browser->text("{$panel} [data-busy-title]"))->toBe('Checking the rows')
            ->and($browser->text("{$panel} [data-busy-count]"))->toBe('120 of 450 rows')
            ->and($browser->text("{$panel} [data-busy-percent]"))->toBe('42%')
            ->and($browser->script("return [...document.querySelectorAll('{$panel} [data-busy-list] li')].map((li) => li.dataset.state);")[0])
            ->toBe(['done', 'done', 'now', 'later', 'later'])
            // The plain line steps aside.
            ->and($browser->script("return [...document.querySelectorAll('{$panel} [data-busy-line]')].filter((p) => p.getClientRects().length).length;")[0])->toBe(0);

        foreach ([[1280, 900, 'desktop'], [768, 1024, 'tablet'], [360, 780, 'phone']] as [$w, $h, $name]) {
            $browser->resize($w, $h)->pause(300)->screenshot("busy-overlay-progress-{$name}");
            expect($browser->script('return document.documentElement.scrollWidth <= window.innerWidth;')[0])->toBeTrue();
        }

        $browser->resize(1280, 900)->script("document.documentElement.dataset.mode = 'dark';");
        $browser->pause(300)->screenshot('busy-overlay-progress-dark');
        $browser->script('delete document.documentElement.dataset.mode;');

        // The end: every step ticked, the bar full.
        sendBusyMessage($browser, busyMessage($steps, 5, null, 100, true));
        $browser->pause(300);
        expect($browser->script("return [...document.querySelectorAll('{$panel} [data-busy-list] li')].map((li) => li.dataset.state);")[0])
            ->toBe(['done', 'done', 'done', 'done', 'done'])
            ->and($browser->text("{$panel} [data-busy-percent]"))->toBe('100%');

        // Junk is ignored, never a broken cover.
        sendBusyMessage($browser, 'not json');
        $browser->pause(200);
        expect($browser->text("{$panel} [data-busy-percent]"))->toBe('100%');

        hideBusyStep($browser);
    });
});

it('takes the steps from a real Livewire stream response, and starts the next action from the spinner', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web')
            ->visit(BUSY_BASE.'/fees/import')
            ->waitFor('[data-busy-overlay]', 10)
            ->pause(500);

        // The server's answer to Check is wrapped in a stream that first sends
        // three progress messages, 700 ms apart - the shape ProgressStream
        // sends - and is read by Livewire's own stream reader. Check with no
        // file only says "Choose the Excel file": nothing is read or written.
        $steps = json_encode(['Reading the file', 'Checking the rows', 'Making the report']);
        $browser->script(file_get_contents(__DIR__.'/fixtures/busy-stream.js').";\nwindow.__busyStream({$steps});");

        $browser->pause(1100)->screenshot('busy-overlay-progress-streamed');
        $browser->waitUntil("window.__busySeen.length === 3 && document.querySelector('[data-busy-overlay] > [data-busy-panel]').getClientRects().length === 0", 20);

        expect($browser->script('return window.__busySeen;')[0])->toEqual([
            ['shown' => true, 'title' => 'Reading the file', 'percent' => '10%'],
            ['shown' => true, 'title' => 'Checking the rows', 'percent' => '47%'],
            ['shown' => true, 'title' => 'Making the report', 'percent' => '90%'],
        ]);

        // The page took the real answer: the file box says what is missing.
        $browser->waitForText('Choose the Excel file to import.', 10);

        // The next action starts from the plain spinner, not the old steps.
        expect($browser->script("return Alpine.\$data(document.querySelector('[data-busy-overlay]')).run !== null;")[0])->toBeTrue();
        $browser->script("Livewire.find(document.querySelector('[data-busy-overlay]').closest('[wire\\\\:id]').getAttribute('wire:id')).call('clearFile');");
        $browser->pause(1500);
        expect($browser->script("return Alpine.\$data(document.querySelector('[data-busy-overlay]')).run === null;")[0])->toBeTrue();
    });
});

it('moves the upload on to checking the file at 100%, instead of vanishing', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web')
            ->visit(BUSY_BASE.'/fees/import')
            ->waitFor('#import-file', 10)
            ->pause(500);

        $browser->script(<<<'JS'
            const input = document.getElementById('import-file');
            input.dispatchEvent(new CustomEvent('livewire-upload-start', { bubbles: true }));
            input.dispatchEvent(new CustomEvent('livewire-upload-progress', { bubbles: true, detail: { progress: 100 } }));
        JS);
        $browser->pause(300)->screenshot('busy-overlay-upload-checking');

        $upload = '[data-busy-panel="upload"]';
        expect($browser->script("return document.querySelector('{$upload}').getClientRects().length > 0;")[0])->toBeTrue()
            ->and($browser->text("{$upload} [data-busy-title]"))->toBe('Checking the file…')
            ->and($browser->script("return [...document.querySelectorAll('{$upload} [data-busy-list] li')].map((li) => li.dataset.state + ':' + li.querySelector('span.truncate').textContent.trim());")[0])
            ->toBe(['done:File uploaded', 'now:Checking the file…'])
            ->and($browser->text("{$upload} [data-busy-percent]"))->toBe('100%');

        $browser->script("document.getElementById('import-file').dispatchEvent(new CustomEvent('livewire-upload-finish', { bubbles: true }));");
        $browser->pause(300);
        expect($browser->script("return document.querySelector('{$upload}').getClientRects().length;")[0])->toBe(0);
    });
});

it('closes the upload cover after a real upload, though the page swaps the file box for the file name', function () {
    // The real thing, not a made-up event: the fee payments page replaces the
    // file box with the file's name once it is up, so Livewire's
    // livewire-upload-finish fires on a box that is gone. The cover must end
    // with the _finishUpload request instead (owner, 2026-11-13: it sat on
    // "Checking the file…" for 15 minutes). Only the upload runs - nothing is
    // checked or imported.
    $csv = tempnam(sys_get_temp_dir(), 'busy').'.csv';
    file_put_contents($csv, "Admission No.,Student Name,Date,Session / Year,Fee Category,Fees Type,Amount Paid,Mode\n");

    try {
        $this->browse(function (Browser $browser) use ($csv) {
            $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web')
                ->visit(BUSY_BASE.'/fees/import')
                ->waitFor('#import-file', 10)
                ->pause(500)
                ->attach('#import-file', $csv)
                ->waitUntilMissing('#import-file', 20)
                ->pause(800);

            $upload = '[data-busy-panel="upload"]';
            expect($browser->script("return document.querySelector('{$upload}').getClientRects().length;")[0])->toBe(0);
        });
    } finally {
        @unlink($csv);
    }
});

/** Puts a queued run's message on the page's cover, the way a poll's render does (null: none). */
function setBackground(Browser $browser, ?array $message): void
{
    $value = $message === null ? '' : json_encode($message);
    $browser->script("document.querySelector('[data-busy-overlay]').setAttribute('data-background', ".json_encode($value).');');
}

it('covers the page with the queued run\'s steps from its poll, and lets go when the render says it is over', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 900)->visit(BUSY_BASE.'/_dusk/login/1/web')
            ->visit(BUSY_BASE.'/students/import')
            ->waitFor('[data-busy-overlay]', 10)
            ->pause(500);

        $panel = '[data-busy-panel="background"]';
        expect($browser->script("return document.querySelector('{$panel}').getClientRects().length;")[0])->toBe(0);

        // Saving the rows: the same card as a streamed step.
        setBackground($browser, [
            'steps' => ['Saving the file', 'Starting the import', 'Saving the rows'],
            'step' => 3, 'count' => '717 of 3,623 rows', 'note' => 'students-2026.xlsx', 'percent' => 35, 'finished' => false,
        ]);
        $browser->pause(400);

        expect($browser->text("{$panel} [data-busy-step-of]"))->toBe('STEP 3 OF 3')
            ->and($browser->text("{$panel} [data-busy-title]"))->toBe('Saving the rows')
            ->and($browser->text("{$panel} [data-busy-count]"))->toBe('717 of 3,623 rows')
            ->and($browser->text("{$panel} [data-busy-percent]"))->toBe('35%')
            ->and($browser->script("return [...document.querySelectorAll('{$panel} [data-busy-list] li')].map((li) => li.dataset.state);")[0])
            ->toBe(['done', 'done', 'now']);

        foreach ([[1280, 900, 'desktop'], [768, 1024, 'tablet'], [360, 780, 'phone']] as [$w, $h, $name]) {
            $browser->resize($w, $h)->pause(300)->screenshot("busy-overlay-background-{$name}");

            // The card adds no sideways scroll of its own.
            $withCard = $browser->script('return document.documentElement.scrollWidth;')[0];
            $browser->script("document.querySelector('{$panel}').style.visibility = 'hidden';");
            $without = $browser->script('return document.documentElement.scrollWidth;')[0];
            $browser->script("document.querySelector('{$panel}').style.visibility = '';");
            expect($withCard)->toBe($without);

            // Nothing behind it can be clicked.
            $hit = $browser->script(<<<'JS'
                const b = document.querySelector('[data-guide="template"]');
                b.scrollIntoView({ block: 'center' });
                const r = b.getBoundingClientRect();
                const at = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                return !!at.closest('[data-busy-panel]');
            JS)[0];
            expect($hit)->toBeTrue();
        }

        // ...nor pressed from the keyboard.
        $blocked = $browser->script(<<<'JS'
            const e = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
            document.body.dispatchEvent(e);
            return e.defaultPrevented;
        JS)[0];
        expect($blocked)->toBeTrue();

        // A step with nothing to count (the AI reading a form): no number, the bar sweeps.
        $browser->resize(1280, 900);
        setBackground($browser, [
            'steps' => ['Saving the pages', 'Starting to read the form', 'Reading the form'],
            'step' => 3, 'count' => null, 'note' => 'APP-2026-0042', 'percent' => null, 'finished' => false,
        ]);
        $browser->pause(400);
        expect($browser->script("return document.querySelector('{$panel} [data-busy-percent]').getClientRects().length;")[0])->toBe(0)
            ->and($browser->script("return !!document.querySelector('{$panel} [role=progressbar] .u-busy-sweep');")[0])->toBeTrue()
            ->and($browser->script("return document.querySelector('{$panel} [role=progressbar]').hasAttribute('aria-valuenow');")[0])->toBeFalse();
        $browser->screenshot('busy-overlay-background-reading');

        $browser->script("document.documentElement.dataset.mode = 'dark';");
        $browser->pause(300)->screenshot('busy-overlay-background-dark');
        $browser->script('delete document.documentElement.dataset.mode;');

        // The next render says nothing runs (the real page: nothing is
        // importing): Livewire's morph empties the attribute and the card goes.
        $browser->script("Livewire.find(document.querySelector('[data-busy-overlay]').closest('[wire\\\\:id]').getAttribute('wire:id')).\$refresh();");
        $browser->pause(1500);
        expect($browser->attribute('[data-busy-overlay]', 'data-background'))->toBe('')
            ->and($browser->script("return document.querySelector('{$panel}').getClientRects().length;")[0])->toBe(0);

        $free = $browser->script(<<<'JS'
            const e = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
            document.body.dispatchEvent(e);
            return e.defaultPrevented;
        JS)[0];
        expect($free)->toBeFalse();
    });
});
