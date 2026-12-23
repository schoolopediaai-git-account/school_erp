<?php

use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| RTE settings on School details (owner, 2026-10-06): the RTE quota and the
| government's rate per child sit together in the "RTE" card, and Fee setup
| only points there - at 1280 and 360.
|
| Dusk drives the dev database, which holds real RTE claims (Tamal Das). A
| rate change would work those claims out again, so this test only renders:
| it never presses Save, and checks rte_rates is exactly as it was.
*/

function rteSettingsNoSidewaysScroll(Browser $browser, string $where): void
{
    $overflow = $browser->script(
        'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
    )[0];

    expect($overflow)->toBeLessThanOrEqual(1, "{$where}: body scrolls sideways by {$overflow}px");
}

it('shows the RTE quota and the government rate together on School details at 1280 and 360', function () {
    $ratesBefore = DB::table('rte_rates')->get(['id', 'academic_session_id', 'amount', 'updated_at'])->toArray();

    $this->browse(function (Browser $browser) {
        foreach ([1280, 360] as $width) {
            $browser->visit('http://localhost:8001/_dusk/login/1/web')->resizeViewport($width, 1000)
                ->visit('http://localhost:8001/settings/school')
                ->waitForText('School details')
                ->pause(500)
                ->assertPresent('[dusk="rte-group"]')
                ->assertSeeIn('[dusk="rte-group"]', 'RTE QUOTA (%)')
                ->assertSeeIn('[dusk="rte-group"]', 'GOVERNMENT RATE PER CHILD (₹ / YEAR)')
                ->assertSeeIn('[dusk="rte-group"]', 'the session open in the header');

            $helper = $browser->script("return document.querySelector('[dusk=\"rte-group\"]').innerText;")[0];
            expect($helper)->toMatch('/For \d{4}-\d{2}/');

            $browser->script("document.querySelector('[dusk=\"rte-group\"]').scrollIntoView({block: 'start'}); window.scrollBy(0, -90);");
            $browser->pause(300)->screenshot("rte-settings-school-{$width}");
            rteSettingsNoSidewaysScroll($browser, "School details at {$width}");
        }
    });

    expect(DB::table('rte_rates')->get(['id', 'academic_session_id', 'amount', 'updated_at'])->toArray())->toEqual($ratesBefore);
});

it('leaves only a pointer to School details on Fee setup', function () {
    $this->browse(function (Browser $browser) {
        foreach ([1280, 360] as $width) {
            $browser->visit('http://localhost:8001/_dusk/login/1/web')->resizeViewport($width, 1000)
                ->visit('http://localhost:8001/fees/setup');
            // The first-visit guide would sit over the button; mark it seen.
            $browser->script("try { localStorage.setItem('guide:fee-setup-chart', '1'); } catch (e) {}");
            // The note sits in Settings, with the late fee and mid-year admissions.
            $browser->refresh()
                ->waitFor('@open-settings')
                ->click('@open-settings')
                ->waitFor('[dusk="rte-moved-note"]', 30)
                ->assertSeeIn('[dusk="rte-moved-note"]', 'RTE settings are on School details.')
                ->assertDontSee('Save rate')
                ->assertMissing('[dusk="rte-rate"]');

            $browser->script("document.querySelector('[dusk=\"rte-moved-note\"]').scrollIntoView({block: 'center'});");
            $browser->pause(300)->screenshot("rte-settings-feesetup-{$width}");
            rteSettingsNoSidewaysScroll($browser, "Fee setup at {$width}");
        }
    });
});
