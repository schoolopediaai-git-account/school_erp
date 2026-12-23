<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\AdmissionApplication;
use App\Models\AdmissionEnquiry;
use App\Models\Student;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\EnquiryService;
use App\Services\RecentAdmissionsService;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Admissions for the chatbot: enquiries and their follow ups, the
 * applications waiting to be checked, and who was admitted this session.
 *
 * Every question needs an enquiry, follow-up, application or period word
 * besides "admission", so "Rahul admission date" stays the built-in
 * student answer. Enquirer mobiles never go into a reply - names only.
 */
final class Admissions extends Topic
{
    private const ENQUIRY = ['enquiry', 'enquiries', 'enquirie', 'inquiry', 'inquiries', 'inquirie'];

    public function __construct(
        private readonly EnquiryService $enquiries,
        private readonly RecentAdmissionsService $recent,
    ) {}

    public function questions(): array
    {
        return [
            // Before admission_enquiries: "enquiry follow ups due today" holds
            // both, and the follow-ups question is the more specific reading.
            'admission_followups_due' => [
                'label' => 'Which enquiry follow ups are due today?',
                'audience' => 'staff',
                'abilities' => ['admissions.enquiries'],
                'words' => [
                    ['follow up', 'follow ups', 'followup', 'followups', 'follow-up', 'call back', 'callback'],
                    ['due', 'today', 'pending', 'overdue', 'late', 'missed', 'left', 'count'],
                ],
                'examples' => ['Which follow ups are due today?', 'Enquiry follow ups pending', 'How many follow ups are overdue?'],
                'description' => 'The open admission enquiries whose next follow up is due today, and how many are late from earlier days.',
                'properties' => ['date' => DataTopics::PROPERTIES['date']],
            ],
            'admission_enquiries' => [
                'label' => 'How many admission enquiries came today?',
                'audience' => 'staff',
                'abilities' => ['admissions.enquiries'],
                'words' => [
                    self::ENQUIRY,
                    ['today', 'yesterday', 'thismonth', 'this month', 'lastmonth', 'last month', 'month', 'count', 'received', 'came', 'list', 'status'],
                ],
                'examples' => ['How many enquiries today?', 'Admission enquiries this month', 'Enquiries received last month'],
                'description' => 'How many admission enquiries came on a day or in a month, by status, with the children\'s names. Defaults to today.',
                'properties' => ['date' => DataTopics::PROPERTIES['date'], 'month' => DataTopics::PROPERTIES['month']],
            ],
            'admission_applications_pending' => [
                'label' => 'Which admission applications are waiting to be checked?',
                'audience' => 'staff',
                'abilities' => ['admissions.applications'],
                'words' => [
                    ['admission', 'admissions', 'online', 'apply', 'registration'],
                    ['application', 'applications', 'form', 'forms'],
                    ['pending', 'waiting', 'review', 'submitted', 'unchecked', 'check', 'count', 'received', 'today', 'list'],
                ],
                'examples' => ['Pending online applications', 'How many admission applications are waiting?', 'Admission forms to review'],
                'description' => 'Admission applications sent in and not yet approved or rejected, oldest first, with how many are still drafts.',
                'properties' => [],
            ],
            'admission_admitted_count' => [
                'label' => 'How many students were admitted this session?',
                'audience' => 'staff',
                'abilities' => ['students.view'],
                'words' => [
                    ['admission', 'admissions', 'admitted', 'joined', 'newly admitted'],
                    ['count', 'session', 'thismonth', 'this month', 'this year', 'recent', 'latest', 'list', 'who'],
                ],
                'examples' => ['How many admissions this session?', 'Who was admitted this month?', 'Recent admissions'],
                'description' => 'How many students were admitted this session and this month, and the latest few - only in the asking teacher\'s classes.',
                'properties' => [],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return match ($ask->question) {
            'admission_followups_due' => $this->followUps($ask),
            'admission_enquiries' => $this->enquiries($ask),
            'admission_applications_pending' => $this->applications($ask),
            default => $this->admitted($ask),
        };
    }

    private function followUps(Ask $ask): ChatReply
    {
        $day = $ask->date() ?? CarbonImmutable::today();
        $due = $this->enquiries->due(null, Carbon::parse($day->toDateString()));

        $names = AdmissionEnquiry::query()
            ->whereIn('status', AdmissionEnquiry::OPEN)
            ->whereDate('next_follow_up_on', $day->toDateString())
            ->orderBy('child_name')
            ->pluck('child_name');

        $link = $this->link($ask->user, 'Open enquiries', 'admissions.enquiries', ['due' => 'today'], 'admissions.enquiries');

        if ($due['today'] + $due['late'] === 0) {
            return $this->answered($ask, 'No enquiry follow up is due on '.$day->format('d/m/Y').'.', [$link]);
        }

        $text = 'Follow ups due on '.$day->format('d/m/Y').': '.$due['today'];

        if ($names->isNotEmpty()) {
            $text .= ' ('.$this->names($names).')';
        }

        $text .= '.';

        if ($due['late'] > 0) {
            $text .= ' Late from earlier days: '.$due['late'].'.';
        }

        return $this->answered($ask, $text, [$link]);
    }

    private function enquiries(Ask $ask): ChatReply
    {
        $month = $ask->month();
        $date = $ask->date();

        if ($date === null && $month !== null) {
            $from = CarbonImmutable::create($month[0], $month[1], 1);
            $to = $from->endOfMonth();
            $period = 'in '.$from->format('F Y');
        } else {
            $from = $to = $date ?? CarbonImmutable::today();
            $period = $from->isToday() ? 'today' : 'on '.$from->format('d/m/Y');
        }

        $query = $this->enquiries->filtered(['from' => $from->toDateString(), 'to' => $to->toDateString()]);
        $counts = $this->enquiries->counts($query);
        $total = array_sum($counts);
        $link = $this->link($ask->user, 'Open enquiries', 'admissions.enquiries', ['from' => $from->toDateString(), 'to' => $to->toDateString()], 'admissions.enquiries');

        if ($total === 0) {
            return $this->answered($ask, 'No admission enquiry came '.$period.'.', [$link]);
        }

        $byStatus = collect(AdmissionEnquiry::STATUSES)
            ->filter(fn (string $s) => ($counts[$s] ?? 0) > 0)
            ->map(fn (string $s) => AdmissionEnquiry::statusLabel($s).' '.$counts[$s])
            ->implode(', ');

        $text = $total.' admission '.($total === 1 ? 'enquiry' : 'enquiries').' came '.$period.' ('.$byStatus.').';

        if ($from->equalTo($to)) {
            $text .= ' Children: '.$this->names((clone $query)->orderBy('child_name')->pluck('child_name')).'.';
        }

        return $this->answered($ask, $text, [$link]);
    }

    private function applications(Ask $ask): ChatReply
    {
        $waiting = AdmissionApplication::query()
            ->whereIn('status', [AdmissionApplication::SUBMITTED, AdmissionApplication::NEEDS_REVIEW])
            ->orderBy('submitted_at')
            ->orderBy('id')
            ->get(['id', 'application_no', 'first_name', 'last_name', 'status', 'submitted_at']);

        $drafts = AdmissionApplication::query()->where('status', AdmissionApplication::DRAFT)->count();
        $link = $this->link($ask->user, 'Open applications', 'admissions.index', ['status' => AdmissionApplication::SUBMITTED], 'admissions.applications');

        if ($waiting->isEmpty()) {
            $text = 'No admission application is waiting to be checked.';

            return $this->answered($ask, $drafts > 0 ? $text.' '.$drafts.' still being filled in (draft).' : $text, [$link]);
        }

        $review = $waiting->where('status', AdmissionApplication::NEEDS_REVIEW)->count();
        $text = $waiting->count().' admission '.($waiting->count() === 1 ? 'application is' : 'applications are').' waiting to be checked';
        $text .= $review > 0 ? ' ('.$review.' marked Needs review).' : '.';
        $text .= ' Oldest first: '.$this->names($waiting->map(fn (AdmissionApplication $a) => trim($a->first_name.' '.$a->last_name).' ('.$a->application_no.')')).'.';

        if ($drafts > 0) {
            $text .= ' '.$drafts.' more still being filled in (draft).';
        }

        return $this->answered($ask, $text, [$link]);
    }

    private function admitted(Ask $ask): ChatReply
    {
        $summary = $this->recent->summary($ask->user, 5);
        $link = $this->link($ask->user, 'Open students', 'students.index', [], 'students.view');

        if ($summary['session'] === 0) {
            return $this->answered($ask, 'No student has been admitted this session yet.', [$link]);
        }

        $text = $summary['session'].' '.($summary['session'] === 1 ? 'student was' : 'students were').' admitted this session, '.$summary['this_month'].' this month.';
        $text .= ' Latest: '.$this->names($summary['recent']->map(fn (Student $s) => $s->fullName().' ('.$s->admission_date?->format('d/m/Y').')')).'.';

        return $this->answered($ask, $text, [$link]);
    }
}
