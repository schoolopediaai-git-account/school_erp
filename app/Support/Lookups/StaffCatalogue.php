<?php

namespace App\Support\Lookups;

/**
 * The vocabularies the staff module introduces (ADR-017).
 *
 * Designation and department are the two a school will actually edit - every
 * school has its own idea of what a "Coordinator" covers and which departments
 * exist - so they are lookup rows, not an enum in a FormRequest.
 */
class StaffCatalogue
{
    /** @return list<array{type: string, code: string, name: string, sort_order: int}> */
    public static function rows(): array
    {
        $rows = [];

        foreach (self::vocabularies() as $type => $values) {
            $order = 0;

            foreach ($values as $code => $name) {
                $rows[] = [
                    'type' => $type,
                    'code' => (string) $code,
                    'name' => $name,
                    'sort_order' => $order += 10,
                ];
            }
        }

        return $rows;
    }

    /** @return array<string, array<string, string>> */
    public static function vocabularies(): array
    {
        return [
            'designation' => [
                'PRINCIPAL' => 'Principal',
                'VICE_PRINCIPAL' => 'Vice principal',
                'COORDINATOR' => 'Coordinator',
                'HOD' => 'Head of department',
                'PGT' => 'PGT - Post graduate teacher',
                'TGT' => 'TGT - Trained graduate teacher',
                'PRT' => 'PRT - Primary teacher',
                'NTT' => 'NTT - Nursery teacher',
                'SPECIAL_EDUCATOR' => 'Special educator',
                'LIBRARIAN' => 'Librarian',
                'COUNSELLOR' => 'Counsellor',
                'LAB_ASSISTANT' => 'Lab assistant',
                'SPORTS' => 'Physical education teacher',
                'ACCOUNTANT' => 'Accountant',
                'CLERK' => 'Office clerk',
                'RECEPTIONIST' => 'Receptionist',
                'NURSE' => 'Nurse',
                'DRIVER' => 'Driver',
                'SECURITY' => 'Security guard',
                'HOUSEKEEPING' => 'Housekeeping',
                'OTHER' => 'Other',
            ],

            'department' => [
                'ENGLISH' => 'English',
                'HINDI' => 'Hindi',
                'SANSKRIT' => 'Sanskrit',
                'MATHS' => 'Mathematics',
                'SCIENCE' => 'Science',
                'PHYSICS' => 'Physics',
                'CHEMISTRY' => 'Chemistry',
                'BIOLOGY' => 'Biology',
                'SOCIAL_SCIENCE' => 'Social science',
                'COMPUTER' => 'Computer science',
                'COMMERCE' => 'Commerce',
                'ARTS' => 'Arts and crafts',
                'MUSIC' => 'Music and dance',
                'SPORTS' => 'Physical education',
                'PRIMARY' => 'Primary wing',
                'PRE_PRIMARY' => 'Pre-primary wing',
                'LIBRARY' => 'Library',
                'ADMIN' => 'Administration',
                'ACCOUNTS' => 'Accounts',
                'TRANSPORT' => 'Transport',
                'MAINTENANCE' => 'Maintenance',
                'OTHER' => 'Other',
            ],

            'employment_type' => [
                'PERMANENT' => 'Permanent',
                'PROBATION' => 'On probation',
                'CONTRACT' => 'Contractual',
                'PART_TIME' => 'Part time',
                'GUEST' => 'Guest faculty',
                'INTERN' => 'Intern / trainee',
            ],

            'qualification' => [
                'BELOW_10' => 'Below class X',
                'SECONDARY' => 'Class X',
                'SR_SECONDARY' => 'Class XII',
                'DIPLOMA' => 'Diploma',
                'GRADUATE' => 'Graduate',
                'POST_GRADUATE' => 'Post graduate',
                'M_PHIL' => 'M.Phil',
                'PHD' => 'Ph.D',
                'OTHER' => 'Other',
            ],

            'marital_status' => [
                'SINGLE' => 'Single',
                'MARRIED' => 'Married',
                'WIDOWED' => 'Widowed',
                'DIVORCED' => 'Divorced',
                'SEPARATED' => 'Separated',
            ],
        ];
    }
}
