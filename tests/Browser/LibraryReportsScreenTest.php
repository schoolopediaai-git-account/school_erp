<?php

use Laravel\Dusk\Browser;

/*
| Library → Reports (L-17) at a laptop, a tablet and a phone, every report.
| Read-only: it opens the reports on the demonstration library (LibrarySeeder).
*/

it('lays every library report out at every width without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        $browser->resize(1280, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        $reports = [
            'books' => 'books',
            'register' => 'register&from=2026-08-01&to=2026-10-31',
            'borrower' => 'borrower',
            'book' => 'book',
            'lost' => 'lost',
        ];

        foreach ([[1280, 2400, 'laptop'], [768, 2600, 'tablet'], [360, 3600, 'phone']] as [$width, $height, $shot]) {
            foreach ($reports as $name => $query) {
                $browser->resize($width, $height)
                    ->visit('http://localhost:8001/library/reports?report='.$query)
                    ->waitForText('Library reports', 10)->pause(900);

                $browser->screenshot("library-reports-{$name}-{$shot}");

                $overflow = $browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0];
                expect($overflow)->toBeLessThanOrEqual(0);
            }
        }
    });
});
