<?php

use App\Models\AcademicSession;
use App\Models\SessionRollover;
use App\Models\User;
use App\Services\RolloverService;
use App\Support\Context\SchoolContext;
use Laravel\Dusk\Browser;

/*
| Promotion (M07) in a real browser: every student's own choices - what
| happens, the class, the section - in their row, and several ticked at once,
| at a phone and a desk.
|
| The development database has no move set up, so this makes one - into a
| 2099-00 session made for the purpose - and removes both at the end.
*/

it('decides each student in their own row, and several at once, at every width', function () {
    $user = User::query()->where('email', 'principal@school.test')->firstOrFail();
    auth()->login($user);
    $context = app(SchoolContext::class);
    $from = $context->session();

    $to = AcademicSession::create([
        'school_id' => $context->schoolId(), 'name' => '2099-00', 'starts_on' => '2099-04-01', 'ends_on' => '2100-03-31',
    ]);

    try {
        $move = app(RolloverService::class)->save(['from_session' => $from->id, 'to_session' => $to->id, 'result_setup' => '']);
        app(RolloverService::class)->preview($move);

        $this->browse(function (Browser $browser) use ($user, $move) {
            $browser->loginAs($user);

            foreach ([360 => 800, 768 => 1024, 1280 => 900] as $width => $height) {
                $browser->resizeViewport($width, $height)->visit('/academics/promotion?move='.$move->id)
                    ->waitFor('select[aria-label^="What happens to"]', 15)->pause(600);

                expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])
                    ->toBeLessThanOrEqual(0, "promotion scrolls sideways at {$width}px");

                $browser->resizeViewport($width, 2400)->pause(300)->screenshot("promotion-list-{$width}");
            }

            // One student kept back, from their own row.
            $browser->resizeViewport(1280, 900)->visit('/academics/promotion?move='.$move->id)->waitFor('select[aria-label^="What happens to"]', 15);
            $browser->script("const s = document.querySelector('select[aria-label^=\"What happens to\"]'); s.value = 'DETAIN'; s.dispatchEvent(new Event('change', { bubbles: true }));");
            $browser->waitForText('changed by hand', 10);

            // Two ticked: the bar for several appears.
            $browser->script("[...document.querySelectorAll('input[wire\\\\:model\\\\.live=selected]')].slice(0, 2).forEach(c => c.click());");
            $browser->waitForText('APPLY TO THE TICKED', 10);
            $browser->resizeViewport(360, 2400)->pause(500)->screenshot('promotion-bulk-360');

            expect($browser->script('return document.documentElement.scrollWidth - window.innerWidth;')[0])->toBeLessThanOrEqual(0);
        });
    } finally {
        SessionRollover::query()->where('to_session_id', $to->id)->delete();
        $to->delete();
    }
});
