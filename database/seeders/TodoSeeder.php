<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * A few to-do items for the admin account, so the dashboard's "On your list
 * today" panel has something in it on a fresh install. Dated from the day the
 * seeder runs, and skipped if the admin already has a list.
 */
class TodoSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@school.test')->first();

        if ($admin === null || $admin->todos()->exists()) {
            return;
        }

        $today = today();

        $admin->todos()->createMany([
            ['title' => 'Staff briefing', 'note' => 'Conference room', 'due_on' => $today, 'due_at' => '10:30'],
            ['title' => 'Class X chemistry practical', 'note' => 'Chemistry lab', 'due_on' => $today, 'due_at' => '12:00'],
            ['title' => 'Transport committee', 'note' => "Principal's office", 'due_on' => $today, 'due_at' => '14:30'],
            ['title' => 'Sign Unit Test II question papers', 'note' => 'Exam cell', 'due_on' => $today->copy()->addDays(2)],
            ['title' => 'Call the bus vendor about route 4', 'note' => null, 'due_on' => null],
            ['title' => 'Approve September timetable changes', 'note' => null, 'due_on' => $today->copy()->subDay(), 'completed_at' => now()->subDay()],
        ]);
    }
}
