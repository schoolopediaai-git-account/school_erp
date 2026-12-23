<?php

use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Normalizer;

require_once __DIR__.'/fixture.php';

/*
| Which module topic (Data/Topics) a typed staff question reaches - one
| table over every module, so a new topic that steals another's questions
| shows up here. Null: no topic takes it (the built-in answers and the help
| guide do).
*/

beforeEach(function () {
    chatbotSchool($this);
});

it('sends each question to its own module', function (string $question, ?string $expected) {
    $found = app(DataTopics::class)->detect(false, app(Normalizer::class)->words($question), $question);

    expect($found['name'] ?? null)->toBe($expected);
})->with([
    ['fees due of rahul sharma', 'fee_dues_student'],
    ['fee defaulters of class 6 a', 'fee_dues_class'],
    ['how much fee collected today', 'fee_collection'],
    ['fees collected this month', 'fee_collection'],
    ['show receipt number 12', 'fee_receipt'],
    ['last fees paid by rahul', 'fee_paid_student'],
    ['concession of rahul', 'fee_concession_student'],
    ['marks of rahul in half yearly', 'exam_student_marks'],
    ['toppers of 6 a in annual exam', 'exam_toppers'],
    ['who failed in half yearly in 6 a', 'exam_failing'],
    ['which subjects marks are pending for half yearly', 'exam_marks_pending'],
    ['list of exams this session', 'exam_list'],
    ['my periods today', 'timetable_my_day'],
    ['timetable of 6 a today', 'timetable_section_day'],
    ['which teachers are free now', 'timetable_free_teachers'],
    ['who is class teacher of 6 a', 'academics_class_teacher'],
    ['who teaches maths in 6 a', 'academics_subject_teacher'],
    ['subjects of class 6', 'academics_class_subjects'],
    ['what do i teach', 'academics_my_classes'],
    ['which staff are absent today', 'staff_attendance_day'],
    ['how many teachers are there', 'staff_count'],
    ['details of teacher meena', 'staff_details'],
    ['staff attendance this month', 'staff_attendance_month'],
    ['my attendance this month', 'staff_my_attendance'],
    ['my leave balance', 'leave_balance'],
    ['pending leave requests', 'leave_pending'],
    ['my leave applications', 'leave_my_requests'],
    ['is godan book available', 'library_book_available'],
    ['overdue library books', 'library_overdue'],
    ['books due today', 'library_due_today'],
    ['books issued to rahul', 'library_member_books'],
    ['stock of chalk', 'inventory_item_stock'],
    ['how much chalk is in stock', 'inventory_item_stock'],
    ['items low in stock', 'inventory_low_stock'],
    ['my item requests', 'inventory_my_requests'],
    ['stock waiting for approval', 'inventory_waiting_approval'],
    ['cash in hand balance', 'accounts_cash_bank'],
    ['bank balance today', 'accounts_cash_bank'],
    ['ledger balance of electricity', 'accounts_ledger_balance'],
    ['vouchers pending approval', 'accounts_pending_vouchers'],
    ['day book today', 'accounts_day_book'],
    ['expenses this month', 'accounts_income_expense'],
    ['my payslip', 'payroll_my_payslip'],
    ['salary of meena for september', 'payroll_staff_salary'],
    ['payroll status this month', 'payroll_month_status'],
    ['enquiries today', 'admission_enquiries'],
    ['follow ups due today', 'admission_followups_due'],
    ['pending online admission applications', 'admission_applications_pending'],
    ['how many admissions this session', 'admission_admitted_count'],
    ['visitors today', 'frontdesk_visitors_today'],
    ['open complaints', 'frontdesk_complaints_open'],
    ['latest notices', 'notice_latest'],
    ['notice drafts', 'notice_drafts'],
    ['homework given today in 6 a', 'homework_given'],
    ['homework not done', 'homework_not_done'],
    ['my tasks today', 'todo_due'],
    ['tc issued this month', 'certificate_tc_issued'],
    ['how many pdfs are in the e-library for class 6', 'elibrary_shelf'],
    ['how many books in the e library', 'elibrary_shelf'],
    ['show e-library pdfs of nursery', 'elibrary_shelf'],
    ['which e-library pdfs were opened most this month', 'elibrary_opened'],
    ['when will games open', 'smartclass_coming_soon'],
    // Smart class "what is" questions stay with the help guide (smart-class.md).
    ['what is a general subject in the e-library', null],
    ['what is smart class', null],
    ['how many books are in the library', 'library_summary'],
    // The built-in student answers keep theirs.
    ['who is absent today', null],
    ['attendance of rahul this month', null],
    ['how many students in class 6', null],
    ['roll number of rahul sharma', null],
    ['rahul admission date', null],
]);

it('leaves every "how do I" question to the help guide', function (string $question) {
    // Every help doc, as the live setting reads them.
    config(['chatbot.help_docs' => ['*']]);
    $this->actingAs($this->admin);
    $reply = app(ChatbotService::class)->ask($this->admin, $question);

    expect((string) $reply->matchedKey)->not->toStartWith('intent:fee_')
        ->and((string) $reply->matchedKey)->not->toStartWith('intent:timetable_')
        ->and((string) $reply->matchedKey)->not->toStartWith('intent:inventory_')
        ->and((string) $reply->matchedKey)->not->toStartWith('intent:elibrary_');
})->with(['how do i collect fees', 'how do i make the timetable', 'how do i give items out', 'how do i upload a chapter pdf in the e-library']);
