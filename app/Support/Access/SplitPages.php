<?php

namespace App\Support\Access;

/**
 * Dropdowns whose entries shared one tick, each entry now its own page on
 * Settings -> Permissions (owner, 2026-12-12: "same dusre pages ke routes ke
 * liye vi kardena", after Accounts - AccountsAbilities).
 *
 * The dropdown's own tick stays and keeps its first entry: Exam reports is
 * still "Consolidated - all class", with its Edit for the report layouts,
 * rules and notes; Payroll is still the salary sheets and payslips. Every
 * other entry is a tick of its own.
 *
 * LEGACY is how the old tick was turned into the new ones on the update
 * (2026_12_12_290000_split_exam_report_and_payroll_permissions): whoever had
 * the dropdown has every entry, so nobody's access changed.
 */
class SplitPages
{
    public const EXAM_REPORTS = 'exams.reports';

    /** Exam reports page (route `exams.report.<page>`) => its tick. */
    public const EXAM_PAGES = [
        'all-class' => self::EXAM_REPORTS,
        'marksheet' => 'exams.report.marksheet',
        'ia-9-10' => 'exams.report.ia-9-10',
        'combine' => 'exams.report.combine',
        'tabulation' => 'exams.report.tabulation',
        'cards' => 'exams.report.cards',
        'udise' => 'exams.report.udise',
        'toolsheets' => 'exams.report.toolsheets',
        'academic' => 'exams.report.academic',
        'activity' => 'exams.report.activity',
        'notes' => 'exams.report.notes',
        // Edit only, as before (ExamReports::EDIT).
        'rules' => self::EXAM_REPORTS,
    ];

    public const PAYROLL = 'payroll.view';

    public const PAYROLL_ADVANCES = 'payroll.advances';

    public const PAYROLL_STATUTORY = 'payroll.statutory';

    public const PAYROLL_REPORTS = 'payroll.reports';

    /** The tick an Exam reports page needs. */
    public static function examPage(string $page): string
    {
        return self::EXAM_PAGES[$page] ?? self::EXAM_REPORTS;
    }

    /**
     * The tick a printed exam sheet needs (ExamExportController::printSheet):
     * the Students tabulation, or one of the Toolsheets page's.
     */
    public static function examPrint(string $kind): string
    {
        return $kind === 'tabulation' ? self::EXAM_PAGES['tabulation'] : self::EXAM_PAGES['toolsheets'];
    }

    /** @return list<string> every Exam reports tick, the dropdown's own first */
    public static function examTicks(): array
    {
        return array_values(array_unique(array_values(self::EXAM_PAGES)));
    }

    /** @return array<string, list<string>> old tick => the new ticks it also gave */
    public static function legacy(): array
    {
        return [
            self::EXAM_REPORTS => array_values(array_diff(self::examTicks(), [self::EXAM_REPORTS])),
            self::PAYROLL => [self::PAYROLL_ADVANCES, self::PAYROLL_STATUTORY, self::PAYROLL_REPORTS],
        ];
    }

    /**
     * A list written in the old ticks (the shipped defaults), with the new
     * ones each of them gave.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public static function expand(array $abilities): array
    {
        $legacy = self::legacy();

        return array_values(array_unique(array_merge($abilities, ...array_map(fn (string $a) => $legacy[$a] ?? [], $abilities))));
    }
}
