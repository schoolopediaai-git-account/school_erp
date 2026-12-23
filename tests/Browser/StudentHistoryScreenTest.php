<?php

use Laravel\Dusk\Browser;

/*
| Students -> Student history at the three widths (ADR-018): the search, and
| one student's years.
*/

it('shows the search and a student history at 360, 768 and 1280', function () {
    $this->browse(function (Browser $browser) {
        foreach ([360, 768, 1280] as $width) {
            $browser->loginAs(1)->resizeViewport($width, 1000)
                ->visit('/students/history')
                ->waitForText('Student history')
                ->type('@history-search', 'ra')
                ->waitFor('@history-matches', 10)
                ->screenshot("student-history-search-{$width}");

            $student = (int) env('HISTORY_STUDENT', 1960);

            $browser->visit('/students/history?student='.$student)
                ->waitFor('@history-summary', 10)
                ->pause(600)
                ->screenshot("student-history-{$width}");

            foreach ([1, 2, 3, 4] as $page) {
                $browser->script("window.scrollTo(0, window.innerHeight * 0.9 * {$page});");
                $browser->pause(500)->screenshot("student-history-{$width}-p{$page}");
            }

            $overflow = $browser->script('return document.documentElement.scrollWidth > window.innerWidth;')[0];
            expect($overflow)->toBeFalse();
        }

        $browser->resizeViewport(1280, 1000)->visit('/students/history/'.((int) env('HISTORY_STUDENT', 1960)).'/print')->pause(1500)->screenshot('student-history-print');
    });
});
