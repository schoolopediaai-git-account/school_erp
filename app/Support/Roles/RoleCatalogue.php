<?php

namespace App\Support\Roles;

/**
 * The roles the application itself understands (ADR-004).
 *
 * Installed by the migration rather than a seeder: production runs migrations
 * and skips seeders, and a school whose only account has no role is a school
 * nobody can administer.
 *
 * A school may add its own roles on top - "Lab assistant", "Sports coach" -
 * but it cannot delete these, because the code names them.
 */
class RoleCatalogue
{
    /** @return list<array{code: string, name: string, scope: string, description: string, is_system: bool, sort_order: int}> */
    public static function rows(): array
    {
        $rows = [];
        $order = 0;

        foreach (self::definitions() as $code => [$name, $scope, $description]) {
            $rows[] = [
                'code' => $code,
                'name' => $name,
                'scope' => $scope,
                'description' => $description,
                'is_system' => true,
                'sort_order' => $order += 10,
            ];
        }

        return $rows;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function definitions(): array
    {
        return [
            // Runs the software. Everything else is granted by this account.
            'super_admin' => ['Super admin', 'system', 'Full access, including roles and school setup'],
            'admin' => ['Administrator', 'staff', 'Day-to-day administration across every module'],
            'principal' => ['Principal', 'staff', 'Heads the school; signs transfer certificates'],
            'vice_principal' => ['Vice principal', 'staff', 'Deputises for the principal'],
            'coordinator' => ['Coordinator', 'staff', 'Runs a wing or a stage - primary, middle, senior'],
            'head_of_department' => ['Head of department', 'staff', 'Leads a subject department'],
            'teacher' => ['Teacher', 'staff', 'Teaches, marks attendance, enters marks'],
            'class_teacher' => ['Class teacher', 'staff', 'A teacher who also owns a section'],
            'librarian' => ['Librarian', 'staff', 'Runs the library'],
            'counsellor' => ['Counsellor', 'staff', 'Student guidance and wellbeing'],
            'lab_assistant' => ['Lab assistant', 'staff', 'Supports the science and computer labs'],
            'accountant' => ['Accountant', 'staff', 'Fee collection, receipts and the ledger'],
            'clerk' => ['Office clerk', 'staff', 'Admissions desk and records'],
            'receptionist' => ['Receptionist', 'staff', 'Front desk and visitor register'],
            'transport_incharge' => ['Transport in-charge', 'staff', 'Routes, vehicles and drivers'],
            'hostel_warden' => ['Hostel warden', 'staff', 'Dormitory and boarders'],
            'nurse' => ['Nurse', 'staff', 'Medical room and health records'],
            'security' => ['Security', 'staff', 'Gate, visitor passes and premises'],
            'support_staff' => ['Support staff', 'staff', 'Housekeeping, maintenance and grounds'],
            // The accounts module's two (M10-36). Existing installs get them
            // from 2026_10_02_180000_add_accounts_roles.
            'store_keeper' => ['Store keeper', 'staff', 'Stock in, stock out and stock counts'],
            'auditor' => ['Auditor', 'staff', 'Reads every account report and voucher; enters nothing'],
            // Not staff, and that is exactly why scope exists.
            'student' => ['Student', 'student', 'Sees their own record, timetable and results'],
            'parent' => ['Parent / guardian', 'parent', 'Sees their children, fees and communication'],
        ];
    }
}
