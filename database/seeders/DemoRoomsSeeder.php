<?php

namespace Database\Seeders;

use App\Models\Room;
use App\Models\SchoolClass;
use App\Services\TimetableSetupService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Seeder;

/**
 * Rooms to try Timetable setup with: a classroom for every live section and
 * four to spare, twelve to a floor (Room 101, Room 102 ... Room 412), and
 * the special rooms a subject asks for - labs, a library, grounds, an art
 * and a music room, a hall.
 *
 * Only the rooms: no section is given a home room, so choosing one on
 * Timetable setup can be tried. TimetableSeeder builds a whole school's
 * timetable, rooms included; this is for a database that has its classes
 * and wants the rest done by hand.
 *
 *   php artisan db:seed --class=DemoRoomsSeeder
 *
 * Safe to run again: a room whose name is taken is skipped.
 */
class DemoRoomsSeeder extends Seeder
{
    private const SPECIAL = [
        ['Physics lab', 'SCIENCE_LAB', 30], ['Chemistry lab', 'SCIENCE_LAB', 30], ['Biology lab', 'SCIENCE_LAB', 30],
        ['Junior science lab', 'SCIENCE_LAB', 40],
        ['Computer lab 1', 'COMPUTER_LAB', 40], ['Computer lab 2', 'COMPUTER_LAB', 40],
        ['Library', 'LIBRARY', 60],
        ['Main ground', 'GROUND', null], ['Basketball court', 'GROUND', null], ['Indoor games room', 'GROUND', 40],
        ['Art room', 'ACTIVITY', 40], ['Music room', 'ACTIVITY', 40],
        ['Assembly hall', 'HALL', 400],
    ];

    public function run(): void
    {
        if (app(SchoolContext::class)->school() === null) {
            $this->command?->warn('No school yet - run the school seeder first.');

            return;
        }

        $setup = app(TimetableSetupService::class);
        $sections = \DB::table('school_class_section')->where('is_active', true)
            ->where('academic_session_id', SchoolClass::sectionSessionId())->count();
        $added = 0;

        $rooms = collect(range(0, $sections + 3))
            ->map(fn (int $i) => ['Room '.(intdiv($i, 12) + 1).sprintf('%02d', $i % 12 + 1), 'CLASSROOM', 40])
            ->concat(self::SPECIAL);

        foreach ($rooms as [$name, $kind, $capacity]) {
            if (Room::query()->where('name', $name)->exists()) {
                continue;
            }

            $setup->saveRoom(['name' => $name, 'kind' => $kind, 'capacity' => $capacity]);
            $added++;
        }

        $this->command?->info("{$added} demo rooms added.");
    }
}
