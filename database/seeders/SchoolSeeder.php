<?php

namespace Database\Seeders;

use App\Models\AcademicSession;
use App\Models\School;
use Illuminate\Database\Seeder;

class SchoolSeeder extends Seeder
{
    public function run(): void
    {
        $school = School::query()->updateOrCreate(
            ['id' => 1],
            [
                'name' => 'Schoolopedia Public School',
                'board_code' => 'CBSE',
                'affiliation_no' => '2130456',
                'udise_code' => '09876543210',
                'email' => 'office@schoolopedia.test',
                'phone' => '01123456789',
                'address' => '12 Nehru Marg, New Delhi 110001',
            ],
        );

        // Sessions run April to March on both boards.
        foreach ([['2025-26', 2025, false], ['2026-27', 2026, true]] as [$name, $year, $current]) {
            AcademicSession::query()->updateOrCreate(
                ['school_id' => $school->id, 'name' => $name],
                [
                    'starts_on' => "{$year}-04-01",
                    'ends_on' => ($year + 1).'-03-31',
                    'is_current' => $current,
                ],
            );
        }
    }
}
