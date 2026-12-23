<?php

namespace App\Support\Push;

use App\Jobs\SendPushMessages;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Whether push notifications are on, who can get one, and sending pushes
 * once the response has gone.
 *
 * Nothing here talks to Firebase: sending is SendPushMessages' job, run after
 * the response, so a slow or broken Firebase never makes a screen or an API
 * call wait. Never through the queue: the school's host has only FTP - no
 * worker, often no cron - and a push that waits for the next page is late.
 */
class Push
{
    /** @var array<string, bool> credentials path + project id => usable */
    private static array $checked = [];

    /**
     * On in config, and the key file is for the same Firebase project as
     * FIREBASE_PROJECT_ID. A mismatch logs one warning and sends nothing.
     */
    public function enabled(): bool
    {
        if (! config('push.enabled')) {
            return false;
        }

        $path = config('firebase.projects.app.credentials');
        $projectId = (string) config('push.project_id');
        $key = (is_string($path) ? $path : 'array').'|'.$projectId;

        return self::$checked[$key] ??= $this->credentialsMatch($path, $projectId);
    }

    /**
     * Each step push needs, for Settings -> Test push: on in .env, the
     * project id, the key file there, and the key file for that project.
     * Never shows anything from inside the key file but its project id.
     *
     * @return list<array{label: string, ok: bool, detail: string}>
     */
    public function checks(): array
    {
        $on = (bool) config('push.enabled');
        $projectId = (string) config('push.project_id');
        $path = config('firebase.projects.app.credentials');
        $shown = is_string($path) ? $path : '';

        if (is_string($path) && $path !== '' && ! str_starts_with($path, '/') && ! preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            $path = base_path($path);
        }

        $readable = is_string($path) && $path !== '' && is_readable($path);
        $json = $readable ? json_decode((string) file_get_contents($path), true) : null;
        $fileProject = is_array($json) ? (string) ($json['project_id'] ?? '') : '';

        return [
            [
                'label' => __('Push switched on'),
                'ok' => $on,
                'detail' => $on ? __('PUSH_ENABLED=true') : __('PUSH_ENABLED is not true in .env, so nothing is sent.'),
            ],
            [
                'label' => __('Firebase project'),
                'ok' => $projectId !== '',
                'detail' => $projectId !== '' ? $projectId : __('FIREBASE_PROJECT_ID is empty in .env.'),
            ],
            [
                'label' => __('Key file'),
                'ok' => $readable,
                'detail' => $readable
                    ? $shown
                    : __('Not found or cannot be read: :path', ['path' => $shown !== '' ? $shown : __('FIREBASE_CREDENTIALS is empty in .env')]),
            ],
            [
                'label' => __('Key file is for this project'),
                'ok' => $readable && $fileProject !== '' && $fileProject === $projectId,
                'detail' => ! $readable
                    ? __('Cannot tell until the key file is there.')
                    : ($fileProject === $projectId
                        ? __('Yes')
                        : __('No: the key file is for “:file”, .env says “:env”.', ['file' => $fileProject, 'env' => $projectId])),
            ],
        ];
    }

    /** Push is on and this login has the app on at least one phone. */
    public function reaches(object $notifiable): bool
    {
        return $notifiable instanceof User
            && $this->enabled()
            && $notifiable->devices()->exists();
    }

    /** @var list<PushMessage> pushes of this request, sent together once the response has gone */
    private static array $pending = [];

    private static bool $flushArmed = false;

    /**
     * Send these once the response has gone, whatever the queue connection -
     * and at once on the command line, where there is no response to wait for.
     *
     * @param  list<PushMessage>  $messages
     */
    public function queue(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        if (app()->runningInConsole()) {
            $this->sendNow($messages);

            return;
        }

        $this->defer($messages);
    }

    /**
     * Keep these for the end of the request: every push one request makes
     * (a new game tells the whole school, one person at a time) goes out as
     * ONE job, so Firebase gets them 500 to a call. One job per person ran
     * one Firebase call per person after the response, and on the shared
     * host the time limit stopped it part way - staff (lower ids) were told,
     * the parents after them never were.
     *
     * @param  list<PushMessage>  $messages
     */
    public function defer(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        array_push(self::$pending, ...$messages);

        if (! self::$flushArmed) {
            self::$flushArmed = true;
            app()->terminating(fn () => $this->flush());
        }
    }

    /** Send what this request kept (defer), in one job. */
    public function flush(): void
    {
        $messages = self::$pending;
        self::$pending = [];
        self::$flushArmed = false;

        $this->sendNow($messages);
    }

    /** @param  list<PushMessage>  $messages */
    private function sendNow(array $messages): void
    {
        if ($messages === []) {
            return;
        }

        try {
            dispatch_sync(new SendPushMessages(array_map(fn (PushMessage $m) => $m->toArray(), $messages)));
        } catch (Throwable $e) {
            // A push is never worth failing the request that caused it.
            report($e);
        }
    }

    /** Forget the credentials check and anything kept - for tests. */
    public static function forget(): void
    {
        self::$checked = [];
        self::$pending = [];
        self::$flushArmed = false;
    }

    private function credentialsMatch(mixed $path, string $projectId): bool
    {
        if ($projectId === '') {
            Log::warning('Push notifications are on but FIREBASE_PROJECT_ID is empty; nothing is sent.');

            return false;
        }

        // A relative FIREBASE_CREDENTIALS is from the project folder, as
        // kreait reads it - a web request runs from public/.
        if (is_string($path) && $path !== '' && ! str_starts_with($path, '/') && ! preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            $path = base_path($path);
        }

        if (! is_string($path) || $path === '' || ! is_readable($path)) {
            Log::warning('Push notifications are on but the FIREBASE_CREDENTIALS file cannot be read; nothing is sent.');

            return false;
        }

        $json = json_decode((string) file_get_contents($path), true);
        $fileProject = is_array($json) ? (string) ($json['project_id'] ?? '') : '';

        if ($fileProject !== $projectId) {
            // The two project ids only - never anything else from the key file.
            Log::warning('Push notifications are on but the key file is for another Firebase project; nothing is sent.', [
                'key_file_project_id' => $fileProject,
                'firebase_project_id' => $projectId,
            ]);

            return false;
        }

        return true;
    }
}
