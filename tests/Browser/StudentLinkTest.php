<?php

use Laravel\Dusk\Browser;

/*
| A student's name in a side panel opens their record in a new tab
| (owner, 2026-10-06). Read-only: it only opens a student's fees.
*/

it('makes the student name in the Collect fees panel a new-tab link to their record', function () {
    $this->browse(function (Browser $browser) {
        $url = 'http://localhost:8001/fees/collect?class=4&student=14';

        $browser->resize(1280, 900)->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit($url)
            ->waitFor('[role="dialog"] aside h2 a[dusk="student-link"]', 10)->pause(900);

        $link = '[role="dialog"] aside h2 a[dusk="student-link"]';

        expect($browser->attribute($link, 'target'))->toBe('_blank')
            ->and($browser->attribute($link, 'rel'))->toBe('noopener')
            ->and($browser->attribute($link, 'href'))->toEndWith('/students?student=14')
            ->and($browser->attribute($link, 'wire:navigate'))->toBeNull();

        // The photograph beside it goes to the same record.
        $photo = $browser->script("return document.querySelectorAll('[role=\"dialog\"] aside a[dusk=\"student-link\"][href\$=\"/students?student=14\"]').length;")[0];
        expect($photo)->toBe(2);

        $browser->mouseover($link)->pause(300)->screenshot('student-link-1280');

        $browser->resize(360, 800)->visit($url)
            ->waitFor($link, 10)->pause(900)
            ->screenshot('student-link-360');

        // Still on one line's worth of room, and the body does not scroll sideways.
        $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
        expect($overflow)->toBeLessThanOrEqual(0);
    });
});
