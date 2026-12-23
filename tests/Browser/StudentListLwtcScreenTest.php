<?php

use Laravel\Dusk\Browser;

/*
| Students -> Mark as LWTC at the three acceptance widths: the ticked bar and
| the box that asks before anything changes. Nothing is marked here - the
| box is shut with Cancel - so the dev register is left as it was.
*/

it('shows the Mark as LWTC box at each width without sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web')
            ->visit('http://localhost:8001/students')
            // The walk-through has been seen, so it does not cover the rows.
            ->script("localStorage.setItem('guide:students-list', '1');");

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resize($width, 1400)
                ->visit('http://localhost:8001/students')
                ->waitFor('table')
                ->pause(400);

            // At 768 the page header's buttons already run past the edge
            // before anything is ticked (x-page-header, not this feature):
            // the ticked bar and the box must add nothing to it.
            $before = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

            // Tick the first two rows.
            $browser->script("document.querySelectorAll('tbody input[type=checkbox]').forEach((b, i) => { if (i < 2) b.click(); });");
            $browser->waitForText('MARK TICKED AS LWTC', 15)
                ->pause(800)
                ->screenshot("students-lwtc-ticked-{$band}");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(max(1, $before), "students @ {$width}: body scrolls sideways by {$overflow}px");

            $browser->script("document.querySelector('[dusk=lwtc-ticked]').click();");
            $browser
                ->waitForText('Mark 2 students as LWTC?', 15)
                ->pause(300)
                ->screenshot("students-lwtc-box-{$band}");

            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(max(1, $before), "lwtc box @ {$width}: body scrolls sideways by {$overflow}px");
            if ($width !== 768) {
                expect($before)->toBeLessThanOrEqual(1, "students @ {$width}: body scrolls sideways by {$before}px");
            }

            $browser->script("document.querySelector('[dusk=lwtc-cancel]').click();");
            $browser->waitUntilMissingText('Mark 2 students as LWTC?', 15);
        }
    });
});
