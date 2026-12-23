<?php

use App\Models\Enrollment;
use App\Models\User;
use App\Models\Visitor;
use App\Services\VisitorService;
use App\Support\Context\SchoolContext;
use Laravel\Dusk\Browser;

/*
| Gate visitor (owner 2026-11-11) at the three widths of ADR-018: the
| Visitor book drawer with the Visitor type box, and the Class / Section /
| Child boxes that show only for a parent; and Front desk -> Visitor report.
| No server error, the body never scrolls sideways. Two visits are written
| for the report to show (one a parent's) and erased again at the end.
*/

dataset('gate-visitor-widths', [360, 768, 1280]);

it('shows the visitor type, the parent boxes and the visitor report without a sideways scroll', function (int $width) {
    $made = [];
    $service = app(VisitorService::class);
    $by = User::query()->find(1);
    $today = now('Asia/Kolkata')->toDateString();

    $made[] = $service->checkIn([
        'name' => 'Dusk Courier', 'mobile' => '9000000001', 'people_count' => 1, 'visitor_type' => 'VENDOR', 'purpose' => 'DELIVERY',
        'visited_on' => $today, 'in_time' => '00:01', 'out_time' => '00:20', 'note' => 'Books for the library',
    ], $by, VisitorService::VIA_DESK)->id;

    $enrollment = Enrollment::query()->where('academic_session_id', app(SchoolContext::class)->sessionId())
        ->where('status', 'ACTIVE')->whereNotNull('section_id')->first();

    if ($enrollment) {
        $made[] = $service->checkIn([
            'name' => 'Dusk Parent', 'mobile' => '9000000002', 'people_count' => 2, 'visitor_type' => 'PARENT', 'purpose' => 'PARENT_MEETING',
            'class_id' => $enrollment->school_class_id, 'section_id' => $enrollment->section_id, 'student_id' => $enrollment->student_id,
            'visited_on' => $today, 'in_time' => '00:05', 'out_time' => '', 'note' => 'About the report card',
        ], $by, VisitorService::VIA_DESK)->id;
    }

    try {
        $this->browse(function (Browser $browser) use ($width) {
            $overflow = fn () => $browser->script('return document.documentElement.scrollWidth - document.documentElement.clientWidth;')[0];

            $browser->resize($width, 1000)->visit('http://localhost:8001/_dusk/login/1/web')
                ->visit('http://localhost:8001/front-desk/visitors?tab=today')->pause(300);
            // The walk-throughs seen already, so no balloon covers the screen.
            $browser->script("['guide:visitor-book', 'guide:visitor-form', 'guide:visitor-report'].forEach(k => localStorage.setItem(k, '1'))");
            $browser->visit('http://localhost:8001/front-desk/visitors?tab=today')->pause(1500)
                ->assertDontSee('Server Error')
                ->screenshot("gate-visitor-book-$width");
            expect($overflow())->toBeLessThanOrEqual(0);

            $browser->script("document.querySelector('[dusk=\"visitor-in\"]').click()");
            $browser->waitFor('[role="dialog"]', 25)->pause(800)
                ->assertSee('VISITOR TYPE')
                ->assertDontSee('Pick a class first')
                ->screenshot("gate-visitor-drawer-$width");

            // A parent: Class, Section and Child show up.
            $browser->script("Livewire.all().find(c => c.name === 'front-desk.visitor-book').\$wire.set('form.visitor_type', 'PARENT')");
            $browser->waitForText('CHILD', 15)->pause(300);
            $browser->script("document.querySelector('[data-guide=\"visitor-form-meet\"]')?.scrollIntoView({block: 'start'})");
            $browser->pause(400)->screenshot("gate-visitor-drawer-parent-$width");
            expect($overflow())->toBeLessThanOrEqual(0);

            $browser->visit('http://localhost:8001/front-desk/visitors/report')->pause(2000)
                ->assertDontSee('Server Error')
                ->assertSee('Visitor report')
                ->assertSee('Dusk Courier')
                ->screenshot("gate-visitor-report-$width");
            expect($overflow())->toBeLessThanOrEqual(0);

            $browser->script("document.querySelector('[data-guide=\"report-list\"]')?.scrollIntoView({block: 'start'}); window.scrollBy(0, -80);");
            $browser->pause(500)->screenshot("gate-visitor-report-list-$width");
        });
    } finally {
        // Only the rows this test wrote.
        Visitor::withTrashed()->whereIn('id', $made)->forceDelete();
    }
})->with('gate-visitor-widths');
