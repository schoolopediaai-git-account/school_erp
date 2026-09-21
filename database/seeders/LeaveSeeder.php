<?php

namespace Database\Seeders;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\Staff;
use App\Models\User;
use App\Services\LeaveService;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Staff leave a CBSE school in India would recognise, and a term's worth of
 * applications in every state the screen can show.
 *
 * The kinds and their days are the usual ones: 12 casual, 12 sick against a
 * certificate after three days in one go, 15 earned that carry forward, and
 * leave without pay with no limit at all. Maternity leave is there because a
 * school with mostly women on the staff needs it, and it is the case that
 * makes "days_per_year" and "per application" pull apart.
 *
 * The applications are spread backwards and forwards from today so the queue
 * has something waiting, the balances have something taken, and the register
 * has leave already marked on days that have been.
 */
class LeaveSeeder extends Seeder
{
    /** code => [name, days a year, paid, half day, carries, papers after, note] */
    private const TYPES = [
        ['CL', 'Casual leave', 12, true, true, false, null, 'Short notice — a day or two at a time.'],
        ['SL', 'Sick leave', 12, true, true, false, 3, 'A medical certificate for three days or more together.'],
        ['EL', 'Earned leave', 15, true, false, true, null, 'Whole days only. What is left carries into next session.'],
        ['ML', 'Maternity leave', 180, true, false, false, null, 'Six months, as the service rules say.'],
        ['LWP', 'Leave without pay', null, false, true, false, null, 'No limit and no pay — deducted from the month’s salary.'],
    ];

    public function run(): void
    {
        $context = app(SchoolContext::class);

        if ($context->school() === null || $context->session() === null) {
            return;
        }

        $leave = app(LeaveService::class);
        $types = $this->types($leave);

        // Both ends of the bell need somebody to ring for.
        $this->logins();

        // Everybody gets the year before anybody applies, or the first
        // application has nothing to draw down.
        $leave->allotYear();

        $this->applications($leave, $types);
    }

    /**
     * Demo logins, one per kind of person in the leave loop, so both ends of
     * the bell can be signed into.
     *
     * Who approves, and so who the bell rings for, is the **account's** role
     * (LeaveService::APPROVER_ROLES): the principal, the vice principal and
     * the administrator hear about a new application; the office clerk and the
     * teachers do not. The clerk is here precisely to show that.
     *
     * Staff logins proper are M15; these are demo accounts on the same
     * password as the admin, and nothing outside the demo school makes them.
     *
     * [account role, email, what to call it, the staff role to attach it to]
     */
    private const LOGINS = [
        ['principal', 'principal@school.test', 'Principal', 'principal'],
        ['vice_principal', 'viceprincipal@school.test', 'Vice principal', 'vice_principal'],
        ['admin', 'office@school.test', 'Administrator', 'head_of_department'],
        ['clerk', 'clerk@school.test', 'Office clerk', 'accountant'],
        ['teacher', 'teacher@school.test', 'Teacher', 'teacher'],
        ['teacher', 'teacher2@school.test', 'Teacher (second)', 'class_teacher'],
    ];

    private function logins(): void
    {
        foreach (self::LOGINS as [$roleCode, $email, $label, $staffRole]) {
            // Somebody already holding this login keeps it, so running the
            // seeder twice does not move the accounts around.
            $held = User::query()->where('email', $email)->value('id');

            $staff = Staff::query()
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $held))
                ->whereHas('role', fn ($q) => $q->where('code', $staffRole))
                ->orderBy('id')
                ->first()
                ?? Staff::query()->whereNull('user_id')->orderBy('id')->first();

            if (! $staff) {
                continue;
            }

            $user = User::query()->updateOrCreate(['email' => $email], [
                'name' => $staff->fullName(),
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
                'role_id' => Role::query()->where('code', $roleCode)->value('id'),
            ]);

            // One staff member to one login, both ways. Both writes go
            // through the query builder: the model instance still holds the
            // id the line above has just cleared, so $staff->update() would
            // see nothing dirty and save nothing.
            Staff::query()->where('user_id', $user->id)->update(['user_id' => null]);
            Staff::query()->whereKey($staff->id)->update(['user_id' => $user->id]);

            $this->command?->info("  Leave: {$email} — {$label}, {$staff->fullName()} ({$staff->postLabel()}).");
        }
    }

    /** @return array<string, LeaveType> */
    private function types(LeaveService $leave): array
    {
        $made = [];

        foreach (self::TYPES as [$code, $name, $days, $paid, $half, $carries, $papers, $note]) {
            $existing = LeaveType::query()->where('code', $code)->first();

            $made[$code] = $leave->saveType([
                'code' => $code,
                'name' => $name,
                'days_per_year' => $days,
                'is_paid' => $paid,
                'half_day_allowed' => $half,
                'carries_forward' => $carries,
                'document_after_days' => $papers,
                'note' => $note,
                'is_active' => true,
            ], $existing);
        }

        return $made;
    }

    /**
     * A term of leave: some already taken, some waiting on the principal, one
     * refused and one taken back, so every state on the screen has a row.
     */
    private function applications(LeaveService $leave, array $types): void
    {
        $people = Staff::query()->whereIn('status', ['ACTIVE', 'ON_LEAVE'])->orderBy('id')->get();

        if ($people->isEmpty()) {
            return;
        }

        $today = CarbonImmutable::today();

        // [days back from today (negative is ahead), kind, how long, what for,
        //  what became of it, whose - a teacher login, or anybody]
        $plan = [
            [-34, 'CL', 1, 'Family function at home.', 'APPROVED', 'teacher@school.test'],
            [-27, 'SL', 3, 'Viral fever — certificate attached.', 'APPROVED', 'teacher2@school.test'],
            [-21, 'CL', 1, 'Bank work.', 'APPROVED', null],
            [-16, 'EL', 5, 'Going out of station.', 'APPROVED', null],
            [-12, 'CL', 2, 'Child’s admission.', 'REJECTED', 'teacher@school.test'],
            [-9, 'SL', 1, 'Not well.', 'APPROVED', 'teacher2@school.test'],
            [-6, 'CL', 1, 'Personal work.', 'CANCELLED', null],
            [-3, 'SL', 2, 'Dengue — under treatment.', 'APPROVED', null],
            [-1, 'CL', 1, 'House shifting.', 'APPROVED', null],
            [2, 'CL', 1, 'Wedding in the family.', 'PENDING', 'teacher@school.test'],
            [4, 'EL', 4, 'Pilgrimage with parents.', 'PENDING', 'teacher2@school.test'],
            [6, 'CL', 1, 'Passport appointment.', 'PENDING', null],
            [9, 'LWP', 7, 'Personal reasons — no leave left.', 'PENDING', null],
            [11, 'SL', 1, 'Operation follow-up.', 'PENDING', null],
        ];

        // The two teacher logins are named in the plan above rather than
        // worked out from the index, so each of them ends with an approval
        // and a refusal to open the bell on.
        $signedIn = Staff::query()
            ->whereHas('user', fn ($q) => $q->whereIn('email', ['teacher@school.test', 'teacher2@school.test']))
            ->with('user')->get()->keyBy(fn (Staff $s) => $s->user->email);

        foreach ($plan as $i => [$offset, $code, $length, $reason, $outcome, $who]) {
            $staff = ($who ? $signedIn->get($who) : null) ?? $people[($i * 5) % $people->count()];
            $from = $today->addDays($offset);
            $to = $from->addDays($length - 1);

            // Half days exist, so one short leave is one.
            $half = ($length === 1 && $i % 4 === 1 && $types[$code]->half_day_allowed) ? 'FIRST' : null;

            // Seeded twice, the same slip should not be filed twice: a
            // cancelled or refused leave leaves its dates free, so apply()
            // would happily take it again.
            $already = LeaveRequest::query()
                ->where('staff_id', $staff->id)
                ->whereDate('from_date', $from->toDateString())
                ->exists();

            if ($already) {
                continue;
            }

            try {
                $request = $leave->apply([
                    'staff_id' => $staff->id,
                    'leave_type_id' => $types[$code]->id,
                    'from_date' => $from->toDateString(),
                    'to_date' => $to->toDateString(),
                    'half_day' => $half,
                    'reason' => $reason,
                ]);
            } catch (RuntimeException) {
                // A clash with a leave already seeded, or a stretch of holidays
                // with no working day in it. Demo data, so move on.
                continue;
            }

            match ($outcome) {
                'APPROVED' => $leave->approve($request, null, null),
                'REJECTED' => $leave->reject($request, null, 'Class cannot be left without a teacher that week.'),
                'CANCELLED' => $leave->cancel($request),
                default => null,
            };
        }

        $this->command?->info('  Leave: '.LeaveType::count().' kinds, '.LeaveRequest::count().' applications.');
    }
}
