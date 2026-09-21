<?php

use App\Models\User;
use Laravel\Dusk\Browser;

/*
| Theme & fonts at both widths, and pages drawn in dark mode and in each theme.
| The themes and modes are set in the browser only - nothing is saved.
*/

function appearancePrincipal(Browser $browser): Browser
{
    return $browser->loginAs(User::query()->where('email', 'principal@school.test')->firstOrFail());
}

function appearanceNoSidewaysScroll(Browser $browser): void
{
    expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
        ->toBeLessThanOrEqual(0);
}

it('shows Theme & fonts at both widths', function () {
    $this->browse(function (Browser $browser) {
        appearancePrincipal($browser)->resize(1440, 1800)
            ->visit('/settings/appearance')->waitForText('Font sizes', 10)->pause(800);

        appearanceNoSidewaysScroll($browser);
        $browser->resize(1440, 3200)->pause(400)->screenshot('appearance-desktop');

        $browser->resize(390, 844)->visit('/settings/appearance')->waitForText('Font sizes', 10)->pause(600);

        appearanceNoSidewaysScroll($browser);
        $browser->resize(390, 5200)->pause(400)->screenshot('appearance-phone');
    });
});

it('shows For everyone to the admin at 1280 and 360, and not to the principal', function () {
    $this->browse(function (Browser $browser) {
        // Looked at only - the button is never pressed, so nobody's look changes.
        $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail())
            ->resize(1280, 900)->visit('/settings/appearance')->waitForText('For everyone', 10)->pause(600)
            ->assertSee('APPLY TO EVERYONE');

        appearanceNoSidewaysScroll($browser);
        $browser->script("document.querySelector('[wire\\\\:click=\"applyToEveryone\"]').scrollIntoView({block: 'center'});");
        $browser->pause(300)->screenshot('appearance-everyone-1280');

        $browser->resize(360, 800)->visit('/settings/appearance')->waitForText('For everyone', 10)->pause(600);

        appearanceNoSidewaysScroll($browser);
        $browser->script("document.querySelector('[wire\\\\:click=\"applyToEveryone\"]').scrollIntoView({block: 'center'});");
        $browser->pause(300)->screenshot('appearance-everyone-360');

        appearancePrincipal($browser)->resize(1280, 900)->visit('/settings/appearance')->waitForText('Font sizes', 10)
            ->assertDontSee('APPLY TO EVERYONE');
    });
});

it('draws pages in dark mode and in every theme', function () {
    $this->browse(function (Browser $browser) {
        appearancePrincipal($browser)->resize(1440, 1400);

        foreach ([['light', 'copper'], ['dark', 'copper'], ['light', 'forest'], ['dark', 'forest'], ['light', 'royal'], ['dark', 'royal']] as [$mode, $brand]) {
            $browser->visit('/exams')->waitForText('EXAMS THIS SESSION', 10)
                ->script("document.documentElement.dataset.mode = '{$mode}'; document.documentElement.dataset.brand = '{$brand}';");

            $browser->pause(500);

            if ($mode === 'dark') {
                // The page itself went dark, not just a panel.
                $background = $browser->script('return getComputedStyle(document.body).backgroundColor;')[0];
                expect($background)->toBe('rgb(21, 20, 18)');
            }

            $browser->screenshot("theme-exams-{$mode}-{$brand}");
        }

        $browser->visit('/dashboard')->pause(1200)
            ->script("document.documentElement.dataset.mode = 'dark'; document.documentElement.dataset.brand = 'copper';");
        $browser->pause(500)->screenshot('theme-dashboard-dark-copper');

        $browser->script("document.documentElement.dataset.mode = 'light'; document.documentElement.dataset.brand = 'copper';");
        $browser->pause(500)->screenshot('theme-dashboard-light-copper');
    });
});
