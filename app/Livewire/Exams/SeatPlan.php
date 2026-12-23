<?php

namespace App\Livewire\Exams;

use App\Exceptions\DomainRefusal;
use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Exam;
use App\Models\ExamSeatPlan;
use App\Models\Room;
use App\Models\Staff;
use App\Services\ExamAttendanceService;
use App\Services\SeatPlanService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Examination → Seat plan (M11-03, M11-08).
 *
 * Pick the exam and the day, tick the rooms and lay each out, then seat
 * everybody - mixed so no two of a class sit together, or class by class. A
 * seat clicked and then another swaps them. The class list and the print view
 * are what go on the notice board and the hall doors.
 *
 * Thin by ADR-002: every rule is SeatPlanService's.
 */
class SeatPlan extends Component
{
    use InteractsWithToasts;

    #[Url(as: 'exam')]
    public ?int $examId = null;

    #[Url(as: 'day')]
    public string $day = '';

    /** rooms | seats | classes */
    #[Url(as: 'view')]
    public string $view = 'rooms';

    /** @var array<int|string, array{on: bool, rows: string, columns: string, invigilator_id: string}> */
    public array $roomsForm = [];

    public string $mode = ExamSeatPlan::MIX;

    /** The first seat clicked for a swap: [plan room id, row, col]. */
    public ?array $picked = null;

    public function mount(SeatPlanService $seating): void
    {
        $exams = $this->exams();

        if (! $this->examId || ! $exams->contains('id', $this->examId)) {
            $this->examId = $exams->first()?->id;
        }

        $this->pickDay($seating);
        $this->loadRooms($seating);
    }

    public function updatedExamId(): void
    {
        $this->day = '';
        $this->pickDay(app(SeatPlanService::class));
        $this->loadRooms(app(SeatPlanService::class));
    }

    public function updatedDay(): void
    {
        $this->loadRooms(app(SeatPlanService::class));
    }

    public function setView(string $view): void
    {
        $this->view = in_array($view, ['rooms', 'seats', 'classes'], true) ? $view : 'rooms';
        $this->picked = null;
    }

    #[Can('exams.seating:edit')]
    public function saveRooms(SeatPlanService $seating): bool
    {
        $plan = $this->plan($seating);

        if (! $plan) {
            return false;
        }

        $chosen = collect($this->roomsForm)->filter(fn ($r) => $r['on'] ?? false)
            ->map(fn ($r) => ['rows' => $r['rows'], 'columns' => $r['columns'], 'invigilator_id' => $r['invigilator_id']])
            ->all();

        return (bool) $this->attempt(function () use ($seating, $plan, $chosen) {
            $seating->setRooms($plan, $chosen);

            return true;
        });
    }

    #[Can('exams.seating:edit')]
    public function generate(SeatPlanService $seating): void
    {
        if (! $this->saveRooms($seating)) {
            return;
        }

        $count = $this->attempt(fn () => $seating->generate($this->plan($seating), $this->mode, auth()->user()));

        if ($count) {
            $this->view = 'seats';
            $this->toast(trans_choice('{1}1 student seated.|[2,*]:count students seated.', $count, ['count' => $count]));
        }
    }

    /** A seat clicked: the first is remembered, the second swaps with it. */
    #[Can('exams.seating:edit')]
    public function pick(int $roomId, int $row, int $col, SeatPlanService $seating): void
    {
        if ($this->picked === null) {
            $this->picked = [$roomId, $row, $col];

            return;
        }

        [$r, $y, $x] = $this->picked;
        $this->picked = null;

        if ([$r, $y, $x] === [$roomId, $row, $col]) {
            return;
        }

        $plan = $this->plan($seating);

        if ($plan && $this->attempt(fn () => tap(true, fn () => $seating->swap($plan, $r, $y, $x, $roomId, $row, $col)))) {
            $this->toast(__('Seats swapped.'));
        }
    }

    public function cancelPick(): void
    {
        $this->picked = null;
    }

    private function attempt(callable $call): mixed
    {
        $this->resetErrorBag();

        try {
            return $call();
        } catch (DomainRefusal $e) {
            $e->field ? $this->addError($e->field, $e->getMessage()) : $this->toastError($e->getMessage());

            return null;
        }
    }

    private function plan(SeatPlanService $seating): ?ExamSeatPlan
    {
        $exam = $this->examId ? Exam::find($this->examId) : null;

        if (! $exam || $this->day === '') {
            return null;
        }

        return $this->attempt(fn () => $seating->plan($exam, $this->day));
    }

    /** Every room, ticked if the plan uses it, laid out as the plan has it or as suggested. */
    private function loadRooms(SeatPlanService $seating): void
    {
        $plan = $this->plan($seating);
        $used = $plan?->rooms()->get()->keyBy('room_id') ?? collect();
        $this->mode = $plan?->mode ?? ExamSeatPlan::MIX;
        $this->picked = null;

        $this->roomsForm = Room::query()->where('is_active', true)->ordered()->get()
            ->mapWithKeys(function (Room $room) use ($used) {
                $layout = $used->get($room->id) ?? SeatPlanService::suggestedLayout($room);

                return [$room->id => [
                    'on' => $used->has($room->id),
                    'rows' => (string) $layout['rows'],
                    'columns' => (string) $layout['columns'],
                    'invigilator_id' => (string) ($used->get($room->id)?->invigilator_id ?? ''),
                ]];
            })->all();
    }

    private function pickDay(SeatPlanService $seating): void
    {
        $exam = $this->examId ? Exam::find($this->examId) : null;
        $days = $exam ? $seating->days($exam) : collect();

        if ($this->day !== '' && $days->contains($this->day)) {
            return;
        }

        $today = today()->toDateString();
        $this->day = $days->first(fn ($d) => $d >= $today) ?? $days->last() ?? '';
    }

    private function exams()
    {
        return app(ExamAttendanceService::class)->exams();
    }

    #[Layout('components.layouts.app')]
    public function render(SeatPlanService $seating)
    {
        $exams = $this->exams();
        $exam = $this->examId ? $exams->firstWhere('id', $this->examId) : null;
        $plan = $exam && $this->day !== '' ? ExamSeatPlan::query()->where('exam_id', $exam->id)->whereDate('exam_on', $this->day)->first() : null;
        $layout = $plan ? $seating->layout($plan) : null;
        $needed = $layout['needed'] ?? ($exam && $this->day !== '' ? $seating->candidates($exam, $this->day)->count() : 0);

        $chosenSeats = collect($this->roomsForm)->filter(fn ($r) => $r['on'] ?? false)
            ->sum(fn ($r) => max(0, (int) $r['rows']) * max(0, (int) $r['columns']));

        return view('livewire.exams.seat-plan', [
            'exams' => $exams,
            'exam' => $exam,
            'days' => $exam ? $seating->days($exam) : collect(),
            'plan' => $plan,
            'layout' => $layout,
            'needed' => $needed,
            'chosenSeats' => $chosenSeats,
            'rooms' => Room::query()->where('is_active', true)->ordered()->get()->keyBy('id'),
            'staff' => Staff::query()->active()->orderBy('first_name')->get()->mapWithKeys(fn (Staff $s) => [$s->id => $s->fullName()])->all(),
            'byClass' => $plan ? $seating->byClass($plan) : collect(),
            'seating' => $seating,
        ])->title(__('Seat plan'));
    }
}
