<?php

use App\Models\AdmissionApplication;
use App\Models\AdmissionScanPage;
use App\Models\AdmissionSetting;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Admissions\AdmissionFormCatalogue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;

/*
| Online admission on a real browser (ADR-018): the public page and form,
| and the staff register, review (with a scanned form beside it), scan and
| settings screens, at 360 / 768 / 1280, with no sideways scroll.
|
| Against the dev database. Whatever it makes - the settings row, the
| applications, their files, the application-number counter - it removes
| again, so a run leaves nothing behind.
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

it('holds up on the admission screens at every width', function () {
    $hadSetting = AdmissionSetting::query()->exists();
    $classes = SchoolClass::query()->where('is_active', true)->ordered()->limit(4)->pluck('id')->all();
    $session = DB::table('academic_sessions')->orderByDesc('is_current')->first();
    $before = AdmissionApplication::withTrashed()->pluck('id')->all();

    if (! $hadSetting) {
        $setting = AdmissionSetting::create(['school_id' => $session->school_id, 'academic_session_id' => $session->id, 'is_open' => true,
            'instructions' => "Registration fee is collected at the school office.\nThe interaction for Nursery is on Saturdays."]);
        $setting->classes()->sync($classes);
    }

    // A scanned paper form with three fields to check, its page an image of the blank form.
    $scan = AdmissionApplication::create([
        'school_id' => $session->school_id, 'academic_session_id' => $session->id, 'serial' => 99001, 'application_no' => 'APP-TEST-99001',
        'source' => 'OFFLINE', 'status' => 'NEEDS_REVIEW', 'scan_status' => 'DONE', 'read_at' => now(), 'ai_model' => 'claude-opus-5',
        'ai_input_tokens' => 9120, 'ai_output_tokens' => 1480,
        'data' => app(AdmissionFormCatalogue::class)->blank() + ['school_class_id' => $classes[1] ?? $classes[0], 'first_name' => 'Meera', 'last_name' => 'Iyer',
            'dob' => '2019-02-03', 'gender' => 'F', 'contact_mobile' => '9876500001', 'category_code' => 'GEN', 'aadhaar' => '12341234123',
            'father_name' => 'Ravi Iyer', 'father_mobile' => '9876500001', 'mother_name' => 'Lakshmi Iyer'],
        'first_name' => 'Meera', 'last_name' => 'Iyer', 'dob' => '2019-02-03', 'contact_mobile' => '9876500001', 'school_class_id' => $classes[1] ?? $classes[0],
        'flags' => [
            'aadhaar' => ['reason' => 'invalid', 'message' => 'An Aadhaar number has 12 digits.'],
            'father_mobile' => ['reason' => 'medium', 'message' => 'last digit could be 7'],
            'place_of_birth' => ['reason' => 'unreadable', 'message' => 'smudged'],
        ],
        'confirmed' => [],
    ]);
    Storage::disk('local')->put("admissions/{$scan->id}/scan/page-1.png", file_get_contents(__DIR__.'/fixtures/admission-form-page.png'));
    AdmissionScanPage::create(['school_id' => $scan->school_id, 'admission_application_id' => $scan->id, 'position' => 1, 'disk' => 'local',
        'path' => "admissions/{$scan->id}/scan/page-1.png", 'mime' => 'image/png', 'bytes' => 1000, 'original_name' => 'form-page-1.png', 'original_bytes' => 1000]);

    try {
        $this->browse(function (Browser $browser) use ($scan) {
            foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
                $browser->resizeViewport($width, 1100)
                    ->visit('/admission')
                    ->waitForText('Keep these ready')
                    ->pause(400)
                    ->screenshot("admission-landing-{$band}");
                assertNoSidewaysScroll($browser, "Landing at {$width}");

                $browser->visit('/admission/apply')
                    ->waitForText(mb_strtoupper('Start application'))
                    ->pause(500)
                    ->screenshot("admission-apply-1-{$band}");
                assertNoSidewaysScroll($browser, "Apply step 1 at {$width}");
            }

            // Start one application at 360 and walk its steps.
            $browser->resizeViewport(360, 1100)->visit('/admission/apply')->waitForText(mb_strtoupper('Start application'));
            // A fresh number each run: the per-mobile limit is real on the dev cache.
            $mobile = '98'.random_int(10000000, 99999999);
            RateLimiter::clear('admission-start:ip:127.0.0.1');
            $classId = $browser->script('return document.querySelector("select[name=\'form.school_class_id\'] option:nth-child(2)").value;')[0];
            $browser->script(<<<JS
                const w = Livewire.first();
                w.\$set('form.school_class_id', '{$classId}', false);
                w.\$set('form.first_name', 'Aarav', false);
                w.\$set('form.last_name', 'Test', false);
                w.\$set('form.dob', '2021-06-11', false);
                w.\$set('form.gender', 'M', false);
                w.\$set('form.contact_mobile', '{$mobile}', false);
            JS);
            $browser->pause(1200)->press(mb_strtoupper('Start application'))
                ->waitForText(mb_strtoupper('Keep this link to come back later'), 10)
                ->pause(500)
                ->screenshot('admission-apply-2-mobile');
            assertNoSidewaysScroll($browser, 'Apply step 2 at 360');

            // Fill the rest in the database - the steps' validation is the
            // feature tests' business - and look at each later step.
            $application = AdmissionApplication::query()->latest('id')->firstOrFail();
            $application->forceFill(['data' => array_merge($application->data, [
                'category_code' => 'GEN', 'aadhaar' => '123412341234', 'father_name' => 'Rakesh Test', 'father_mobile' => '9810012345',
                'mother_name' => 'Sunita Test', 'permanent_address' => '14 Rajouri Garden', 'permanent_state_code' => 'DL',
                'permanent_district' => 'West Delhi', 'permanent_city' => 'New Delhi', 'permanent_pin' => '110027',
                'emergency_source' => 'FATHER', 'is_single_parent' => true, 'absent_parent' => 'FATHER', 'category_code' => 'OBC',
            ])])->save();

            foreach ([3 => 'parents', 4 => 'address', 7 => 'documents', 8 => 'submit'] as $step => $name) {
                $application->forceFill(['step' => $step])->save();

                foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
                    $browser->resizeViewport($width, 1100)->visit('/admission/apply')->pause(900)
                        ->script('document.querySelector("form fieldset, form section")?.scrollIntoView({ block: "start" })');
                    $browser->pause(300)->screenshot("admission-apply-{$name}-{$band}");
                    assertNoSidewaysScroll($browser, "Step {$name} at {$width}");
                }
            }

            // A real upload from a guest browser: a phone photo in, WebP out.
            $application->forceFill(['step' => 7])->save();
            $browser->resizeViewport(1280, 1100)->visit('/admission/apply')->pause(900)
                ->attach('#doc-STUDENT_PHOTO', __DIR__.'/fixtures/photo.jpg')
                ->waitForText(mb_strtoupper('Uploaded'), 20)
                ->pause(500)
                ->screenshot('admission-apply-uploaded-desktop');
            expect($application->documents()->first()?->mime)->toBe('image/webp');

            // The staff side.
            $browser->loginAs(User::query()->where('email', 'admin@school.test')->firstOrFail());

            foreach (['mobile' => 360, 'tablet' => 768, 'desktop' => 1280] as $band => $width) {
                $browser->resizeViewport($width, 1100)
                    ->visit('/admissions')->waitForText('Applications')->pause(600)->screenshot("admissions-list-{$band}");
                assertNoSidewaysScroll($browser, "Register at {$width}");

                $browser->visit('/admissions/'.$scan->id)->waitForText('Meera Iyer')->pause(900)->screenshot("admissions-review-{$band}");
                assertNoSidewaysScroll($browser, "Review at {$width}");

                $browser->visit('/admissions/scan')->waitForText('Upload one form')->pause(500)->screenshot("admissions-scan-{$band}");
                assertNoSidewaysScroll($browser, "Scan at {$width}");

                $browser->visit('/admissions/settings')->waitForText('Classes open for admission')->pause(500)->screenshot("admissions-settings-{$band}");
                assertNoSidewaysScroll($browser, "Settings at {$width}");
            }

            $browser->resizeViewport(1280, 1100)->visit('/admissions/'.$scan->id)->waitForText('Meera Iyer')->pause(700)
                ->assertSee('3 FIELDS TO CHECK')
                ->script('window.scrollTo(0, 700)');
            $browser->pause(400)->screenshot('admissions-review-fields-desktop');
        });
    } finally {
        // Leave nothing behind.
        $made = AdmissionApplication::withTrashed()->whereNotIn('id', $before)->get();

        foreach ($made as $application) {
            Storage::disk('local')->deleteDirectory("admissions/{$application->id}");
            DB::table('admission_scan_pages')->where('admission_application_id', $application->id)->delete();
            DB::table('admission_documents')->where('admission_application_id', $application->id)->delete();
            DB::table('admission_applications')->where('id', $application->id)->delete();
        }

        if (! $hadSetting) {
            AdmissionSetting::query()->delete();
            DB::table('document_sequences')->where('series', 'ADM_APP')->delete();
        }
    }
});
