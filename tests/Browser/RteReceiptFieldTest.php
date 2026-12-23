<?php

use Laravel\Dusk\Browser;

/*
| "RTE claim for session" on a Receipt line on the RTE fee income ledger (RTE
| claims plan §2), at the three widths of ADR-018: it shows under that line in
| single entry and in Dr/Cr lines, and the body never scrolls sideways.
| Read-only against the dev database: nothing is posted.
*/

dataset('rte-field-widths', [360, 768, 1280]);

it('shows the RTE claim session field on an RTE fee income line', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $browser->resize($width, 1100)->visit('http://localhost:8001/_dusk/login/1/web');
        $browser->visit('http://localhost:8001/accounts/voucher?type=RV')->pause(1500);
        $browser->assertDontSee('Server Error')->assertMissing('[dusk^=rte-session-]');

        // Pick RTE fee income on the first line through Livewire, by the option's text.
        $pick = <<<'JS'
            const select = document.querySelector('select[name="lines.%d.ledger_id"]');
            const option = [...select.options].find((o) => o.text.startsWith('RTE fee income'));
            const id = Livewire.find(select.closest('[wire\\:id]').getAttribute('wire:id'));
            id.set('lines.%d.ledger_id', option.value);
            id.set('lines.%d.amount', '1000');
        JS;
        $browser->script(sprintf($pick, 0, 0, 0));
        // The label is upper-cased by CSS, so look for the field itself.
        $browser->pause(2500)->assertPresent('[dusk=rte-session-0]');
        $browser->script("document.querySelector('[dusk=rte-session-0]').scrollIntoView({ block: 'center' })");
        $browser->pause(300)->screenshot("rte-session-single-$width");

        $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
        expect($overflow)->toBeLessThanOrEqual(0, "voucher entry scrolls sideways by {$overflow}px at $width");

        // Save without a session: the line says what is missing.
        $browser->script("document.querySelector('[dusk=post-voucher]').click()");
        $browser->pause(2500);
        $browser->script("document.querySelector('[dusk=rte-session-0]').scrollIntoView({ block: 'center' })");
        $browser->pause(300)->screenshot("rte-session-required-$width");
        $browser->assertSee("Choose which session's RTE claim this money is for.");

        // Dr/Cr lines: the field moves with the line.
        $browser->script("document.querySelector('[dusk=toggle-single]').click()");
        $browser->pause(2500);
        $browser->script("document.querySelector('[dusk^=rte-session-]')?.scrollIntoView({ block: 'center' })");
        $browser->pause(300)->screenshot("rte-session-drcr-$width");
        $browser->assertPresent('[dusk^=rte-session-]');
    });
})->with('rte-field-widths');
