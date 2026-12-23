<?php

namespace App\Livewire\Settings;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Device;
use App\Models\User;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use App\Support\Push\PushSender;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Settings -> Test push: is push set up on this server, and does it reach
 * one person's phone?
 *
 *  - The checks: PUSH_ENABLED, FIREBASE_PROJECT_ID, the key file and its
 *    project (Push::checks) - never anything else from the key file.
 *  - How many phones are signed in with the app, all and parents.
 *  - Find a login (name, email or phone), see its phones (platform, app
 *    version, last seen), and Send test push: sent at once, not after the
 *    response, so Firebase's answer for each phone is shown on the page. A
 *    phone Firebase no longer knows is taken off, as on every push.
 *
 * Push only - no bell entry. The push opens the app's Home. Super admin's
 * alone (settings.push-test, Abilities::SUPER_ADMIN_ONLY), like the Licence page.
 */
class PushTest extends Component
{
    use InteractsWithToasts;

    public const ABILITY = 'settings.push-test';

    public string $search = '';

    #[Locked]
    public ?int $userId = null;

    /** @var array{handed: int, sent: int, failed: list<array{device_id: int, error: string}>, removed: int, error: ?string, phones: int}|null */
    #[Locked]
    public ?array $result = null;

    public function mount(): void
    {
        $this->authorize(self::ABILITY);
    }

    public function updatedSearch(): void
    {
        $this->search = mb_substr($this->search, 0, 100);
    }

    #[Can(self::ABILITY)]
    public function pick(int $id): void
    {
        $user = User::query()->find($id);

        if ($user === null) {
            $this->toastError(__('That login is not there any more.'));

            return;
        }

        $this->userId = $user->id;
        $this->result = null;
    }

    #[Can(self::ABILITY)]
    public function clearPick(): void
    {
        $this->userId = null;
        $this->result = null;
    }

    #[Can(self::ABILITY)]
    public function send(PushSender $sender): void
    {
        $user = $this->userId === null ? null : User::query()->find($this->userId);

        if ($user === null) {
            $this->toastError(__('Pick a login first.'));

            return;
        }

        $phones = Device::query()->where('user_id', $user->id)->count();

        $report = $sender->sendWithReport([new PushMessage(
            (int) $user->id,
            __('Test push'),
            __('Push notifications are working on this phone. Sent from :school at :time.', [
                'school' => config('app.name'),
                'time' => now()->format('d/m/Y H:i'),
            ]),
            '/',
            'push.test',
        )]);

        $this->result = [...$report, 'phones' => $phones];
    }

    #[Layout('components.layouts.app')]
    public function render(Push $push)
    {
        $term = trim($this->search);

        $found = $this->userId !== null || mb_strlen($term) < 2 ? collect() : User::query()
            ->with('role')
            ->withCount('devices')
            ->where(fn (Builder $q) => $q->where('name', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('email', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhere('phone', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderByDesc('devices_count')
            ->orderBy('name')
            ->limit(10)
            ->get();

        $picked = $this->userId === null ? null : User::query()->with('role')->find($this->userId);

        return view('livewire.settings.push-test', [
            'checks' => $push->checks(),
            'ready' => $push->enabled(),
            'phonesAll' => Device::query()->count(),
            'phonesParents' => Device::query()->whereHas('user.role', fn (Builder $q) => $q->where('scope', 'parent'))->count(),
            'found' => $found,
            'picked' => $picked,
            'devices' => $picked === null ? collect() : Device::query()->where('user_id', $picked->id)->latest('last_seen_at')->get(),
        ])->title(__('Test push'));
    }
}
