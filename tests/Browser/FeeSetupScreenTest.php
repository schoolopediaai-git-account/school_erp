<?php

use App\Models\FeeGroup;
use App\Models\FeeHead;
use Laravel\Dusk\Browser;

/*
| Fee setup on a real browser (M08-22, ADR-018), laid out like the school's
| paper fee chart (owner, 2026-10-13).
|
| The feature tests prove what each drawer saves. This proves a school can
| actually use the page: the chart (or its empty state), the + Fee head and
| Settings drawers, and the groups given by ticks on Assign to students - at
| 360 / 768 / 1280, with nothing pushing the page sideways. It runs on the
| dev database, so it reads what is there and leaves it as it found it: the
| one group it makes is deleted again.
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
 * It shows itself once per browser, and it is deliberately in the way - a
 * balloon that can be clicked through would be a balloon nobody reads. The
 * walk below is about the page, so it is dismissed; the test after this one
 * is about the walk-through itself.
 */
function hideGuide(Browser $browser): Browser
{
    $browser->script("try { localStorage.setItem('guide:fee-setup-chart', '1'); } catch (e) {}");

    return $browser;
}

it('opens the class fee chart and its drawers at every width', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->visit('http://localhost:8001/_dusk/login/1/web')
                ->resize($width, 1000)
                ->visit('http://localhost:8001/fees/setup')
                ->waitForText('Fee setup');

            hideGuide($browser);

            // An old wizard link lands on the chart.
            $browser->visit('http://localhost:8001/fees/setup?tab=lists&step=2')
                ->waitFor('@tab-chart')
                ->pause(400)
                ->assertAttribute('@tab-chart', 'aria-selected', 'true')
                ->assertPresent('@open-settings')
                ->assertDontSee('How is the year split?')
                ->screenshot("fee-setup-chart-{$band}");

            assertNoSidewaysScroll($browser, "fee setup chart at {$width}");

            // The chart, when there is one, scrolls inside its own box.
            $inner = $browser->script("const t = document.querySelector('.fc-scroll'); return t ? t.getBoundingClientRect().right - document.documentElement.clientWidth : 0;")[0];
            expect($inner)->toBeLessThanOrEqual(1, "the chart box runs off the page by {$inner}px at {$width}");

            // + Fee head opens its drawer; Cancel closes it, nothing saved.
            $browser->script('window.scrollTo(0, 0)');
            $browser->pause(200)
                ->click('@add-fee-head')
                ->waitFor('@head-name', 15)
                ->assertSee('What does the school charge for?')
                ->pause(300)
                ->screenshot("fee-setup-head-drawer-{$band}");
            assertNoSidewaysScroll($browser, "fee head drawer at {$width}");
            $browser->click('@head-cancel')->waitUntilMissing('[role="dialog"]', 15);

            // Settings: mid-year admissions (the late fee has its own tab).
            $browser->script('window.scrollTo(0, 0)');
            $browser->pause(200)
                ->click('@open-settings')
                ->waitFor('@settings-title', 15)
                ->assertDontSee('How much is the late fee?')
                ->assertSee('Mid-year admissions')
                ->pause(300)
                ->screenshot("fee-setup-settings-{$band}");
            assertNoSidewaysScroll($browser, "fee settings drawer at {$width}");
            $browser->click('@settings-close')->waitUntilMissing('[role="dialog"]', 15);
        }
    });
});

it('makes, prices and deletes a group given by ticks, leaving the school as it was', function () {
    $this->markTestSkipped('Assign to students is hidden from Fee setup by the owner (2026-10-14); ?tab=students opens the chart.');

    // scope-exempt: the browser test has no school context of its own.
    $head = FeeHead::withoutGlobalScopes()->where('is_active', true)->where('code', '!=', 'LIBRARY_FINE')->orderBy('sort_order')->first();

    if ($head === null) {
        $this->markTestSkipped('The dev database has no fee head to put in a group.');
    }

    $this->browse(function (Browser $browser) use ($head) {
        foreach (['mobile' => 360, 'desktop' => 1280] as $band => $width) {
            $name = 'DUSK GROUP '.strtoupper($band);

            // A run that failed half way leaves its group behind; never given
            // to anybody, it can simply go.
            // scope-exempt: the browser test has no school context of its own.
            FeeGroup::withoutGlobalScopes()->where('name', $name)->whereDoesntHave('assignments')->delete();

            $browser->visit('http://localhost:8001/_dusk/login/1/web')
                ->resize($width, 1000)
                ->visit('http://localhost:8001/fees/setup?tab=students')
                ->waitFor('@tick-groups', 15);

            $browser->script("document.querySelector('[dusk=\"new-group-name\"]')?.scrollIntoView({block: 'center'})");
            $browser->type('@new-group-name', $name)
                ->click('@add-group')
                ->waitForText('No heads in this group yet', 15);

            // scope-exempt: as above.
            $group = FeeGroup::withoutGlobalScopes()->where('name', $name)->where('is_active', true)->firstOrFail();
            $box = "group-amount-{$group->id}-{$head->id}";

            $browser->script("document.querySelector('[dusk=\"group-{$group->id}\"]')?.scrollIntoView({block: 'start'})");
            $browser->select("@add-group-head-{$group->id}", (string) $head->id)
                ->type("@add-group-amount-{$group->id}", '30000')
                ->click("@add-group-head-save-{$group->id}")
                ->waitFor("@{$box}", 15)
                ->assertInputValue("@{$box}", '30,000');

            $browser->script("document.querySelector('[dusk=\"group-{$group->id}\"]')?.scrollIntoView({block: 'start'})");
            $browser->pause(200)->screenshot("fee-setup-tick-group-{$band}");
            assertNoSidewaysScroll($browser, "groups given by ticks at {$width}");

            // A bad amount is named under its box, and nothing is saved.
            $browser->type("@{$box}", 'abc')
                ->keys("@{$box}", '{enter}')
                ->waitForText('in rupees.', 15);

            // Delete asks first, then the group is gone.
            $browser->click("@delete-group-{$group->id}")
                ->waitFor('[role="alertdialog"]', 15)
                ->assertSee('has not been given to anybody');
            $browser->script("document.querySelector('[role=\"alertdialog\"] div:last-child button:last-child').click()");
            $browser->waitUntilMissing("@group-{$group->id}", 15);

            // scope-exempt: as above.
            expect(FeeGroup::withoutGlobalScopes()->whereKey($group->id)->exists())->toBeFalse();
        }
    });
});

it('walks somebody through the chart, and stays gone once it is dismissed', function () {
    $this->browse(function (Browser $browser) {
        foreach (['mobile' => 360, 'desktop' => 1280] as $band => $width) {
            $browser->visit('http://localhost:8001/_dusk/login/1/web')
                ->resize($width, 1000)
                ->visit('http://localhost:8001/fees/setup')
                ->waitForText('Fee setup');

            // A browser that has never seen this screen gets the walk-through
            // on its own, without being asked.
            $browser->script("try { localStorage.removeItem('guide:fee-setup-chart'); } catch (e) {}");

            $browser->visit('http://localhost:8001/fees/setup')
                ->waitForText('Fee setup')
                ->waitFor('@guide', 15)
                ->screenshot("fee-setup-guide-1-{$band}");

            assertNoSidewaysScroll($browser, "fee setup guide at {$width}");

            // Next walks on until it is gone - one balloon per thing on screen.
            for ($i = 0; $i < 8 && $browser->element('[dusk="guide"]:not([style*="display: none"]) [dusk="guide-next"]') !== null; $i++) {
                $browser->click('@guide-next')->pause(300);
            }

            $browser->assertMissing('@guide');

            // Dismissed for good on this browser - but never further than the
            // button in the header.
            $browser->visit('http://localhost:8001/fees/setup')
                ->waitForText('Fee setup')
                ->pause(900)
                ->assertMissing('@guide')
                ->click('@show-me-how')
                ->waitFor('@guide')
                ->click('@guide-close')
                ->pause(250)
                ->assertMissing('@guide');
        }
    });
});
