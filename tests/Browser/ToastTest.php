<?php

use Laravel\Dusk\Browser;

/*
| Every screen that saves without navigating away has to say so. These drive
| the real page, because a feature test can prove the event was dispatched but
| not that anything appeared on screen.
*/

it('confirms a class-section assignment the moment it is ticked', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1200))
            ->visit('/settings/classes?selected=1')
            ->waitForText('Sections run by')
            ->pause(400);

        // Section C is not assigned to Nursery in the seed - ticking it saves
        // silently unless the screen speaks up.
        $browser->script(
            "Array.from(document.querySelectorAll('label')).find(l => l.innerText.trim().startsWith('Section C')).querySelector('input').click();"
        );

        $browser->waitForText('added to')
            ->assertSeeLabel('Saved')
            ->assertSee('Section C added to Nursery')
            ->screenshot('toast-assignment-saved');

        // Put it back, and check the removal is announced too.
        $browser->pause(600)->script(
            "Array.from(document.querySelectorAll('label')).find(l => l.innerText.trim().startsWith('Section C')).querySelector('input').click();"
        );

        $browser->waitForText('removed from')
            ->assertSee('Section C removed from Nursery');
    });
});

it('says what happened when a seat limit changes', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1200))
            ->visit('/settings/classes?selected=1')
            ->waitForText('Sections run by')
            ->pause(400);

        // The seats box is the narrow input inside the assignment panel;
        // input[type=text] alone would find the class form's Code field.
        $browser->script(
            "const el = document.querySelector('input.u-input.w-20');"
            ."el.value = '45'; el.dispatchEvent(new Event('change', {bubbles: true}));"
        );

        $browser->waitForText('45 seats')
            ->assertSeeLabel('Saved');
    });
});

it('shows a refusal as a refusal, not as a success', function () {
    $this->browse(function (Browser $browser) {
        // Section A has students in Nursery, so unticking it must be refused -
        // and a refusal dressed in success green reads as "done".
        asAdmin($browser->resize(1440, 1200))
            ->visit('/settings/classes?selected=6')
            ->waitForText('Sections run by')
            ->pause(400);

        $browser->script(
            "Array.from(document.querySelectorAll('label')).find(l => l.innerText.trim().startsWith('Section A')).querySelector('input').click();"
        );

        $browser->waitForText('Students are enrolled')
            ->assertSeeLabel('Not done')
            ->pause(400)
            ->screenshot('toast-refusal');

        // The message is only half the job: the checkbox must go back to
        // matching the database, or the screen says one thing and the data
        // says another.
        $stillTicked = $browser->script(
            "return Array.from(document.querySelectorAll('label')).find(l => l.innerText.trim().startsWith('Section A')).querySelector('input').checked;"
        )[0];

        expect($stillTicked)->toBeTrue();
    });
});

it('carries a message across a redirect', function () {
    $this->browse(function (Browser $browser) {
        asAdmin($browser->resize(1440, 1000))
            ->visit('/students')
            ->waitForText('Students')
            ->pause(300)
            ->click('button[aria-haspopup="menu"]')
            ->waitForText('Academic session')
            ->pause(200)
            // Switching session redirects; the message rides in the session
            // flash and the layout's toast renders it on the next page.
            ->click('[role="menu"] li:nth-of-type(2) button')
            ->waitForText('You are now working in')
            ->assertSee('No other user is affected')
            ->screenshot('toast-after-redirect');

        // Put the user back on the default so later tests are unaffected.
        // It is a button, not a link, and .t-overline uppercases its text.
        $browser->click('button[aria-haspopup="menu"]')
            ->pause(300)
            ->pressLabel('Follow the school default')
            ->waitForText('following the school default')
            ->pause(300);
    });
});
