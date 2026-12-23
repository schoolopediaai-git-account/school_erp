<?php

namespace App\Livewire\Attendance\Concerns;

use App\Livewire\Attributes\Can;
use App\Services\AttendanceService;
use App\Support\Context\SchoolContext;
use App\Support\Context\SessionDates;
use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

/**
 * The day a marking screen is on. In the URL, defaults to today (the
 * session's last day once the session picked in the top bar is over), and
 * anything that is not a real Y-m-d date - a typo in a bookmark - falls back
 * to that day rather than an error page.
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
    #[Can('settings.holidays:add')]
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
    #[Can('settings.holidays:delete')]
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

    /**
     * A real Y-m-d day kept inside the session picked in the top bar and
     * never after today (insideSession()). A typo lands on today - or on the
     * session's last day once that session is over - and a bookmark from
     * another year on the nearest day of this one.
     */
    protected function normaliseDate(): void
    {
        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $this->date);
            $valid = $parsed && $parsed->format('Y-m-d') === $this->date;
        } catch (Throwable) {
            $valid = false;
        }

        $this->date = $valid
            ? $this->insideSession(Carbon::parse($this->date))
            : $this->insideSession(today());
    }

    public function updatedDate(): void
    {
        $this->normaliseDate();
    }

    /** Step a day back or forward; never past today, never out of the session. */
    public function shiftDay(int $days): void
    {
        $this->date = $this->insideSession(Carbon::parse($this->date)->addDays($days));
    }

    public function goToday(): void
    {
        $this->date = $this->insideSession(today());
    }

    /**
     * The day pulled inside the session, and never after today: a session
     * that has not started yet opens on today (owner, 2026-12-06), where
     * the service then says the day is outside the session.
     */
    private function insideSession(Carbon $day): string
    {
        $day = SessionDates::clamp($day->isAfter(today()) ? today() : $day, app(SchoolContext::class)->session());

        return ($day->isAfter(today()) ? today() : $day)->toDateString();
    }

    protected function day(): Carbon
    {
        return Carbon::parse($this->date);
    }
}
