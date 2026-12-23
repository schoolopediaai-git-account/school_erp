<?php

namespace App\Notifications\Channels;

use App\Support\Push\Audience;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;

/**
 * The bell row, as Laravel writes it, with `for` (parent or staff) added to
 * its data - the same audience the push beside it carries (Support\Push\
 * Audience). Bound over Laravel's DatabaseChannel, so no notification has to
 * remember it.
 */
class AudienceDatabaseChannel extends DatabaseChannel
{
    /**
     * @param  mixed  $notifiable
     * @return array<string, mixed>
     */
    protected function getData($notifiable, Notification $notification)
    {
        $data = parent::getData($notifiable, $notification);

        if (is_array($data) && ! isset($data[Audience::KEY])) {
            $kind = $data['kind'] ?? null;
            $data[Audience::KEY] = Audience::resolve($notifiable, $notification, is_string($kind) ? $kind : null);
        }

        return $data;
    }
}
