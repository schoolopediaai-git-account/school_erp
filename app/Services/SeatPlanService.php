<?php

namespace App\Services;

use App\Exceptions\DomainRefusal;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamSeat;
use App\Models\ExamSeatPlan;
use App\Models\ExamSeatPlanRoom;
use App\Models\Room;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Seat plan (M11-03): where each student sits on an exam day. The one writer
 * of `exam_seat_plans`, `exam_seat_plan_rooms` and `exam_seats`.
 *
 *   - **who is seated.** Everybody sitting a paper that day - the same lists
 *     Exam attendance and Marks entry use. A student with two papers that day
 *     keeps one seat;
 *   - **where.** The rooms the school picks, each laid out as rows × columns.
 *     There must be a seat for everyone before anybody is seated;
 *   - **how.** MIX fills seat by seat, never putting a student beside or
 *     behind one of the same class while another class is left to seat;
 *     CLASS seats a class, then the next. Both keep roll order within a class;
 *   - **changes.** Two seats can be swapped, or a student moved to an empty
 *     seat. Generating again starts from scratch.
 */
class SeatPlanService
{
    public const MAX_SIDE = 30;

    public function __construct(
        private readonly ExamAttendanceService $attendance,
        private readonly MarkEntryService $entry,
    ) {}

    /** The plan for an exam day, made (empty) the first time it is asked for. */
    public function plan(Exam $exam, string $day): ExamSeatPlan
    {
        if (! $this->attendance->days($exam)->contains($day)) {
            throw DomainRefusal::forField('day', __('No paper of :exam is sat on that day.', ['exam' => $exam->name]));
        }

        return ExamSeatPlan::query()->firstOrCreate(
            ['exam_id' => $exam->id, 'exam_on' => $day],
            ['mode' => ExamSeatPlan::MIX],
        );
    }

    /**
     * Everybody sitting a paper that day, in class and roll order, once each.
     *
     * @return Collection<int, array{student_id: int, enrollment: Enrollment, paper_id: int, class_id: int, section_id: ?int, group: string}>
     */
    public function candidates(Exam $exam, string $day): Collection
    {
        $out = collect();

        foreach ($this->attendance->sheets($exam, $day) as $sheet) {
            foreach ($this->entry->roster($exam, $sheet['class'], $sheet['section'], $sheet['paper']->subject) as $enrollment) {
                if ($out->has($enrollment->student_id)) {
                    continue;
                }

                $out->put($enrollment->student_id, [
                    'student_id' => (int) $enrollment->student_id,
                    'enrollment' => $enrollment,
                    'paper_id' => $sheet['paper']->id,
                    'class_id' => $sheet['class']->id,
                    'section_id' => $sheet['section']?->id,
                    'group' => (string) $sheet['class']->id,
                ]);
            }
        }

        return $out->values();
    }

    /**
     * The rooms used and how each is laid out. Rooms left out are dropped,
     * with their seats.
     *
     * @param  array<int|string, array{rows?: mixed, columns?: mixed, invigilator_id?: mixed}>  $rooms  room id => layout, in filling order
     */
    public function setRooms(ExamSeatPlan $plan, array $rooms): void
    {
        $ids = collect(array_keys($rooms))->map(fn ($id) => (int) $id);
        $known = Room::query()->whereKey($ids->all())->pluck('id');

        if ($ids->diff($known)->isNotEmpty()) {
            throw DomainRefusal::forField('rooms', __('One of those rooms is not on the list. Reload and try again.'));
        }

        $staff = Staff::query()->pluck('id')->map(fn ($id) => (int) $id);

        DB::transaction(function () use ($plan, $rooms, $ids, $staff) {
            $plan->rooms()->whereNotIn('room_id', $ids->all())->delete();

            foreach (array_values($ids->all()) as $order => $roomId) {
                $layout = $rooms[$roomId] ?? [];
                $rows = (int) ($layout['rows'] ?? 0);
                $columns = (int) ($layout['columns'] ?? 0);

                if ($rows < 1 || $columns < 1 || $rows > self::MAX_SIDE || $columns > self::MAX_SIDE) {
                    throw DomainRefusal::forField("rooms.{$roomId}", __('Give each room 1 to :max rows and columns.', ['max' => self::MAX_SIDE]));
                }

                $invigilator = (int) ($layout['invigilator_id'] ?? 0);

                $existing = $plan->rooms()->where('room_id', $roomId)->first();

                // A smaller room cannot keep the seats that no longer exist.
                if ($existing && ($rows < $existing->rows || $columns < $existing->columns)) {
                    $existing->seats()->where(fn ($q) => $q->where('row', '>', $rows)->orWhere('col', '>', $columns))->delete();
                }

                $plan->rooms()->updateOrCreate(['room_id' => $roomId], [
                    'rows' => $rows,
                    'columns' => $columns,
                    'invigilator_id' => $staff->contains($invigilator) ? $invigilator : null,
                    'sort_order' => ($order + 1) * 10,
                ]);
            }
        });
    }

    /** Seat everybody afresh. */
    public function generate(ExamSeatPlan $plan, string $mode, User $user): int
    {
        RolloverService::assertOpen($plan->exam?->academic_session_id);

        if (! in_array($mode, [ExamSeatPlan::MIX, ExamSeatPlan::CLASS_WISE], true)) {
            throw DomainRefusal::forField('mode', __('Choose how to seat the students.'));
        }

        $plan->loadMissing('exam');
        $rooms = $plan->rooms()->get();
        $students = $this->candidates($plan->exam, $plan->exam_on->toDateString());

        if ($students->isEmpty()) {
            throw new DomainRefusal(__('Nobody sits a paper that day.'));
        }

        if ($rooms->isEmpty()) {
            throw DomainRefusal::forField('rooms', __('Pick the rooms to seat them in.'));
        }

        $seats = $rooms->sum(fn (ExamSeatPlanRoom $r) => $r->capacity());

        if ($seats < $students->count()) {
            throw DomainRefusal::forField('rooms', __(':need students need seats and the rooms hold :have. Add a room or more rows.', [
                'need' => $students->count(), 'have' => $seats,
            ]));
        }

        $placed = $mode === ExamSeatPlan::MIX
            ? $this->mixed($rooms, $students)
            : $this->classWise($rooms, $students);

        DB::transaction(function () use ($plan, $placed, $mode, $user) {
            $plan->seats()->delete();

            foreach ($placed as $seat) {
                $plan->seats()->create($seat);
            }

            $plan->update(['mode' => $mode, 'generated_by' => $user->id, 'generated_at' => now()]);
        });

        return count($placed);
    }

    /**
     * Swap two seats, or move a student into an empty one.
     */
    public function swap(ExamSeatPlan $plan, int $roomA, int $rowA, int $colA, int $roomB, int $rowB, int $colB): void
    {
        $a = $this->place($plan, $roomA, $rowA, $colA);
        $b = $this->place($plan, $roomB, $rowB, $colB);

        $seatA = $plan->seats()->where(['exam_seat_plan_room_id' => $a->id, 'row' => $rowA, 'col' => $colA])->first();
        $seatB = $plan->seats()->where(['exam_seat_plan_room_id' => $b->id, 'row' => $rowB, 'col' => $colB])->first();

        if (! $seatA && ! $seatB) {
            return;
        }

        DB::transaction(function () use ($seatA, $seatB, $a, $b, $rowA, $colA, $rowB, $colB) {
            // Out of the way first: the (room, row, col) key is unique.
            $seatA?->update(['row' => 0, 'col' => 0]);
            $seatB?->update(['exam_seat_plan_room_id' => $a->id, 'row' => $rowA, 'col' => $colA]);
            $seatA?->update(['exam_seat_plan_room_id' => $b->id, 'row' => $rowB, 'col' => $colB]);
        });
    }

    /**
     * The plan as it stands: each room's grid, and who is not seated yet.
     *
     * @return array{rooms: Collection<int, array{room: ExamSeatPlanRoom, grid: array<int, array<int, ?ExamSeat>>, used: int}>, unseated: Collection<int, array<string, mixed>>, seated: int, needed: int}
     */
    public function layout(ExamSeatPlan $plan): array
    {
        $plan->loadMissing('exam');
        $seats = $plan->seats()->with(['student', 'schoolClass', 'section', 'paper.subject'])->get()->groupBy('exam_seat_plan_room_id');
        $candidates = $this->candidates($plan->exam, $plan->exam_on->toDateString());
        $seatedIds = $plan->seats()->pluck('student_id')->map(fn ($id) => (int) $id);

        $rooms = $plan->rooms()->with(['room', 'invigilator'])->get()->map(function (ExamSeatPlanRoom $room) use ($seats) {
            $grid = [];
            $mine = $seats->get($room->id, collect())->keyBy(fn (ExamSeat $s) => $s->row.'-'.$s->col);

            for ($r = 1; $r <= $room->rows; $r++) {
                for ($c = 1; $c <= $room->columns; $c++) {
                    $grid[$r][$c] = $mine->get($r.'-'.$c);
                }
            }

            return ['room' => $room, 'grid' => $grid, 'used' => $mine->count()];
        });

        return [
            'rooms' => $rooms,
            'unseated' => $candidates->reject(fn (array $c) => $seatedIds->contains($c['student_id']))->values(),
            'seated' => $seatedIds->count(),
            'needed' => $candidates->count(),
        ];
    }

    /**
     * Where each class-section sits, for the notice board and the class
     * teacher: room and seats, in roll order.
     *
     * @return Collection<int, array{label: string, rooms: Collection<int, array{room: string, from: string, to: string, count: int}>}>
     */
    public function byClass(ExamSeatPlan $plan): Collection
    {
        return $plan->seats()
            ->with(['schoolClass', 'section', 'planRoom.room'])
            ->get()
            ->sortBy(fn (ExamSeat $s) => [$s->schoolClass->sequence ?? 0, $s->section?->name ?? '', $s->planRoom->sort_order, $s->row, $s->col])
            ->groupBy(fn (ExamSeat $s) => $s->school_class_id.'-'.($s->section_id ?? 0))
            ->map(fn (Collection $seats) => [
                'label' => $seats->first()->schoolClass->name.($seats->first()->section ? ' '.$seats->first()->section->name : ''),
                'rooms' => $seats->groupBy('exam_seat_plan_room_id')->map(fn (Collection $in) => [
                    'room' => $in->first()->planRoom->room->name,
                    'from' => $in->first()->label(),
                    'to' => $in->last()->label(),
                    'count' => $in->count(),
                ])->values(),
            ])
            ->values();
    }

    // ============================================================ internals

    private function place(ExamSeatPlan $plan, int $roomId, int $row, int $col): ExamSeatPlanRoom
    {
        $room = $plan->rooms()->find($roomId);

        if (! $room || $row < 1 || $col < 1 || $row > $room->rows || $col > $room->columns) {
            throw new DomainRefusal(__('That seat is not in this plan. Reload and try again.'));
        }

        return $room;
    }

    /**
     * Seat by seat, row by row: the class with most students still to seat
     * that is neither beside nor in front of this seat. Only when every other
     * class is seated does a class sit next to itself.
     *
     * @param  Collection<int, ExamSeatPlanRoom>  $rooms
     * @param  Collection<int, array<string, mixed>>  $students
     * @return list<array<string, mixed>>
     */
    private function mixed(Collection $rooms, Collection $students): array
    {
        $queues = $students->groupBy('group')->map(fn (Collection $g) => $g->values()->all())->all();
        $placed = [];

        foreach ($rooms as $room) {
            $taken = [];

            for ($r = 1; $r <= $room->rows; $r++) {
                for ($c = 1; $c <= $room->columns; $c++) {
                    if ($queues === []) {
                        break 3;
                    }

                    $near = array_filter([$taken[$r][$c - 1] ?? null, $taken[$r - 1][$c] ?? null]);
                    $pick = null;

                    foreach ($queues as $group => $queue) {
                        if (in_array((string) $group, $near, true)) {
                            continue;
                        }

                        if ($pick === null || count($queue) > count($queues[$pick])) {
                            $pick = (string) $group;
                        }
                    }

                    // Only one class left, and it is next door: leave the seat
                    // empty while the room still has space for the rest.
                    if ($pick === null) {
                        $left = array_sum(array_map('count', $queues));
                        $roomLeft = ($room->rows - $r) * $room->columns + ($room->columns - $c);

                        if ($roomLeft >= $left) {
                            continue;
                        }

                        $pick = (string) array_key_first($queues);
                    }

                    $student = array_shift($queues[$pick]);

                    if ($queues[$pick] === []) {
                        unset($queues[$pick]);
                    }

                    $taken[$r][$c] = $pick;
                    $placed[] = $this->seatRow($room, $r, $c, $student);
                }
            }
        }

        // Seats skipped to keep a class apart may leave students over; they
        // go into whatever is free, in order.
        return $queues === [] ? $placed : $this->fillRemaining($rooms, $placed, array_merge(...array_values($queues)));
    }

    /**
     * @param  Collection<int, ExamSeatPlanRoom>  $rooms
     * @param  Collection<int, array<string, mixed>>  $students
     * @return list<array<string, mixed>>
     */
    private function classWise(Collection $rooms, Collection $students): array
    {
        return $this->fillRemaining($rooms, [], $students->values()->all());
    }

    /**
     * @param  Collection<int, ExamSeatPlanRoom>  $rooms
     * @param  list<array<string, mixed>>  $placed
     * @param  list<array<string, mixed>>  $students
     * @return list<array<string, mixed>>
     */
    private function fillRemaining(Collection $rooms, array $placed, array $students): array
    {
        $used = collect($placed)->map(fn ($p) => $p['exam_seat_plan_room_id'].'-'.$p['row'].'-'.$p['col'])->flip();

        foreach ($rooms as $room) {
            for ($r = 1; $r <= $room->rows; $r++) {
                for ($c = 1; $c <= $room->columns; $c++) {
                    if ($students === []) {
                        return $placed;
                    }

                    if (! $used->has($room->id.'-'.$r.'-'.$c)) {
                        $placed[] = $this->seatRow($room, $r, $c, array_shift($students));
                    }
                }
            }
        }

        return $placed;
    }

    /** @param array<string, mixed> $student */
    private function seatRow(ExamSeatPlanRoom $room, int $row, int $col, array $student): array
    {
        return [
            'exam_seat_plan_room_id' => $room->id,
            'row' => $row,
            'col' => $col,
            'student_id' => $student['student_id'],
            'exam_subject_id' => $student['paper_id'],
            'school_class_id' => $student['class_id'],
            'section_id' => $student['section_id'],
        ];
    }

    /** Rows and columns to suggest for a room: six across, as many rows as its seats need. */
    public static function suggestedLayout(Room $room): array
    {
        $columns = 6;
        $rows = $room->capacity ? (int) ceil($room->capacity / $columns) : 5;

        return ['rows' => max(1, min(self::MAX_SIDE, $rows)), 'columns' => $columns];
    }

    /** @return Collection<int, string> Y-m-d days with papers */
    public function days(Exam $exam): Collection
    {
        return $this->attendance->days($exam);
    }

    public function dayLabel(string $day): string
    {
        return Carbon::parse($day)->translatedFormat('D, j M');
    }
}
