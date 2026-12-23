<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phone tokens minted before 1.25.1 had the licence applied at sign-in: an
 * ability of a module that was off then is missing from the token for good,
 * so switching the module on later did nothing for a phone until it signed
 * in again (owner, 2026-11-16: phones stay signed in for months).
 *
 * From 1.25.1 a token holds what the school gave the person before the
 * licence, and the licence is applied on every request (User::tokenCan).
 * Every token that exists now is marked here with `licence:stripped`, and
 * PhoneTokens::renew() rewrites it to the person's full grant the first time
 * it is used - the same list a fresh sign-in would mint.
 *
 * A token that says "*" can already do everything; a marked token is not
 * marked twice. Running it again changes nothing.
 */
return new class extends Migration
{
    /** Written out rather than read from the class: a migration must not change when the code does. */
    private const MARK = 'licence:stripped';

    public function up(): void
    {
        DB::table('personal_access_tokens')
            ->where('tokenable_type', 'App\Models\User')
            ->orderBy('id')
            ->each(function (object $token) {
                $abilities = json_decode((string) $token->abilities, true) ?: [];

                if (in_array('*', $abilities, true) || in_array(self::MARK, $abilities, true)) {
                    return;
                }

                DB::table('personal_access_tokens')->where('id', $token->id)
                    ->update(['abilities' => json_encode([...$abilities, self::MARK])]);
            });
    }

    public function down(): void
    {
        DB::table('personal_access_tokens')
            ->where('abilities', 'like', '%'.self::MARK.'%')
            ->orderBy('id')
            ->each(function (object $token) {
                $abilities = json_decode((string) $token->abilities, true) ?: [];

                DB::table('personal_access_tokens')->where('id', $token->id)
                    ->update(['abilities' => json_encode(array_values(array_diff($abilities, [self::MARK])))]);
            });
    }
};
