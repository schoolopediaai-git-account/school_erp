<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Appointment;
use App\Services\AppointmentService;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\Topic;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;

/**
 * Parent appointments for the chatbot (appointments-plan.md §3): a parent's
 * "when is my appointment", and the desk's "how many appointments today".
 *
 * Read only through AppointmentService - forParent() is the parent's own
 * children only (ParentScope), counts() / today() answer nothing to a login
 * without the Appointments page. No mobile number or reason goes into a
 * reply.
 */
final class Appointments extends Topic
{
    /** The most appointments a reply lists. */
    private const LIST = 8;

    public function __construct(private readonly AppointmentService $appointments) {}

    public function questions(): array
    {
        return [
            'appointment_parent_next' => [
                'label' => 'When is my appointment at school?',
                'audience' => 'parent',
                'abilities' => [AppointmentService::ASK],
                'words' => [
                    ['appointment', 'appointments'],
                    ['when', 'next', 'my', 'status', 'confirmed', 'time', 'date', 'day', 'upcoming', 'booked', 'waiting', 'list'],
                ],
                'examples' => ['When is my appointment?', 'Is my appointment confirmed?', 'My next appointment at school'],
                'description' => 'A parent\'s own next confirmed appointment at school (day, time, whom they meet), and how many requests still wait for the school\'s answer.',
                'properties' => [],
            ],
            'appointment_desk_today' => [
                'label' => 'How many appointments are there today, and how many are waiting?',
                'audience' => 'staff',
                'abilities' => [AppointmentService::PAGE],
                'words' => [
                    ['appointment', 'appointments'],
                    ['today', 'waiting', 'pending', 'count', 'many', 'list', 'who', 'coming', 'confirmed'],
                ],
                'examples' => ['How many appointments today?', 'Which appointments are waiting?', 'Parent appointments today'],
                'description' => 'Parents\' appointments confirmed for today, by time, and how many requests are waiting for an answer.',
                'properties' => [],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return $ask->question === 'appointment_parent_next' ? $this->parent($ask) : $this->desk($ask);
    }

    private function parent(Ask $ask): ChatReply
    {
        $next = $this->appointments->nextForParent($ask->user);
        $waiting = (clone $this->appointments->forParent($ask->user))
            ->reorder()
            ->setEagerLoads([])
            ->where('status', Appointment::WAITING)
            ->whereDate('asked_on', '>=', CarbonImmutable::today()->toDateString())
            ->count();

        $text = $next
            ? 'Your next appointment is on '.$next->day()->format('d/m/Y').' at '.$next->timeLabel()
                .', with '.($next->meetWith?->name ?? 'the school').' (for '.($next->student?->first_name ?? 'your child').').'
            : 'You have no confirmed appointment coming up.';

        if ($waiting > 0) {
            $text .= ' '.$waiting.' '.($waiting === 1 ? 'request is' : 'requests are').' waiting for the school to answer.';
        }

        return $this->answered($ask, $text);
    }

    private function desk(Ask $ask): ChatReply
    {
        if (! $this->appointments->isDesk($ask->user)) {
            return $this->denied($ask);
        }

        $counts = $this->appointments->counts($ask->user);
        $today = $this->appointments->today($ask->user);
        $link = $this->link($ask->user, 'Open Appointments', 'frontdesk.appointments', [], AppointmentService::PAGE);

        $text = $today->isEmpty()
            ? 'No appointment is confirmed for today.'
            : $today->count().' '.($today->count() === 1 ? 'appointment' : 'appointments').' today: '
                .$this->names($today->take(self::LIST)->map(fn (Appointment $a) => $a->timeLabel().' '.($a->student?->fullName() ?? '')
                    .($a->meetWith ? ' with '.$a->meetWith->name : '')))
                .($today->count() > self::LIST ? ' and '.($today->count() - self::LIST).' more' : '').'.';

        $text .= $counts['waiting'] === 0
            ? ' None is waiting for an answer.'
            : ' '.$counts['waiting'].' '.($counts['waiting'] === 1 ? 'request is' : 'requests are').' waiting for an answer.';

        return $this->answered($ask, $text, [$link]);
    }
}
