<?php

use App\Livewire\Settings\PushTest;
use App\Models\Device;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Context\SchoolContext;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use App\Support\Push\PushSender;
use Livewire\Livewire;

/*
| Settings -> Test push: the set-up checks, finding a login and its phones,
| and the test push with Firebase's answer. Firebase itself is not called:
| PushSender is swapped for a fake that answers like it.
*/

beforeEach(function () {
    School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    app(SchoolContext::class)->forget();

    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    // Super admin's page alone (owner, 2026-12-07); `admin` keeps its old name here.
    $this->admin = User::factory()->create(['role_id' => $role('super_admin', 'system')->id, 'name' => 'School Admin']);
    $this->principal = User::factory()->create(['role_id' => $role('principal')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id, 'name' => 'Ravi Gautam', 'email' => 'ravi-push@school.in']);

    $this->key = storage_path('framework/testing-push-page-key.json');
    @mkdir(dirname($this->key), 0777, true);
    file_put_contents($this->key, json_encode(['project_id' => 'page-test', 'private_key' => 'SECRET-NEVER-SHOWN']));
    config(['push.enabled' => true, 'push.project_id' => 'page-test', 'firebase.projects.app.credentials' => $this->key]);
    Push::forget();
});

afterEach(function () {
    @unlink($this->key);
    Push::forget();
});

it('opens for super admin and is 403 for anybody else, the principal too', function () {
    $this->actingAs($this->admin)->get(route('settings.push-test'))->assertOk()
        ->assertSee('Test push')
        ->assertSee('Ready to send')
        ->assertSee('page-test')
        ->assertDontSee('SECRET-NEVER-SHOWN');

    $this->actingAs($this->teacher)->get(route('settings.push-test'))->assertForbidden();
    $this->actingAs($this->principal)->get(route('settings.push-test'))->assertForbidden();
});

it('says what is wrong with the set-up', function () {
    config(['push.project_id' => 'other-project']);
    Push::forget();

    Livewire::actingAs($this->admin)->test(PushTest::class)
        ->assertSee('Not ready - nothing is sent')
        ->assertSee('the key file is for “page-test”, .env says “other-project”.', false);

    config(['firebase.projects.app.credentials' => 'storage/app/firebase/missing.json']);
    Push::forget();

    Livewire::actingAs($this->admin)->test(PushTest::class)
        ->assertSee('Not found or cannot be read: storage/app/firebase/missing.json');

    config(['push.enabled' => false]);
    Livewire::actingAs($this->admin)->test(PushTest::class)->assertSee('PUSH_ENABLED is not true in .env');
});

it('finds a login with its phones, and says so when it has none', function () {
    Device::create(['user_id' => $this->parent->id, 'token' => 'push-page-tok', 'platform' => 'android', 'app_version' => '1.1.0+9']);

    Livewire::actingAs($this->admin)->test(PushTest::class)
        ->assertSee('1 phone')->assertSee('1 of a parent')
        ->set('search', 'ravi')
        ->assertSee('Ravi Gautam')
        ->call('pick', $this->parent->id)
        ->assertSee('1.1.0+9')
        ->call('clearPick')
        ->call('pick', $this->teacher->id)
        ->assertSee('This login has no phone with the app');
});

it('sends the test push and shows Firebase’s answer', function () {
    Device::create(['user_id' => $this->parent->id, 'token' => 'push-page-tok-2', 'platform' => 'android']);
    $sent = [];

    $fake = Mockery::mock(PushSender::class);
    $fake->shouldReceive('sendWithReport')->andReturnUsing(function (array $messages) use (&$sent) {
        $sent = $messages;

        return ['handed' => 1, 'sent' => 1, 'failed' => [], 'removed' => 0, 'error' => null];
    });
    app()->instance(PushSender::class, $fake);

    Livewire::actingAs($this->admin)->test(PushTest::class)
        ->call('pick', $this->parent->id)
        ->call('send')
        ->assertSee('Firebase took the push for 1 phone.');

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->userId)->toBe($this->parent->id)
        ->and($sent[0]->title)->toBe('Test push')
        ->and($sent[0]->type)->toBe('push.test');
});

it('shows a refusal and a phone Firebase no longer knows', function () {
    Device::create(['user_id' => $this->parent->id, 'token' => 'push-page-tok-3', 'platform' => 'android']);

    $fake = Mockery::mock(PushSender::class);
    $fake->shouldReceive('sendWithReport')->andReturn([
        'handed' => 1, 'sent' => 0, 'failed' => [['device_id' => 7, 'error' => 'Requested entity was not found.']], 'removed' => 1, 'error' => null,
    ]);
    app()->instance(PushSender::class, $fake);

    Livewire::actingAs($this->admin)->test(PushTest::class)
        ->call('pick', $this->parent->id)
        ->call('send')
        ->assertSee('The push did not go through')
        ->assertSee('Phone #7: Requested entity was not found.')
        ->assertSee('so it was taken off');
});

it('reports per phone from PushSender when push is not set up', function () {
    config(['push.enabled' => false]);
    Push::forget();

    $report = app(PushSender::class)->sendWithReport([new PushMessage((int) $this->parent->id, 'T', 'B', '/', 'push.test')]);

    expect($report['handed'])->toBe(0)->and($report['error'])->toContain('not set up');
});
