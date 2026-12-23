<?php

use App\Models\AcademicSession;
use App\Models\Notice;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\NoticeService;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;

require_once __DIR__.'/../fixture.php';

/*
| The staff notice questions (Data/Topics/Communication.php): the notices on
| the board for the asking member of staff, and - for whoever manages the
| board - the drafts and the ones waiting for their day. A parent's notices
| stay ParentIntents'.
|
| Wednesday 9 September 2026 (the chatbot fixture).
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $this->notice = function (string $title, array $more = [], bool $publish = true): Notice {
        $service = app(NoticeService::class);
        $notice = $service->save(array_merge(['title' => $title, 'audience' => 'ALL', 'publish_on' => '2026-09-09'], $more));

        return $publish ? $service->publish($notice, $this->admin->id) : $notice;
    };

    $this->ask = function (User $user, string $text): ChatReply {
        $this->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    };
});

it('lists the notices on the board for a teacher - only the ones meant for her', function () {
    $this->actingAs($this->admin);
    ($this->notice)('School closes at 12:30 on Saturday');
    ($this->notice)('Office staff meeting', ['audience' => 'OFFICE']);
    ($this->notice)('Still being written', [], false);

    $reply = ($this->ask)($this->teacher, 'latest notices');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:notice_latest')
        ->and($reply->text)->toContain('School closes at 12:30 on Saturday (from 09/09/2026)')
        ->and($reply->text)->not->toContain('Office staff meeting')
        ->and($reply->text)->not->toContain('Still being written');
});

it('says when the board has nothing for the person', function () {
    expect(($this->ask)($this->teacher, 'any notice today')->text)->toBe('There is no notice on the board for you right now.');
});

it('gives the drafts and the waiting notices to the board\'s manager, and refuses a teacher', function () {
    $this->actingAs($this->admin);
    ($this->notice)('Still being written', [], false);
    ($this->notice)('Diwali holidays', ['publish_on' => '2026-10-01']);

    $reply = ($this->ask)($this->admin, 'which notices are drafts');

    expect($reply->matchedKey)->toBe('intent:notice_drafts')
        ->and($reply->text)->toContain('1 in draft: Still being written')
        ->and($reply->text)->toContain('1 waiting to go up: Diwali holidays (on 01/10/2026)');

    expect(($this->ask)($this->teacher, 'which notices are drafts')->outcome)->toBe(ChatReply::DENIED);
});

it('leaves a parent\'s notices to the parent answer', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);

    expect((string) ($this->ask)($parent, 'latest notices')->matchedKey)->not->toStartWith('intent:notice_');
});

it('answers as an AI tool', function () {
    $this->actingAs($this->admin);
    ($this->notice)('Sports day on Friday', ['kind' => 'EVENT', 'event_on' => '2026-09-11']);

    $run = app(AnswerTools::class)->run($this->teacher, false, 'notice_latest', []);

    expect($run['ok'])->toBeTrue()
        ->and($run['text'])->toContain('Sports day on Friday')
        ->and($run['text'])->toContain('event on 11/09/2026');
});

it('gives the drafts and waiting notices of the session picked in the top bar only', function () {
    $this->actingAs($this->admin);
    ($this->notice)('Still being written', [], false);
    ($this->notice)('Diwali holidays', ['publish_on' => '2026-10-01']);

    $old = AcademicSession::create([
        'school_id' => $this->school->id, 'name' => '2024-25',
        'starts_on' => '2024-04-01', 'ends_on' => '2025-03-31', 'is_current' => false,
    ]);
    $this->admin->forceFill(['academic_session_id' => $old->id])->save();
    app(SchoolContext::class)->forget();

    expect(($this->ask)($this->admin, 'which notices are drafts')->text)
        ->toBe('No notice is in draft or waiting to go up.');
});
