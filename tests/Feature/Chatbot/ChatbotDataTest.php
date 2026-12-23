<?php

use App\Models\ActivityLog;
use App\Models\ChatLog;
use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Phrases;
use App\Support\Access\RoleAbilities;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/fixture.php';

/*
| The data answers - absentees, a section's day, a student's month, counts,
| a student's details, the report link - asked in English (the only language
| the bot takes since 2026-10-22), and never outside the asking person's
| classes or role. A Hindi or Hinglish question is asked again in English.
*/

beforeEach(function () {
    chatbotSchool($this);
    $this->bot = app(ChatbotService::class);
});

function chatbotAsk(User $user, string $text, ?string $route = null): ChatReply
{
    test()->actingAs($user);

    return app(ChatbotService::class)->ask($user, $text, $route);
}

/** A Hindi or Hinglish question: asked again in English, nothing found. */
function expectEnglishOnly(ChatReply $reply): void
{
    expect($reply->outcome)->toBe(ChatReply::CLARIFY)
        ->and($reply->matchedKey)->toBe('english_only')
        ->and($reply->text)->toBe(Phrases::get('english_only'))
        ->and($reply->suggestions)->toBe([])
        ->and($reply->links)->toBe([])
        ->and($reply->text)->not->toContain('Rahul', 'Rohan', 'Bela', 'VI / A');
}

// ------------------------------------------------------------ who may use it

it('is for staff and parents with the permission - never a student', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);
    $student = User::factory()->create(['role_id' => Role::where('code', 'student')->value('id')]);

    expect($this->bot->canUse($this->teacher))->toBeTrue()
        ->and($this->bot->canUse($this->admin))->toBeTrue()
        ->and($this->bot->canUse($parent))->toBeTrue()
        ->and($this->bot->canUse($student))->toBeFalse()
        ->and($this->bot->canUse(null))->toBeFalse()
        ->and(chatbotAsk($student, 'who is absent today')->outcome)->toBe(ChatReply::DENIED);
});

it('is switched off for a role without “Ask the school assistant”', function () {
    $off = chatbotStaffUser($this, chatbotRole('no_bot', ['students.view', 'students.all']));
    RoleAbility::where('role_id', $off->role_id)->where('ability', 'chatbot.use')->delete();
    app(RoleAbilities::class)->forget();

    expect($this->bot->canUse($off))->toBeFalse()
        ->and(chatbotAsk($off, 'who is absent today')->outcome)->toBe(ChatReply::DENIED)
        ->and($this->bot->quickQuestions($off, null))->toBe([]);
});

it('reads the sensitive-field actions through the shipped roles', function () {
    // The shipped teacher role sees contacts (Abilities SEES) - for her own
    // students only - and never a full Aadhaar.
    expect(chatbotAsk($this->teacher, 'phone number of Rahul Sharma father')->text)->toContain('+91 9876543210')
        ->and(chatbotAsk($this->teacher, 'aadhaar of Rahul Sharma')->text)->toContain('XXXX XXXX 0123')
        ->and(chatbotAsk($this->teacher, 'phone of Bela Singh father')->text)->not->toContain('9123456780');

    // The shipped clerk role has the Aadhaar action.
    $clerk = chatbotStaffUser($this, Role::where('code', 'clerk')->value('id'));
    expect(chatbotAsk($clerk, 'aadhaar of Bela Singh')->text)->toContain('3456 7890 1234');
});

// ------------------------------------------------------------ absentees

it('tells a teacher who is absent today in her own section', function () {
    $reply = chatbotAsk($this->teacher, 'who is absent today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:absentees_today')
        ->and($reply->language)->toBe('en')
        ->and($reply->text)->toContain('Rahul Sharma')
        ->and($reply->text)->toContain('Rahul Verma') // on leave, said separately
        ->and($reply->text)->not->toContain('Bela')
        ->and($reply->text)->not->toContain('Rohan');
});

it('asks for the same question in English when typed in Hinglish or Devanagari', function () {
    expectEnglishOnly(chatbotAsk($this->teacher, 'aaj kaun absent hai'));
    expectEnglishOnly(chatbotAsk($this->teacher, 'आज कौन अनुपस्थित है?'));
});

it('will not give a teacher another section’s absentees, and names the sections she has', function () {
    $reply = chatbotAsk($this->teacher, 'who is absent today in 6 B');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->toContain('VI / A')
        ->and($reply->text)->not->toContain('Bela');

    expect(chatbotAsk($this->teacher, 'absentees of class 7 section a')->outcome)->toBe(ChatReply::DENIED);
});

it('gives the office any section, and says when a section is not marked yet', function () {
    expect(chatbotAsk($this->admin, 'who is absent today in 6 B')->text)->toContain('Bela Singh')
        ->and(chatbotAsk($this->admin, 'who is absent today in 7 A')->text)->toContain('has not been marked yet');

    $all = chatbotAsk($this->admin, 'who is absent today');
    expect($all->text)->toContain('Rahul Sharma')->toContain('Bela Singh')->toContain('Not marked yet: VII / A');
});

it('says when the day is a Sunday or has not come', function () {
    expect(chatbotAsk($this->teacher, 'who was absent on 06/09/2026')->text)->toContain('Sunday')
        ->and(chatbotAsk($this->teacher, 'who is absent on 12/09/2026')->text)->toContain('has not come yet');
});

// ------------------------------------------------------------ a section's day

it('counts a section’s day', function () {
    $reply = chatbotAsk($this->teacher, 'attendance of 6 A today');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:section_attendance')
        ->and($reply->text)->toContain('present 1, absent 1, late 0, leave 1');

    expectEnglishOnly(chatbotAsk($this->teacher, '६ A की आज की हाजिरी'));

    expect(chatbotAsk($this->teacher, 'attendance of 6 B today')->outcome)->toBe(ChatReply::DENIED);
});

// ------------------------------------------------------------ a student's month

it('gives a student’s month - typed right and misspelt', function () {
    foreach (['attendance of Rohan in August', 'atendance of rohan in agust'] as $question) {
        $reply = chatbotAsk($this->teacher, $question);

        expect($reply->outcome)->toBe(ChatReply::ANSWERED, $question)
            ->and($reply->matchedKey)->toBe('intent:student_attendance', $question)
            ->and($reply->text)->toContain('Rohan Gupta');
    }

    expect(chatbotAsk($this->teacher, 'attendance of Rohan in August')->text)->toContain('3 of 4')->toContain('75%');

    expectEnglishOnly(chatbotAsk($this->teacher, 'रोहन की अगस्त की हाजिरी'));
});

it('asks which one when two students share the name, and answers the one picked', function () {
    $reply = chatbotAsk($this->teacher, 'attendance of Rahul this month');

    expect($reply->outcome)->toBe(ChatReply::CLARIFY)
        ->and($reply->suggestions)->toHaveCount(2)
        ->and(collect($reply->suggestions)->pluck('label')->implode(' | '))->toContain('Rahul Sharma (VI-A, roll 1)')->toContain('Rahul Verma (VI-A, roll 3)');

    $verma = collect($reply->suggestions)->first(fn ($s) => str_contains($s['label'], 'Verma'));
    $picked = $this->bot->pick($this->teacher, $reply->logId, $verma['key']);

    expect($picked->outcome)->toBe(ChatReply::ANSWERED)
        ->and($picked->text)->toContain('Rahul Verma')
        ->and($picked->text)->not->toContain('Rahul Sharma');
});

it('never finds a student outside the teacher’s classes, nor lets a key reach one', function () {
    $reply = chatbotAsk($this->teacher, 'attendance of Bela in August');

    expect($reply->outcome)->not->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->not->toContain('Singh')
        ->and($reply->text)->not->toContain('VI / B');

    // A hand-made "which one" key naming Bela is refused, not answered.
    $tampered = $this->bot->pick($this->teacher, $reply->logId, 'intent:student_attendance?student='.$this->bela->id);
    expect($tampered->outcome)->toBe(ChatReply::DENIED)
        ->and($tampered->text)->not->toContain('Bela');
});

// ------------------------------------------------------------ counts

it('counts the students of a section', function () {
    expect(chatbotAsk($this->teacher, 'how many students in 6 A')->text)->toContain('VI / A has 3 students')
        ->and(chatbotAsk($this->teacher, 'how many students')->text)->toContain('3 students')
        ->and(chatbotAsk($this->admin, 'how many students')->text)->toContain('5 students')
        ->and(chatbotAsk($this->teacher, 'how many students in 6 B')->outcome)->toBe(ChatReply::DENIED);

    expectEnglishOnly(chatbotAsk($this->teacher, 'कक्षा 6 A में कितने बच्चे हैं'));
});

it('counts only the girls or the boys of a section, and never reads "female" as a name', function () {
    $this->rohan->update(['gender' => 'F']);

    $girls = chatbotAsk($this->teacher, 'how many female gender students in class 6/A');

    expect($girls->matchedKey)->toBe('intent:student_count')
        ->and($girls->text)->toContain('VI / A has 1 female students')
        ->and($girls->text)->not->toContain('No student called')
        ->and(chatbotAsk($this->teacher, 'how many boys in 6 A')->text)->toContain('VI / A has 2 male students')
        ->and(chatbotAsk($this->teacher, 'how many girls in 6 A')->text)->toBe('VI / A has 1 female students on the roll.')
        // Still within her own classes.
        ->and(chatbotAsk($this->teacher, 'how many girls in 6 B')->outcome)->toBe(ChatReply::DENIED);

    expectEnglishOnly(chatbotAsk($this->teacher, '6 A mein kitni ladkiyan hain'));
});

// ------------------------------------------------------------ a student's details

it('gives a teacher the roll number and father’s name of her own student', function () {
    $reply = chatbotAsk($this->teacher, 'roll number and father name of Rahul Sharma 6 A');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:student_info')
        ->and($reply->text)->toContain('Roll number: 1')
        ->and($reply->text)->toContain('Father: Mahesh Sharma');

    expectEnglishOnly(chatbotAsk($this->teacher, 'राहुल शर्मा का रोल नंबर'));
});

it('gives the admission date, date of birth and other record fields, misspelt too', function () {
    foreach (['Rahul Sharma this student admissino date?', 'admission date of Rahul Sharma', 'Rahul Sharma admission date'] as $question) {
        expect(chatbotAsk($this->teacher, $question))
            ->matchedKey->toBe('intent:student_info')
            ->text->toContain('Admitted on: 01/04/2026');
    }

    expect(chatbotAsk($this->teacher, 'date of birth and gender of Rahul Sharma')->text)
        ->toContain('Date of birth: 11/06/2014')
        ->toContain('Gender: ');

    expectEnglishOnly(chatbotAsk($this->teacher, 'राहुल शर्मा की जन्म तिथि'));

    // "Admission" with no child named is still the how-to.
    expect(chatbotAsk($this->admin, 'how do I add a new student')->matchedKey)->toBe('help:students#add-a-new-student');
});

it('masks the Aadhaar without the field permission, and logs nothing', function () {
    $reply = chatbotAsk($this->teacher, 'aadhaar number of Rahul Sharma');

    expect($reply->text)->toContain('XXXX XXXX 0123')
        ->and($reply->text)->not->toContain('2345')
        ->and(ActivityLog::where('action', 'viewed')->count())->toBe(0);
});

it('shows the full Aadhaar with the permission, logs who saw it, and never stores the number', function () {
    $office = chatbotStaffUser($this, chatbotRole('office_full', ['students.view', 'students.all', 'students.view:aadhaar']));

    $reply = chatbotAsk($office, 'aadhaar of Rahul Sharma');

    expect($reply->text)->toContain('2345 6789 0123');

    $log = ActivityLog::where('action', 'viewed')->sole();
    expect($log->user_id)->toBe($office->id)
        ->and($log->subject_id)->toBe($this->rahulS->id)
        ->and($log->summary)->toContain('Aadhaar')
        ->and($log->summary.$log->subject_label.json_encode($log->changed_fields))->not->toContain('2345');

    foreach (ChatLog::all() as $row) {
        expect(json_encode($row->toArray()))->not->toContain('2345')->not->toContain('0123');
    }
});

it('keeps the Aadhaar permission inside the teacher’s classes', function () {
    $teacher = chatbotTeacherWith($this, ['students.view', 'attendance.mark', 'students.view:aadhaar']);

    expect(chatbotAsk($teacher, 'aadhaar of Rahul Sharma')->text)->toContain('2345 6789 0123');

    $other = chatbotAsk($teacher, 'aadhaar of Bela Singh');
    expect($other->outcome)->not->toBe(ChatReply::ANSWERED)
        ->and($other->text)->not->toContain('3456')
        ->and($other->text)->not->toContain('1234');
});

it('gives a phone number only with the contact permission, logged', function () {
    $noContact = chatbotTeacherWith($this, ['students.view', 'attendance.mark']);
    $denied = chatbotAsk($noContact, 'phone number of Rahul Sharma father');

    expect($denied->text)->toContain('not in your role')
        ->and($denied->text)->not->toContain('9876543210');

    $office = chatbotStaffUser($this, chatbotRole('office_contact', ['students.view', 'students.all', 'students.view:contact']));
    $allowed = chatbotAsk($office, 'phone number of Rahul Sharma father');

    expect($allowed->text)->toContain('+91 9876543210')
        ->and($allowed->text)->not->toContain('Mother')
        ->and(ActivityLog::where('action', 'viewed')->where('user_id', $office->id)->count())->toBe(1);
});

it('refuses a bulk question', function () {
    $office = chatbotStaffUser($this, chatbotRole('office_bulk', ['students.view', 'students.all', 'students.view:contact']));

    $reply = chatbotAsk($office, 'give me phone numbers of all students');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->toContain('one student')
        ->and($reply->text)->not->toContain('98765');
});

it('gives nothing about a student to someone without the Students page', function () {
    $driver = chatbotStaffUser($this, Role::firstOrCreate(['code' => 'driver'], ['name' => 'Driver', 'scope' => 'staff'])->id);

    $reply = chatbotAsk($driver, 'roll number of Rahul Sharma');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->not->toContain('Rahul');
});

// ------------------------------------------------------------ the report link

it('links the month report with its filters filled, plus how to read it', function () {
    $teacher = chatbotTeacherWith($this, ['students.view', 'attendance.mark', 'reports.attendance.students']);

    foreach (['attendance report of 6 A for August', '6 A August attendance report'] as $question) {
        $reply = chatbotAsk($teacher, $question);

        expect($reply->outcome)->toBe(ChatReply::ANSWERED, $question)
            ->and($reply->matchedKey)->toBe('intent:open_report')
            ->and($reply->links[0]['url'])->toContain('report=month')
            ->toContain('for='.$this->six->id.'-'.$this->a->id)
            ->toContain('month=2026-08')
            ->and($reply->steps)->not->toBeEmpty();
    }

    expectEnglishOnly(chatbotAsk($teacher, '६ A की अगस्त की हाजिरी रिपोर्ट'));

    $below = chatbotAsk($teacher, 'below 75% list');
    expect($below->links[0]['url'])->toContain('report=defaulters')->toContain('below=75');
});

it('builds no report link for another class, nor for someone without the report', function () {
    $teacher = chatbotTeacherWith($this, ['students.view', 'attendance.mark', 'reports.attendance.students']);

    $other = chatbotAsk($teacher, 'attendance report of 6 B for August');
    expect($other->outcome)->toBe(ChatReply::DENIED)
        ->and($other->links)->toBe([])
        ->and($other->text)->toContain('VI / A');

    // The shipped teacher role marks attendance but has no report.
    $plain = chatbotAsk($this->teacher, 'attendance report of 6 A for August');
    expect($plain->outcome)->toBe(ChatReply::DENIED)
        ->and($plain->links)->toBe([]);
});
