<?php

namespace Database\Seeders;

use App\Models\Notice;
use App\Models\User;
use App\Services\NoticeService;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * A term's worth of board: the notices a CBSE school actually puts up, and
 * the events it actually runs.
 *
 * Every state the screen can show is here - pinned, plain, heads-only, a
 * draft waiting to go up, and one already taken down - so nobody has to
 * create test data to see what the board looks like when it is being used.
 *
 * The principal's login writes them, so "put up by" reads as a person rather
 * than as the system.
 */
class NoticeSeeder extends Seeder
{
    /**
     * [days from today, kind, audience, title, body, event time, venue,
     *  days it stays up, pinned, what became of it]
     */
    private const BOARD = [
        [-9, 'NOTICE', 'ALL', 'Winter uniform from 1 November',
            'Full winter uniform for all classes from Monday 1 November. Class teachers to inform parents in the diary this week.',
            null, null, 40, false, 'PUBLISHED'],
        [-6, 'NOTICE', 'TEACHING', 'Unit Test II question papers due to the exam cell by Wednesday',
            'Two sets per subject, sealed, with the marking scheme. Hand them to the exam cell in person — not through students.',
            null, null, 14, true, 'PUBLISHED'],
        [-4, 'NOTICE', 'ALL', 'School closes at 12:30 on Saturday for staff training',
            'Buses will run at 12:45. Please make sure every child in your class knows before they leave on Friday.',
            null, null, 10, false, 'PUBLISHED'],
        [-2, 'NOTICE', 'OFFICE', 'Fee counter open till 4 pm on the last three days of the month',
            'Extra counter in the front office. Cash only up to ₹20,000; above that, cheque or online.',
            null, null, 20, false, 'PUBLISHED'],
        [-1, 'NOTICE', 'HEADS', 'Board affiliation file review on Friday',
            'Please bring your department’s teacher qualification records and the in-service training register.',
            null, null, 7, false, 'PUBLISHED'],

        [3, 'EVENT', 'TEACHING', 'Parent-teacher meeting — primary wing',
            'Classes I to V. Report cards to be ready and signed by the class teacher the evening before.',
            '09:00', 'Primary wing', 30, false, 'PUBLISHED'],
        [6, 'EVENT', 'ALL', 'Unit Test II begins',
            'Classes VI to X. Invigilation duty chart goes up on the staff room board on Monday.',
            '08:30', 'Halls A and B', 30, true, 'PUBLISHED'],
        [12, 'EVENT', 'ALL', 'Inter-house science quiz',
            'Four houses, two rounds. Staff are welcome to watch the final round after the lunch break.',
            '11:00', 'Auditorium', 30, false, 'PUBLISHED'],
        [18, 'EVENT', 'ALL', 'Annual sports day',
            'Full day. House colours, and staff on duty as per the chart circulated separately.',
            '08:00', 'School ground', 40, false, 'PUBLISHED'],
        [25, 'EVENT', 'TEACHING', 'CBSE capacity building workshop — Mathematics',
            'One teacher per class group. Give your name to the academic coordinator by the 20th.',
            '10:00', 'Computer lab', 30, false, 'PUBLISHED'],

        // Not on the board: one still being written, one already taken down.
        [5, 'EVENT', 'ALL', 'Diwali break — school reopens on the 26th',
            'Dates to be confirmed with the management before this goes up.',
            null, null, 30, false, 'DRAFT'],
        [-30, 'NOTICE', 'ALL', 'Independence Day assembly — 15 August',
            'Assembly at 07:30, full white uniform.',
            null, null, 5, false, 'ARCHIVED'],
    ];

    public function run(): void
    {
        $context = app(SchoolContext::class);

        if ($context->school() === null || $context->session() === null) {
            return;
        }

        $notices = app(NoticeService::class);
        $author = User::query()->where('email', 'principal@school.test')->first()
            ?? User::query()->where('email', 'admin@school.test')->first();

        $today = CarbonImmutable::today();
        $made = 0;

        foreach (self::BOARD as [$offset, $kind, $audience, $title, $body, $time, $venue, $days, $pinned, $outcome]) {
            // Running the seeder twice should not put the same notice up twice.
            if (Notice::query()->where('title', $title)->exists()) {
                continue;
            }

            $on = $today->addDays($offset);
            $publishOn = $kind === Notice::EVENT ? min($today, $on)->toDateString() : $on->toDateString();

            $notice = $notices->save([
                'title' => $title,
                'body' => $body,
                'kind' => $kind,
                'audience' => $audience,
                'event_on' => $kind === Notice::EVENT ? $on->toDateString() : null,
                'event_time' => $time,
                'venue' => $venue,
                'publish_on' => $publishOn,
                'expires_on' => $on->addDays($days)->toDateString(),
                'is_pinned' => $pinned,
            ], null, $author?->id);

            match ($outcome) {
                'PUBLISHED' => $notices->publish($notice, $author?->id),
                'ARCHIVED' => $notices->archive($notices->publish($notice, $author?->id)),
                default => null,
            };

            $made++;
        }

        $this->command?->info("  Notices: {$made} put on the board.");
    }
}
