<?php

use Laravel\Dusk\Browser;

/*
| Settings -> Bot training in a real browser, at the three widths (ADR-018):
| every tab, including the super admin's AI learning tab, renders without the
| page scrolling sideways. Read only - nothing is saved. Signs in as user 1
| (the super admin) on localhost, the only licensed host.
*/

it('draws every Bot training tab at 360, 768 and 1280 without sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $host = 'http://localhost:8001';
        $browser->visit($host.'/_dusk/login/1');

        foreach ([360, 768, 1280] as $width) {
            $browser->resize($width, 900);

            foreach (['unanswered', 'pending', 'synonyms', 'ai'] as $tab) {
                $browser->visit($host.'/settings/bot-training?tab='.$tab)
                    ->waitForText('Bot training', 10)
                    ->pause(400)
                    ->screenshot("bot-training-{$tab}-{$width}");

                $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
                expect($overflow)->toBeLessThanOrEqual(0, "{$tab} at {$width} scrolls sideways by {$overflow}px");
            }
        }
    });
});
