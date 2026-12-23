<?php

use Laravel\Dusk\Browser;

/*
| Every side drawer (<x-drawer>) covers the page beside the sidebar on a
| laptop, the sidebar left in sight, and the whole screen on a phone (owner,
| 2026-10-03). Read-only: it only opens a student's fees.
*/

it('opens a drawer up to the sidebar on a laptop, and full screen on a phone', function () {
    $this->browse(function (Browser $browser) {
        $rect = fn () => $browser->script(<<<'JS'
            const d = document.querySelector('[role="dialog"][aria-modal="true"] aside');
            const s = document.querySelector('body aside.fixed');
            const r = d.getBoundingClientRect();
            return [Math.round(r.left), Math.round(r.right), window.innerWidth, s ? Math.round(s.getBoundingClientRect().right) : null];
        JS)[0];

        $browser->resize(1440, 900)->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit('http://localhost:8001/fees/collect?student=22&view=details')
            ->waitFor('[role="dialog"] aside', 10)->pause(900);

        [$left, $right, $width, $sidebarRight] = $rect();
        $browser->screenshot('drawer-laptop');

        expect($right)->toBe($width)
            ->and($left)->toBe($sidebarRight)
            ->and($left)->toBeGreaterThan(100);

        $browser->resize(390, 844)->visit('http://localhost:8001/fees/collect?student=22&view=details')
            ->waitFor('[role="dialog"] aside', 10)->pause(900);

        [$left, $right, $width] = $rect();
        $browser->screenshot('drawer-phone');

        expect($left)->toBe(0)->and($right)->toBe($width);
    });
});
