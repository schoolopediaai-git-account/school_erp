<?php

namespace App\Support\Push;

use App\Models\Device;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification;
use Kreait\Firebase\Messaging\SendReport;
use Throwable;

/**
 * Sends pushes to Firebase Cloud Messaging (HTTP v1), one message per phone,
 * in batches of up to 500 (sendAll). Run inside SendPushMessages - never in
 * a request.
 *
 * A token Firebase no longer knows (the app was uninstalled, or the phone
 * made a new token) has its device row deleted, so it is not tried again.
 * Every other failure is logged and dropped: a push is a nudge, and the
 * notification itself is already saved for the bell and the app's list.
 */
class PushSender
{
    /** FCM takes at most 500 messages in one sendAll(). */
    private const BATCH = 500;

    public function __construct(private readonly Push $push) {}

    /**
     * @param  list<PushMessage>  $messages
     * @return int how many messages were handed to Firebase
     */
    public function send(array $messages): int
    {
        return $this->sendWithReport($messages)['handed'];
    }

    /**
     * Send, and say what happened to each phone - for Settings -> Test push.
     *
     * @param  list<PushMessage>  $messages
     * @return array{handed: int, sent: int, failed: list<array{device_id: int, error: string}>, removed: int, error: ?string}
     */
    public function sendWithReport(array $messages): array
    {
        $report = ['handed' => 0, 'sent' => 0, 'failed' => [], 'removed' => 0, 'error' => null];

        if ($messages === [] || ! $this->push->enabled()) {
            $report['error'] = $messages === [] ? null : __('Push is not set up (see the checks above).');

            return $report;
        }

        $userIds = array_values(array_unique(array_map(fn (PushMessage $m) => $m->userId, $messages)));
        $devices = Device::query()->whereIn('user_id', $userIds)->get(['id', 'user_id', 'token'])->groupBy('user_id');

        $cloud = [];
        $deviceOf = [];

        foreach ($messages as $message) {
            foreach ($devices->get($message->userId, collect()) as $device) {
                $cloud[] = $this->build($message, $device->token);
                $deviceOf[$device->token] = (int) $device->id;
            }
        }

        if ($cloud === []) {
            return $report;
        }

        try {
            $messaging = app(Messaging::class);
        } catch (Throwable $e) {
            Log::error('Push notifications: Firebase could not be set up.', ['error' => $e->getMessage()]);
            $report['error'] = __('Firebase could not be set up: :reason', ['reason' => $e->getMessage()]);

            return $report;
        }

        $report['handed'] = count($cloud);

        foreach (array_chunk($cloud, self::BATCH) as $batch) {
            try {
                $result = $messaging->sendAll($batch);
            } catch (Throwable $e) {
                Log::error('Push notifications: Firebase refused the batch.', ['error' => $e->getMessage(), 'messages' => count($batch)]);
                $report['error'] = __('Firebase refused the batch: :reason', ['reason' => $e->getMessage()]);

                continue;
            }

            $report['sent'] += $result->successes()->count();
            $gone = [];

            foreach ($result->failures()->getItems() as $failure) {
                $token = $failure->target()->value();
                $error = (string) $failure->error()?->getMessage();
                $report['failed'][] = ['device_id' => $deviceOf[$token] ?? 0, 'error' => $error];

                if ($this->tokenIsGone($failure)) {
                    $gone[] = $token;

                    continue;
                }

                Log::warning('Push notifications: one message was not sent.', [
                    'device_id' => $deviceOf[$token] ?? null,
                    'error' => $error,
                ]);
            }

            if ($gone !== []) {
                $report['removed'] += Device::query()->whereIn('token', $gone)->delete();
            }
        }

        return $report;
    }

    public function build(PushMessage $message, string $token): CloudMessage
    {
        return CloudMessage::withTarget('token', $token)
            ->withNotification(Notification::create($message->title, $message->body))
            ->withData($message->data())
            ->withAndroidConfig(AndroidConfig::fromArray([
                'priority' => 'high',
                'notification' => ['channel_id' => (string) config('push.android_channel', 'erp_default')],
            ]));
    }

    /**
     * Firebase says the token is unknown (NotFound), or refused it as not a
     * valid registration (InvalidMessage naming the token, or UNREGISTERED).
     * A message refused for any other reason keeps its device.
     */
    private function tokenIsGone(SendReport $failure): bool
    {
        if ($failure->messageWasSentToUnknownToken()) {
            return true;
        }

        if (! $failure->messageWasInvalid()) {
            return false;
        }

        $error = (string) $failure->error()?->getMessage();

        return $failure->messageTargetWasInvalid()
            || stripos($error, 'unregistered') !== false
            || stripos($error, 'registration') !== false;
    }
}
