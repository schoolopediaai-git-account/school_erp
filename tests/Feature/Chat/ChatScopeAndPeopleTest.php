<?php

use App\Models\AcademicSession;
use App\Models\Chat\Conversation;
use App\Models\Chat\Member;
use App\Models\Role;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use App\Services\Chat\ChatPeople;
use App\Services\LoginControlService;
use App\Support\Access\RoleAbilities;
use App\Support\Chat\ChatScope;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| ChatScope - "is this person in this chat" (C1.11) - and ChatPeople, the
| names on a chat screen read for everybody at once (C1.12;
| staff-chat-plan.md 4.2, 7, 11).
*/

beforeEach(function () {
    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher', 'scope' => 'staff']);
    $this->parentRole = Role::firstOrCreate(['code' => 'parent'], ['name' => 'Parent', 'scope' => 'parent']);
    $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'scope' => 'staff'])->id]);

    $this->staff = function (string $first, string $last, array $extra = []): User {
        $user = User::factory()->create(['role_id' => $this->teacherRole->id, 'name' => strtolower($first)]);
        Staff::factory()->create(['user_id' => $user->id, 'first_name' => $first, 'middle_name' => null, 'last_name' => $last] + $extra);

        return $user;
    };

    $this->meena = ($this->staff)('Meena', 'Sharma');
    $this->ravi = ($this->staff)('Ravi', 'Kumar');
    $this->outsider = ($this->staff)('Anil', 'Verma');

    $this->group = Conversation::create(['type' => 'group', 'title' => 'Class 6 teachers', 'created_by' => $this->meena->id]);
    Member::create(['conversation_id' => $this->group->id, 'user_id' => $this->meena->id, 'role' => 'admin', 'joined_at' => now()]);
    Member::create(['conversation_id' => $this->group->id, 'user_id' => $this->ravi->id, 'joined_at' => now()->subDay(), 'left_at' => now()]);

    $this->scope = app(ChatScope::class);
    $this->scope->forget();
});

it('answers who is in a chat now, who was, and who never was', function () {
    expect($this->scope->isMember($this->meena, $this->group->id))->toBeTrue()
        ->and($this->scope->wasMember($this->meena, $this->group->id))->toBeTrue()
        // Ravi left: reads up to leaving, sends nothing.
        ->and($this->scope->isMember($this->ravi, $this->group->id))->toBeFalse()
        ->and($this->scope->wasMember($this->ravi, $this->group->id))->toBeTrue()
        ->and($this->scope->isMember($this->outsider, $this->group->id))->toBeFalse()
        ->and($this->scope->wasMember($this->outsider, $this->group->id))->toBeFalse()
        ->and($this->scope->conversationIds($this->ravi->id))->toBe([$this->group->id])
        ->and($this->scope->conversationIds($this->ravi->id, includingLeft: false))->toBe([]);
});

it('answers 403 for somebody not in the chat', function () {
    expect($this->scope->authorize($this->meena, $this->group->id, current: true)->user_id)->toBe($this->meena->id)
        ->and($this->scope->authorize($this->ravi, $this->group->id)->user_id)->toBe($this->ravi->id);

    expect(fn () => $this->scope->authorize($this->ravi, $this->group->id, current: true))->toThrow(HttpException::class)
        ->and(fn () => $this->scope->authorize($this->outsider, $this->group->id))->toThrow(HttpException::class)
        ->and(fn () => $this->scope->authorize(null, $this->group->id))->toThrow(HttpException::class);
});

it('closes every chat at once when chat.use is taken away, and opens them again', function () {
    app(LoginControlService::class)->setAbility($this->meena, 'chat.use', false, $this->admin);
    app(RoleAbilities::class)->forget();

    expect($this->scope->isMember($this->meena, $this->group->id))->toBeFalse()
        ->and($this->scope->wasMember($this->meena, $this->group->id))->toBeFalse();

    app(LoginControlService::class)->setAbility($this->meena, 'chat.use', true, $this->admin);
    app(RoleAbilities::class)->forget();

    expect($this->scope->isMember($this->meena, $this->group->id))->toBeTrue();
});

it('never lets a parent into a chat, even with a membership row', function () {
    $parent = User::factory()->create(['role_id' => $this->parentRole->id]);
    Member::create(['conversation_id' => $this->group->id, 'user_id' => $parent->id, 'joined_at' => now()]);

    expect($this->scope->isMember($parent, $this->group->id))->toBeFalse();
});

it('names everybody on screen with a fixed handful of queries, however many people', function () {
    $people = app(ChatPeople::class);
    $people->forget();

    $more = collect(range(1, 12))->map(fn ($i) => ($this->staff)('Teacher'.$i, 'Test'))->pluck('id');
    $ids = [$this->meena->id, $this->ravi->id, ...$more->all()];

    DB::flushQueryLog();
    DB::enableQueryLog();
    $people->load($ids);
    $first = count(DB::getQueryLog());

    // Asking again in the same request reads nothing.
    foreach ($ids as $id) {
        $people->label($id);
    }
    $again = count(DB::getQueryLog()) - $first;
    DB::disableQueryLog();

    expect($first)->toBeLessThanOrEqual(8)
        ->and($again)->toBe(0)
        ->and($people->label($this->meena->id))->toBe('Meena Sharma')
        ->and($people->get($this->meena->id)['has_chat'])->toBeTrue();
});

it('marks who left the school and who has no chat access', function () {
    $people = app(ChatPeople::class);

    $resigned = ($this->staff)('Sunita', 'Rao', ['status' => 'RESIGNED']);
    $removed = ($this->staff)('Kiran', 'Das');
    Staff::query()->where('user_id', $removed->id)->first()->delete();
    $blocked = ($this->staff)('Mohan', 'Lal');
    $blocked->forceFill(['blocked_at' => now()])->save();

    app(LoginControlService::class)->setAbility($this->ravi, 'chat.use', false, $this->admin);
    app(RoleAbilities::class)->forget();

    $people->forget();
    $people->load([$resigned->id, $removed->id, $blocked->id, $this->ravi->id, 999999]);

    expect($people->label($resigned->id))->toBe('Sunita Rao (left school)')
        ->and($people->label($removed->id))->toBe('Kiran Das (left school)')
        ->and($people->label($blocked->id))->toBe('Mohan Lal (left school)')
        ->and($people->label($this->ravi->id))->toBe('Ravi Kumar (no chat access)')
        ->and($people->get(999999)['left'])->toBeTrue();
});
