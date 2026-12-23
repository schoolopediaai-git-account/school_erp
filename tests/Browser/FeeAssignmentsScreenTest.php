<?php

use App\Models\Enrollment;
use App\Models\FeeGroup;
use App\Models\FeeHead;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\FeeGroupService;
use App\Services\FeeStructureService;
use App\Services\HeadAssignmentService;
use App\Support\Context\SchoolContext;
use Laravel\Dusk\Browser;

/*
| Fee setup → Assign to students, one fees group at a time, on a real browser
| (ADR-018).
|
| The full flow - pick a group, read its heads and instalments, pick a class,
| tick a student, watch the bar, save through the confirm, read the result,
| open the student - at 360, 768 and 1280, with no sideways scroll at any of
| them.
|
| It SAVES, so run it against a throwaway database: a server started with its
| own DB_DATABASE and APP_URL, and this file run with the same two, e.g.
|
|   DB_DATABASE=school_erp_test_x APP_URL=http://127.0.0.1:8015 php -S 127.0.0.1:8015 \
|       vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php -t public
|   DB_DATABASE=school_erp_test_x APP_URL=http://127.0.0.1:8015 vendor/bin/pest tests/Browser/FeeAssignmentsScreenTest.php
|
| Never `php artisan dusk`: it points at the shared dev roll. The database
| needs the school, its classes and students, and one fee head with dated
| instalments; the test makes its own two groups ("Dusk group", ready, and
| "Dusk not ready", whose head has no dates) if they are not there.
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

/** Pick the n-th option of a searchable select through its visible control. */
function faPick(Browser $browser, string $id, int $nth = 0): void
{
    $browser->script("document.getElementById('{$id}').closest('[x-data]').querySelector('button[role=combobox]').click()");
    $browser->pause(250);
    $browser->script("Array.from(document.getElementById('{$id}').closest('[x-data]').querySelectorAll('[role=option]')).filter(o => o.offsetParent !== null)[{$nth}].click()");
    $browser->pause(900);
}

/** The two groups this test works with, made once. */
function faDuskGroups(): FeeGroup
{
    $session = app(SchoolContext::class)->session();
    $dated = app(HeadAssignmentService::class)->datedPlanIds($session);
    $service = app(FeeGroupService::class);

    $ready = FeeGroup::query()->where('name', 'Dusk group')->where('is_active', true)->first();

    if ($ready === null) {
        $head = FeeHead::query()->where('is_active', true)->whereIn('fee_plan_id', $dated)->orderBy('id')->firstOrFail();
        $ready = $service->saveGroup(['name' => 'Dusk group']);
        $service->setGroupHead($ready, $head->id, 18000);
    }

    if (! FeeGroup::query()->where('name', 'Dusk not ready')->where('is_active', true)->exists()) {
        $undated = FeeHead::query()->where('code', 'DUSKLAB')->first()
            ?? app(FeeStructureService::class)->saveHead(['code' => 'DUSKLAB', 'name' => 'Dusk lab fee', 'kind_code' => 'OTHER']);
        $notReady = $service->saveGroup(['name' => 'Dusk not ready']);
        $service->setGroupHead($notReady, $undated->id, 1500);
    }

    return $ready;
}

/**
 * Positions, in the Class dropdown, of the classes with somebody on the roll
 * this session - the seeded school has empty classes too.
 *
 * @return list<int>
 */
function faFilledClasses(): array
{
    $session = app(SchoolContext::class)->session();
    $filled = Enrollment::query()->where('academic_session_id', $session->id)->where('status', 'ACTIVE')
        ->pluck('school_class_id')->map(fn ($id) => (int) $id)->unique()->all();

    return array_keys(array_filter(
        array_keys(SchoolClass::ordered()->pluck('name', 'id')->all()),
        fn (int $id) => in_array($id, $filled, true),
    ));
}

it('picks a group, ticks a student, saves through the confirm, at every width', function () {
    $this->markTestSkipped('Assign to students is hidden from Fee setup by the owner (2026-10-14); ?tab=students opens the chart.');

    $group = faDuskGroups();

    $filled = faFilledClasses();
    expect(count($filled))->toBeGreaterThanOrEqual(4, 'the seeded school needs four classes with students');

    $this->browse(function (Browser $browser) use ($group, $filled) {
        $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());

        $bands = ['mobile' => 360, 'tablet' => 768, 'desktop' => 1280];
        $n = 0;

        foreach ($bands as $band => $width) {
            $browser->resizeViewport($width, 900)
                ->visit('/fees/setup?tab=students')
                ->waitFor('@step-group', 20)
                ->pause(400);

            // Nothing is listed yet: the guide says what to do.
            $browser->assertPresent('@guide');
            assertNoSidewaysScroll($browser, "start at {$width}");

            // A group that is not ready is there, greyed, with the way to fix it.
            expect($browser->script('return document.querySelectorAll("[dusk^=group-not-ready-]").length')[0])->toBeGreaterThan(0);
            expect($browser->script('return document.querySelector("[dusk^=group-not-ready-] input").disabled')[0])->toBeTrue();
            expect($browser->script('return document.querySelector("[dusk^=group-fix-]").getAttribute("href")')[0])->toMatch('/#tick-groups$|\/fees\/setup$/');

            $browser->screenshot("fee-assign-groups-{$band}");

            // The group: its summary, read only.
            $browser->script("document.querySelector('[dusk=\"group-{$group->id}\"]').closest('label').click()");
            $browser->waitFor('@summary', 20)->waitFor('@summary-instalments', 20)->pause(300);
            expect($browser->text('@summary-name'))->toBe('Dusk group');
            expect($browser->script('return new URLSearchParams(location.search).get("group")')[0])->toBe((string) $group->id);

            // An instalment unfolds into its head lines.
            $browser->script("document.querySelector('[dusk=\"inst-toggle-0\"]').click()");
            $browser->pause(200);
            $browser->scrollIntoView('@summary')->pause(200)->screenshot("fee-assign-summary-{$band}");
            assertNoSidewaysScroll($browser, "summary at {$width}");

            // A class; the section opens up for it.
            expect($browser->script("return document.getElementById('section').closest('[x-data]').querySelector('button[role=combobox]').disabled")[0])->toBeTrue();
            // A different class at each width, so each has somebody to tick.
            faPick($browser, 'class', $filled[$n]);
            $browser->waitUntil('document.querySelectorAll("input[dusk^=tick-]").length > 0', 20)->pause(300);
            expect($browser->script("return document.getElementById('section').closest('[x-data]').querySelector('button[role=combobox]').disabled")[0])->toBeFalse();

            $bar = $browser->text('@pending');
            expect($bar)->toContain('0 to add')->toContain('0 to remove');
            expect($browser->script('return document.querySelector("[dusk=save]").disabled')[0])->toBeTrue();

            // Tick one student who does not have it.
            $browser->script("Array.from(document.querySelectorAll('input[dusk^=\"tick-\"]:not([dusk^=\"tick-all\"])')).filter(i => ! i.checked && ! i.disabled)[0].click()");
            $browser->waitForTextIn('@pending', '1 to add', 20)->pause(200);
            expect($browser->script('return document.querySelector("[dusk=save]").disabled')[0])->toBeFalse();

            $browser->script("document.querySelector('tbody tr.bg-surface-tint').scrollIntoView({block: 'center'})");
            $browser->pause(200)->screenshot("fee-assign-students-{$band}");
            assertNoSidewaysScroll($browser, "students at {$width}");

            // The bar is on screen without scrolling to the foot.
            $barInView = $browser->script("const r = document.querySelector('[dusk=\"save-bar\"]').getBoundingClientRect(); return r.bottom <= window.innerHeight + 1 && r.top >= 0;")[0];
            expect($barInView)->toBeTrue("the save bar is not in view at {$width}");

            // Save: the confirm names who is added.
            $browser->click('@save')->waitFor('@confirm-list', 20)->pause(200)
                ->screenshot("fee-assign-confirm-{$band}");
            assertNoSidewaysScroll($browser, "confirm at {$width}");
            expect(mb_strtolower($browser->text('@confirm-list')))->toContain('add 1 student')->toContain('each');

            $browser->press('SAVE AND BILL')->waitFor('@outcome', 30)->pause(300);
            expect($browser->text('@outcome'))->toContain('1 added');
            expect($browser->text('@pending'))->toContain('0 to add');
            $browser->scrollIntoView('@outcome')->pause(200)->screenshot("fee-assign-outcome-{$band}");
            assertNoSidewaysScroll($browser, "outcome at {$width}");

            // The student's panel: every head they carry, the group's pointing back
            // to the list, and no add form.
            $browser->script("Array.from(document.querySelectorAll('tbody tr')).find(r => r.innerText.includes('Has it')).querySelector('button[dusk^=\"open-\"]').click()");
            $browser->waitFor('@fee-panel', 20)->waitFor('@panel-heads', 20)->pause(500)
                ->assertMissing('@panel-add')
                ->assertPresent('[dusk^="in-group-"]')
                ->screenshot("fee-assign-panel-{$band}");
            assertNoSidewaysScroll($browser, "panel at {$width}");

            $panelOverflow = $browser->script("const a = document.querySelector('aside'); return a.scrollWidth - a.clientWidth;")[0];
            expect($panelOverflow)->toBeLessThanOrEqual(1, "the panel scrolls sideways at {$width}");

            $browser->script("document.querySelector('aside header button[aria-label=Close]').click()");
            $browser->waitUntilMissing('@fee-panel', 20);

            $n++;
        }
    });
});

it('ticks everybody with All and unticks them again, and the bar follows', function () {
    $this->markTestSkipped('Assign to students is hidden from Fee setup by the owner (2026-10-14); ?tab=students opens the chart.');

    $group = faDuskGroups();

    $filled = faFilledClasses();

    $this->browse(function (Browser $browser) use ($group, $filled) {
        $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());

        $browser->resizeViewport(1280, 900)
            ->visit('/fees/setup?tab=students&group='.$group->id)
            ->waitFor('@summary', 20)
            ->pause(300);

        faPick($browser, 'class', $filled[3]);
        $browser->waitFor('@tick-all', 20)->pause(300);

        $free = (int) $browser->script("return document.querySelectorAll('input[wire\\\\:model\\\\.live=\"ticked\"]').length")[0];
        $unticked = (int) $browser->script("return Array.from(document.querySelectorAll('input[wire\\\\:model\\\\.live=\"ticked\"]')).filter(i => ! i.checked).length")[0];

        $browser->click('@tick-all')->waitForTextIn('@pending', "{$unticked} to add", 30)->pause(300);
        expect((int) $browser->script("return Array.from(document.querySelectorAll('input[wire\\\\:model\\\\.live=\"ticked\"]')).filter(i => i.checked).length")[0])->toBe($free);
        $browser->screenshot('fee-assign-all-desktop');

        $browser->click('@undo')->waitForTextIn('@pending', '0 to add', 30);
        expect($browser->text('@pending'))->toContain('0 to add')->toContain('0 to remove');
    });
});
