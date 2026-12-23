<?php

namespace App\Services;

use App\Models\AttendancePush;
use App\Models\Guardian;
use App\Models\Student;
use App\Support\Attendance\AttendanceStatus as Status;
use App\Support\Push\Audience;
use App\Support\Push\Push;
use App\Support\Push\PushMessage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * The daily attendance push to parents: "Aadrika was marked absent today."
 *
 * Sent when a section's register is saved (AttendanceService::saveSection -
 * the web grid and POST /attendance/section both go through it), for every
 * status, to the parent logins of each child that have the app on a phone.
 * A push only - not the bell: one entry a day per child would bury the
 * notification list, and the attendance calendar is the record.
 *
 * Once per child per day. attendance_pushes keeps the status last pushed:
 * saving the register again with the same status sends nothing, and a
 * changed status sends one "Correction: …" push.
 *
 * The caller leaves out a Leave written by an approved leave note (the parent
 * already had the decision push). Sundays, holidays and days to come never
 * get here: the register refuses them.
 */
class AttendancePushService
{
    public const ROUTE = '/child/attendance';

    public const TYPE = 'attendance';

    public function __construct(private readonly Push $push) {}

    /**
     * @param  array<int, string>  $statuses  student id => status just saved
     * @return int how many pushes were queued
     */
    public function registerSaved(CarbonInterface $date, array $statuses): int
    {
        if ($statuses === [] || ! $this->push->enabled()) {
            return 0;
        }

        try {
            return $this->send(CarbonImmutable::parse($date)->startOfDay(), $statuses);
        } catch (Throwable $e) {
            // The register is saved; a push is never worth failing that.
            report($e);

            return 0;
        }
    }

    /** @param  array<int, string>  $statuses */
    private function send(CarbonImmutable $date, array $statuses): int
    {
        if ($date->isAfter(CarbonImmutable::today())) {
            return 0;
        }

        $students = Student::query()
            ->whereIn('id', array_keys($statuses))
            ->whereNotNull('family_id')
            ->get(['id', 'first_name', 'family_id']);

        $parentsByFamily = $this->parentsWithPhones($students->pluck('family_id')->unique()->values()->all());

        if ($parentsByFamily === []) {
            return 0;
        }

        $pushed = AttendancePush::query()
            ->whereIn('student_id', $students->pluck('id'))
            ->whereDate('date', $date->toDateString())
            ->pluck('status', 'student_id');

        $messages = [];
        $record = [];
        $now = now();

        foreach ($students as $student) {
            $parents = $parentsByFamily[$student->family_id] ?? [];
            $status = $statuses[$student->id];
            $before = $pushed->get($student->id);

            if ($parents === [] || $before === $status) {
                continue;
            }

            $body = $this->sentence((string) $student->first_name, $status, $date, $before !== null);

            foreach ($parents as $userId) {
                $messages[] = new PushMessage(
                    $userId,
                    __('Attendance'),
                    $body,
                    self::ROUTE,
                    self::TYPE,
                    (string) $student->id,
                    ['date' => $date->toDateString()],
                    Audience::PARENT,
                );
            }

            $record[] = [
                'student_id' => $student->id,
                'date' => $date->toDateString(),
                'status' => $status,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($record === []) {
            return 0;
        }

        AttendancePush::upsert($record, ['student_id', 'date'], ['status', 'updated_at']);
        $this->push->queue($messages);

        return count($messages);
    }

    /**
     * Parent logins - a member of staff linked to the family (ViewAs) too,
     * told as a parent - with at least one phone, by family.
     *
     * @param  list<int>  $familyIds
     * @return array<int, list<int>> family id => user ids
     */
    private function parentsWithPhones(array $familyIds): array
    {
        if ($familyIds === []) {
            return [];
        }

        return Guardian::query()
            ->whereIn('family_id', $familyIds)
            ->whereNotNull('user_id')
            // A member of staff linked to the family (ViewAs) is told too, as a parent.
            ->whereHas('user', fn ($q) => $q->whereHas('devices'))
            ->get(['family_id', 'user_id'])
            ->groupBy('family_id')
            ->map(fn ($rows) => $rows->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
            ->all();
    }

    /** "Aadrika was marked absent today." - a first name and the status, nothing else. */
    private function sentence(string $name, string $status, CarbonImmutable $date, bool $correction): string
    {
        $how = match ($status) {
            Status::PRESENT => __('present'),
            Status::ABSENT => __('absent'),
            Status::LATE => __('late'),
            Status::HALF_DAY => __('on half day'),
            Status::LEAVE => __('on leave'),
            Status::PREP_LEAVE => __('on preparation leave'),
            default => strtolower(Status::label($status)),
        };

        $sentence = $date->isSameDay(CarbonImmutable::today())
            ? __(':name was marked :status today.', ['name' => $name, 'status' => $how])
            : __(':name was marked :status on :date.', ['name' => $name, 'status' => $how, 'date' => $date->format('d/m/Y')]);

        return $correction ? __('Correction: :sentence', ['sentence' => $sentence]) : $sentence;
    }
}
