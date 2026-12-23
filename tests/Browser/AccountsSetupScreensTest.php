<?php

use Facebook\WebDriver\WebDriverBy;
use Laravel\Dusk\Browser;

/*
| Accounts setup screens (M10-05, M10-13, M10-15, M10-16) at the three
| widths of ADR-018: the body never scrolls sideways.
*/

dataset('widths', [360, 768, 1280]);

it('renders ledgers, opening balances and settings without sideways scroll', function (int $width) {
    $this->browse(function (Browser $browser) use ($width) {
        $browser->visit('http://localhost:8001/_dusk/login/1/web')->resizeViewport($width, 900);

        foreach (['accounts/ledgers' => 'ledgers', 'accounts/opening-balances' => 'opening-balances', 'accounts/settings' => 'account-settings'] as $path => $shot) {
            $browser->visit('http://localhost:8001/'.$path)->pause(900);
            $overflow = $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];
            expect($overflow)->toBeLessThanOrEqual(0);
            $browser->screenshot("accounts-$shot-$width");
        }

        // The statement drawer and the ledger form.
        $click = fn (string $css) => $browser->driver->findElement(WebDriverBy::cssSelector($css))->click();

        $browser->visit('http://localhost:8001/accounts/ledgers')->waitForText('Ledgers', 20)->pause(500);
        $click('td[data-cell=identity] button');
        $browser->waitFor('[role=dialog]', 20)->pause(800)->screenshot("accounts-ledger-statement-$width");

        $browser->visit('http://localhost:8001/accounts/ledgers')->waitForText('Ledgers', 20)->pause(500);
        $click('header button.u-btn-brand');
        $browser->waitFor('[role=dialog]', 20)->pause(800)->screenshot("accounts-ledger-form-$width");
    });
})->with('widths');
