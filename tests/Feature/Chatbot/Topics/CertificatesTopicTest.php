<?php

use App\Models\CharacterCertificate;
use App\Models\TransferCertificate;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The certificate questions (Data/Topics/Certificates.php): TCs and
| character certificates issued in a month, for the roles with the two
| registers. Wednesday 9 September 2026 (the chatbot fixture).
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $this->tc = fn ($student, string $status, ?string $issued, ?int $serial) => TransferCertificate::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id,
        'student_id' => $student->id, 'school_class_id' => $this->six->id, 'section_id' => $this->a->id,
        'format' => 'CBSE', 'status' => $status, 'data' => ['values' => []],
        'serial' => $serial, 'number' => $serial ? 'TC-'.$serial : null, 'issue_date' => $issued,
    ]);

    $this->ask = function (User $user, string $text): ChatReply {
        $this->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    };
});

it('counts the TCs issued this month and the drafts waiting', function () {
    ($this->tc)($this->rahulS, TransferCertificate::ISSUED, '2026-09-03', 1);
    ($this->tc)($this->bela, TransferCertificate::ISSUED, '2026-08-20', 2);
    ($this->tc)($this->chirag, TransferCertificate::DRAFT, null, null);

    $reply = ($this->ask)($this->admin, 'how many TCs issued this month');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:certificate_tc_issued')
        ->and($reply->text)->toContain('1 transfer certificate was issued in September 2026: Rahul Sharma (TC-1)')
        ->and($reply->text)->toContain('1 TC is prepared and waiting to be issued')
        ->and($reply->text)->not->toContain('Bela');

    expect(($this->ask)($this->admin, 'transfer certificates issued last month')->text)->toContain('Bela Singh (TC-2)');
});

it('counts character certificates, and refuses a teacher both registers', function () {
    CharacterCertificate::create([
        'school_id' => $this->school->id, 'academic_session_id' => $this->session->id, 'student_id' => $this->rohan->id,
        'serial' => 1, 'number' => 'CC-1', 'status' => CharacterCertificate::ISSUED, 'issue_date' => '2026-09-02', 'data' => [],
    ]);

    expect(($this->ask)($this->admin, 'character certificates issued this month')->text)->toContain('1 character certificate was issued in September 2026: Rohan Gupta (CC-1)')
        ->and(($this->ask)($this->teacher, 'how many TCs issued this month')->outcome)->toBe(ChatReply::DENIED)
        ->and(($this->ask)($this->teacher, 'character certificates issued this month')->outcome)->toBe(ChatReply::DENIED);
});

it('answers as an AI tool for a month', function () {
    ($this->tc)($this->bela, TransferCertificate::ISSUED, '2026-08-20', 2);

    $run = app(AnswerTools::class)->run($this->admin, false, 'certificate_tc_issued', ['month' => '2026-08']);

    expect($run['ok'])->toBeTrue()->and($run['text'])->toContain('Bela Singh');
});
