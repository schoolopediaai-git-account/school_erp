<?php

namespace App\Services\Chatbot;

use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;

/**
 * "6 A ki August attendance report" -> a link to Reports -> Attendance ·
 * students with its filters already chosen, plus that report's "how to read
 * it" steps from docs/help/attendance-reports.md (plan §3.3).
 *
 * The query keys are the screen's own #[Url] names
 * (StudentAttendanceReports, ReportsTheMonth): report, for
 * ("<class>-<section or 0>"), month (Y-m), scope, class, section, below,
 * from, to. The class and section are checked against the person's scope
 * here as well - a second layer; the report screen applies its own.
 */
final class ReportIntent
{
    private const ROUTE = 'reports.attendance.students';

    /** Which help article explains each tab. */
    private const ARTICLES = [
        'month' => 'help:attendance-reports#see-one-sections-month',
        'year' => 'help:attendance-reports#see-the-year-month-by-month',
        'defaulters' => 'help:attendance-reports#find-the-students-below-the-line',
        'summary' => 'help:attendance-reports#compare-the-sections',
    ];

    public function __construct(
        private readonly ClassScope $classes,
        private readonly AttendanceService $attendance,
        private readonly HelpAnswers $help,
        private readonly TeachingScope $scope,
        private readonly SchoolContext $context,
    ) {}

    /** @param  list<string>  $words  the question's canonical words */
    public function answer(User $user, Slots $slots, array $words, string $language): ChatReply
    {
        if ($slots->class && ! $this->classes->allows($user, $slots->class, $slots->section)) {
            return new ChatReply(ChatReply::DENIED, $language, $this->classes->denial($user, $language), matchedKey: 'intent:open_report');
        }

        $report = match (true) {
            in_array('below', $words, true) => 'defaulters',
            in_array('year', $words, true) => 'year',
            in_array('summary', $words, true) => 'summary',
            default => 'month',
        };

        $today = CarbonImmutable::today();
        [$year, $month] = $slots->month ?? [$today->year, $today->month];
        $monthLabel = Phrases::month($year, $month, $language);
        $section = $slots->class ? ($slots->section ?? $this->onlySection($user, $slots->class)) : null;
        $sectionKey = $slots->class && ($section !== null || $this->sectionIds($user, $slots->class) === [0])
            ? $slots->class->id.'-'.($section->id ?? 0)
            : null;
        $label = $slots->class ? ($section ? $this->attendance->label($slots->class, $section) : $slots->class->code) : null;
        $scope = $label ? ' — '.$label : '';

        switch ($report) {
            case 'defaulters':
                $below = $slots->below !== null ? max(30, min(100, $slots->below)) : 75;
                $params = array_filter([
                    'report' => 'defaulters',
                    'class' => $slots->class?->id,
                    'section' => $section?->id,
                    'below' => $below,
                    'from' => $slots->month ? CarbonImmutable::create($year, $month, 1)->toDateString() : null,
                    'to' => $slots->month ? CarbonImmutable::create($year, $month, 1)->endOfMonth()->min($today)->toDateString() : null,
                ]);
                $text = Phrases::get('report_defaulters', $language, ['below' => $below, 'scope' => $scope]);
                break;
            case 'year':
                $params = array_filter(['report' => 'year', 'scope' => $sectionKey]);
                $text = Phrases::get('report_year', $language, ['scope' => $scope]);
                break;
            case 'summary':
                $params = ['report' => 'summary'];
                $text = Phrases::get('report_summary', $language, ['scope' => '']);
                break;
            default:
                $params = array_filter(['report' => 'month', 'for' => $sectionKey, 'month' => sprintf('%04d-%02d', $year, $month)]);
                $text = $sectionKey
                    ? Phrases::get('report_month', $language, ['section' => (string) $label, 'month' => $monthLabel])
                    : Phrases::get('report_month_pick', $language, ['month' => $monthLabel]);
        }

        $guide = $this->help->steps($user, self::ARTICLES[$report], $language);

        return new ChatReply(
            ChatReply::ANSWERED,
            $language,
            $text,
            steps: $guide,
            links: [['label' => Phrases::get('open_report', $language), 'url' => route(self::ROUTE, $params)]],
            matchedKey: 'intent:open_report',
        );
    }

    /**
     * A class named without its section: the section, when the person can
     * see only one of that class (the month report needs one).
     */
    private function onlySection(User $user, SchoolClass $class): ?Section
    {
        $ids = $this->sectionIds($user, $class);

        return count($ids) === 1 && $ids[0] !== 0 ? Section::query()->find($ids[0]) : null;
    }

    /** @return list<int> the sections of a class on the roll this person may see; 0 for a class without sections */
    private function sectionIds(User $user, SchoolClass $class): array
    {
        $sessionId = $this->context->sessionId();
        $query = Enrollment::query()->where('academic_session_id', $sessionId)->where('school_class_id', $class->id);
        $this->scope->onEnrollments($query, $user, $sessionId);

        return $query->distinct()->pluck('section_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }
}
