<?php

use App\Models\Payroll\PayrollLine;
use App\Models\Payroll\PayrollRun;
use App\Models\Payroll\StaffSalaryStructure;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The payroll questions (Data\Topics\Payroll): the month's salary sheet, one
| staff member's salary for payroll.view, and "my payslip" for anyone on the
| staff - their own only, from approved or paid sheets only.
|
| On Wednesday 9 September 2026 (the fixture's day):
|   July 2026    reversed  - the teacher 99,999 (never shown)
|   August 2026  paid on 01/09/2026 - the teacher 30,000, Anita Rao 24,045.16
|   September    draft     - Anita Rao 25,000
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $this->accountant = chatbotStaffUser($this, Role::where('code', 'accountant')->value('id'));
    $this->anita = Staff::factory()->create(['school_id' => $this->school->id, 'first_name' => 'Anita', 'middle_name' => null, 'last_name' => 'Rao']);

    $run = fn (int $month, string $status, array $more = []) => PayrollRun::factory()->month(2026, $month)->create(['school_id' => $this->school->id, 'status' => $status, ...$more]);
    $line = function (PayrollRun $run, Staff $staff, string $net, array $more = []) {
        $structure = StaffSalaryStructure::query()->where('staff_id', $staff->id)->first()
            ?? StaffSalaryStructure::factory()->create(['staff_id' => $staff->id, 'school_id' => $this->school->id]);

        return PayrollLine::factory()->for($run, 'run')->for($structure, 'structure')->create([
            'school_id' => $this->school->id, 'staff_name' => $staff->fullName(), 'designation' => 'TGT',
            'gross_earned' => bcadd($net, '1000', 2), 'total_deductions' => '1000.00', 'net' => $net, ...$more,
        ]);
    };

    $july = $run(7, PayrollRun::STATUS_REVERSED);
    $line($july, $this->teacher->staff, '99999.00');

    $this->august = $run(8, PayrollRun::STATUS_PAID, [
        'paid_on' => '2026-09-01', 'total_gross' => '56045.16', 'total_deductions' => '2000.00', 'total_net' => '54045.16',
    ]);
    $line($this->august, $this->teacher->staff, '30000.00', ['payslip_no' => 'PS/2026-08/001']);
    $line($this->august, $this->anita, '24045.16', ['payslip_no' => 'PS/2026-08/002']);

    $this->september = $run(9, PayrollRun::STATUS_DRAFT, ['total_gross' => '26000.00', 'total_deductions' => '1000.00', 'total_net' => '25000.00']);
    $line($this->september, $this->anita, '25000.00');
});

if (! function_exists('payrollTopicAsk')) {
    function payrollTopicAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    }
}

it('tells the office where this month’s salary sheet stands, in totals', function () {
    $reply = payrollTopicAsk($this->accountant, 'payroll status this month');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:payroll_month_status')
        ->and($reply->text)->toContain('September 2026 is prepared (draft) - not approved yet')
        ->and($reply->text)->toContain('1 staff member, net pay ₹25,000.00')
        ->and($reply->text)->not->toContain('Anita');

    expect(payrollTopicAsk($this->accountant, 'is the salary paid last month')->text)
        ->toContain('August 2026 is paid on 01/09/2026')
        ->toContain('2 staff members, net pay ₹54,045.16');
});

it('gives one staff member’s salary to payroll.view only', function () {
    $reply = payrollTopicAsk($this->accountant, 'net salary of Anita Rao for august');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:payroll_staff_salary')
        ->and($reply->text)->toContain('Anita Rao (TGT) - August 2026: net pay ₹24,045.16')
        ->and($reply->text)->toContain('Paid on 01/09/2026');

    // The latest sheet by default - a draft, said so.
    expect(payrollTopicAsk($this->accountant, 'salary of Anita')->text)
        ->toContain('September 2026: net pay ₹25,000.00')->toContain('still a draft');

    $denied = payrollTopicAsk($this->teacher, 'net salary of Anita Rao for august');
    expect($denied->outcome)->toBe(ChatReply::DENIED)
        ->and($denied->text)->not->toContain('24,045');

    expect(payrollTopicAsk($this->teacher, 'payroll status this month')->outcome)->toBe(ChatReply::DENIED);
});

it('shows "my payslip" to any staff member - their own, never a reversed sheet', function () {
    $reply = payrollTopicAsk($this->teacher, 'my last payslip');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:payroll_my_payslip')
        ->and($reply->text)->toContain('Your payslip for August 2026 (No. PS/2026-08/001): net pay ₹30,000.00')
        ->and($reply->text)->toContain('Paid on 01/09/2026')
        ->and($reply->text)->not->toContain('24,045')
        ->and($reply->text)->not->toContain('Anita');

    expect(payrollTopicAsk($this->teacher, 'my salary for july')->text)
        ->toContain('no payslip for July 2026')->not->toContain('99,999');

    // Anita's September sheet is a draft: no payslip for her yet, and the accountant has none at all.
    expect(payrollTopicAsk($this->accountant, 'my salary this month')->text)->toContain('no payslip');

    // A login with no staff record behind it.
    expect(payrollTopicAsk($this->admin, 'my payslip')->text)->toContain('not linked to a staff record');
});

it('leaves "how do I" questions to the help articles', function () {
    // At most offered as a suggestion (the examples are searchable) - never answered with figures.
    $reply = payrollTopicAsk($this->accountant, 'how do I make the salary sheet');

    expect($reply->outcome === ChatReply::ANSWERED && str_starts_with((string) $reply->matchedKey, 'intent:payroll_'))->toBeFalse()
        ->and($reply->text)->not->toContain('₹');
});

it('answers as an AI tool - the teacher’s own payslip, and no one else’s salary', function () {
    $mine = app(AnswerTools::class)->run($this->teacher, false, 'payroll_my_payslip', ['month' => '2026-08']);

    expect($mine['ok'])->toBeTrue()
        ->and($mine['reply']->text)->toContain('₹30,000.00');

    expect(app(AnswerTools::class)->run($this->teacher, false, 'payroll_staff_salary', ['name' => 'Anita'])['ok'])->toBeFalse();

    $office = app(AnswerTools::class)->run($this->accountant, false, 'payroll_staff_salary', ['name' => 'Anita Rao', 'month' => '2026-08']);
    expect($office['reply']->text)->toContain('₹24,045.16');
});
