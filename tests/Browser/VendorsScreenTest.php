<?php

use Laravel\Dusk\Browser;

/*
| Vendors (M10-20) at the three widths of ADR-018: the body never scrolls
| sideways. At 1280 a vendor is added through the drawer and removed again
| (a vendor ledger only - no voucher is posted on the dev database).
*/

dataset('vendor-widths', [360, 768, 1280]);

it('renders the vendors list and its drawers', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web');

        $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

        $browser->visit('http://localhost:8001/accounts/vendors')->pause(1200);
        expect($overflow())->toBeLessThanOrEqual(0);
        $browser->screenshot("vendors-list-$width");

        $browser->visit('http://localhost:8001/accounts/vendors?panel=bill')->pause(1500);
        $browser->screenshot("vendors-bill-$width");

        $browser->visit('http://localhost:8001/accounts/vendors?panel=pay')->pause(1500);
        $browser->screenshot("vendors-pay-$width");

        if ($width === 1280) {
            $name = 'Dusk Vendor '.now()->format('His');
            $browser->visit('http://localhost:8001/accounts/vendors?panel=form')->pause(1500)
                ->type('#vendorForm\.name', $name)
                ->type('#vendorForm\.tds_rate', '2')
                ->screenshot('vendors-form-1280')
                ->click('@save-vendor')->pause(2000)
                ->assertSee($name)
                ->screenshot('vendors-detail-1280')
                ->press('Statement')->pause(1200)
                ->screenshot('vendors-statement-1280')
                ->click('@remove-vendor')->pause(800)
                ->screenshot('vendors-remove-1280')
                ->press('Remove vendor')->pause(1500)
                ->assertDontSee($name);
        }
    });
})->with('vendor-widths');
