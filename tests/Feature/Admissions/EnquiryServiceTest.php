<?php

use App\Exceptions\DomainRefusal;
use App\Jobs\SendEnquiryReminders;
use App\Models\AdmissionApplication;
use App\Models\AdmissionEnquiry;
use App\Models\AdmissionEnquiryFollowUp;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AppAlert;
use App\Notifications\EnquiryFollowUpsDue;
use App\Services\ApplicationConversionService;
use App\Services\EnquiryService;
use App\Services\OnlineAdmissionService;
use App\Support\Push\Notify;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/EnquiryHelpers.php';

/*
| EnquiryService (M23-17, M23-18, M23-22, M23-23, M23-26): the status rules,
| insert-only follow ups, the same mobile seen before, the application made
| from an enquiry and what its approval or rejection does, the morning
| reminder, and the report's counts.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-11 10:00'));
    enquirySetup($this);
    $this->service = app(EnquiryService::class);
});

function followUpData(array $overrides = []): array
{
    return array_merge([
        'followed_on' => today()->toDateString(),
        'mode_code' => 'PHONE',
        'note' => 'Called the father.',
        'status' => null,
        'next_follow_up_on' => null,
        'reject_reason_code' => null,
        'reject_note' => null,
    ], $overrides);
}

it('starts a new enquiry as New, in the given session, with codes for its lists', function () {
    $enquiry = makeEnquiry(['reference_code' => 'PARENT', 'next_follow_up_on' => '2026-10-13']);

    expect($enquiry->status)->toBe(AdmissionEnquiry::NEW)
        ->and($enquiry->academic_session_id)->toBe($this->session->id)
        ->and($enquiry->source_code)->toBe('NEWSPAPER')
        ->and($enquiry->reference_code)->toBe('PARENT')
        ->and($enquiry->next_follow_up_on->toDateString())->toBe('2026-10-13')
        ->and($enquiry->created_by)->toBe($this->admin->id);
});

it('refuses an enquiry without the needed fields, a bad mobile, or a future date', function () {
    expect(fn () => makeEnquiry(['child_name' => '', 'guardian_name' => '', 'source_code' => '', 'school_class_id' => null]))
        ->toThrow(ValidationException::class);

    try {
        makeEnquiry(['mobile' => '12345', 'enquired_on' => '2026-10-20', 'source_code' => 'NOPE']);
        $this->fail('should not save');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKeys(['mobile', 'enquired_on', 'source_code']);
    }

    expect(AdmissionEnquiry::query()->count())->toBe(0);
});

it('keeps only the last 10 digits of a mobile typed with +91 or spaces', function () {
    $enquiry = makeEnquiry(['mobile' => '+91 98100 12345']);

    expect($enquiry->mobile)->toBe('9810012345');
});

it('moves New to Follow up on the first follow up, and records who and when', function () {
    $enquiry = makeEnquiry();

    $row = $this->service->followUp($enquiry, followUpData(['next_follow_up_on' => '2026-10-15']), $this->receptionist->id);

    expect($row->status_from)->toBe('NEW')
        ->and($row->status_to)->toBe('FOLLOW_UP')
        ->and($row->user_id)->toBe($this->receptionist->id)
        ->and($row->mode_code)->toBe('PHONE')
        ->and($enquiry->fresh()->status)->toBe('FOLLOW_UP')
        ->and($enquiry->fresh()->next_follow_up_on->toDateString())->toBe('2026-10-15');

    // A second talk without a new stage keeps it, and an empty next date means no more calls.
    $second = $this->service->followUp($enquiry, followUpData(['mode_code' => 'WHATSAPP']), $this->receptionist->id);

    expect($second->status_to)->toBeNull()
        ->and($enquiry->fresh()->status)->toBe('FOLLOW_UP')
        ->and($enquiry->fresh()->next_follow_up_on)->toBeNull()
        ->and($enquiry->followUps()->count())->toBe(2);
});

it('lets a follow up choose Registered straight from New', function () {
    $enquiry = makeEnquiry();

    $this->service->followUp($enquiry, followUpData(['status' => 'REGISTRATION']), $this->admin->id);

    expect($enquiry->fresh()->status)->toBe('REGISTRATION');
});

it('needs a reason to mark Not joining, and a note when the reason is Other', function () {
    $enquiry = makeEnquiry(['next_follow_up_on' => '2026-10-12']);

    expect(fn () => $this->service->followUp($enquiry, followUpData(['status' => 'REJECTED']), $this->admin->id))
        ->toThrow(ValidationException::class);

    try {
        $this->service->followUp($enquiry, followUpData(['status' => 'REJECTED', 'reject_reason_code' => 'OTHER']), $this->admin->id);
        $this->fail('should ask for a note');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('reject_note');
    }

    expect($enquiry->fresh()->status)->toBe('NEW')
        ->and(AdmissionEnquiryFollowUp::query()->count())->toBe(0);

    $this->service->followUp($enquiry, followUpData(['status' => 'REJECTED', 'reject_reason_code' => 'OTHER', 'reject_note' => 'Moving to Pune']), $this->admin->id);

    $fresh = $enquiry->fresh();
    expect($fresh->status)->toBe('REJECTED')
        ->and($fresh->reject_reason_code)->toBe('OTHER')
        ->and($fresh->reject_note)->toBe('Moving to Pune')
        ->and($fresh->next_follow_up_on)->toBeNull()
        ->and($fresh->followUps()->first()->note)->toContain('Moving to Pune');
});

it('takes a family back from Not joining to Follow up, clearing the reason', function () {
    $enquiry = makeEnquiry();
    $this->service->followUp($enquiry, followUpData(['status' => 'REJECTED', 'reject_reason_code' => 'FEES_HIGH']), $this->admin->id);

    $this->service->followUp($enquiry, followUpData(['status' => 'FOLLOW_UP', 'note' => 'They came back.', 'next_follow_up_on' => '2026-10-14']), $this->admin->id);

    $fresh = $enquiry->fresh();
    expect($fresh->status)->toBe('FOLLOW_UP')
        ->and($fresh->reject_reason_id)->toBeNull()
        ->and($fresh->next_follow_up_on->toDateString())->toBe('2026-10-14')
        ->and($fresh->followUps()->pluck('status_to')->all())->toBe(['FOLLOW_UP', 'REJECTED']);
});

it('never lets a follow up choose Admitted, or go before itself', function () {
    $enquiry = makeEnquiry();

    expect(fn () => $this->service->followUp($enquiry, followUpData(['status' => 'ADMISSION']), $this->admin->id))->toThrow(ValidationException::class)
        ->and(fn () => $this->service->followUp($enquiry, followUpData(['note' => '']), $this->admin->id))->toThrow(ValidationException::class)
        ->and(fn () => $this->service->followUp($enquiry, followUpData(['next_follow_up_on' => '2026-10-01']), $this->admin->id))->toThrow(ValidationException::class)
        ->and(fn () => $this->service->followUp($enquiry, followUpData(['followed_on' => '2026-10-12']), $this->admin->id))->toThrow(ValidationException::class);
});

it('never changes or removes a follow up', function () {
    $row = $this->service->followUp(makeEnquiry(), followUpData(), $this->admin->id);

    expect(fn () => $row->update(['note' => 'changed']))->toThrow(LogicException::class)
        ->and(fn () => $row->delete())->toThrow(LogicException::class)
        ->and($row->fresh()->note)->toBe('Called the father.');
});

it('does not change the stage when the enquiry is edited', function () {
    $enquiry = makeEnquiry();
    $this->service->followUp($enquiry, followUpData(['status' => 'REGISTRATION']), $this->admin->id);

    $saved = $this->service->save($enquiry->fresh(), enquiryData(['child_name' => 'Aarav S', 'source_code' => 'SOCIAL']), $this->admin->id);

    expect($saved->status)->toBe('REGISTRATION')
        ->and($saved->child_name)->toBe('Aarav S')
        ->and($saved->source_code)->toBe('SOCIAL');
});

it('finds the earlier enquiry with the same mobile, never the one being edited', function () {
    $first = makeEnquiry(['child_name' => 'Older child', 'enquired_on' => '2026-09-01']);

    expect($this->service->previousWithMobile('9810012345')?->id)->toBe($first->id)
        ->and($this->service->previousWithMobile('+91 98100-12345')?->id)->toBe($first->id)
        ->and($this->service->previousWithMobile('9810012345', $first->id))->toBeNull()
        ->and($this->service->previousWithMobile('98100'))->toBeNull()
        ->and($this->service->previousWithMobile('9999999999'))->toBeNull();

    $second = makeEnquiry(['child_name' => 'Younger child']);
    expect($this->service->previousWithMobile('9810012345', $first->id)?->id)->toBe($second->id);
});

it('makes an application filled from the enquiry, and moves it to Registered', function () {
    $enquiry = makeEnquiry(['child_name' => 'Aarav Kumar Sharma']);

    $application = $this->service->makeApplication($enquiry, $this->admin->id);

    expect($application->source)->toBe(AdmissionApplication::ENQUIRY)
        ->and($application->status)->toBe(AdmissionApplication::NEEDS_REVIEW)
        ->and($application->academic_session_id)->toBe($this->session->id)
        ->and($application->school_class_id)->toBe($this->six->id)
        ->and($application->first_name)->toBe('Aarav')
        ->and($application->last_name)->toBe('Kumar Sharma')
        ->and($application->contact_mobile)->toBe('9810012345')
        ->and($application->data['father_name'])->toBe('Rakesh Sharma')
        ->and($application->application_no)->toStartWith('APP-2026-');

    $fresh = $enquiry->fresh();
    expect($fresh->status)->toBe('REGISTRATION')
        ->and($fresh->admission_application_id)->toBe($application->id)
        ->and($fresh->followUps()->first()->status_to)->toBe('REGISTRATION');

    expect(fn () => $this->service->makeApplication($fresh, $this->admin->id))->toThrow(DomainRefusal::class);
});

it('marks the enquiry Admitted when its application is approved', function () {
    $enquiry = makeEnquiry();
    $application = $this->service->makeApplication($enquiry, $this->admin->id);

    // The office completes the form and uploads the documents, then approves.
    $conversion = app(ApplicationConversionService::class);
    $conversion->saveReview($application, admissionAnswers(), $this->admin->id);
    $online = app(OnlineAdmissionService::class);
    foreach (['STUDENT_PHOTO', 'FATHER_PHOTO', 'MOTHER_PHOTO', 'FAMILY_PHOTO'] as $code) {
        $online->attachDocument($application->fresh(), $code, admissionImage(strtolower($code).'.jpg'), $this->admin->id, byStaff: true);
    }
    foreach (['BIRTH_CERTIFICATE', 'AADHAAR', 'ADDRESS_PROOF', 'TC', 'LAST_MARKSHEET'] as $code) {
        $online->attachDocument($application->fresh(), $code, admissionPdf(strtolower($code).'.pdf'), $this->admin->id, byStaff: true);
    }

    $student = $conversion->approve($application->fresh(), ['section_id' => $this->section->id], $this->admin->id);

    $fresh = $enquiry->fresh();
    expect($fresh->status)->toBe('ADMISSION')
        ->and($fresh->student_id)->toBe($student->id)
        ->and($fresh->next_follow_up_on)->toBeNull()
        ->and($fresh->followUps()->first()->status_to)->toBe('ADMISSION');

    // Admitted is the end: no more follow ups, no remove.
    expect(fn () => $this->service->followUp($fresh, followUpData(), $this->admin->id))->toThrow(DomainRefusal::class)
        ->and(fn () => $this->service->remove($fresh))->toThrow(DomainRefusal::class);
});

it('only writes a note when the application is rejected', function () {
    $enquiry = makeEnquiry();
    $application = $this->service->makeApplication($enquiry, $this->admin->id);

    app(ApplicationConversionService::class)->reject($application, 'Documents were not given.', $this->admin->id);

    $fresh = $enquiry->fresh();
    expect($fresh->status)->toBe('REGISTRATION')
        ->and($fresh->followUps()->first()->note)->toContain('Documents were not given.')
        ->and($fresh->followUps()->first()->status_to)->toBeNull();
});

it('removes softly, keeping the row', function () {
    $enquiry = makeEnquiry();

    $this->service->remove($enquiry);

    expect(AdmissionEnquiry::query()->count())->toBe(0)
        ->and(AdmissionEnquiry::withTrashed()->count())->toBe(1);
});

it('counts follow ups due today and missed, open enquiries only', function () {
    makeEnquiry(['next_follow_up_on' => '2026-10-11', 'mobile' => '9810000001']);
    makeEnquiry(['next_follow_up_on' => '2026-10-11', 'mobile' => '9810000002']);
    makeEnquiry(['enquired_on' => '2026-10-01', 'next_follow_up_on' => '2026-10-05', 'mobile' => '9810000003']);
    makeEnquiry(['next_follow_up_on' => '2026-10-20', 'mobile' => '9810000004']);
    $rejected = makeEnquiry(['next_follow_up_on' => '2026-10-11', 'mobile' => '9810000005']);
    $this->service->followUp($rejected, followUpData(['status' => 'REJECTED', 'reject_reason_code' => 'TOO_FAR']), $this->admin->id);

    expect($this->service->due())->toBe(['today' => 2, 'late' => 1])
        ->and($this->service->filtered(['due' => 'today'])->count())->toBe(2)
        ->and($this->service->filtered(['due' => 'late'])->count())->toBe(1);
});

it('reminds each assigned member of staff once a day, however often it runs', function () {
    $ashaUser = User::factory()->create(['role_id' => Role::where('code', 'receptionist')->value('id')]);
    $asha = enquiryStaff('Asha', $ashaUser);
    $noLogin = enquiryStaff('Binu');

    makeEnquiry(['assigned_staff_id' => $asha->id, 'next_follow_up_on' => '2026-10-11', 'mobile' => '9810000001']);
    makeEnquiry(['assigned_staff_id' => $asha->id, 'enquired_on' => '2026-10-01', 'next_follow_up_on' => '2026-10-02', 'mobile' => '9810000002']);
    makeEnquiry(['assigned_staff_id' => $noLogin->id, 'next_follow_up_on' => '2026-10-11', 'mobile' => '9810000003']);

    foreach (range(1, 5) as $run) {
        (new SendEnquiryReminders)->handle($this->service);
    }

    $reminders = fn () => $ashaUser->notifications()->where('type', EnquiryFollowUpsDue::class);

    expect($reminders()->count())->toBe(1);
    $note = $reminders()->sole();
    expect($note->type)->toBe(EnquiryFollowUpsDue::class)
        ->and($note->data['today'])->toBe(1)
        ->and($note->data['late'])->toBe(1)
        ->and($note->data['on'])->toBe('2026-10-11')
        ->and($note->data['url'])->toContain('/admissions/enquiries?due=today')
        ->and($note->data)->not->toHaveKey('category');

    // The push opens the app's Assigned screen on its Enquiries tab.
    $push = (new EnquiryFollowUpsDue(1, 1, $asha->id, '2026-10-11'))->toFcm($ashaUser);
    expect($push['route'])->toBe('/assigned')
        ->and($push['type'])->toBe('admissions.enquiries.due')
        ->and($push['extra']['tab'])->toBe('enquiries')
        ->and($push['extra'])->not->toHaveKey('category')
        ->and($push['title'])->toBe('1 follow up today');

    // The next morning, again once.
    $this->travelTo(Carbon::parse('2026-10-12 08:00'));
    expect($this->service->remindAssigned())->toBe(1)
        ->and($this->service->remindAssigned())->toBe(0)
        ->and($reminders()->count())->toBe(2);
});

it('tells the person an enquiry is given to, once, and not when they give it to themselves', function () {
    $ashaUser = User::factory()->create(['role_id' => Role::where('code', 'receptionist')->value('id')]);
    $asha = enquiryStaff('Asha', $ashaUser);
    $binu = enquiryStaff('Binu', $this->receptionist);
    $assigned = fn (User $user) => $user->notifications()->where('type', AppAlert::class)->get()
        ->filter(fn ($n) => ($n->data['kind'] ?? null) === 'admissions.enquiries.assigned');

    $enquiry = makeEnquiry(['assigned_staff_id' => $asha->id]);

    expect($assigned($ashaUser))->toHaveCount(1);
    $note = $assigned($ashaUser)->first();
    expect($note->data['title'])->toBe('New enquiry to follow up')
        ->and($note->data['body'])->toContain('Aarav Sharma')
        ->and($note->data['body'])->toContain('9810012345')
        ->and($note->data['url'])->toContain('/admissions/enquiries?assigned='.$asha->id)
        ->and($note->data['tab'])->toBe('enquiries')
        ->and($note->data)->not->toHaveKey('category');

    // Saved again with the same person: no second message.
    $this->service->save($enquiry, enquiryData(['assigned_staff_id' => $asha->id]), $this->admin->id);
    expect($assigned($ashaUser))->toHaveCount(1);

    // Given to Binu by Binu's own login: nobody is told.
    $this->service->save($enquiry->fresh(), enquiryData(['assigned_staff_id' => $binu->id]), $this->receptionist->id);
    expect($assigned($this->receptionist))->toHaveCount(0);

    // Given back to Asha: told again.
    $this->service->save($enquiry->fresh(), enquiryData(['assigned_staff_id' => $asha->id]), $this->admin->id);
    expect($assigned($ashaUser))->toHaveCount(2);
});

it('leaves enquiry notifications out of the app\'s Notifications list and its unread count', function () {
    $ashaUser = User::factory()->create(['role_id' => Role::where('code', 'receptionist')->value('id')]);
    $asha = enquiryStaff('Asha', $ashaUser);

    makeEnquiry(['assigned_staff_id' => $asha->id, 'mobile' => '9810000001']);
    makeEnquiry(['assigned_staff_id' => $asha->id, 'mobile' => '9810000002', 'child_name' => 'Meera Iyer']);
    Notify::make('notice.published')->title('Holiday')->body('School shut on Monday.')->send($ashaUser);

    Sanctum::actingAs($ashaUser, []);

    $all = $this->getJson('/api/v1/notifications')->assertOk();
    expect($all->json('meta.total'))->toBe(1)
        ->and($all->json('meta.unread'))->toBe(1)
        ->and($all->json('data.*.kind'))->toBe(['notice.published'])
        ->and(array_keys($all->json('meta')))->toBe(['current_page', 'last_page', 'per_page', 'total', 'unread']);

    // Mark all read on the list: the enquiry ones wait for the Assigned screen.
    $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('message', 'Marked 1 notification read.');
    expect($ashaUser->unreadNotifications()->count())->toBe(2);
});

it('reports enquiries, registrations and admissions by source, and why families said no', function () {
    makeEnquiry(['source_code' => 'NEWSPAPER', 'mobile' => '9810000001']);
    $registered = makeEnquiry(['source_code' => 'NEWSPAPER', 'mobile' => '9810000002']);
    $this->service->followUp($registered, followUpData(['status' => 'REGISTRATION']), $this->admin->id);
    $no = makeEnquiry(['source_code' => 'SOCIAL', 'mobile' => '9810000003']);
    $this->service->followUp($no, followUpData(['status' => 'REJECTED', 'reject_reason_code' => 'FEES_HIGH']), $this->admin->id);
    $no2 = makeEnquiry(['source_code' => 'SOCIAL', 'mobile' => '9810000004']);
    $this->service->followUp($no2, followUpData(['status' => 'REJECTED', 'reject_reason_code' => 'FEES_HIGH']), $this->admin->id);

    $report = $this->service->report([]);
    $bySource = collect($report['sources'])->keyBy('code');

    expect($bySource['NEWSPAPER'])->toMatchArray(['enquiries' => 2, 'registered' => 1, 'admitted' => 0])
        ->and($bySource['SOCIAL'])->toMatchArray(['enquiries' => 2, 'registered' => 0, 'rejected' => 2])
        ->and($bySource['HOARDING']['enquiries'])->toBe(0)
        ->and($report['totals'])->toBe(['enquiries' => 4, 'registered' => 1, 'admitted' => 0, 'rejected' => 2])
        ->and($report['reasons'])->toBe([['label' => 'Fees too high', 'count' => 2]])
        ->and(EnquiryService::percent(1, 4))->toBe(25)
        ->and(EnquiryService::percent(0, 0))->toBeNull();

    // The same numbers as the list.
    expect($this->service->filtered([])->count())->toBe($report['totals']['enquiries']);
});
