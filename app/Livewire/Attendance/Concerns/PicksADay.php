<?php

namespace App\Livewire\Attendance\Concerns;

use App\Services\AttendanceService;
use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

/**
 * The day a marking screen is on. In the URL, defaults to today, and anything
 * that is not a real Y-m-d date - a typo in a bookmark - falls back to today
 * rather than an error page.
 *
 * The using component declares `public string $date` itself, with its own
 * #[Url] attribute.
 */
trait PicksADay
{
    /** The "declare a holiday" box is open. */
    public bool $declaring = false;

    public string $holidayReason = '';

    /**
     * Shut the school on the day on screen - every class and the staff, not
     * just this section - with a reason that prints on the register.
     */
    public function declareHoliday(): void
    {
        $this->validate(
            ['holidayReason' => ['required', 'string', 'max:80']],
            ['holidayReason.required' => __('Say why the school is shut — it prints on the register.')],
        );

        try {
            app(AttendanceService::class)->declareHoliday($this->day(), null, $this->holidayReason);
        } catch (RuntimeException $e) {
            $this->addError('holidayReason', $e->getMessage());

            return;
        }

        $this->declaring = false;
        $this->holidayReason = '';
        $this->toast(__(':date is now a holiday for the whole school.', ['date' => $this->day()->format('d/m/Y')]));
    }

    /** Take back a declared holiday; the day can be marked again. */
    public function undoHoliday(): void
    {
        if (app(AttendanceService::class)->removeHoliday($this->day())) {
            $this->toast(__(':date is a working day again.', ['date' => $this->day()->format('d/m/Y')]));
        }
    }

    public function cancelDeclaring(): void
    {
        $this->declaring = false;
        $this->holidayReason = '';
        $this->resetValidation('holidayReason');
    }

    protected function normaliseDate(): void
    {
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $this->date);
            $this->date = $parsed && $parsed->format('Y-m-d') === $this->date ? $this->date : today()->toDateString();
        } catch (Throwable) {
            $this->date = today()->toDateString();
        }
    }

    public function updatedDate(): void
    {
        $this->normaliseDate();
    }

    /** Step a day back or forward; never past today. */
    public function shiftDay(int $days): void
    {
        $next = Carbon::parse($this->date)->addDays($days);
        $this->date = ($next->isAfter(today()) ? today() : $next)->toDateString();
    }

    public function goToday(): void
    {
        $this->date = today()->toDateString();
    }

    protected function day(): Carbon
    {
        return Carbon::parse($this->date);
    }
}
