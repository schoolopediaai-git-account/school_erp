<?php

namespace App\Livewire\Attendance;

use App\Livewire\Attributes\Can;
use App\Livewire\Concerns\InteractsWithToasts;
use App\Models\Holiday;
use App\Services\AttendanceService;
use App\Support\Context\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Component;
use RuntimeException;

/**
 * Days the school is shut on top of Sundays. Add one day or a range (the
 * Diwali break), remove one. Nobody is marked on a holiday and it is not a
 * working day in any percentage.
 *
 * Each holiday says who it is for (payroll design §5.3): students only (a
 * PTM or result day - the staff still come), staff only, or both. A staff
 * holiday is never a salary cut and never counts inside a leave.
 */
class HolidayList extends Component
{
    use InteractsWithToasts;

    /** @var array{from: string, to: string, name: string, applies_to: string} */
    public array $form = ['from' => '', 'to' => '', 'name' => '', 'applies_to' => Holiday::APPLIES_BOTH];

    public ?int $confirmingDelete = null;

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
    }

    #[Can('settings.holidays:add')]
    public function add(AttendanceService $attendance): void
    {
        $this->validate([
            'form.from' => ['required', 'date'],
            'form.to' => ['nullable', 'date', 'after_or_equal:form.from'],
            'form.name' => ['required', 'string', 'max:80'],
            'form.applies_to' => ['required', Rule::in(Holiday::APPLIES_TO)],
        ], [
            'form.to.after_or_equal' => __('The last day cannot be before the first.'),
        ], [
            'form.from' => 'date',
            'form.to' => __('last day'),
            'form.name' => __('name'),
            'form.applies_to' => __('holiday for'),
        ]);

        try {
            $added = $attendance->declareHoliday(
                Carbon::parse($this->form['from']),
                $this->form['to'] ? Carbon::parse($this->form['to']) : null,
                $this->form['name'],
                $this->form['applies_to'],
            );
        } catch (RuntimeException $e) {
            $this->addError('form.from', $e->getMessage());

            return;
        }

        $this->form = ['from' => '', 'to' => '', 'name' => '', 'applies_to' => Holiday::APPLIES_BOTH];
        $this->resetValidation();
        $this->toast(trans_choice('{0}Those days were already holidays.|{1}1 holiday added.|[2,*]:count holidays added.', $added, ['count' => $added]));
    }

    #[Can('settings.holidays:delete')]
    public function delete(): void
    {
        $holiday = Holiday::findOrFail($this->confirmingDelete);
        $holiday->delete();

        $this->confirmingDelete = null;
        $this->toast(__(':date is a working day again.', ['date' => $holiday->date->format('d/m/Y')]));
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $session = app(SchoolContext::class)->session();

        $holidays = Holiday::query()
            ->when($session, fn ($q) => $q->whereBetween('date', [$session->starts_on, $session->ends_on]))
            ->orderBy('date')
            ->get();

        return view('livewire.attendance.holidays', [
            'upcoming' => $holidays->filter(fn (Holiday $h) => $h->date->gte(today()))->values(),
            'past' => $holidays->filter(fn (Holiday $h) => $h->date->lt(today()))->reverse()->values(),
            'session' => $session,
            'confirmDelete' => $this->confirmingDelete ? Holiday::find($this->confirmingDelete) : null,
            'audiences' => self::audiences(),
        ]);
    }

    /**
     * Holiday::APPLIES_TO in words, in the order the form offers them.
     *
     * @return array<string, string>
     */
    public static function audiences(): array
    {
        return array_combine(Holiday::APPLIES_TO, array_map(fn (string $code) => match ($code) {
            Holiday::APPLIES_STUDENTS => __('Students only'),
            Holiday::APPLIES_STAFF => __('Staff only'),
            default => __('Students and staff'),
        }, Holiday::APPLIES_TO));
    }
}
