<?php

namespace App\Services;

use App\Models\Staff;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Push\Audience;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Staff attendance pushes (owner, 2026-12-15):
 *  - the staff member: "Attendance marked: In at 08:02" (and Out), on their
 *    own phone, so they know the kiosk or the app counted them;
 *  - the logins with attendance.staff.arrival-push (the principal by
 *    default): "Asha Verma is in at 08:02", once a day per staff member,
 *    when they first come in. Out is not sent to them.
 * A push only, not the bell: forty rows a morning would bury it. A push is
 * never worth failing the attendance that caused it.
 *
 * One push per staff member per day for each of In and Out, whichever way
 * marked it first (owner, 2026-12-16): with Both on, the face scan and the
 * phone's location both mark the day, and the staff member and principal
 * get the In once, not twice.
 */
class StaffAttendancePushService
{
    public const ABILITY = 'attendance.staff.arrival-push';

    public const TYPE = 'staff_attendance';

    /** The app's own month (Routes.myAttendance) and staff register (Routes.staffAttendance). */
    public const ROUTE_OWN = '/more/my-attendance';

    public const ROUTE_REGISTER = '/attendance/staff';

    public function __construct(private readonly Push $push) {}

    /**
     * @param  bool  $firstIn  the day's first in: the principal is told too
     */
    public function marked(Staff $staff, string $kind, CarbonInterface $at, bool $firstIn): void
    {
        try {
            if (! $this->push->enabled()) {
                return;
            }

            $time = $at->format('H:i');
            $date = $at->format('Y-m-d');

            // Already pushed today for this kind, by face or by location.
            if (! Cache::add(self::sentKey($staff, $kind, $date), $time, $at->copy()->endOfDay()->addHour())) {
                return;
            }
            $messages = [];

            if ($staff->user_id !== null) {
                $messages[] = new PushMessage(
                    (int) $staff->user_id,
                    __('Attendance marked'),
                    $kind === 'in' ? __('In at :time', ['time' => $time]) : __('Out at :time', ['time' => $time]),
                    self::ROUTE_OWN,
                    self::TYPE,
                    (string) $staff->id,
                    ['date' => $date, 'kind' => $kind],
                );
            }

            if ($firstIn) {
                foreach ($this->watchers((int) $staff->user_id) as $userId) {
                    $messages[] = new PushMessage(
                        $userId,
                        __('Staff attendance'),
                        __(':name is in at :time', ['name' => $staff->fullName(), 'time' => $time]),
                        self::ROUTE_REGISTER,
                        self::TYPE,
                        (string) $staff->id,
                        ['date' => $date, 'kind' => 'in'],
                    );
                }
            }

            $this->push->queue($messages);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Cache key that marks today's In (or Out) push as sent for a staff member. */
    public static function sentKey(Staff $staff, string $kind, string $date): string
    {
        return "staff-attendance-push:{$staff->id}:{$date}:{$kind}";
    }

    /**
     * Staff logins with a phone and the arrival tick, the staff member
     * themselves left out (they had their own push).
     *
     * @return list<int>
     */
    private function watchers(int $exceptUserId): array
    {
        return User::query()
            ->whereHas('devices')
            // Staff roles only: the parents (most phones) never hold the tick.
            ->whereHas('role', fn ($role) => $role->whereIn('scope', ['staff', 'system']))
            ->whereKeyNot($exceptUserId)
            ->with(['role', 'staff', 'guardian'])
            ->get()
            ->filter(fn (User $user) => Audience::ofRecipient($user) === Audience::STAFF && Abilities::allows($user, self::ABILITY))
            ->map(fn (User $user) => (int) $user->id)
            ->values()
            ->all();
    }
}
