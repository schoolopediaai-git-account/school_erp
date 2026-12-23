<?php

namespace App\Services;

use App\Models\Guardian;
use App\Models\Staff;
use App\Models\Student;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Auth\DefaultPassword;
use App\Support\Imports\Sheet;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Who can sign in, as an Excel workbook - the list on Staff -> Staff logins,
 * and the one on Parents -> Parent logins. One row a person, with
 * their login email, whether it is on, where they may sign in from, whether
 * they still have the shared first password, and when it was last used - so
 * the office can hand out logins or chase the ones never used.
 *
 * Nobody's own password is ever on it: only the shared first password, and
 * only for a login that still has it (must_change_password).
 *
 * Streamed a chunk at a time (Support\Imports\Sheet), so a big school never
 * holds every login in memory.
 */
class LoginExportService
{
    /** People fetched per database round trip. */
    private const CHUNK = 200;

    public function __construct(
        private readonly StaffLoginBulkService $bulk,
        private readonly StaffLoginService $staffLogins,
        private readonly GuardianLoginService $guardianLogins,
        private readonly TeachingScope $scope,
    ) {}

    // ---------------------------------------------------------------- staff

    /** @param  Builder<Staff>  $staff  already filtered the way the page is */
    public function downloadStaff(Builder $staff, string $fileName): StreamedResponse
    {
        return Sheet::download($fileName, __('Staff logins'), $this->staffHeadings(), $this->staffRows($staff), letterhead: true);
    }

    /** @return list<string> */
    public function staffHeadings(): array
    {
        return [
            __('Employee code'), __('Name'), __('Designation'), __('Department'), __('Mobile'), __('Role'),
            ...$this->loginHeadings(),
            __('Why no login'),
        ];
    }

    /**
     * @param  Builder<Staff>  $staff
     * @return \Generator<int, list<string|null>>
     */
    public function staffRows(Builder $staff): \Generator
    {
        foreach ($staff->with(['role', 'user.role'])->lazy(self::CHUNK)->chunk(self::CHUNK) as $lazy) {
            $chunk = $lazy->collect();
            $seen = $this->lastSeen($chunk->pluck('user'));

            foreach ($chunk as $person) {
                /** @var Staff $person */
                $login = $person->user;

                yield [
                    $person->employee_code,
                    $person->fullName(),
                    $person->lookupLabel('designation_code'),
                    $person->lookupLabel('department_code'),
                    $person->mobile,
                    $login?->role?->name ?? $person->role?->name,
                    ...$this->loginCells($login, $seen),
                    $login ? null : $this->staffLogins->whyNoDefaultLogin($person),
                ];
            }
        }
    }

    // -------------------------------------------------------------- parents

    /**
     * @param  Builder<Guardian>  $guardians  already filtered the way the page is (ParentLoginBulkService::query)
     * @param  User  $for  whoever is exporting: the children named are only those they may see
     */
    public function downloadParents(Builder $guardians, User $for, string $fileName): StreamedResponse
    {
        return Sheet::download($fileName, __('Parent logins'), $this->parentHeadings(), $this->parentRows($guardians, $for), letterhead: true);
    }

    /** @return list<string> */
    public function parentHeadings(): array
    {
        return [
            __('Parent ID'), __('Relationship'), __('Name'), __('Mobile'), __('Children'),
            ...$this->loginHeadings(),
            __('Why no login'),
        ];
    }

    /**
     * One row per father, mother or guardian - each has their own login.
     *
     * @param  Builder<Guardian>  $guardians
     * @return \Generator<int, list<string|null>>
     */
    public function parentRows(Builder $guardians, User $for): \Generator
    {
        foreach ($guardians->with(['family', 'user'])->lazy(self::CHUNK)->chunk(self::CHUNK) as $lazy) {
            $chunk = $lazy->collect();
            $seen = $this->lastSeen($chunk->pluck('user'));
            $children = $this->childrenOf($chunk->pluck('family_id')->filter()->unique()->values()->all(), $for);

            foreach ($chunk as $guardian) {
                /** @var Guardian $guardian */
                $login = $guardian->user;

                yield [
                    $guardian->family?->code,
                    $guardian->relationshipLabel(),
                    $guardian->name,
                    $guardian->mobile,
                    $children[(int) $guardian->family_id] ?? null,
                    ...$this->loginCells($login, $seen),
                    $login ? null : $this->guardianLogins->whyNoDefaultLogin($guardian),
                ];
            }
        }
    }

    /**
     * Each family's children this person may see, "Name (Class Section)"
     * joined "; ", keyed by family id - one query a chunk.
     *
     * @param  list<int>  $familyIds
     * @return array<int, string>
     */
    private function childrenOf(array $familyIds, User $for): array
    {
        if ($familyIds === []) {
            return [];
        }

        $students = $this->scope->onStudents(Student::query(), $for)
            ->whereIn('family_id', $familyIds)
            ->with(['currentEnrollment.schoolClass', 'currentEnrollment.section'])
            ->orderBy('id')
            ->get();

        return $students->groupBy('family_id')
            ->map(fn (Collection $kids) => $kids
                ->map(fn (Student $s) => $s->fullName().($this->classOf($s) ? ' ('.$this->classOf($s).')' : ''))
                ->implode('; '))
            ->all();
    }

    // ------------------------------------------------------------- shared

    /** @return list<string> */
    private function loginHeadings(): array
    {
        return [__('Login email'), __('Login'), __('Password'), __('School ERP'), __('Phone app'), __('Last seen')];
    }

    /**
     * @param  array<int, CarbonInterface>  $seen
     * @return list<string|null>
     */
    private function loginCells(?User $login, array $seen): array
    {
        if (! $login) {
            return [null, __('No login'), null, null, null, null];
        }

        $at = $seen[$login->id] ?? null;

        return [
            $login->email,
            $login->isBlocked() ? __('Off') : __('On'),
            $login->mustChangePassword()
                ? __(':password (not changed yet)', ['password' => DefaultPassword::value()])
                : __('Changed'),
            $login->web_access === false ? __('No') : __('Yes'),
            $login->app_access === false ? __('No') : __('Yes'),
            $at ? $at->timezone('Asia/Kolkata')->format('d/m/Y H:i') : __('Never'),
        ];
    }

    /**
     * @param  Collection<int, User|null>  $logins
     * @return array<int, CarbonInterface>
     */
    private function lastSeen(Collection $logins): array
    {
        return $this->bulk->lastSeen($logins->filter()->map(fn (User $u) => (int) $u->id)->values()->all());
    }

    private function classOf(Student $student): ?string
    {
        $enrolment = $student->currentEnrollment;

        return $enrolment?->schoolClass
            ? trim($enrolment->schoolClass->name.($enrolment->section ? ' '.$enrolment->section->name : ''))
            : null;
    }
}
