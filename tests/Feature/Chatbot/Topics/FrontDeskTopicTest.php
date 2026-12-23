<?php

use App\Models\FrontDesk\Complaint;
use App\Models\Role;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\ComplaintService;
use App\Services\VisitorService;
use App\Support\Chatbot\ChatReply;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../fixture.php';

/*
| The front desk questions (Data/Topics/FrontDesk.php): today's visitors and
| who is still inside, for the visitor book's roles; open complaints through
| ComplaintScope - the desk sees all, a teacher only the ones given to her.
|
| Wednesday 9 September 2026, 10:00 IST - the chatbot fixture.
*/

beforeEach(function () {
    chatbotSchool($this);
    app(DataTopics::class)->forget();
    Notification::fake();
    Storage::fake(config('uploads.disk', 'local'));

    $this->desk = User::factory()->create(['role_id' => Role::where('code', 'receptionist')->value('id')]);
    $this->guard = User::factory()->create(['role_id' => Role::where('code', 'security')->value('id')]);

    $this->visit = fn (string $name, string $on, string $in, string $out = '') => app(VisitorService::class)->checkIn([
        'name' => $name, 'mobile' => '9876543210', 'people_count' => 1, 'purpose' => 'MEETING',
        'visited_on' => $on, 'in_time' => $in, 'out_time' => $out, 'note' => '',
    ], $this->admin);

    $this->complaint = fn (string $name, array $more = []) => app(ComplaintService::class)->save($this->admin, [
        'complainant_type' => 'OTHER', 'complainant_name' => $name, 'mobile' => '9876543210',
        'type' => 'TRANSPORT', 'source' => 'PHONE', 'description' => 'The bus came late.',
    ] + $more);

    $this->ask = function (User $user, string $text): ChatReply {
        $this->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text, null);
    };
});

it('counts today\'s visitors and names who is still inside, for the gate too', function () {
    $this->actingAs($this->admin);
    ($this->visit)('Ramesh Kumar', '2026-09-09', '09:00', '09:30');
    ($this->visit)('Sunita Devi', '2026-09-09', '09:45');
    ($this->visit)('Yesterday Man', '2026-09-08', '11:00', '11:30');

    foreach ([$this->desk, $this->guard] as $user) {
        $reply = ($this->ask)($user, 'how many visitors today');

        expect($reply->outcome)->toBe(ChatReply::ANSWERED)
            ->and($reply->matchedKey)->toBe('intent:frontdesk_visitors_today')
            ->and($reply->text)->toContain('2 visits today')
            ->and($reply->text)->toContain('Still inside: Sunita Devi (in at 09:45 AM)')
            ->and($reply->text)->not->toContain('Ramesh Kumar (in')
            ->and($reply->text)->not->toContain('9876543210');
    }

    expect(($this->ask)($this->desk, 'visitors yesterday')->text)->toBe('1 visit on 08/09/2026.');
});

it('counts a month of visits by visitor type, for the desk but not the gate', function () {
    $this->actingAs($this->admin);
    $typed = fn (string $name, string $type, string $on, string $in, string $out) => app(VisitorService::class)->checkIn([
        'name' => $name, 'mobile' => '', 'people_count' => 1, 'visitor_type' => $type, 'purpose' => 'MEETING',
        'visited_on' => $on, 'in_time' => $in, 'out_time' => $out, 'note' => '',
    ], $this->admin, VisitorService::VIA_DESK);

    $typed('Guest One', 'GUEST', '2026-09-02', '09:00', '09:30');
    $typed('Guest Two', 'GUEST', '2026-09-03', '10:00', '11:30');
    $typed('Courier', 'VENDOR', '2026-09-04', '11:00', '11:30');
    $typed('August Guest', 'GUEST', '2026-08-20', '11:00', '11:10');

    $reply = ($this->ask)($this->desk, 'how many visitors this month');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->matchedKey)->toBe('intent:frontdesk_visitors_month')
        ->and($reply->text)->toBe('3 visits in September 2026. By type: guest 2, vendor / delivery 1. Average time inside: 50 min.')
        ->and($reply->links[0]['url'] ?? '')->toContain('front-desk/visitors/report');

    expect(($this->ask)($this->guard, 'how many visitors this month')->outcome)->toBe(ChatReply::DENIED);
});

it('refuses the visitor book to a teacher', function () {
    expect(($this->ask)($this->teacher, 'how many visitors today')->outcome)->toBe(ChatReply::DENIED);
});

it('counts open complaints for the desk, with the late and the oldest', function () {
    $this->actingAs($this->admin);
    $old = ($this->complaint)('Old Parent');
    $old->forceFill(['complained_on' => '2026-08-30'])->saveQuietly();
    ($this->complaint)('New Parent');
    $done = ($this->complaint)('Happy Parent');
    $done->forceFill(['status' => Complaint::RESOLVED, 'closed_at' => now()])->saveQuietly();

    $reply = ($this->ask)($this->desk, 'how many complaints are open');

    expect($reply->matchedKey)->toBe('intent:frontdesk_complaints_open')
        ->and($reply->text)->toContain('2 complaints still open')
        ->and($reply->text)->toContain('1 open for 7 days or more')
        ->and($reply->text)->toContain('Oldest: Old Parent')
        ->and($reply->text)->not->toContain('Happy Parent')
        ->and($reply->text)->not->toContain('9876543210');
});

it('tells a teacher only the complaints given to her, and refuses one given none', function () {
    $this->actingAs($this->admin);
    $mine = ($this->complaint)('Given To Teacher');
    ($this->complaint)('Desk Only');
    app(ComplaintService::class)->assign($this->admin, $mine->fresh(), $this->teacher->staff->id);

    $reply = ($this->ask)($this->teacher, 'pending complaints');

    expect($reply->outcome)->toBe(ChatReply::ANSWERED)
        ->and($reply->text)->toContain('1 complaint given to you still open')
        ->and($reply->text)->toContain('Given To Teacher')
        ->and($reply->text)->not->toContain('Desk Only');

    $other = chatbotStaffUser($this, Role::where('code', 'teacher')->value('id'));
    expect(($this->ask)($other, 'pending complaints')->outcome)->toBe(ChatReply::DENIED);
});

it('answers the visitors as an AI tool for a day', function () {
    $this->actingAs($this->admin);
    ($this->visit)('Yesterday Man', '2026-09-08', '11:00', '11:30');

    $run = app(AnswerTools::class)->run($this->desk, false, 'frontdesk_visitors_today', ['date' => 'yesterday']);

    expect($run['ok'])->toBeTrue()
        ->and($run['text'])->toContain('1 visit on 08/09/2026');
});
