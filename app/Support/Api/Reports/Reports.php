<?php

namespace App\Support\Api\Reports;

use App\Models\User;

/**
 * Every report the app can open (director-app-contract.md §1), in the order
 * the list shows them. The route file reads this to give each key its own
 * route and ability; the list reads it to leave out what a login may not open.
 */
final class Reports
{
    /** @var array<string, class-string<ReportBuilder>> */
    public const BUILDERS = [
        'fees-collection' => FeesCollectionReport::class,
        'fees-concessions' => FeesConcessionsReport::class,
        'fees-summary' => FeesSummaryReport::class,
        'fees-dues' => FeesDuesReport::class,
        'fees-defaulters' => FeesDefaultersReport::class,
        'fees-head-wise' => FeesHeadWiseReport::class,
        'accounts-dashboard' => AccountsDashboardReport::class,
        'staff-attendance' => StaffAttendanceReport::class,
        'students-class-wise' => StudentsClassWiseReport::class,
    ];

    /** The ability each key's route carries. Written here so routes need not build a builder. */
    public const ABILITIES = [
        'fees-collection' => 'fees.dues',
        'fees-concessions' => 'fees.dues',
        'fees-summary' => 'fees.dues',
        'fees-dues' => 'reports.fees.dues',
        'fees-defaulters' => 'reports.fees.defaulters',
        'fees-head-wise' => 'fees.dues',
        'accounts-dashboard' => 'accounts.view',
        'staff-attendance' => 'reports.attendance.staff',
        'students-class-wise' => 'students.incomplete',
    ];

    public static function get(string $key): ?ReportBuilder
    {
        $class = self::BUILDERS[$key] ?? null;

        return $class !== null ? app($class) : null;
    }

    /**
     * The reports this login may open: its token holds the ability and the
     * licence leaves it on (User::tokenCan).
     *
     * @return list<array{key: string, title: string, group: string}>
     */
    public static function for(User $user): array
    {
        $list = [];

        foreach (array_keys(self::BUILDERS) as $key) {
            $report = self::get($key);

            if ($report === null || ! $user->tokenCan($report->ability()) || ! $report->opensFor($user)) {
                continue;
            }

            $list[] = ['key' => $key, 'title' => $report->title(), 'group' => $report->group()];
        }

        return $list;
    }
}
