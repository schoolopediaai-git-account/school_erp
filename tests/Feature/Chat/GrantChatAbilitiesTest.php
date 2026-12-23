<?php

use App\Models\Role;
use App\Models\RoleAbility;
use App\Models\User;

/*
| The main-database migration grant_chat_abilities (staff-chat-plan.md 3.2
| steps 4-5; C1.8): roles the school already edited get the default chat
| ticks, phones already signed in get them on their tokens, parents get
| nothing, and running it twice changes nothing more.
*/

beforeEach(function () {
    $this->migration = fn () => (require database_path('migrations/2026_11_13_300600_grant_chat_abilities.php'))->up();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);

    $this->teacherRole = $role('teacher');
    $this->principalRole = $role('principal');
    $this->clerkRole = $role('clerk');
    $this->parentRole = $role('parent', 'parent');

    // The school has edited each of these on Settings -> Permissions.
    foreach ([$this->teacherRole, $this->principalRole, $this->clerkRole, $this->parentRole] as $edited) {
        $edited->forceFill(['abilities_configured_at' => now()])->save();
        RoleAbility::create(['role_id' => $edited->id, 'ability' => 'students.view']);
    }
});

it('gives edited staff roles their default chat ticks, and parents none', function () {
    ($this->migration)();

    $held = fn (Role $role) => RoleAbility::where('role_id', $role->id)->where('ability', 'like', 'chat.%')->orderBy('ability')->pluck('ability')->all();

    expect($held($this->teacherRole))->toBe(['chat.create_group', 'chat.send_files', 'chat.use'])
        ->and($held($this->principalRole))->toBe(['chat.create_group', 'chat.send_files', 'chat.use', 'chat.view_logs'])
        ->and($held($this->clerkRole))->toBe(['chat.send_files', 'chat.use'])
        ->and($held($this->parentRole))->toBe([]);
});

it('adds the chat abilities to staff phones already signed in, never to a parent’s', function () {
    $teacher = User::factory()->create(['role_id' => $this->teacherRole->id]);
    $parent = User::factory()->create(['role_id' => $this->parentRole->id]);
    $everything = User::factory()->create(['role_id' => $this->clerkRole->id]);

    $teacherPhone = $teacher->createToken('phone', ['students.view'])->accessToken;
    $parentPhone = $parent->createToken('phone', ['students.view'])->accessToken;
    $starPhone = $everything->createToken('phone', ['*'])->accessToken;

    ($this->migration)();

    expect($teacherPhone->fresh()->abilities)->toBe(['students.view', 'chat.use', 'chat.send_files', 'chat.create_group'])
        ->and($parentPhone->fresh()->abilities)->toBe(['students.view'])
        ->and($starPhone->fresh()->abilities)->toBe(['*']);
});

it('is safe to run twice', function () {
    $teacher = User::factory()->create(['role_id' => $this->teacherRole->id]);
    $phone = $teacher->createToken('phone', ['students.view'])->accessToken;

    ($this->migration)();
    ($this->migration)();

    expect(RoleAbility::where('role_id', $this->teacherRole->id)->where('ability', 'chat.use')->count())->toBe(1)
        ->and($phone->fresh()->abilities)->toBe(['students.view', 'chat.use', 'chat.send_files', 'chat.create_group']);
});
