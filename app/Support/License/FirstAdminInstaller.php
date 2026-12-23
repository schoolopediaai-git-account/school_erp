<?php

namespace App\Support\License;

use App\Models\Role;
use App\Models\School;
use App\Models\User;
use App\Support\Context\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Insidedigit\ErpLicence\Contracts\CreatesFirstAdmin;
use RuntimeException;

/**
 * A brand-new install's first sign-in (the licence package's
 * CreatesFirstAdmin). Schoolopedia creates the client with the school's email,
 * generates a password and sends both to the school; the licence file carries
 * the name, the email and the bcrypt hash of that password. When the school
 * activates the file on an empty database, this makes the super admin, so
 * the school signs in with exactly those details.
 *
 * Only ever on an installation with no users at all: never a second
 * administrator, and an installation already in use is not touched. The
 * school row is made only when there is none - from the licensed name, with
 * the email the client was created with. No academic session, no classes, no
 * demonstration data: the super admin sets those up in Settings.
 */
class FirstAdminInstaller implements CreatesFirstAdmin
{
    public function __construct(private readonly SchoolContext $context) {}

    public function createFirstAdmin(string $name, string $email, string $passwordHash, ?string $school): bool
    {
        if (DB::table('users')->exists()) {
            return false;
        }

        try {
            $created = DB::transaction(function () use ($name, $email, $passwordHash, $school): bool {
                // Asked again under the lock: two uploads at the same moment
                // make one administrator, and the unique email stops a second.
                if (DB::table('users')->lockForUpdate()->exists()) {
                    return false;
                }

                $role = Role::query()->where('code', 'super_admin')->first()
                    ?? throw new RuntimeException('The super admin role is missing. Run the migrations first.');

                if (! School::query()->exists()) {
                    School::query()->create([
                        'name' => mb_substr($school ?? 'School', 0, 255),
                        'email' => $email,
                    ]);
                }

                $user = new User;
                $user->forceFill([
                    'name' => $name,
                    'email' => $email,
                    'role_id' => $role->id,
                    'email_verified_at' => now(),
                ]);

                // The hash exactly as Schoolopedia made it. Not through the
                // `hashed` cast: it refuses a hash whose cost is above this
                // server's BCRYPT_ROUNDS. Hash::check reads any bcrypt cost, and
                // the first sign-in rehashes it to this server's own.
                $user->setRawAttributes(['password' => $passwordHash] + $user->getAttributes());
                $user->save();

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        $this->context->forget();

        return $created;
    }
}
