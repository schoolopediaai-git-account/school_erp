<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\FrontDesk\Complaint;
use App\Models\Visitor;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\ComplaintService;
use App\Services\VisitorReportService;
use App\Services\VisitorService;
use App\Support\Access\ComplaintScope;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;

/**
 * The front desk for the chatbot: the visitor book, the visitor report (a
 * month's visits by visitor type) and complaints.
 *
 * Complaints are read through ComplaintScope, like the Complaints page: the
 * desk sees every one, anybody else only the complaints given to them. No
 * mobile number goes into a reply.
 */
final class FrontDesk extends Topic
{
    public function __construct(
        private readonly VisitorService $visitors,
        private readonly ComplaintService $complaints,
        private readonly ComplaintScope $scope,
        private readonly VisitorReportService $report,
    ) {}

    public function questions(): array
    {
        return [
            // Before today's: both have two word groups, and the first wins a
            // tie - "visitors this month" must not be read as today.
            'frontdesk_visitors_month' => [
                'label' => 'How many visitors came this month, and who were they?',
                'audience' => 'staff',
                'abilities' => ['frontdesk.visitors.report'],
                'words' => [
                    ['visitor', 'visitors', 'visitor report', 'parents visited', 'parents came', 'vendors', 'guests'],
                    ['month', 'thismonth', 'lastmonth', 'this month', 'last month', 'monthly', 'visitor report', 'by type', 'visitor type', 'visitor types'],
                ],
                'examples' => ['How many visitors this month?', 'Visitor report for last month', 'How many parents visited this month?'],
                'description' => 'How many visits in a month (default this month): people, how many of each visitor type (parent, vendor, guest...), still inside, and the average time inside. Links to Front desk -> Visitor report.',
                'properties' => ['month' => DataTopics::PROPERTIES['month']],
            ],
            'frontdesk_visitors_today' => [
                'label' => 'How many visitors came today, and who is still inside?',
                'audience' => 'staff',
                'abilities' => ['frontdesk.visitors'],
                'words' => [
                    ['visitor', 'visitors', 'guest', 'guests', 'visitor book'],
                    ['today', 'yesterday', 'inside', 'still', 'now', 'count', 'came', 'list', 'who', 'gate'],
                ],
                'examples' => ['How many visitors today?', 'Which visitors are still inside?', 'Visitors yesterday'],
                'description' => 'How many visitors came on a day (default today) and, for today, who has not been marked out yet.',
                'properties' => ['date' => DataTopics::PROPERTIES['date']],
            ],
            'frontdesk_complaints_open' => [
                'label' => 'How many complaints are still open?',
                'audience' => 'staff',
                // ComplaintScope decides: the desk, or whoever was given one.
                'abilities' => [],
                'words' => [
                    ['complaint', 'complaints', 'grievance', 'grievances'],
                    ['open', 'pending', 'count', 'unresolved', 'not resolved', 'active', 'late', 'oldest', 'in progress', 'status', 'list', 'mine', 'given', 'assigned'],
                ],
                'examples' => ['How many complaints are open?', 'Oldest pending complaint', 'Complaints given to me'],
                'description' => 'Open and in-progress complaints the person may see: how many, how many are late (a week or more) and the oldest ones.',
                'properties' => [],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'frontdesk_visitors_today' => $this->visitors($ask),
            'frontdesk_visitors_month' => $this->month($ask),
            default => $this->complaints($ask),
        };
    }

    private function visitors(Ask $ask): ChatReply
    {
        $today = CarbonImmutable::parse($this->visitors->today());
        $day = $ask->date() ?? $today;
        $isToday = $day->toDateString() === $today->toDateString();

        $visits = $isToday
            ? $this->visitors->browse(VisitorService::TAB_TODAY)
            : $this->visitors->browse(VisitorService::TAB_ALL, '', $day->toDateString());

        $count = (clone $visits)->count();
        $people = (int) (clone $visits)->reorder()->sum('people_count');
        $link = $this->link($ask->user, 'Open the visitor book', 'frontdesk.visitors', $isToday ? ['tab' => VisitorService::TAB_TODAY] : ['tab' => VisitorService::TAB_ALL, 'date' => $day->toDateString()], 'frontdesk.visitors');
        $when = $isToday ? 'today' : 'on '.$day->format('d/m/Y');

        if ($count === 0) {
            return $this->answered($ask, 'No visitor came '.$when.'.', [$link]);
        }

        $text = $count.' '.($count === 1 ? 'visit' : 'visits').' '.$when.($people > $count ? ' ('.$people.' people)' : '').'.';

        if ($isToday) {
            $inside = $this->visitors->browse(VisitorService::TAB_INSIDE)->with('meetStaff')->get();

            $text .= $inside->isEmpty()
                ? ' Nobody is inside now.'
                : ' Still inside: '.$this->names($inside->map(fn (Visitor $v) => $v->name.' (in at '.$v->in_at->setTimezone(VisitorService::TZ)->format('h:i A').')')).'.';
        }

        return $this->answered($ask, $text, [$link]);
    }

    /** A month's visits, by visitor type - the Visitor report's figures. */
    private function month(Ask $ask): ChatReply
    {
        $today = CarbonImmutable::parse($this->visitors->today());
        [$year, $month] = $ask->month() ?? [$today->year, $today->month];
        $start = CarbonImmutable::create($year, $month, 1) ?? $today->startOfMonth();
        $label = $start->format('F Y');

        $filters = $this->report->normalise(['from' => $start->toDateString(), 'to' => $start->endOfMonth()->toDateString()]);
        $summary = $this->report->summary($filters);
        $link = $this->link($ask->user, 'Open the visitor report', 'frontdesk.visitors.report', ['from' => $filters['from'], 'to' => $filters['to']], 'frontdesk.visitors.report');

        if ($summary['visitors'] === 0) {
            return $this->answered($ask, 'No visitor came in '.$label.'.', [$link]);
        }

        $byType = Visitor::query()
            ->whereBetween('visited_on', [$filters['from'], $filters['to']])
            ->with('visitorType:id,name')
            ->get(['id', 'visitor_type_id'])
            ->groupBy(fn (Visitor $v) => $v->visitorType?->getAttribute('name') ?? 'type not written')
            ->map(fn ($rows) => $rows->count())
            ->sortDesc()
            ->map(fn (int $count, string $name) => mb_strtolower($name).' '.$count);

        $text = $summary['visitors'].' '.($summary['visitors'] === 1 ? 'visit' : 'visits').' in '.$label
            .($summary['people'] > $summary['visitors'] ? ' ('.$summary['people'].' people)' : '').'.'
            .' By type: '.$this->names($byType).'.';

        if ($summary['average_minutes'] !== null) {
            $m = $summary['average_minutes'];
            $text .= ' Average time inside: '.($m < 60 ? $m.' min' : intdiv($m, 60).' h'.($m % 60 ? ' '.($m % 60).' min' : '')).'.';
        }

        if ($summary['inside'] > 0) {
            $text .= ' Not marked out: '.$summary['inside'].'.';
        }

        return $this->answered($ask, $text, [$link]);
    }

    private function complaints(Ask $ask): ChatReply
    {
        if (! $this->scope->mayOpen($ask->user)) {
            return $this->denied($ask);
        }

        $counts = $this->complaints->counts($ask->user);
        $active = $counts[Complaint::OPEN] + $counts[Complaint::IN_PROGRESS];
        $all = $this->scope->seesAll($ask->user);
        $link = $all
            ? $this->link($ask->user, 'Open complaints', 'frontdesk.complaints', [], 'frontdesk.complaints')
            : $this->link($ask->user, 'Open my complaints', 'frontdesk.complaints.mine');
        $whose = $all ? '' : ' given to you';

        if ($active === 0) {
            return $this->answered($ask, 'No complaint'.$whose.' is open right now.', [$link]);
        }

        $open = $this->scope->on(Complaint::query(), $ask->user)
            ->whereIn('status', Complaint::ACTIVE)
            ->with('type')
            ->orderBy('complained_on')
            ->orderBy('id')
            ->get();

        $late = $open->filter(fn (Complaint $c) => $c->isLate())->count();

        $text = $active.' '.($active === 1 ? 'complaint' : 'complaints').$whose.' still open ('
            .Complaint::statusLabel(Complaint::OPEN).' '.$counts[Complaint::OPEN].', '
            .Complaint::statusLabel(Complaint::IN_PROGRESS).' '.$counts[Complaint::IN_PROGRESS].').';

        if ($late > 0) {
            $text .= ' '.$late.' open for '.Complaint::LATE_DAYS.' days or more.';
        }

        $text .= ' Oldest: '.$this->names($open->take(5)->map(function (Complaint $c) {
            $type = $c->type?->getAttribute('name');
            $days = $c->daysOpen();

            return $c->complainant_name.($type ? ', '.$type : '').($days !== null ? ', '.$days.' '.($days === 1 ? 'day' : 'days') : '');
        })).'.';

        return $this->answered($ask, $text, [$link]);
    }
}
