<?php

namespace Database\Seeders;

use App\Models\Timetable;
use App\Services\TimetableGenerator;
use App\Services\TimetableService;
use App\Support\Context\SchoolContext;
use Illuminate\Database\Seeder;

/**
 * A routine for the demo school: generated from the setup the timetable
 * seeder wrote, then published from the first day of the session, so the
 * timetable screens open on a school that is actually running.
 *
 * Runs once - a school that already has a routine is left alone - and only
 * when the setup is ready, so it never publishes half a timetable.
 */
class TimetableRoutineSeeder extends Seeder
{
    public function run(): void
    {
        $context = app(SchoolContext::class);
        $session = $context->session();

        if ($context->school() === null || $session === null || Timetable::query()->exists()) {
            return;
        }

        $generator = app(TimetableGenerator::class);

        if (! $generator->readiness()['ready']) {
            $this->command?->warn('Timetable setup is not ready; no routine generated.');

            return;
        }

        $draft = $generator->generate(__('Routine :session', ['session' => $session->name]));
        $left = collect($draft->unplaced())->sum('periods');

        app(TimetableService::class)->publish($draft, $session->starts_on);

        $this->command?->info(sprintf(
            'Routine published: %s periods placed%s.',
            number_format($draft->placedCount()),
            $left ? ", {$left} left over" : '',
        ));
    }
}
