<?php

namespace App\Notifications\Concerns;

use App\Notifications\Channels\FcmChannel;
use App\Support\Push\Push;

/**
 * The bell, as always - and a push to the phone too when push notifications
 * are on and this person has the app on a phone (FcmChannel).
 */
trait PushesToPhones
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return app(Push::class)->reaches($notifiable) ? ['database', FcmChannel::class] : ['database'];
    }
}
