<?php

use App\Models\HomeworkCompletion;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\HomeworkService;
use App\Support\Chatbot\ChatReply;

require_once __DIR__.'/../fixture.php';

/*
| The staff homework questions (Data/Topics/Homework.php): homework given on
| a day, and homework due that not every student has done - read through
| HomeworkService, so the teacher (class teacher of VI A) hears only VI A.
|
| Wednesday 9 September 2026 (the chatbot fixture).
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();

    $this->set = fn ($class, $section, string $title, array $more = []) => app(HomeworkService::class)->save(
        $this->admin,
        ['school_class_id' => $class->id, 'section_id' => $section->id, 'title' => $title] + $more,
    );

    $this->ask = function (User $user, string $text): ChatReply {
        $this->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    };
});

it('lists today\'s homework - a teacher only in her own section', function () {
    $this->actingAs($this->admin);
    ($this->set)($this->six, $this->a, 'Chapter 3 questions', ['due_on' => '2026-09-11']);
    ($this->set)($this->six, $this->b, 'Map work');
    ($this->set)($this->six, $this->a, 'Old work', ['assigned_on' => '2026-09-01']);

    $teacher = ($this->ask)($this->teacher, 'what homework was given today');

    expect($teacher->outcome)->toBe(ChatReply::ANSWERED)
        ->and($teacher->matchedKey)->toBe('intent:homework_given')
        ->and($teacher->text)->toContain('1 homework given today')
        ->and($teacher->text)->toContain('VI / A: Chapter 3 questions (due 11/09/2026), done 0 of 3')
        ->and($teacher->text)->not->toContain('Map work')
        ->and($teacher->text)->not->toContain('Old work');

    expect(($this->ask)($this->admin, 'what homework was given today')->text)->toContain('2 homeworks given today')->toContain('Map work')
        ->and(($this->ask)($this->admin, 'homework given today in 6 B')->text)->toContain('in VI / B')->not->toContain('Chapter 3');
});

it('refuses a teacher another section\'s homework', function () {
    $this->actingAs($this->admin);
    ($this->set)($this->six, $this->b, 'Map work');

    $reply = ($this->ask)($this->teacher, 'homework given today in 6 B');

    expect($reply->outcome)->toBe(ChatReply::DENIED)
        ->and($reply->text)->not->toContain('Map work');
});

it('lists homework due that not every student has done', function () {
    $this->actingAs($this->admin);
    $due = ($this->set)($this->six, $this->a, 'Essay', ['assigned_on' => '2026-09-01', 'due_on' => '2026-09-08']);
    $all = ($this->set)($this->six, $this->a, 'Easy sums', ['assigned_on' => '2026-09-01', 'due_on' => '2026-09-08']);
    ($this->set)($this->six, $this->a, 'Not due yet', ['due_on' => '2026-09-20']);

    HomeworkCompletion::create(['school_id' => $this->school->id, 'homework_id' => $due->id, 'student_id' => $this->rohan->id, 'marked_at' => now()]);

    foreach ([$this->rahulS, $this->rohan, $this->rahulV] as $student) {
        HomeworkCompletion::create(['school_id' => $this->school->id, 'homework_id' => $all->id, 'student_id' => $student->id, 'marked_at' => now()]);
    }

    $reply = ($this->ask)($this->teacher, 'which homework is pending');

    expect($reply->matchedKey)->toBe('intent:homework_not_done')
        ->and($reply->text)->toContain('1 homework is not done by every student yet')
        ->and($reply->text)->toContain('Essay (due 08/09/2026), done 1 of 3')
        ->and($reply->text)->not->toContain('Easy sums')
        ->and($reply->text)->not->toContain('Not due yet');
});

it('leaves a parent\'s homework to the parent answer, and the how-to to the help', function () {
    $parent = User::factory()->create(['role_id' => Role::where('code', 'parent')->value('id')]);

    expect((string) ($this->ask)($parent, 'homework given today')->matchedKey)->not->toStartWith('intent:homework_')
        ->and((string) ($this->ask)($this->teacher, 'how do I give homework')->matchedKey)->not->toBe('intent:homework_given');
});

it('answers as an AI tool for one section', function () {
    $this->actingAs($this->admin);
    ($this->set)($this->six, $this->b, 'Map work');

    $run = app(AnswerTools::class)->run($this->admin, false, 'homework_given', ['class_id' => $this->six->id, 'section_id' => $this->b->id, 'date' => 'today']);
    $teacher = app(AnswerTools::class)->run($this->teacher, false, 'homework_given', ['class_id' => $this->six->id, 'section_id' => $this->b->id]);

    expect($run['ok'])->toBeTrue()
        ->and($run['text'])->toContain('Map work')
        ->and($teacher['ok'])->toBeFalse()
        ->and($teacher['text'])->not->toContain('Map work');
});
