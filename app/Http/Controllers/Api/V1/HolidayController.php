<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\HolidayYearRequest;
use App\Models\Holiday;
use App\Services\AttendanceService;
use App\Support\Access\Abilities;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use App\Support\License\LicenseModules;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Insidedigit\ErpLicence\License;
use Laravel\Sanctum\Exceptions\MissingAbilityException;

/**
 * The school's holiday list for students, for anybody signed in - the parent
 * app's "Holidays" page and the calendar's red days.
 *
 * The days are AttendanceService's: the same students' holidays (and
 * everybody's) that the register refuses to be marked on. Staff-only holidays
 * are not a student's and are left out. Sundays are not listed - they are
 * shut every week, and a client paints them itself.
 *
 * Holidays are set up under Attendance, so a licence without attendance has
 * no list to give: 403 forbidden, as the library does.
 *
 * A parent needs the Holidays tick for the parent role (holidays.view, on
 * Settings -> Permissions); without it `403 missing_ability`. Staff are not
 * asked - the list holds nothing private.
 */
class HolidayController extends Controller
{
    /** GET /holidays?year=2026 - a calendar year; without it, the session. */
    public function index(HolidayYearRequest $request, AttendanceService $attendance, SchoolContext $context): JsonResponse
    {
        if (LicenseModules::isOff('attendance.mark', app(License::class)->current()->disabledModules())) {
            throw new AuthorizationException(__('Attendance is not part of this school’s licence.'));
        }

        $user = $request->user();

        if (app(TeachingScope::class)->isParent($user) && ! $user->tokenCan(Abilities::HOLIDAYS)) {
            throw new MissingAbilityException([Abilities::HOLIDAYS]);
        }

        $session = $context->session();

        if ($request->filled('year')) {
            $from = CarbonImmutable::create($request->integer('year'), 1, 1);
            $to = $from->endOfYear();
        } elseif ($session) {
            $from = CarbonImmutable::parse($session->starts_on);
            $to = CarbonImmutable::parse($session->ends_on);
        } else {
            $from = CarbonImmutable::today()->startOfYear();
            $to = $from->endOfYear();
        }

        $holidays = $attendance->holidaysBetween($from, $to, Holiday::APPLIES_STUDENTS);
        ksort($holidays);
        $today = CarbonImmutable::today();

        return response()->json([
            'data' => collect($holidays)->map(function (string $name, string $date) use ($today) {
                // Whole days from today: 0 today, negative once gone.
                $away = (int) $today->diffInDays(CarbonImmutable::parse($date), false);

                return [
                    'date' => $date,
                    'weekday' => CarbonImmutable::parse($date)->isoWeekday(),
                    'name' => $name,
                    'past' => $away < 0,
                    'days_away' => $away,
                    // "Today", "Tomorrow", "In 5 days"; null for a day gone.
                    'when_label' => match (true) {
                        $away < 0 => null,
                        $away === 0 => __('Today'),
                        $away === 1 => __('Tomorrow'),
                        default => __('In :n days', ['n' => $away]),
                    },
                    // The word for a day gone ("Past"); null while it is to come.
                    'past_label' => $away < 0 ? __('Past') : null,
                ];
            })->values()->all(),
            'meta' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'session' => $session?->name,
            ],
        ]);
    }
}
