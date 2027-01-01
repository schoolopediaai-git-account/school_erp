<?php

use App\Models\FeePlan;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\Student;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\FeeCalculationService;
use App\Services\FeeCollectionService;
use App\Services\FeeLedgerService;
use App\Services\FeeStructureService;
use App\Support\Chatbot\ChatReply;
use App\Support\Fees\Money;

require_once __DIR__.'/../fixture.php';

/*
| The fee questions, on the chatbot school of 9 September 2026.
|
| Quarterly tuition: Class VI ₹48,000 a year (₹12,000 a quarter), Class VII
| ₹40,000 (₹10,000). Quarters fall due 20 Apr, 20 Jul, 20 Oct and 20 Jan, so
| on 9 September two quarters are late for whoever has not paid.
|
|   Rahul Sharma (VI A) paid ₹24,000 on 20 Apr and ₹12,000 today
|                                               - not late, ₹12,000 left
|   Rohan Gupta  (VI A) paid ₹12,000 on 20 Apr  - late, ₹36,000 left
|   Rahul Verma  (VI A) nothing paid            - late, ₹48,000
|   Bela Singh   (VI B) nothing paid            - late, ₹48,000
|   Chirag Rao   (VII A) nothing paid           - late, ₹40,000
*/

beforeEach(function () {
    chatbotSchool($this);
    $this->actingAs($this->admin);

    $fees = app(FeeStructureService::class);
    $fees->saveHead(['code' => 'TUI', 'name' => 'Tuition', 'kind_code' => 'TUITION']);
    $plan = $fees->savePlan(['code' => 'QTR', 'name' => 'Quarterly', 'cycle' => FeePlan::QUARTERLY]);
    $fees->generateInstalments($plan, $this->session, '2026-04-20', graceDays: 7);

    foreach ([[$this->six, 'MIDDLE', 48000], [$this->seven, 'SENIOR', 40000]] as [$class, $code, $yearly]) {
        $structure = $fees->saveStructure(['code' => $code, 'name' => $code, 'fee_plan_id' => $plan->id]);
        $version = $fees->draftVersion($structure, '2026-04-01');
        $fees->setLines($version, [['head_code' => 'TUI', 'amount' => $yearly]]);
        $fees->setScopes($version, [['school_class_id' => $class->id]]);
        $fees->publish($version);
    }

    $ledger = app(FeeLedgerService::class);

    foreach ([$this->rahulS, $this->rohan, $this->rahulV, $this->bela, $this->chirag] as $student) {
        $ledger->raiseDemands($ledger->assignByScope($student, '2026-04-01'), '2026-04-01');
    }

    $collect = app(FeeCollectionService::class);
    // Paid on time, so no late fee is in any figure below.
    $this->rohanReceipt = $collect->collect($this->rohan, 12000, ['on' => '2026-04-20']);
    $collect->collect($this->rahulS, 24000, ['on' => '2026-04-20']);
    $this->rahulReceipt = $collect->collect($this->rahulS, 12000, ['on' => '2026-09-09']);

    $this->accountant = chatbotStaffUser($this, Role::where('code', 'accountant')->value('id'));
});

$ask = function (User $user, string $text): ChatReply {
    test()->actingAs($user);

    return app(ChatbotService::class)->ask($user, $text);
};

it('answers a student’s dues for the fee desk', function () use ($ask) {
    $reply = $ask($this->accountant, 'fees due of Rohan Gupta');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:fee_dues_student')
        ->and($reply->text)->toContain('Rohan Gupta (VI / A)')
        ->and($reply->text)->toContain('is late')        // Q2, with its late fee worked out to today
        ->and($reply->text)->toContain('Total outstanding this session: '.Money::rupees(app(FeeCalculationService::class)->quote($this->rohan)['total']))
        ->and(collect($reply->links)->pluck('label')->all())->toContain('Open Rohan’s fee record');

    $paid = $ask($this->accountant, 'fee balance of Rahul Sharma');
    expect($paid->text)->toContain('Nothing is due today', 'Total outstanding this session: ₹12,000.00', 'due on 20/01/2027');
});

it('lists the late payers of a class, a section and the school', function () use ($ask) {
    $school = $ask($this->accountant, 'fee defaulters');

    expect($school->outcome)->toBe(ChatReply::ANSWERED)
        ->and($school->matchedKey)->toBe('intent:fee_dues_class')
        ->and($school->text)->toContain('4 students are late')
        ->and($school->text)->toContain('₹1,72,000.00')
        ->and($school->text)->toContain('Rohan Gupta', 'Rahul Verma', 'Bela Singh', 'Chirag Rao')
        ->and($school->text)->not->toContain('Rahul Sharma');

    $section = $ask($this->accountant, 'who has not paid fees in class 6 A');
    expect($section->matchedKey)->toBe('intent:fee_dues_class')
        ->and($section->text)->toContain('2 students are late')
        ->and($section->text)->toContain('₹84,000.00')
        ->and($section->text)->not->toContain('Bela');
});

it('shows a class teacher with Fee dues only their own students', function () use ($ask) {
    $teacher = chatbotTeacherWith($this, ['fees.dues']);

    $reply = $ask($teacher, 'fee defaulters');
    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('Your classes')
        ->and($reply->text)->toContain('Rohan Gupta', 'Rahul Verma')
        ->and($reply->text)->not->toContain('Bela', 'Chirag');

    expect($ask($teacher, 'fee dues of Bela Singh')->text)->not->toContain('₹48,000')
        ->and($ask($teacher, 'fee defaulters of class 7')->text)->toBe('That class is not one of yours.');

    // A receipt of their own class's student is shown.
    expect($ask($teacher, 'receipt number '.$this->rohanReceipt->receipt_no)->text)->toContain('Rohan Gupta');
});

it('adds up the money collected on a day and in a month', function () use ($ask) {
    $today = $ask($this->accountant, 'how much fee collected today');

    expect($today->outcome)->toBe(ChatReply::ANSWERED)
        ->and($today->matchedKey)->toBe('intent:fee_collection')
        ->and($today->text)->toContain('₹12,000.00 collected in 1 receipt');

    expect($ask($this->accountant, 'fee collection this month')->text)->toContain('September 2026', '₹12,000.00 collected in 1 receipt')
        ->and($ask($this->accountant, 'fee collection in April')->text)->toContain('April 2026', '₹36,000.00 collected in 2 receipts')
        ->and($ask($this->accountant, 'fees collected yesterday')->text)->toContain('no fees were collected');
});

it('finds a receipt by its number', function () use ($ask) {
    $no = $this->rahulReceipt->receipt_no;
    $reply = $ask($this->accountant, 'receipt number '.$no);

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:fee_receipt')
        ->and($reply->text)->toContain('Receipt '.$no, 'Rahul Sharma', '₹12,000.00', '09/09/2026');

    // Just the running number finds it too.
    $short = (string) (int) substr($no, -5);
    expect($ask($this->accountant, 'show receipt no '.$short)->text)->toContain('Receipt '.$no);
    expect($ask($this->accountant, 'receipt number 99999')->text)->toContain('No receipt has the number');
});

it('tells what a student has paid and their concessions', function () use ($ask) {
    $paid = $ask($this->accountant, 'last fee payment of Rohan Gupta');

    expect($paid->matchedKey)->toBe('intent:fee_paid_student')
        ->and($paid->text)->toContain('Paid this session: ₹12,000.00 in 1 receipt')
        ->and($paid->text)->toContain($this->rohanReceipt->receipt_no);

    $concession = $ask($this->accountant, 'fee concession of Rohan Gupta');
    expect($concession->outcome)->toBe(ChatReply::ANSWERED)
        ->and($concession->matchedKey)->toBe('intent:fee_concession_student')
        ->and($concession->text)->toContain('No concession this session');
});

it('refuses a role without the fee abilities', function () use ($ask) {
    // The shipped teacher role holds neither Fee dues nor Collect fees.
    foreach (['fees due of Rohan Gupta', 'fee defaulters', 'fee collection today', 'receipt number 1'] as $question) {
        expect($ask($this->teacher, $question)->outcome)->toBe(ChatReply::DENIED);
    }

    // Collect fees alone: a student's dues yes, the class list no.
    $cashier = chatbotStaffUser($this, chatbotRole('cashier', ['fees.collect', 'students.all']));
    expect($ask($cashier, 'fees due of Rohan Gupta')->outcome)->toBe(ChatReply::ANSWERED)
        ->and($ask($cashier, 'fee defaulters')->outcome)->toBe(ChatReply::DENIED);
});

it('shows a parent the receipts of their own children only', function () use ($ask) {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $this->rohan->fresh()->family_id, 'name' => 'Rohan’s father', 'user_id' => $parent->id]);

    $reply = $ask($parent, 'my fee receipts');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:fee_parent_receipts')
        ->and($reply->text)->toContain('Rohan Gupta', '₹12,000.00', $this->rohanReceipt->receipt_no)
        ->and($reply->text)->not->toContain('Rahul', $this->rahulReceipt->receipt_no);

    // "Fees due" is still the parent's own fees answer, not this topic's.
    expect($ask($parent, 'fees due')->matchedKey)->toBe('intent:parent_fees');

    // A staff fee question never runs for a parent.
    expect(app(AnswerTools::class)->run($parent, true, 'fee_dues_class', [])['ok'])->toBeFalse();
});

it('answers as an AI tool through the same scope', function () {
    $this->actingAs($this->accountant);
    $out = app(AnswerTools::class)->run($this->accountant, false, 'fee_dues_class', ['class_id' => $this->six->id, 'section_id' => $this->a->id]);

    expect($out['ok'])->toBeTrue()
        ->and($out['text'])->toContain('2 students are late', '₹84,000.00');

    $collection = app(AnswerTools::class)->run($this->accountant, false, 'fee_collection', ['month' => '2026-04']);
    expect($collection['text'])->toContain('₹36,000.00');

    expect(app(AnswerTools::class)->run($this->teacher, false, 'fee_collection', ['date' => 'today'])['ok'])->toBeFalse();
});

it('leaves a “how do I” fee question to the help articles', function () use ($ask) {
    $reply = $ask($this->accountant, 'how do I collect fees');

    expect((string) $reply->matchedKey)->not->toStartWith('intent:fee_');
});
