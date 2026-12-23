<?php

use Laravel\Dusk\Browser;

/*
| Voucher entry (M10-66) at the three widths of ADR-018: it opens without a
| server error, the body never scrolls sideways, and the type keys switch
| the tabs. Read-only against the dev database: nothing is posted.
*/

dataset('voucher-widths', [360, 768, 1280]);

it('opens voucher entry at every width and the keys switch the type', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $browser->resize($width, 1100)->visit('http://localhost:8001/_dusk/login/1/web');
        $browser->visit('http://localhost:8001/accounts/voucher')->pause(1200);

        $browser->assertDontSee('Server Error')->assertSee('Voucher entry');
        $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
        $browser->screenshot("voucher-entry-payment-$width");
        expect($overflow)->toBeLessThanOrEqual(0, "voucher entry scrolls sideways by {$overflow}px at $width");

        // The lower half: pending bills, the accounting entry, the buttons.
        $browser->script("document.querySelector('[dusk=post-voucher]').scrollIntoView({ block: 'center' })");
        $browser->pause(300)->screenshot("voucher-entry-bottom-$width");

        // F7: Journal, in Dr/Cr lines.
        $browser->script("document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'F7', bubbles: true, cancelable: true }))");
        $browser->pause(5000);
        expect($browser->script("return document.querySelector('[role=tab][aria-selected=true]')?.innerText ?? ''")[0])->toContain('Journal');
        $browser->screenshot("voucher-entry-journal-$width");

        // Ctrl+F9: Debit Note.
        $browser->script("document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'F9', ctrlKey: true, bubbles: true, cancelable: true }))");
        $browser->pause(5000);
        expect($browser->script("return document.querySelector('[role=tab][aria-selected=true]')?.innerText ?? ''")[0])->toContain('Debit Note');
        $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
        expect($overflow)->toBeLessThanOrEqual(0);
    });
})->with('voucher-widths');
