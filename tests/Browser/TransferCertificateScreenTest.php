<?php

use App\Models\Enrollment;
use App\Models\TransferCertificate;
use App\Models\User;
use Laravel\Dusk\Browser;

/*
| Transfer certificates on a real browser (M14-02, ADR-018): the register,
| and a draft open in the side panel with all 23 items, at 360 / 768 / 1280.
| The feature tests prove the rules; this proves the screen holds up at a
| phone's width - the panel is the widest thing on it.
|
| Against the dev database. The draft it prepares is removed at the end, so
| a run leaves nothing behind.
*/

if (! function_exists('assertNoSidewaysScroll')) {
    function assertNoSidewaysScroll(Browser $browser, string $where): void
    {
        $overflow = $browser->script(
            'return document.documentElement.scrollWidth - document.documentElement.clientWidth;'
        )[0];

        expect($overflow)->toBeLessThanOrEqual(1, "{$where}: body scrolls sideways by {$overflow}px");
    }
}

it('holds up on the transfer certificate screen, register and form, at every width', function () {
    // A student on the roll with no TC yet.
    $studentId = Enrollment::query()
        ->where('status', 'ACTIVE')
        ->whereNotIn('student_id', TransferCertificate::query()->select('student_id'))
        ->value('student_id');

    expect($studentId)->not->toBeNull();

    try {
        $this->browse(function (Browser $browser) use ($studentId) {
            // Signed in as the admin without typing a password the dev
            // database may have changed.
            $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());

            foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
                $browser->resizeViewport($width, 1100)
                    ->visit('/students/transfer-certificates')
                    ->waitForText('Transfer certificates')
                    ->pause(600)
                    ->screenshot("tc-register-{$band}");

                assertNoSidewaysScroll($browser, "TC register at {$width}");

                $browser->visit('/students/transfer-certificates?student='.$studentId)
                    ->waitForText(mb_strtoupper('Issue TC'))
                    ->pause(700)
                    ->assertSee(mb_strtoupper('1. Name of pupil'))
                    ->assertSee(mb_strtoupper('11. Subjects studied'))
                    ->screenshot("tc-draft-{$band}");

                assertNoSidewaysScroll($browser, "TC draft at {$width}");

                // Further down the form: the subjects and the typed items.
                $browser->script('document.querySelector("[role=dialog] aside .overflow-y-auto").scrollTop = 1250;');
                $browser->pause(300)->screenshot("tc-draft-subjects-{$band}");
            }
        });
    } finally {
        // scope-exempt: test clean-up of the one draft this run made.
        TransferCertificate::query()->withoutGlobalScopes()->where('student_id', $studentId)->where('status', 'DRAFT')->get()->each->delete();
    }
});
