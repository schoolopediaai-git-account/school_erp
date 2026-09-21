<?php

use App\Models\User;
use Laravel\Dusk\Browser;

/*
| The sidebar: an 80px crest, and a rail you can collapse to.
*/

it('shows the school crest at 80px', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1000))
            ->visit('/dashboard')
            ->waitForText('Dashboard')
            ->pause(500);

        // Measure what is actually on screen - a hidden element reports zero.
        $height = $browser->script(
            "const el = Array.from(document.querySelectorAll('aside img, aside a > span'))"
            .'.find(e => e.offsetParent !== null && e.getBoundingClientRect().height > 0);'
            .'return el ? Math.round(el.getBoundingClientRect().height) : 0;'
        )[0];

        expect($height)->toBeGreaterThanOrEqual(80);
    });
});

it('collapses to a rail and remembers the choice', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1000))
            ->visit('/dashboard')
            ->waitForText('Dashboard')
            ->pause(500);

        $railWidth = "return Math.round(document.querySelector('aside').getBoundingClientRect().width);";

        $expanded = $browser->script($railWidth)[0];
        expect($expanded)->toBeGreaterThan(200);

        $browser->click('button[aria-label="Collapse sidebar"]')
            ->pause(600)
            ->screenshot('sidebar-collapsed');

        $collapsed = $browser->script($railWidth)[0];
        expect($collapsed)->toBeLessThan($expanded);

        // Icons carry the nav in the rail, so the labels can go without
        // leaving a column of nothing.
        $icons = $browser->script(
            "return Array.from(document.querySelectorAll('aside nav svg')).filter(s => s.offsetParent !== null).length;"
        )[0];

        expect($icons)->toBeGreaterThan(5);

        // It is a viewing preference, so it survives a page load.
        $browser->visit('/students')
            ->waitForText('Students')
            ->pause(600);

        expect($browser->script($railWidth)[0])->toBe($collapsed);

        // Put it back, and confirm the labels return.
        $browser->click('button[aria-label="Expand sidebar"]')
            ->pause(600)
            ->assertSee('Academic sessions')
            ->screenshot('sidebar-expanded');

        expect($browser->script($railWidth)[0])->toBe($expanded);
    });
});

it('keeps the menu where it was when a low entry is picked', function () {
    $this->browse(function (Browser $browser) {
        // Short enough that the bottom of the menu is out of sight.
        $browser->loginAs(User::query()->where('email', 'principal@school.test')->firstOrFail())
            ->resize(1440, 700)
            ->visit('/dashboard')
            ->waitForText('Dashboard')
            ->pause(500);

        $inView = "const nav = document.querySelector('aside nav'), here = nav.querySelector('[aria-current=page]');"
            .'if (! here) return false;'
            .'const a = here.getBoundingClientRect(), b = nav.getBoundingClientRect();'
            .'return a.top >= b.top && a.bottom <= b.bottom;';

        // Scroll to the bottom and pick the last page there, the way a person would.
        $href = $browser->script(
            "const nav = document.querySelector('aside nav'); nav.scrollTop = nav.scrollHeight;"
            ."const links = Array.from(nav.querySelectorAll('a[href]'));"
            .'return links[links.length - 1].getAttribute(\'href\');'
        )[0];

        $browser->pause(400)
            ->script("const links = Array.from(document.querySelectorAll('aside nav a[href]')); links[links.length - 1].click();");

        $browser->waitUntil("document.querySelector('aside nav [aria-current=page]')?.getAttribute('href') === ".json_encode($href), 10)
            ->pause(400)
            ->screenshot('sidebar-kept-scroll');

        expect($browser->script("return document.querySelector('aside nav').scrollTop;")[0])->toBeGreaterThan(0)
            ->and($browser->script($inView)[0])->toBeTrue();

        // Opened straight from a link, with nothing remembered: the page's
        // own entry is still brought into sight.
        $browser->script("sessionStorage.removeItem('sidebar-scroll');");
        $browser->visit($href)->pause(800);

        expect($browser->script($inView)[0])->toBeTrue();
    });
});

it('leaves the phone drawer alone', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(360, 900))
            ->visit('/dashboard')
            ->waitForText('Dashboard')
            ->pause(400)
            // Collapsing a drawer would be a second way to hide the same thing.
            ->assertMissing('button[aria-label="Collapse sidebar"]')
            ->click('button[aria-label="Open navigation"]')
            ->pause(500)
            ->assertSee('Academic sessions')
            ->screenshot('sidebar-mobile-drawer');

        // Sign out left the sidebar with the identity it belongs to.
        expect($browser->script(
            "return document.querySelector('aside').innerText.toLowerCase().includes('sign out');"
        )[0])->toBeFalse();
    });
});
