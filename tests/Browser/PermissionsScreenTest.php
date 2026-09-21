<?php

use App\Models\Notice;
use App\Models\User;
use Laravel\Dusk\Browser;

/*
| Settings → Permissions at both widths, signed in as the principal, and a
| teacher reading a notice from the link the bell sends. Read-only: it ticks
| nothing, so the demo school's access stays as it is.
|
| .t-label and .t-overline are uppercased by CSS and Dusk reads what is
| rendered, so the waits on them are in capitals.
*/

function signInAs(Browser $browser, string $email): Browser
{
    // Dusk's own loginAs, not the form. Switching users between tests by
    // signing out and typing into the form was flaky - one run in three left
    // the browser on a fresh, empty sign-in page. The form itself is covered
    // by LoginTest; these tests are about what each role sees once it is in.
    return $browser->loginAs(User::query()->where('email', $email)->firstOrFail())->visit('/dashboard');
}

it('shows the permissions page at both widths without a sideways scroll', function () {
    $this->browse(function (Browser $browser) {
        signInAs($browser, 'principal@school.test')->resize(390, 844);

        $browser->visit('/settings/permissions')->waitForText('Choose a role', 10)->pause(700);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        $browser->resize(390, 2600)->pause(400)->screenshot('permissions-phone');

        $browser->resize(1440, 2200)->visit('/settings/permissions')
            ->waitForText('Choose a role', 10)->pause(900)->screenshot('permissions-desktop');
    });
});

it('lets a teacher read a notice from the link the bell sends', function () {
    $id = Notice::query()->where('status', 'PUBLISHED')->where('audience', 'ALL')->value('id');

    $this->browse(function (Browser $browser) use ($id) {
        signInAs($browser, 'teacher@school.test')->resize(1440, 1600);

        $browser->visit('/notices?notice='.$id)->waitForText('ON THE BOARD', 10)->pause(700)
            ->assertPresent('[aria-expanded="true"]')
            ->screenshot('notices-teacher-desktop');

        $browser->resize(390, 844)->visit('/notices?notice='.$id)->waitForText('ON THE BOARD', 10)->pause(500);
        expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
            ->toBeLessThanOrEqual(0);

        $browser->resize(390, 2200)->pause(300)->screenshot('notices-teacher-phone');
    });
});
