<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Student;
use App\Models\User;
use App\Support\Access\ParentScope;
use App\Support\Access\TeachingScope;
use App\Support\License\LicenseModules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Insidedigit\ErpLicence\License;
use Laravel\Sanctum\Exceptions\MissingAbilityException;

/**
 * Who may read one student's attendance, timetable, exams, results or fees
 * through /students/{student}/... - the parent app's child screens.
 *
 * These routes ride `students.view`, which a parent's role carries by
 * default, so the parent app needs no page of the school's own:
 *
 *  - a **parent** reads only their own children (ParentScope). Another
 *    family's child is `403 forbidden`, whatever ability the token holds.
 *    Each child screen is also its own tick for the parent role on Settings
 *    -> Permissions (Fees for my children, and so on) - without it,
 *    `403 missing_ability`;
 *  - **staff** read a student in a class they teach (TeachingScope), and only
 *    with the ability of the screen that shows the same thing at the desk -
 *    a teacher who may not open Fees does not read a child's fees here
 *    either. Without it: `403 missing_ability`.
 *
 * The licence comes first: a module switched off is `403 forbidden` for
 * everybody, parent or staff, as the library is (LibraryController).
 */
trait ReadsOneStudent
{
    /**
     * @param  string  $what  the module in words, for the licence refusal
     * @param  non-empty-list<string>  $staffAbilities  any one of these lets staff in; the first is the module's own
     * @param  string  $parentAbility  what a parent needs for this child screen (Abilities, "for my children")
     */
    protected function authorizeStudentRead(Request $request, Student $student, string $what, array $staffAbilities, string $parentAbility): User
    {
        /** @var User $user */
        $user = $request->user();

        if (LicenseModules::isOff($staffAbilities[0], app(License::class)->current()->disabledModules())) {
            throw new AuthorizationException(__(':what is not part of this school’s licence.', ['what' => $what]));
        }

        if (app(TeachingScope::class)->isParent($user)) {
            if (! $user->tokenCan($parentAbility)) {
                throw new MissingAbilityException([$parentAbility]);
            }

            if (! app(ParentScope::class)->allowsStudent($user, $student)) {
                throw new AuthorizationException(__('This is not one of your children.'));
            }

            return $user;
        }

        if (! collect($staffAbilities)->contains(fn (string $ability) => $user->tokenCan($ability))) {
            throw new MissingAbilityException($staffAbilities);
        }

        if (! app(TeachingScope::class)->allowsStudent($user, $student)) {
            throw new AuthorizationException(__('This student is not in a class you teach.'));
        }

        return $user;
    }

    /**
     * Where the student sits this session. A child with no class this session
     * has no timetable or exams to show - said in words, not an empty list.
     */
    protected function currentEnrollment(Student $student): Enrollment
    {
        $enrollment = $student->currentEnrollment()->with(['schoolClass', 'section'])->first();

        if ($enrollment === null || $enrollment->schoolClass === null) {
            throw new DomainRefusal(__(':name is not enrolled in a class this session.', ['name' => $student->fullName()]));
        }

        return $enrollment;
    }
}
