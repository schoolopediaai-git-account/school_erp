<?php

use Laravel\Dusk\Browser;

/*
| The Apply for leave panel with its optional document box, at the three
| widths of ADR-018. Nothing is saved: the panel is opened, looked at and
| left - no file is picked and Send is never pressed.
*/

dataset('leave-attachment-widths', [360, 768, 1280]);

it('shows the document box on Apply for leave without a sideways scroll', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');
        $browser->visit('http://localhost:8001/staff/leave')->pause(1500);
        $browser->assertDontSee('Server Error');

        $browser->script("[...document.querySelectorAll('button')].find(b => b.innerText.includes('APPLY FOR LEAVE'))?.click();");
        $browser->waitForText('SEND FOR APPROVAL', 10)->pause(600);

        $browser->assertPresent('[dusk="leave-attachment"]');
        $browser->script("document.querySelector('[dusk=\"leave-attachment\"]').scrollIntoView({block: 'center'});");
        $browser->pause(400)->screenshot("leave-attachment-apply-$width");

        expect($browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0])
            ->toBeLessThanOrEqual(0, "apply panel scrolls sideways at $width");
    });
})->with('leave-attachment-widths');
