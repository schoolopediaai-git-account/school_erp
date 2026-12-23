<?php

namespace App\Support\Auth;

/**
 * The shared first password automatic staff logins - and parents' logins -
 * start with (config/erp.php). Every login that is given it is marked
 * must_change_password, and nobody may choose it as their own.
 */
final class DefaultPassword
{
    public static function value(): string
    {
        return (string) config('erp.default_staff_password', 'Password@123');
    }

    public static function is(string $password): bool
    {
        return hash_equals(self::value(), $password);
    }
}
