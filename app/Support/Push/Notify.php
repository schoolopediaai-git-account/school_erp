<?php

namespace App\Support\Push;

use App\Models\User;
use App\Notifications\AppAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Throwable;

/**
 * The common way to tell people something from ANY section: the bell, and a
 * push to their phone when they have the app.
 *
 *     Notify::make('fees.due')
 *         ->title('Fee due')
 *         ->body('April fee of Aarav is due on 10 Apr')
 *         ->url(route('fees.dues', [], false))   // where the bell opens (web)
 *         ->route('/fees')                        // where the app opens on tap
 *         ->id($student->id)                      // optional
 *         ->data(['student_id' => $student->id])  // optional, bell + push
 *         ->except($by)                           // optional, e.g. the sender
 *         ->send($parents);                       // User, id, list, Collection or query
 *
 * - send() returns how many people were told.
 * - A blocked login is never told; the same person is told only once.
 * - Sent straight away, one person at a time (the live server has no queue
 *   worker): one failure is reported and the rest are still told. The push
 *   itself goes after the response (Push::queue), so a slow Firebase never
 *   makes the screen wait.
 * - ->bellOnly() skips the phone.
 * - ->forParents() / ->forStaff() say who it is for (`for` on the bell row and
 *   the push, Audience); left out, the kind or each person decides.
 * - The app opens `route` only if it is in its pushRoutes list
 *   (school_mobile_app lib/app/push_host.dart); any other route opens Home.
 *
 * Who may see the thing is the caller's job: hand in only people who may.
 */
final class Notify
{
    private const CHUNK = 200;

    private string $title = '';

    private string $body = '';

    private ?string $url = null;

    private string $route = '/';

    private ?string $id = null;

    /** @var array<string, int|string|bool|null> */
    private array $data = [];

    private string $icon = 'notice';

    private string $accent = 'amber';

    private bool $push = true;

    private ?string $audience = null;

    /** @var list<int> */
    private array $except = [];

    private function __construct(private readonly string $kind) {}

    /** @param  string  $kind  what it is about, "section.event" - e.g. fees.due, transport.late */
    public static function make(string $kind): self
    {
        return new self($kind);
    }

    public function title(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function body(string $body): self
    {
        $this->body = $body;

        return $this;
    }

    /** The web page the bell opens - a relative address, e.g. route('x', [], false). */
    public function url(?string $url): self
    {
        $this->url = $url;

        return $this;
    }

    /** The app screen a tap on the push opens, e.g. /notices. */
    public function route(string $route): self
    {
        $this->route = $route;

        return $this;
    }

    public function id(int|string|null $id): self
    {
        $this->id = $id === null ? null : (string) $id;

        return $this;
    }

    /** @param  array<string, int|string|bool|null>  $data  more keys for the bell and the push */
    public function data(array $data): self
    {
        $this->data = [...$this->data, ...$data];

        return $this;
    }

    /** The bell's icon name, as on the other notifications (notice, fees, leave, library, ...). */
    public function icon(string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    /** The bell's dot: amber, success, error or stone. */
    public function accent(string $accent): self
    {
        $this->accent = $accent;

        return $this;
    }

    /** The bell only, no push to the phone. */
    public function bellOnly(): self
    {
        $this->push = false;

        return $this;
    }

    /** Told as parents: `for: parent` on the bell row and the push (Audience). */
    public function forParents(): self
    {
        $this->audience = Audience::PARENT;

        return $this;
    }

    /** Told as staff: `for: staff` on the bell row and the push (Audience). */
    public function forStaff(): self
    {
        $this->audience = Audience::STAFF;

        return $this;
    }

    /** People left out, e.g. whoever did the thing. */
    public function except(User|int|iterable|null $users): self
    {
        $this->except = array_values(array_unique([...$this->except, ...self::ids($users)]));

        return $this;
    }

    /** The notification this sends - for tests, or to send by another way. */
    public function notification(): AppAlert
    {
        if (trim($this->kind) === '' || trim($this->title) === '' || trim($this->body) === '') {
            throw new InvalidArgumentException('Notify needs a kind, a title and a body.');
        }

        return new AppAlert(
            kind: $this->kind,
            title: $this->title,
            body: $this->body,
            url: $this->url,
            route: $this->route,
            itemId: $this->id,
            data: $this->data,
            icon: $this->icon,
            accent: $this->accent,
            push: $this->push,
            audience: $this->audience,
        );
    }

    /**
     * Tell these people.
     *
     * @param  User|int|iterable<User|int>|Builder<User>|null  $users
     * @return int how many were told
     */
    public function send(User|int|iterable|Builder|null $users): int
    {
        $notification = $this->notification();

        $ids = $users instanceof Builder
            ? $users->pluck((new User)->qualifyColumn('id'))->map(fn ($id) => (int) $id)->all()
            : self::ids($users);

        $ids = array_values(array_diff(array_unique($ids), $this->except));

        if ($ids === []) {
            return 0;
        }

        $told = 0;

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $people = User::query()->whereKey($chunk)->whereNull('blocked_at')->get();

            foreach ($people as $user) {
                try {
                    $user->notify($notification);
                    $told++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $told;
    }

    /**
     * @param  User|int|iterable<User|int>|null  $users
     * @return list<int>
     */
    private static function ids(User|int|iterable|null $users): array
    {
        if ($users === null) {
            return [];
        }

        if ($users instanceof User || is_int($users)) {
            $users = [$users];
        }

        return Collection::make($users)
            ->map(fn ($user) => $user instanceof User ? (int) $user->getKey() : (int) $user)
            ->filter(fn (int $id) => $id > 0)
            ->values()
            ->all();
    }
}
