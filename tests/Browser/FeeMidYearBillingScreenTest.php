<?php

use App\Models\School;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| Mid-year admissions on Fee setup → Settings, on a real browser (owner,
| 2026-10-06; ADR-018): the setting, and the "Apply to existing mid-year
| admissions" preview drawer at 1280 and 360.
|
| Dusk drives the dev database (.env.dusk.local). The preview reads the
| SAVED setting, so this test saves "From the start of the session" through
| the screen to see what Apply would do - and puts the school's setting back
| exactly as it found it afterwards (the row removed if there was none), with
| the activity lines it wrote. Apply itself is never pressed: the preview
| writes nothing, and the test checks that no bill line or ledger entry
| moved.
|
| Only http://localhost:8001 is licensed, so full URLs are visited.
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

it('shows the mid-year setting and the Apply preview at 1280 and 360, and writes no bill', function () {
    $base = 'http://localhost:8001';
    $schoolId = (int) School::query()->value('id');
    $original = DB::table('fee_billing_rules')->where('school_id', $schoolId)->value('mid_year_from');
    $activity = (int) DB::table('activity_logs')->max('id');
    $money = [
        'demands' => DB::table('fee_demands')->count(),
        'entries' => DB::table('fee_ledger_entries')->count(),
        'cancelled' => DB::table('fee_demands')->where('status', 'CANCELLED')->count(),
        'due_dates' => DB::table('fee_demands')->selectRaw('COALESCE(SUM(TO_DAYS(due_date)), 0) AS d')->value('d'),
    ];

    // The walk switches to "From the start of the session"; a school already
    // on it starts from the default for the length of the test.
    if ($original === 'SESSION_START') {
        DB::table('fee_billing_rules')->where('school_id', $schoolId)->update(['mid_year_from' => 'JOINING']);
    }

    try {
        $this->browse(function (Browser $browser) use ($base) {
            $browser->visit($base.'/_dusk/login/1/web')
                ->resize(1280, 1000)
                ->visit($base.'/fees/setup')
                ->waitForText('Fee setup');

            $browser->script("try { localStorage.setItem('guide:fee-setup-chart', '1'); } catch (e) {}");
            $browser->visit($base.'/fees/setup')->waitFor('@open-settings')->pause(400)
                ->click('@open-settings')->waitForText('Mid-year admissions', 30)->pause(400);

            // Saved as the start of the session, through the screen.
            $browser->script("document.querySelector('[data-guide=\"mid-year\"]')?.scrollIntoView({block: 'start'})");
            $browser->radio('midYearFrom', 'SESSION_START')
                ->waitForText('NOT SAVED YET')
                ->assertSee('pays every instalment from April')
                ->pause(200)
                ->screenshot('mid-year-setting-unsaved-1280')
                ->click('@save-mid-year')
                ->waitUntilMissingText('NOT SAVED YET')
                ->pause(300)
                ->screenshot('mid-year-setting-1280');

            assertNoSidewaysScroll($browser, 'mid-year setting at 1280');

            foreach ([1280, 360] as $width) {
                $browser->resize($width, $width === 360 ? 800 : 1000)
                    ->visit($base.'/fees/setup')
                    ->waitFor('@open-settings')
                    ->pause(300);
                $browser->script('window.scrollTo(0, 0)');
                $browser->click('@open-settings')->waitForText('Mid-year admissions', 30)->pause(300);

                $browser->script("document.querySelector('[data-guide=\"mid-year\"]')?.scrollIntoView({block: 'start'})");
                $browser->pause(200)->screenshot("mid-year-section-{$width}");
                assertNoSidewaysScroll($browser, "mid-year section at {$width}");

                $browser->click('@preview-mid-year')
                    ->waitForText('Nothing has changed yet.', 60)
                    ->pause(500)
                    ->screenshot("mid-year-preview-{$width}");

                assertNoSidewaysScroll($browser, "mid-year preview at {$width}");

                if ($width === 1280) {
                    // What Apply would do on dev, for the report.
                    $summary = $browser->script("return document.querySelector('[role=dialog][aria-label=\"Fee settings\"]')?.innerText ?? '';")[0];
                    file_put_contents(base_path('tests/Browser/screenshots/mid-year-preview-1280.txt'), $summary);

                    $browser->script("document.querySelector('[dusk=\"mid-year-table\"]')?.scrollIntoView({block: 'end'})");
                    $browser->pause(200)->screenshot('mid-year-preview-1280-foot');
                } else {
                    $browser->script("document.querySelector('[dusk=\"mid-year-table\"] tbody tr')?.scrollIntoView({block: 'start'})");
                    $browser->pause(200)->screenshot('mid-year-preview-360-rows');
                }

                // Closed without applying.
                $browser->click('@close-mid-year')->waitUntilMissingText('Nothing has changed yet.')->pause(300);
            }
        });
    } finally {
        // The school's setting, exactly as it was.
        if ($original === null) {
            DB::table('fee_billing_rules')->where('school_id', $schoolId)->delete();
        } else {
            DB::table('fee_billing_rules')->where('school_id', $schoolId)->update(['mid_year_from' => $original]);
        }

        DB::table('activity_logs')->where('id', '>', $activity)->where('action', 'fee.billing_rule')->delete();
    }

    expect(DB::table('fee_billing_rules')->where('school_id', $schoolId)->value('mid_year_from'))->toBe($original)
        ->and([
            'demands' => DB::table('fee_demands')->count(),
            'entries' => DB::table('fee_ledger_entries')->count(),
            'cancelled' => DB::table('fee_demands')->where('status', 'CANCELLED')->count(),
            'due_dates' => DB::table('fee_demands')->selectRaw('COALESCE(SUM(TO_DAYS(due_date)), 0) AS d')->value('d'),
        ])->toEqual($money);
});
