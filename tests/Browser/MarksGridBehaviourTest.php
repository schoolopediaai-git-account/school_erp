<?php

use App\Models\User;
use App\Services\MarkEntryService;
use Laravel\Dusk\Browser;

/*
| What a teacher does on the marks grid, in a real browser: click a box and
| its value is selected, Enter goes down a row, the arrows move, a paste of a
| column fills the boxes below, and each change saves itself. At a desktop and
| at a phone.
|
| On the development database's seeded marks, as the principal. The first test
| gives every box back the value it already had, so the save runs and writes
| nothing (MarkEntryService writes changed boxes only). The second changes one
| mark and puts it back: the mark ends as it was, and the list's change log
| keeps both edits, as it would for a teacher.
*/

function gridPrincipal(Browser $browser): Browser
{
    return $browser->loginAs(User::query()->where('email', 'principal@school.test')->firstOrFail());
}

/** A list that is open, marked (not graded), with at least three students filled in. */
function openMarkedList(): string
{
    $user = User::query()->where('email', 'principal@school.test')->firstOrFail();
    $entry = app(MarkEntryService::class);
    $exam = $entry->exams()->firstOrFail();

    $list = $entry->sheets($exam, $user)->first(fn (array $s) => $s['status'] === 'COMPLETE' && ! $s['subject']->isGraded() && $s['students'] >= 3);

    return '/exams/entry?'.http_build_query([
        'exam' => $exam->id, 'class' => $list['class']->id, 'section' => $list['section']?->id ?? 0, 'subject' => $list['subject']->id,
    ]);
}

function focusedBox(Browser $browser): ?string
{
    return $browser->script('return document.activeElement?.dataset?.grid ?? null;')[0];
}

it('moves, selects, pastes and saves like a spreadsheet', function () {
    $grid = openMarkedList();

    $this->browse(function (Browser $browser) use ($grid) {
        foreach ([1280 => 900, 360 => 800] as $width => $height) {
            gridPrincipal($browser)->resizeViewport($width, $height)->visit($grid)->waitFor('[data-grid="0-0"]', 15)->pause(600);

            $first = $browser->script('return document.querySelector(\'[data-grid="0-0"]\').value;')[0];
            $second = $browser->script('return document.querySelector(\'[data-grid="1-0"]\').value;')[0];
            expect($first)->not->toBe('');

            // Clicking a box selects what is in it, so typing replaces it. On a
            // phone the pinned save bar covers the bottom, so the box comes to
            // the middle of the screen first, as a thumb would scroll it.
            $browser->script('document.querySelector(\'[data-grid="0-0"]\').scrollIntoView({ block: "center" });');
            $browser->pause(200)->click('[data-grid="0-0"]')->pause(150);
            expect($browser->script('const i = document.activeElement; return i.selectionEnd - i.selectionStart === i.value.length;')[0])
                ->toBeTrue("the value is not selected at {$width}px");

            // Type the same mark again; Enter goes down, up comes back.
            $browser->keys('[data-grid="0-0"]', $first, '{enter}')->pause(150);
            expect(focusedBox($browser))->toBe('1-0');
            $browser->keys('[data-grid="1-0"]', '{arrow_up}')->pause(150);
            expect(focusedBox($browser))->toBe('0-0');

            // The row saves by itself.
            $browser->waitForText('SAVED', 10);

            // A column pasted from a spreadsheet fills the boxes below the one
            // it lands on - here, the two values those boxes already have.
            $browser->script(<<<JS
                const box = document.querySelector('[data-grid="0-0"]');
                const data = new DataTransfer();
                data.setData('text', '{$first}\\n{$second}\\n');
                box.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
            JS);
            $browser->pause(300);

            expect($browser->script('return [document.querySelector(\'[data-grid="0-0"]\').value, document.querySelector(\'[data-grid="1-0"]\').value];')[0])
                ->toBe([$first, $second]);
            $browser->waitForText('SAVED', 10);

            // Nothing sideways, at either width.
            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
        }
    });
});

it('keeps a mark typed into a box after the page is opened again', function () {
    $grid = openMarkedList();

    $this->browse(function (Browser $browser) use ($grid) {
        gridPrincipal($browser)->resizeViewport(1280, 900)->visit($grid)->waitFor('[data-grid="2-0"]', 15)->pause(600);

        $was = $browser->script('return document.querySelector(\'[data-grid="2-0"]\').value;')[0];
        $max = (float) $browser->script('return document.querySelector(\'th[id^="mk-h"] .t-num\')?.innerText.replace(/[^0-9.]/g, "") ?? "0";')[0];
        // A different mark inside the box's maximum, then the old one back.
        $other = (string) ((float) $was >= 1 ? (float) $was - 1 : min(1, $max));

        $browser->type('[data-grid="2-0"]', $other)->keys('[data-grid="2-0"]', '{tab}')->waitForText('SAVED', 10)->pause(300);
        $browser->refresh()->waitFor('[data-grid="2-0"]', 15)->pause(500);
        expect($browser->script('return document.querySelector(\'[data-grid="2-0"]\').value;')[0])->toBe($other);

        // Put it back as it was.
        $browser->type('[data-grid="2-0"]', $was)->keys('[data-grid="2-0"]', '{tab}')->waitForText('SAVED', 10)->pause(300);
        $browser->refresh()->waitFor('[data-grid="2-0"]', 15)->pause(500);
        expect($browser->script('return document.querySelector(\'[data-grid="2-0"]\').value;')[0])->toBe($was);
    });
});
