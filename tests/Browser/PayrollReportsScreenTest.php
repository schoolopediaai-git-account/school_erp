<?php

use Laravel\Dusk\Browser;

/*
| Payroll reports and the dashboard's salary card at the three widths
| (ADR-018). Read-only - nothing is saved. PAYROLL_DUSK_BASE points it at
| another server (a throwaway database); the default is the dev server.
*/

it('draws the payroll reports and the salary card at 360, 768 and 1280 without a sideways scroll', function () {
    $base = getenv('PAYROLL_DUSK_BASE') ?: 'http://localhost:8001';

    $this->browse(function (Browser $browser) use ($base) {
        // Only localhost is licensed.
        $browser->visit("{$base}/_dusk/login/1/web");

        foreach ([360, 768, 1280] as $width) {
            foreach (['register' => 'payroll/reports', 'annual' => 'payroll/reports?tab=annual', 'bank' => 'payroll/reports?tab=bank'] as $name => $path) {
                $browser->resize($width, 2200)
                    ->visit("{$base}/{$path}")
                    ->waitForText('Payroll reports')
                    ->pause(800)
                    ->screenshot("payroll-reports-{$name}-{$width}");

                $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
                $culprits = $overflow > 0 ? $browser->script('return [...document.querySelectorAll("body *")].filter(e => e.getBoundingClientRect().right > document.documentElement.clientWidth + 1).slice(0, 8).map(e => e.tagName + "." + e.className.toString().slice(0, 80));')[0] : [];
                expect($overflow)->toBeLessThanOrEqual(0, "{$name} at {$width} scrolls sideways: ".json_encode($culprits));
            }

            $browser->visit("{$base}/dashboard")
                ->waitForText('Dashboard')
                ->pause(1000);
            $browser->script("document.querySelector('[data-section=\"dashboard.payroll\"]')?.scrollIntoView()");
            $browser->pause(300)->screenshot("payroll-dashboard-card-{$width}");
        }

        $browser->visit("{$base}/_dusk/logout/web");
    });
});
