<?php

use Laravel\Dusk\Browser;

/*
| The popup cards for new notifications, at the three widths and in dark mode.
| The cards are fed straight to the page's bell-popups event, so nothing is
| written to the database.
*/

function bellPopupFeed(Browser $browser, array $titles): void
{
    $items = array_map(fn (string $title, int $i) => [
        'id' => 'dusk-popup-'.$i.'-'.uniqid(),
        'title' => $title,
        'body' => 'Asha Verma (Class VI / A) asked for leave from 12/11/2026 to 14/11/2026.',
        'accent' => ['amber', 'success', 'error', 'stone'][$i % 4],
        'icon' => '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5"><rect x="2.5" y="3.5" width="15" height="14"/></svg>',
        'url' => true,
        'at' => now()->toIso8601String(),
    ], $titles, array_keys($titles));

    $browser->script('window.dispatchEvent(new CustomEvent("bell-popups", { detail: { items: '.json_encode($items).' } }));');
}

it('pops up at most three cards (two on a phone), at every width, and Cancel closes one', function () {
    $this->browse(function (Browser $browser) {
        foreach ([1280 => 3, 768 => 3, 360 => 2] as $width => $most) {
            $browser->resize($width, 900)->visit('http://localhost:8001/_dusk/login/1/web');
            $browser->visit('http://localhost:8001/dashboard')->pause(1500);
            $browser->script('try { localStorage.clear(); } catch (e) {}');

            bellPopupFeed($browser, ['Leave asked', 'Complaint assigned', 'Homework done', 'Library book overdue']);
            $browser->pause(500);

            expect($browser->script('return document.querySelectorAll("[data-bell-popup]").length;')[0])->toBe($most);
            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);

            $browser->screenshot("bell-popup-{$width}");

            // Cancel (the first button of the top card) closes just that card.
            $browser->script('document.querySelector("[data-bell-popup] button").click();');
            $browser->pause(400);
            expect($browser->script('return document.querySelectorAll("[data-bell-popup]").length;')[0])->toBe($most - 1);
        }

        $browser->resize(1280, 900)->visit('http://localhost:8001/dashboard')->pause(1500)
            ->script("document.documentElement.dataset.mode = 'dark';");
        bellPopupFeed($browser, ['Leave asked', 'Homework done']);
        $browser->pause(500)->screenshot('bell-popup-1280-dark');

        // Gone on their own after 10 seconds.
        $browser->pause(10500);
        expect($browser->script('return document.querySelectorAll("[data-bell-popup]").length;')[0])->toBe(0);
    });
});
