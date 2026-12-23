<?php

use App\Models\ChatLog;
use App\Models\Guardian;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Phrases;
use App\Services\PermissionService;
use App\Support\Access\ParentScope;
use App\Support\Access\RoleAbilities;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/fixture.php';

/*
| The rule engine reads English only (owner, 2026-10-22): with Claude off, a
| Hindi or Hinglish question is asked again in English - logged with the
| language it came in (owner, 2026-11-28: with Claude any language works). The quick buttons each role gets, and parents: they may
| use the assistant, and it answers them only about their own children -
| never a staff data answer.
*/

beforeEach(function () {
    chatbotSchool($this);
    $this->bot = app(ChatbotService::class);

    // Rohan Gupta's parent, with a real login on his family.
    $this->parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    Guardian::create(['school_id' => $this->school->id, 'family_id' => $this->rohan->fresh()->family_id, 'name' => 'Rohan’s father', 'user_id' => $this->parent->id]);
    app(ParentScope::class)->forget();
    app(RoleAbilities::class)->forget();
});

function rolesAsk(User $user, string $text, ?string $route = null): ChatReply
{
    test()->actingAs($user);

    return app(ChatbotService::class)->ask($user, $text, $route);
}

/** @return list<string> */
function quickLabels(User $user, ?string $route = 'dashboard'): array
{
    return array_column(app(ChatbotService::class)->quickQuestions($user, $route), 'label');
}

// ------------------------------------------------------------ language

it('speaks English only', function () {
    expect(Phrases::get('step_by_role', 'en', ['roles' => 'Accountant, Admin']))->toBe('(Done by Accountant, Admin) ')
        ->and(Phrases::get('parent_only'))->toBe('I can answer about your own children only.')
        ->and(Phrases::get('english_only'))->toContain('Please ask your question in English');
});

it('answers an English question in English', function () {
    $reply = rolesAsk($this->teacher, 'who is absent today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->language)->toBe('en')
        ->and($reply->matchedKey)->toBe('intent:absentees_today')
        ->and($reply->text)->not->toMatch('/\p{Devanagari}/u');
});

it('asks for a Hindi or Hinglish question again in English, and leaks nothing', function (string $question, string $code) {
    $reply = rolesAsk($this->teacher, $question);

    expect($reply->outcome)->toBe(ChatReply::CLARIFY)
        ->and($reply->language)->toBe('en')
        ->and($reply->matchedKey)->toBe('english_only')
        ->and($reply->text)->toBe(Phrases::get('english_only'))
        ->and($reply->text)->not->toContain('Rahul', 'Bela', 'Rohan')
        ->and($reply->suggestions)->toBe([])
        ->and($reply->steps)->toBe([]);

    $log = ChatLog::findOrFail($reply->logId);
    expect($log->text)->toBe($question)
        ->and($log->language)->toBe($code)
        ->and($log->outcome)->toBe(ChatReply::CLARIFY);
})->with([
    'Devanagari' => ['आज कौन अनुपस्थित है?', 'hi'],
    'Roman Hindi' => ['aaj kaun absent hai', 'hi-Latn'],
    'Hinglish with a name' => ['Rahul Sharma ka roll number kya hai', 'hi-Latn'],
]);

it('labels the quick buttons in English, with no Devanagari', function () {
    $labels = quickLabels($this->admin);

    expect($labels)->toContain('Who is absent today?')
        ->and(implode(' ', $labels))->not->toMatch('/\p{Devanagari}/u');
});

// ------------------------------------------------------------ role quick buttons

it('gives each role its own quick buttons where the page has none', function () {
    $teacher = chatbotStaffUser($this, Role::where('code', 'teacher')->value('id'));
    $accountant = chatbotStaffUser($this, Role::where('code', 'accountant')->value('id'));
    $clerk = chatbotStaffUser($this, Role::where('code', 'clerk')->value('id'));
    $librarian = chatbotStaffUser($this, Role::where('code', 'librarian')->value('id'));
    $principal = chatbotStaffUser($this, Role::where('code', 'principal')->value('id'));

    expect(quickLabels($teacher))->toContain('How do I mark attendance?', 'How do I enter marks?', 'How do I give homework?', 'Where is my timetable?')
        ->not->toContain('How do I collect fees?');

    expect(quickLabels($accountant))->toContain('How do I collect fees?', 'How do I see the fee dues?', 'How do I see the day’s fee collection?')
        ->not->toContain('How do I mark attendance?');

    expect(quickLabels($clerk))->toContain('How do I check an admission application?', 'How do I print a TC?')
        ->not->toContain('How do I collect fees?');

    expect(quickLabels($librarian))->toContain('How do I give a book?', 'How do I take a book back?');

    expect(quickLabels($principal))->toContain('Who is absent today?', 'How do I see the fee dues?', 'How many students are there?', 'This month’s attendance report');

    // A page with its own set keeps it, whatever the role.
    expect(quickLabels($accountant, 'attendance.index'))->toContain('How do I mark attendance?');
});

it('still filters every role button by the role’s abilities', function () {
    $accountant = chatbotStaffUser($this, Role::where('code', 'accountant')->value('id'));
    app(PermissionService::class)->setMany(Role::findOrFail($accountant->role_id), ['fees.collect'], false, $this->admin);
    app(RoleAbilities::class)->forget();

    expect(quickLabels($accountant))->not->toContain('How do I collect fees?', 'How do I cancel a wrong receipt?')
        ->toContain('How do I see the fee dues?');
});

it('answers every role’s quick buttons', function () {
    // Every help doc, as on a live school: the buttons name real guides.
    config(['chatbot.help_docs' => ['*']]);

    foreach (['teacher', 'accountant', 'clerk', 'receptionist', 'librarian', 'principal', 'admin'] as $code) {
        $user = chatbotStaffUser($this, Role::where('code', $code)->value('id'));

        foreach ($this->bot->quickQuestions($user, 'dashboard') as $quick) {
            $reply = rolesAsk($user, $quick['text'], 'dashboard');

            expect($reply->outcome)->toBeIn([ChatReply::ANSWERED, ChatReply::CLARIFY], $code.': '.$quick['text'].' -> '.$reply->outcome.' '.$reply->matchedKey)
                ->and($reply->matchedKey)->not->toBe('english_only', $quick['text']);
        }
    }
});

// ------------------------------------------------------------ parents

it('gives a parent the four parent buttons and nothing of the staff', function () {
    expect(quickLabels($this->parent, 'students.index'))->toBe(['My child’s attendance', 'Fees due', 'Homework', 'Notices']);
});

it('answers each parent button about the parent’s own child', function () {
    foreach ($this->bot->quickQuestions($this->parent, 'dashboard') as $quick) {
        $reply = rolesAsk($this->parent, $quick['text']);

        expect($reply->matchedKey)->toStartWith('intent:parent_', $quick['text'])
            ->and($reply->outcome)->not->toBe(ChatReply::UNANSWERED, $quick['text']);
    }

    $reply = rolesAsk($this->parent, 'my child attendance');
    expect($reply->matchedKey)->toBe('intent:parent_attendance')
        ->and($reply->text)->toContain('Rohan')
        ->and($reply->text)->not->toContain('Rahul')
        ->and($reply->text)->not->toContain('Bela');
});

it('never lets a parent reach a staff data answer', function () {
    foreach (['how many students', 'who is absent today in 6 A', 'roll number of Rahul Sharma', 'attendance of 6 A today', 'attendance of Bela in August', 'attendance report this month', 'aaj kaun absent hai 6 A', 'Rahul Sharma ka roll number'] as $question) {
        $reply = rolesAsk($this->parent, $question);

        expect($reply->matchedKey ?? '')->not->toBeIn(['intent:student_count', 'intent:absentees_today', 'intent:student_info', 'intent:section_attendance', 'intent:student_attendance', 'intent:open_report'], $question)
            ->and($reply->text)->not->toContain('Rahul', 'Bela', 'Sharma', 'Singh');
    }

    expect(rolesAsk($this->parent, 'how many students'))
        ->outcome->toBe(ChatReply::DENIED)
        ->text->toBe('I can answer about your own children only.');

    // A Hinglish question gets the English-only reply, not a staff answer.
    expect(rolesAsk($this->parent, 'kitne students hain'))
        ->matchedKey->toBe('english_only')
        ->text->toBe(Phrases::get('english_only'));

    // A hand-made key cannot cross over either.
    $log = rolesAsk($this->parent, 'xyz qwerty');
    $tampered = $this->bot->pick($this->parent, $log->logId, 'intent:student_info?student='.$this->rahulS->id.'&fields=rollno');
    expect($tampered->outcome)->toBe(ChatReply::DENIED)
        ->and($tampered->text)->not->toContain('Rahul');

    // ...and staff never reach a parent answer.
    expect($this->bot->pick($this->teacher, rolesAsk($this->teacher, 'xyz qwerty')->logId, 'intent:parent_fees')->outcome)->toBe(ChatReply::DENIED);
});

it('gives a parent without “Ask the school assistant” nothing at all', function () {
    // Settings -> Permissions: the school switches it off for parents.
    app(PermissionService::class)->setMany(Role::findOrFail($this->parent->role_id), ['chatbot.use'], false, $this->admin);
    app(RoleAbilities::class)->forget();

    $reply = rolesAsk($this->parent, 'my child attendance');

    expect($this->bot->canUse($this->parent))->toBeFalse()
        ->and($this->bot->quickQuestions($this->parent, 'dashboard'))->toBe([])
        ->and($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->toBe('The assistant is not switched on for your role. Please ask the admin if you need it.')
        ->and($reply->text)->not->toContain('Rohan');
});
