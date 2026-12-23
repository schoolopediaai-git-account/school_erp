<?php

namespace App\Services;

use App\Models\Student;
use App\Models\User;
use App\Support\Access\TeachingScope;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who was admitted this session - the dashboard's "Recent admissions" card on
 * the web and the app's home, answered once so the two never disagree.
 *
 * Read through TeachingScope, so a teacher sees only the classes they teach;
 * the students' admission date decides, not when the record was typed in.
 */
class RecentAdmissionsService
{
    /**
     * @return array{session: int, this_month: int, recent: Collection<int, Student>}
     */
    public function summary(User $user, int $limit = 5): array
    {
        $session = app(SchoolContext::class)->session();

        if (! $session) {
            return ['session' => 0, 'this_month' => 0, 'recent' => collect()];
        }

        $admitted = fn (): Builder => app(TeachingScope::class)
            ->onStudents(Student::query(), $user, $session->id)
            ->whereBetween('admission_date', [$session->starts_on, $session->ends_on]);

        $today = Carbon::today();

        return [
            'session' => $admitted()->count(),
            'this_month' => $admitted()
                ->whereBetween('admission_date', [$today->copy()->startOfMonth(), $today->copy()->endOfMonth()])
                ->count(),
            'recent' => $admitted()
                ->with(['photo', 'currentEnrollment.schoolClass', 'currentEnrollment.section'])
                ->orderByDesc('admission_date')
                ->orderByDesc('id')
                ->limit($limit)
                ->get(),
        ];
    }

    /** "Today", else "3 Oct" - the server's words, so no screen formats a date. */
    public static function label(Student $student): ?string
    {
        return $student->admission_date?->isToday()
            ? __('Today')
            : $student->admission_date?->translatedFormat('j M');
    }
}
