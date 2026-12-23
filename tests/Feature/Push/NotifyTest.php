<?php

use App\Jobs\SendPushMessages;
use App\Models\Device;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AppAlert;
use App\Notifications\Channels\FcmChannel;
use App\Support\Push\Notify;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $role = fn (string $code, string $scope = 'staff') => Role::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'scope' => $scope]);
    $this->admin = User::factory()->create(['role_id' => $role('admin')->id]);
    $this->parent = User::factory()->create(['role_id' => $role('parent', 'parent')->id]);
    $this->teacher = User::factory()->create(['role_id' => $role('teacher')->id]);

    $this->key = storage_path('framework/testing-notify-push-key.json');
    @mkdir(dirname($this->key), 0777, true);
    file_put_contents($this->key, json_encode(['project_id' => 'notify-test']));
    config(['push.enabled' => true, 'push.project_id' => 'notify-test', 'firebase.projects.app.credentials' => $this->key]);
    Push::forget();

    $this->alert = fn () => Notify::make('fees.due')
        ->title('Fee due')
        ->body('April fee is due on 10 Apr')
        ->url('/fees/dues')
        ->route('/fees')
        ->id(42)
        ->data(['student_id' => 7, 'paid' => false, 'note' => null]);
});

afterEach(function () {
    @unlink($this->key);
    Push::forget();
});

it('rings the bell with the words, links and data', function () {
    $told = ($this->alert)()->send($this->parent);

    $row = DB::table('notifications')->where('notifiable_id', $this->parent->id)->sole();
    $data = json_decode($row->data, true);

    expect($told)->toBe(1)
        ->and($row->type)->toBe(AppAlert::class)
        ->and($data)->toMatchArray([
            'kind' => 'fees.due', 'icon' => 'notice', 'accent' => 'amber',
            'title' => 'Fee due', 'body' => 'April fee is due on 10 Apr', 'url' => '/fees/dues',
            'student_id' => 7, 'paid' => false,
        ]);
});

it('pushes to a phone with route, type, id and string data - only for people with the app', function () {
    Device::create(['user_id' => $this->parent->id, 'token' => 'notify-tok-parent', 'platform' => 'android']);
    Bus::fake();

    ($this->alert)()->send([$this->parent, $this->teacher]);

    $messages = collect(Bus::dispatchedSync(SendPushMessages::class))->flatMap(fn ($job) => $job->messages);

    expect($messages)->toHaveCount(1)
        ->and($messages->first())->toMatchArray([
            'user_id' => $this->parent->id, 'title' => 'Fee due', 'body' => 'April fee is due on 10 Apr',
            'route' => '/fees', 'type' => 'fees.due', 'id' => '42',
            'extra' => ['student_id' => '7', 'paid' => '0'],
        ])
        // The teacher has no phone: the bell only.
        ->and(DB::table('notifications')->where('notifiable_id', $this->teacher->id)->count())->toBe(1);
});

it('sends no push with bellOnly, or when push is switched off', function () {
    Device::create(['user_id' => $this->parent->id, 'token' => 'notify-tok-parent-2', 'platform' => 'android']);

    expect(($this->alert)()->bellOnly()->notification()->via($this->parent))->toBe(['database'])
        ->and(($this->alert)()->notification()->via($this->parent))->toBe(['database', FcmChannel::class]);

    config(['push.enabled' => false]);
    Push::forget();

    expect(($this->alert)()->notification()->via($this->parent))->toBe(['database']);
});

it('takes ids, lists, collections and queries; leaves out except, blocked logins and repeats', function () {
    Notification::fake();
    $blocked = User::factory()->create(['blocked_at' => now()]);

    $told = ($this->alert)()->except($this->admin)->send(
        collect([$this->admin, $this->parent, $this->parent->id, $this->teacher->id, $blocked])
    );

    expect($told)->toBe(2);
    Notification::assertSentToTimes($this->parent, AppAlert::class, 1);
    Notification::assertSentTo($this->teacher, AppAlert::class);
    Notification::assertNotSentTo($this->admin, AppAlert::class);
    Notification::assertNotSentTo($blocked, AppAlert::class);

    $byQuery = ($this->alert)()->send(User::query()->whereKey([$this->admin->id, $this->teacher->id]));

    expect($byQuery)->toBe(2)
        ->and(($this->alert)()->send(null))->toBe(0)
        ->and(($this->alert)()->send([]))->toBe(0);
});

it('refuses an alert without a title or a body', function () {
    Notify::make('x.y')->title('Only a title')->send($this->parent);
})->throws(InvalidArgumentException::class);

it('sends every push of one request as ONE job once the response has gone', function () {
    Bus::fake();
    $push = app(Push::class);
    $message = fn (User $user) => new PushMessage((int) $user->id, 'New game', 'Fraction Pizza', '/smart-class/games', 'games.added');

    $push->defer([$message($this->admin)]);
    $push->defer([$message($this->parent)]);
    $push->defer([$message($this->teacher)]);

    Bus::assertNothingDispatched();

    app()->terminate();

    $jobs = Bus::dispatchedSync(SendPushMessages::class);

    expect($jobs)->toHaveCount(1)
        ->and(array_column($jobs->first()->messages, 'user_id'))->toBe([$this->admin->id, $this->parent->id, $this->teacher->id]);

    // Nothing is kept for the next request.
    app()->terminate();
    expect(Bus::dispatchedSync(SendPushMessages::class))->toHaveCount(1);
});
