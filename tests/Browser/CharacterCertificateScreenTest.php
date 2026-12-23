<?php

use App\Models\CharacterCertificate;
use App\Models\Enrollment;
use App\Models\User;
use Laravel\Dusk\Browser;

/*
| Character certificates on a real browser (M14-04, ADR-018): the register
| and the issue panel with its wording and the certificate's preview, at
| 360 / 768 / 1280. The feature tests prove the rules; this proves the screen
| holds up - the A4 preview is the widest thing on it.
|
| Against the dev database. Opening the issue panel issues nothing - a run
| leaves nothing behind.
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

it('holds up on the character certificate screens at every width', function () {
    // A student on the roll with no certificate yet.
    $studentId = Enrollment::query()
        ->where('status', 'ACTIVE')
        ->whereNotIn('student_id', CharacterCertificate::query()->select('student_id'))
        ->value('student_id');

    expect($studentId)->not->toBeNull();

    $this->browse(function (Browser $browser) use ($studentId) {
        $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());

        foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 1100)
                ->visit('/students/character-certificates')
                ->waitForText('Character certificates')
                ->pause(600)
                ->screenshot("cc-register-{$band}");

            assertNoSidewaysScroll($browser, "Register at {$width}");

            $browser->visit('/students/character-certificates?student='.$studentId)
                ->waitForText(mb_strtoupper('Issue certificate'))
                ->pause(900)
                ->assertSee('CHARACTER CERTIFICATE')
                ->screenshot("cc-issue-{$band}");

            assertNoSidewaysScroll($browser, "Issue panel at {$width}");

            $browser->script('document.querySelector("[role=dialog] aside .overflow-y-auto").scrollTop = 600;');
            $browser->pause(300)->screenshot("cc-issue-preview-{$band}");

        }

        // The wording typed for this certificate shows in the preview at once.
        $browser->script('const b = document.getElementById("body"); b.value = "Hello {student_name}."; b.dispatchEvent(new Event("input"));');
        $browser->pause(1500);

        expect($browser->script('return document.querySelector(".ccx-text p").innerText;')[0])->toStartWith('Hello ')
            ->and($browser->script('return document.querySelector(".ccx-text p").innerText;')[0])->not->toContain('{student_name}');

        $browser->screenshot('cc-issue-wording-typed');
    });
});
