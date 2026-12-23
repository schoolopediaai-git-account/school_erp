<?php

use App\Models\Todo;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The to-do question (Data/Topics/Todos.php): the asking person's own list -
| due today, overdue - and never anybody else's items.
|
| Wednesday 9 September 2026 (the chatbot fixture).
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $this->ask = function (User $user, string $text): ChatReply {
        $this->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    };
});

it('gives my items due today and overdue, never another person\'s', function () {
    Todo::factory()->create(['user_id' => $this->teacher->id, 'title' => 'Check science copies', 'due_on' => '2026-09-09']);
    Todo::factory()->create(['user_id' => $this->teacher->id, 'title' => 'Send the PTM list', 'due_on' => '2026-09-07']);
    Todo::factory()->done()->create(['user_id' => $this->teacher->id, 'title' => 'Finished thing', 'due_on' => '2026-09-09']);
    Todo::factory()->create(['user_id' => $this->admin->id, 'title' => 'Admin secret task', 'due_on' => '2026-09-09']);

    $reply = ($this->ask)($this->teacher, 'what is on my to do list today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:todo_due')
        ->and($reply->text)->toContain('2 items not done')
        ->and($reply->text)->toContain('Due today: Check science copies')
        ->and($reply->text)->toContain('Overdue: Send the PTM list (07/09/2026)')
        ->and($reply->text)->not->toContain('Finished thing')
        ->and($reply->text)->not->toContain('Admin secret task');

    expect(($this->ask)($this->admin, 'my overdue tasks')->text)->toContain('Admin secret task')->not->toContain('Check science copies');
});

it('tells the person who hands out tasks how many are still open', function () {
    Todo::factory()->assignedBy($this->admin)->create(['user_id' => $this->teacher->id, 'title' => 'Given task', 'staff_id' => $this->teacher->staff->id]);

    expect(($this->ask)($this->admin, 'my pending tasks')->text)->toContain('Tasks you gave to others still open: 1');
});

it('says an empty list plainly, and answers as an AI tool', function () {
    expect(($this->ask)($this->teacher, 'my pending tasks')->text)->toContain('Your to-do list has nothing left to do.');

    $run = app(AnswerTools::class)->run($this->teacher, false, 'todo_due', []);
    expect($run['ok'])->toBeTrue();
});
