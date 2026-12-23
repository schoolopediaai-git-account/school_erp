<?php

use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StaffAdvance;
use Laravel\Dusk\Browser;

/*
| Payroll Phase 2A (§17) at the three widths (ADR-018): Staff advances with
| its side panels, and a month's sheet with a held row and an hourly row.
| Needs payroll data in the database the server uses (runs, advances); it
| skips itself when there is none. Read-only - nothing is saved.
|
| P2A_URL points it at another server (default http://localhost:8001; only
| localhost is licensed).
*/

it('draws staff advances and the hold and hours on a sheet at 360, 768 and 1280', function () {
    $paid = PayrollRun::query()->where('status', PayrollRun::STATUS_PAID)->whereHas('lines', fn ($q) => $q->where('held', true))->latest('id')->first();
    $draft = PayrollRun::query()->where('status', PayrollRun::STATUS_DRAFT)->whereHas('lines', fn ($q) => $q->whereNotNull('hours'))->latest('id')->first();
    $advance = StaffAdvance::query()->where('status', StaffAdvance::STATUS_OPEN)->first();

    if ($paid === null || $draft === null || $advance === null) {
        $this->markTestSkipped('No payroll Phase 2A data in this database.');
    }

    $base = rtrim((string) env('P2A_URL', 'http://localhost:8001'), '/');
    $held = $paid->lines()->where('held', true)->orderBy('staff_name')->first();
    $hourly = $draft->lines()->whereNotNull('hours')->first();

    $this->browse(function (Browser $browser) use ($base, $paid, $draft, $held, $hourly) {
        $browser->visit("{$base}/_dusk/login/1/web");
        $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

        foreach ([360, 768, 1280] as $width) {
            $browser->resize($width, 2200)->visit("{$base}/payroll/advances")->waitForText('Outstanding advances')->pause(800)
                ->screenshot("p2a-advances-{$width}");
            expect($overflow())->toBeLessThanOrEqual(0, "advances at {$width} scrolls sideways");

            $browser->script("Livewire.all().find(c => c.name === 'payroll.staff-advances').\$wire.call('startGive')");
            $browser->waitForText('Give an advance')->pause(600)->screenshot("p2a-advance-give-{$width}");
            $browser->script("Livewire.all().find(c => c.name === 'payroll.staff-advances').\$wire.call('closeGive')");
            $browser->pause(800);

            $browser->script("Livewire.all().find(c => c.name === 'payroll.staff-advances').\$wire.call('open', ".StaffAdvance::query()->where('status', 'open')->value('id').')');
            $browser->waitForText('Month by month')->pause(700)->screenshot("p2a-advance-schedule-{$width}");
            $browser->script("Livewire.all().find(c => c.name === 'payroll.staff-advances').\$wire.call('closeSchedule')");
            $browser->pause(600);

            $browser->visit("{$base}/payroll/runs/{$paid->id}")->waitForText('Salary sheet')->pause(600);
            $browser->click("button[wire\:click='toggle({$held->id})']")->waitForText('held.')->pause(500)->screenshot("p2a-sheet-held-{$width}");
            expect($overflow())->toBeLessThanOrEqual(0, "paid sheet at {$width} scrolls sideways");

            $browser->script("Livewire.all().find(c => c.name === 'payroll.payroll-run-sheet').\$wire.call('startRelease', {$held->id})");
            $browser->waitForText('held on the sheet')->pause(700)->screenshot("p2a-sheet-release-{$width}");

            $browser->visit("{$base}/payroll/runs/{$draft->id}")->waitForText('Salary sheet')->pause(600);
            $browser->click("button[wire\:click='toggle({$hourly->id})']")->waitForText('Basic is the hourly rate')->pause(500);
            $browser->script("document.getElementById('hours')?.scrollIntoView({block: 'center'})");
            $browser->pause(300)->screenshot("p2a-sheet-hourly-{$width}");
            expect($overflow())->toBeLessThanOrEqual(0, "draft sheet at {$width} scrolls sideways");
        }

        $browser->visit("{$base}/_dusk/logout/web");
    });
});
