<?php

namespace Insidedigit\ErpLicence\Contracts;

/**
 * The application's side of a brand-new install: the licence file names the
 * school's first administrator (`first_admin` in the payload), and the
 * application - which alone knows its users, roles and schools - makes that
 * account.
 *
 * Bound in the application's container. Without a binding the licence still
 * activates and no account is made.
 */
interface CreatesFirstAdmin
{
    /**
     * Make the first administrator, only if this installation has no users
     * at all. Everything in one transaction; never a second administrator,
     * and an installation that already has users is not touched.
     *
     * @param  string  $passwordHash  a bcrypt hash, to be stored exactly as given
     * @param  string|null  $school  the licensed school's name, for an install without a school yet
     * @return bool true when the account was made, false when there was nothing to do
     */
    public function createFirstAdmin(string $name, string $email, string $passwordHash, ?string $school): bool;
}
