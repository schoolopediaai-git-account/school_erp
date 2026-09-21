<?php

use App\Models\User;
use Laravel\Dusk\Browser;

/*
| The report card designer (M12-06) in a real browser, as the principal: at
| 360, 768 and 1280 nothing scrolls sideways and the preview draws a card; a
| block dragged to the top moves there, the arrows move it back, and the
| preview follows. Every change is undone at the end, so the development
| database's designs are as they were.
*/

function designerPrincipal(Browser $browser): Browser
{
    return $browser->loginAs(User::query()->where('email', 'principal@school.test')->firstOrFail());
}

/** The block labels in the order the designer lists them. */
function blockOrder(Browser $browser): array
{
    return $browser->script("return [...document.querySelectorAll('ol > li[draggable] button[aria-expanded] > span:first-child')].map(s => s.innerText.trim());")[0];
}

it('fits every width, and draws the card in the preview', function () {
    $this->browse(function (Browser $browser) {
        designerPrincipal($browser);

        foreach ([360 => 800, 768 => 1024, 1280 => 900] as $width => $height) {
            $browser->resizeViewport($width, $height)->visit('/exams/report-card-designs')->waitForText('Blocks', 15)->pause(1200);

            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
                ->toBeLessThanOrEqual(0, "the designer scrolls sideways at {$width}px");

            // The preview frame has a card in it.
            expect($browser->script("const d = document.querySelector('iframe')?.contentDocument; return d ? d.querySelectorAll('.card').length : 0;")[0])
                ->toBeGreaterThan(0);

            $browser->resizeViewport($width, 2200)->pause(400)->screenshot("report-card-designer-{$width}");
        }
    });
});

it('moves a block by dragging it and by its arrows, then undoes it', function () {
    $this->browse(function (Browser $browser) {
        designerPrincipal($browser)->resizeViewport(1280, 900)->visit('/exams/report-card-designs')->waitForText('Blocks', 15)->pause(800);

        $before = blockOrder($browser);
        $summary = array_search('Result summary', $before, true);
        expect($summary)->toBeGreaterThan(0);

        // Drag "Result summary" onto the first block.
        $browser->script(<<<JS
            const items = document.querySelectorAll('ol > li[draggable]');
            const from = items[{$summary}], to = items[0];
            const data = new DataTransfer();
            from.dispatchEvent(new DragEvent('dragstart', { dataTransfer: data, bubbles: true }));
            to.dispatchEvent(new DragEvent('dragover', { dataTransfer: data, bubbles: true, cancelable: true }));
            to.dispatchEvent(new DragEvent('drop', { dataTransfer: data, bubbles: true, cancelable: true }));
            from.dispatchEvent(new DragEvent('dragend', { dataTransfer: data, bubbles: true }));
        JS);
        $browser->waitForText('Not saved yet', 10)->pause(500);

        expect(blockOrder($browser)[0])->toBe('Result summary');

        // Down one with its arrow.
        $browser->script("document.querySelector('button[aria-label=\"Move Result summary down\"]').scrollIntoView({ block: 'center' });");
        $browser->pause(200)->click('button[aria-label="Move Result summary down"]');
        // Wait for the round trip rather than guess how long it takes.
        $browser->waitUntil("document.querySelectorAll('ol > li[draggable] button[aria-expanded] > span:first-child')[1]?.innerText.trim() === 'Result summary'", 10);
        expect(blockOrder($browser)[1])->toBe('Result summary');

        // Undo: back to what is saved.
        $browser->script("[...document.querySelectorAll('button')].find(b => b.innerText.trim() === 'UNDO CHANGES')?.scrollIntoView({ block: 'center' });");
        $browser->pause(200)->press('UNDO CHANGES')->waitUntilMissingText('Not saved yet', 10)->pause(500);
        expect(blockOrder($browser))->toBe($before);
    });
});
