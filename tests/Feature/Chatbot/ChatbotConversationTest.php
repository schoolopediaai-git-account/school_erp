<?php

use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/fixture.php';

/*
| A chat remembers what it has been about (Conversation): "and his father?"
| means the last student, "and 6 B?" the last question for another section -
| and every follow-up is still answered under the asker's own scope. An
| admission number typed names a student exactly.
*/

beforeEach(function () {
    chatbotSchool($this);
    app(ChatbotService::class)->forgetConversation();
});

if (! function_exists('conversationAsk')) {
    function conversationAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }
}

it('reads "his" as the student the last answer was about', function () {
    conversationAsk($this->admin, 'Rahul Sharma attendance this month');
    $reply = conversationAsk($this->admin, 'and his father name');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:student_info')
        ->and($reply->text)->toContain('Rahul Sharma')
        ->and($reply->text)->toContain('Father: Mahesh Sharma');
});

it('asks the last question again for what a short follow-up names', function () {
    $first = conversationAsk($this->admin, 'who is absent today in 6 A');
    $again = conversationAsk($this->admin, 'and 6 B?');

    expect($first->text)->toContain('Rahul Sharma')
        ->and($again->matchedKey)->toBe('intent:absentees_today')
        ->and($again->text)->toContain('Bela Singh')
        ->and($again->text)->not->toContain('Rahul Sharma');
});

it('reads a name typed after "Which student?" as the answer to it', function () {
    $ask = conversationAsk($this->admin, 'father name');
    $reply = conversationAsk($this->admin, 'Bela Singh');

    expect($ask->outcome)->toBe(ChatReply::CLARIFY)
        ->and($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('Father of Bela');
});

it('forgets the chat when it is cleared', function () {
    conversationAsk($this->admin, 'Rahul Sharma attendance this month');
    app(ChatbotService::class)->forgetConversation();
    $reply = conversationAsk($this->admin, 'and his father name');

    expect($reply->text)->not->toContain('Mahesh Sharma');
});

it('re-checks a remembered student against the asker\'s classes', function () {
    // The teacher is class teacher of VI A only; Bela is in VI B.
    session(['chatbot.conversation' => ['key' => 'intent:student_info', 'student' => $this->bela->id, 'at' => now()->getTimestamp()]]);
    $reply = conversationAsk($this->teacher, 'and her father name');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->not->toContain('Father of Bela');
});

it('finds a student by admission number, inside the asker\'s classes only', function () {
    $number = (string) $this->bela->admission_no;
    $admin = conversationAsk($this->admin, $number.' whose admission number is this');

    app(ChatbotService::class)->forgetConversation();
    $teacher = conversationAsk($this->teacher, 'who is '.$number);

    expect($admin->outcome)->toBe(ChatReply::ANSWERED)
        ->and($admin->text)->toContain('Bela Singh')
        ->and($teacher->text)->not->toContain('Bela Singh');
});
