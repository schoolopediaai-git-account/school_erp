<?php

use Laravel\Dusk\Browser;

/*
| Collect fees (owner 2026-11-05) at 360 / 1280 (ADR-018), against the dev
| school: the amount starts at 0 and ticking leaves it there, Collect stays off
| until a line is ticked, and the box with the figures comes up on top of the
| panel. Nothing is saved: the box is only cancelled.
|
| The student is DUSK_COLLECT_STUDENT (default 114).
*/

it('keeps Collect off until a tick, leaves the amount to the cashier, and asks on top of the panel', function () {
    $student = (int) (getenv('DUSK_COLLECT_STUDENT') ?: 114);

    $this->browse(function (Browser $browser) use ($student) {
        $browser->visit('http://localhost:8001/_dusk/login/1/web');
        $browser->visit('http://localhost:8001/fees/collect')
            ->script("['collect-fees', 'collect-fees-take-payment', 'collect-fees-details'].forEach(id => localStorage.setItem('guide:' + id, '1'));");

        foreach (['mobile' => 360, 'desktop' => 1280] as $band => $width) {
            $browser->resizeViewport($width, 900)
                ->visit('http://localhost:8001/fees/collect?student='.$student)
                ->waitFor('@collect', 15)
                ->pause(500);

            $state = fn () => $browser->script("return {
                disabled: document.querySelector('[dusk=\"collect\"]').disabled,
                amount: document.querySelector('[dusk=\"pay-amount\"]').value,
            };")[0];

            expect([$state()['disabled'], $state()['amount']])->toBe([true, '0']);

            $browser->script("document.querySelector('input[dusk^=\"pick-\"]').click();");
            $browser->waitUsing(10, 100, fn () => ! $state()['disabled']);

            expect([$state()['disabled'], $state()['amount']])->toBe([false, '0']);

            $browser->type('@pay-amount', '100')
                ->click('@collect')
                ->waitFor('@collect-confirm', 10)
                ->pause(300)
                ->screenshot("collect-confirm-{$band}");

            // The box is what a click lands on, not the panel behind it.
            $onTop = $browser->script("
                const box = document.querySelector('[dusk=\"collect-confirm\"]').closest('[role=alertdialog]');
                const r = box.getBoundingClientRect();
                return box.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2));
            ")[0];

            expect($onTop)->toBeTrue();
            $browser->assertSeeIn('@confirm-amount', '100.00');

            $browser->script("[...document.querySelectorAll('[role=alertdialog] button')].find(b => b.textContent.trim() === 'Cancel').click();");
            $browser->waitUntilMissing('@collect-confirm', 10);

            expect($state()['amount'])->toBe('100');
        }
    });
});
