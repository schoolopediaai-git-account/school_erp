<?php

use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;

/*
| Several fee charts on Fee setup -> Class fee chart, on a real browser
| (owner, 2026-10-31; ADR-018).
|
| Makes a second chart through "+ New fee chart" with the school's two
| highest classes, then looks at the switcher and the grid at 1280 / 768 /
| 360, and checks that leaving a chart with typing not saved asks first in
| the app's own dialog. It runs on the dev database: the chart it made and
| its activity lines are removed again, so the school is left as it was
| (its classes back on the first chart, no amount changed - nothing is
| saved on the grid).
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

it('makes a second fee chart, switches between charts at every width, and guards unsaved typing', function () {
    $base = 'http://localhost:8001';
    $chartsBefore = (int) DB::table('fee_charts')->max('id');
    $placedBefore = DB::table('fee_chart_classes')->pluck('id')->all();
    $activity = (int) DB::table('activity_logs')->max('id');

    // The two highest classes on the fee chart go on the new chart.
    $classes = DB::table('fee_group_classes')
        ->join('fee_groups', 'fee_groups.id', '=', 'fee_group_classes.fee_group_id')
        ->join('school_classes', 'school_classes.id', '=', 'fee_group_classes.school_class_id')
        ->where('fee_groups.is_active', true)
        ->where('school_classes.is_active', true)
        ->orderByDesc('school_classes.sequence')
        ->limit(2)
        ->pluck('school_classes.id')
        ->map(fn ($id) => (int) $id)
        ->all();

    expect($classes)->toHaveCount(2, 'the dev school needs two classes on the fee chart');

    try {
        $this->browse(function (Browser $browser) use ($base, $classes) {
            $browser->visit($base.'/_dusk/login/1/web')
                ->resize(1280, 1000)
                ->visit($base.'/fees/setup')
                ->waitForText('Fee setup');
            $browser->script("try { localStorage.setItem('guide:fee-setup-chart', '1'); } catch (e) {}");

            // One chart: no switcher, only the button.
            $browser->visit($base.'/fees/setup')->waitFor('@new-fee-chart')->pause(300)
                ->assertMissing('[data-chart-switcher]')
                ->screenshot('fee-charts-one-1280');

            $browser->click('@new-fee-chart')
                ->waitFor('@chart-name', 15)
                ->assertSee('A separate chart for some classes')
                ->type('@chart-name', 'Dusk Senior');
            foreach ($classes as $id) {
                $browser->click('@chart-class-'.$id)->pause(300);
            }
            $browser->pause(300)->screenshot('fee-charts-drawer-1280');
            assertNoSidewaysScroll($browser, 'fee chart drawer at 1280');

            $browser->click('@chart-save-drawer')
                ->waitUntilMissing('[role="dialog"]', 15)
                ->waitFor('[data-chart-switcher]', 15);

            $newId = (int) DB::table('fee_charts')->where('name', 'Dusk Senior')->value('id');

            // The new chart opens by itself.
            $browser->waitUsing(10, 200, fn () => $browser->attribute('@chart-tab-'.$newId, 'aria-selected') === 'true');

            foreach (['desktop' => 1280, 'tablet' => 768, 'mobile' => 360] as $band => $width) {
                $browser->resize($width, 1000)
                    ->visit($base.'/fees/setup?chart='.$newId)
                    ->waitFor('[data-chart-switcher]')
                    ->pause(600)
                    ->assertAttribute('@chart-tab-'.$newId, 'aria-selected', 'true')
                    ->screenshot("fee-charts-two-{$band}");
                assertNoSidewaysScroll($browser, "fee charts at {$width}");

                $rows = $browser->script("return Array.from(document.querySelectorAll('[data-fee-chart] tbody tr')).length;")[0];
                expect($rows)->toBe(2, "the new chart shows its two classes at {$width}");
            }

            // Typing not saved: another chart asks first, and Cancel stays.
            $browser->resize(1280, 1000)->visit($base.'/fees/setup?chart='.$newId)->waitFor('[data-fee-chart]')->pause(500);
            $browser->click('[data-cell="0-0"]')->keys('[data-cell="0-0"]', '12345')->pause(200);
            $first = (int) DB::table('fee_charts')->whereNull('deleted_at')->orderBy('sort_order')->orderBy('id')->value('id');
            $browser->click('@chart-tab-'.$first)
                ->waitFor('[data-app-confirm-cancel]', 10)
                ->pause(300)
                ->screenshot('fee-charts-leave-guard-1280')
                ->click('[data-app-confirm-cancel]')
                ->pause(500)
                ->assertAttribute('@chart-tab-'.$newId, 'aria-selected', 'true');
            $browser->click('@chart-undo')->pause(200);

            // The first chart: the classes moved away are not on it.
            $browser->click('@chart-tab-'.$first)
                ->waitUsing(10, 200, fn () => $browser->attribute('@chart-tab-'.$first, 'aria-selected') === 'true')
                ->pause(500)
                ->screenshot('fee-charts-first-1280');

            // Change <chart> opens the drawer on that chart.
            $browser->click('@edit-fee-chart')->waitFor('@chart-name', 15)->pause(300)->screenshot('fee-charts-edit-1280')
                ->click('@chart-cancel')->waitUntilMissing('[role="dialog"]', 15);
        });
    } finally {
        // Put the school back: the chart made here, its classes and its log lines.
        $made = DB::table('fee_charts')->where('id', '>', $chartsBefore)->pluck('id')->all();
        DB::table('fee_chart_classes')->whereNotIn('id', $placedBefore ?: [0])->delete();
        DB::table('fee_heads')->whereIn('fee_chart_id', $made ?: [0])->update(['fee_chart_id' => null]);
        DB::table('fee_charts')->whereIn('id', $made ?: [0])->delete();
        DB::table('activity_logs')->where('id', '>', $activity)->where('action', 'like', 'fee.chart%')->delete();
    }
});
