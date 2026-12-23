<?php

use Facebook\WebDriver\Interactions\WebDriverActions;
use Facebook\WebDriver\WebDriverBy;
use Laravel\Dusk\Browser;

/*
| Drag to reorder on Communication -> Gallery (resources/js/sort-grid.js).
|
| Pointer events, not HTML drag and drop: a real mouse press, move and
| release on the tiles must move the post and save the order. Runs on the
| dev site (localhost:8001) and puts the order back afterwards.
*/

/** The post ids as the grid shows them, top first. */
function galleryGridOrder(Browser $browser): array
{
    return $browser->script(
        "return [...document.querySelectorAll('[dusk=gallery-grid] > [data-sort-id]')].map(li => li.dataset.sortId);"
    )[0];
}

/** Presses on one tile, drags it over another and lets go. */
function dragTile(Browser $browser, string $fromId, string $toId): void
{
    $driver = $browser->driver;
    $from = $driver->findElement(WebDriverBy::cssSelector("[data-sort-id=\"{$fromId}\"]"));
    $to = $driver->findElement(WebDriverBy::cssSelector("[data-sort-id=\"{$toId}\"]"));

    (new WebDriverActions($driver))
        ->clickAndHold($from)
        ->moveByOffset(12, 12)
        ->moveByOffset(12, 12)
        ->moveToElement($to)
        ->moveByOffset(4, 4)
        ->release()
        ->perform();
}

it('moves a post by dragging it with the mouse, and saves the order', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1440, 1000)
            ->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit('http://localhost:8001/communication/gallery')
            ->waitFor('[dusk=gallery-grid] [data-sort-id]')
            ->pause(500);

        $before = galleryGridOrder($browser);
        expect(count($before))->toBeGreaterThanOrEqual(3);

        try {
            // The first post goes where the third one is.
            dragTile($browser, $before[0], $before[2]);
            $browser->waitForText('Order saved.')->pause(800);

            $after = galleryGridOrder($browser);
            expect($after)->toBe([$before[1], $before[2], $before[0], ...array_slice($before, 3)]);

            // A plain click still opens the post (no drag happened).
            $browser->screenshot('gallery-after-drag');
        } finally {
            // Put the dev site's order back.
            $browser->visit('http://localhost:8001/communication/gallery')
                ->waitFor('[dusk=gallery-grid] [data-sort-id]')
                ->pause(400);
            $now = galleryGridOrder($browser);
            if ($now !== $before) {
                $browser->script(
                    'const root = document.querySelector("[dusk=gallery-grid]").closest("[wire\\\\:id]");'
                    ."Livewire.find(root.getAttribute('wire:id')).movePosts(".json_encode($before).');'
                );
                $browser->pause(1500);
            }
        }

        $browser->visit('http://localhost:8001/communication/gallery')
            ->waitFor('[dusk=gallery-grid] [data-sort-id]');
        expect(galleryGridOrder($browser))->toBe($before);
    });
});

it('still opens a post on a plain click', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1440, 1000)
            ->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit('http://localhost:8001/communication/gallery')
            ->waitFor('[dusk=gallery-grid] [data-sort-id]')
            ->pause(500);

        $first = galleryGridOrder($browser)[0];
        $browser->click("[dusk=gallery-tile-{$first}]")
            ->pause(1200)
            ->screenshot('gallery-click-opens');

        // The viewer opened over the grid.
        expect($browser->script('return document.querySelectorAll("[role=dialog]").length')[0])->toBeGreaterThan(0);
    });
});
