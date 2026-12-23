<?php

namespace App\Support\Dashboard;

/**
 * "Good morning" — the one line the dashboard opens with, on the screen and
 * on the phone alike.
 *
 * It lives here rather than in either of them so the app and the web do not
 * disagree about when the afternoon starts.
 */
final class Greeting
{
    /** The school's day runs on Indian time, as the app clock does. */
    private const TIMEZONE = 'Asia/Kolkata';

    public static function forNow(): string
    {
        $hour = now(self::TIMEZONE)->hour;

        return match (true) {
            $hour < 12 => __('Good morning'),
            $hour < 17 => __('Good afternoon'),
            default => __('Good evening'),
        };
    }
}
