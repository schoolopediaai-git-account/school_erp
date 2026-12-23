<?php

use Laravel\Dusk\Browser;

/*
| Fee collection summary and Fee collection head-wise at a laptop, a tablet
| and a phone: every figure card carries its note, and the body never scrolls
| sideways. Read-only: it only opens the two reports.
*/

it('lays both fee reports out with a note on every figure card at every width', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        $pages = [
            'summary' => ['http://localhost:8001/reports/fees/summary', 'Fee collection summary'],
            'head-wise' => ['http://localhost:8001/reports/fees/head-wise', 'Fee collection head-wise'],
        ];

        foreach ($pages as $name => [$url, $title]) {
            foreach ([[1280, 2400, 'laptop'], [768, 2800, 'tablet'], [360, 5200, 'phone']] as [$width, $height, $shot]) {
                $browser->resize($width, $height)->visit($url)->waitForText($title, 20)->pause(1500);
                $browser->screenshot("fee-standing-{$name}-{$shot}");

                expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
            }

            $browser->assertSee('Fees + late fee − concession − waive off.')
                ->assertSee('Payable − fees and late fee received in these dates.');
        }

        // Head-wise's Graph tab figures carry notes too.
        $browser->resize(1280, 2400)->visit('http://localhost:8001/reports/fees/head-wise?tab=graph')
            ->waitForText('Fee collection head-wise', 20)->pause(2000)
            ->screenshot('fee-standing-head-wise-graph-laptop')
            ->assertSee('(Fees + late fee received in these dates) ÷ Payable × 100.');
    });
});
