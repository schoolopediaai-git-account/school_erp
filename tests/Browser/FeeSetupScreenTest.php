<?php

use Laravel\Dusk\Browser;

/*
| The fee setup wizard on a real browser (M08-22, ADR-018).
|
| The feature tests prove it publishes the right numbers. This proves a school
| can actually use it: five steps, at 360 / 768 / 1280, with the amount grid -
| a genuine matrix - scrolling inside itself rather than pushing the page.
*/

// asAdmin() and assertNoSidewaysScroll() are declared by SettingsScreensTest
// and ResponsiveSmokeTest. Guarded so this file also runs on its own.
if (! function_exists('asAdmin')) {
    function asAdmin(Browser $browser): Browser
    {
        $browser->visit('/dashboard');

        if (! str_contains($browser->driver->getCurrentURL(), '/login')) {
            return $browser;
        }

        return $browser->waitForText('Sign in')
            ->type('email', 'admin@school.test')
            ->type('password', 'password')
            ->click('form button[type="submit"]')
            ->waitForLocation('/dashboard');
    }
}

if (! function_exists('assertNoSidewaysScroll')) {
    function assertNoSidewaysScroll(Browser $browser, string $where): void
    {
        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1, "{$where}: body scrolls sideways by {$overflow}px");
    }
}

/**
 * Put the walk-through away for this browser.
 *
 * It shows itself once per step per browser, and it is deliberately in the way
 * - a balloon that can be clicked through would be a balloon nobody reads. The
 * walk below is about the wizard, so it is dismissed; the test after this one
 * is about the walk-through itself.
 */
function hideGuide(Browser $browser): Browser
{
    $browser->script(
        "for (let s = 1; s <= 5; s++) { try { localStorage.setItem('guide:fee-setup-' + s, '1'); } catch (e) {} }"
    );

    return $browser;
}

it('walks the fee setup wizard at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            asAdmin($browser->resize($width, 1000))
                ->visit('/fees/setup')
                ->waitForText('Fee setup');

            hideGuide($browser);

            $browser->visit('/fees/setup')
                ->waitForText('Fee setup')
                ->pause(400)
                ->assertSee('What does the school charge for?')
                ->screenshot("fee-setup-1-heads-{$band}");

            assertNoSidewaysScroll($browser, "fee setup step 1 at {$width}");

            // Step 2: the dates. The stepper is how you move on a phone too.
            $browser->click('@continue')
                ->waitForText('How is the year split?')
                ->pause(300)
                ->screenshot("fee-setup-2-instalments-{$band}");

            assertNoSidewaysScroll($browser, "fee setup step 2 at {$width}");

            $browser->click('@continue')
                ->waitForText('Who pays what?')
                ->pause(300)
                ->screenshot("fee-setup-3-groups-{$band}");

            assertNoSidewaysScroll($browser, "fee setup step 3 at {$width}");

            $browser->click('@continue')
                ->waitForText('How much does each group pay?')
                ->pause(300)
                ->screenshot("fee-setup-4-amounts-{$band}");

            // The grid is wide on purpose. It must scroll inside its own box.
            assertNoSidewaysScroll($browser, "fee setup step 4 at {$width}");

            $browser->click('@continue')
                ->waitForText('What this will do')
                ->pause(300)
                ->screenshot("fee-setup-5-review-{$band}");

            assertNoSidewaysScroll($browser, "fee setup step 5 at {$width}");

            // The last step offers Publish, not Continue - and it is reachable.
            $browser->assertPresent('@publish');
        }
    });
});

it('walks somebody through the screen, and stays gone once it is dismissed', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'desktop' => 1280] as $band => $width) {
            asAdmin($browser->resize($width, 1000))
                ->visit('/fees/setup')
                ->waitForText('Fee setup');

            // A browser that has never seen this screen gets the walk-through
            // on its own, without being asked.
            $browser->script("for (let s = 1; s <= 5; s++) { try { localStorage.removeItem('guide:fee-setup-' + s); } catch (e) {} }");

            $browser->visit('/fees/setup')
                ->waitForText('Fee setup')
                ->waitFor('@guide')
                ->assertSeeIn('@guide', 'STEP 1')
                ->screenshot("fee-setup-guide-1-{$band}");

            assertNoSidewaysScroll($browser, "fee setup guide at {$width}");

            // Next walks on; the last one says what the next step is for.
            $browser->click('@guide-next')
                ->pause(250)
                ->assertSeeIn('@guide', 'WHO PAYS IT')
                ->click('@guide-next')
                ->pause(250)
                ->click('@guide-next')
                ->pause(250)
                ->assertSeeIn('@guide', 'NEXT: WHEN IT FALLS DUE')
                ->screenshot("fee-setup-guide-last-{$band}")
                ->click('@guide-next')
                ->pause(250)
                ->assertMissing('@guide');

            // Dismissed for good on this browser - but never further than the
            // button in the header.
            $browser->visit('/fees/setup')
                ->waitForText('Fee setup')
                ->pause(900)
                ->assertMissing('@guide')
                ->click('@show-me-how')
                ->waitFor('@guide')
                ->assertSeeIn('@guide', 'STEP 1')
                ->click('@guide-close')
                ->pause(250)
                ->assertMissing('@guide');
        }
    });
});
