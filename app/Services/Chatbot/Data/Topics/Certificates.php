<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\CharacterCertificate;
use App\Models\TransferCertificate;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Certificates for the chatbot: transfer certificates and character
 * certificates issued in a month, from the same registers the two pages
 * keep (students.tc, students.character). Each needs a period or "issued"
 * word as well, so "Rahul TC" alone stays a help question.
 */
final class Certificates extends Topic
{
    private const PERIOD = ['issued', 'given', 'count', 'thismonth', 'this month', 'lastmonth', 'last month', 'month', 'today', 'list', 'draft', 'drafts', 'pending', 'register'];

    public function questions(): array
    {
        $props = ['month' => DataTopics::PROPERTIES['month']];

        return [
            'certificate_tc_issued' => [
                'label' => 'How many TCs were issued this month?',
                'audience' => 'staff',
                'abilities' => ['students.tc'],
                'words' => [
                    ['tc', 'tcs', 'transfer certificate', 'transfer certificates', 'leaving certificate', 'school leaving certificate', 'slc'],
                    self::PERIOD,
                ],
                'examples' => ['How many TCs were issued this month?', 'Transfer certificates issued last month', 'TC drafts pending'],
                'description' => 'Transfer certificates issued in a month (default this month), with the students\' names, and how many drafts are waiting to be issued.',
                'properties' => $props,
            ],
            'certificate_character_issued' => [
                'label' => 'How many character certificates were issued this month?',
                'audience' => 'staff',
                'abilities' => ['students.character'],
                'words' => [
                    ['character certificate', 'character certificates', 'conduct certificate'],
                    self::PERIOD,
                ],
                'examples' => ['Character certificates issued this month', 'How many character certificates last month?'],
                'description' => 'Character certificates issued in a month (default this month), with the students\' names.',
                'properties' => $props,
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        [$year, $month] = $ask->month() ?? [CarbonImmutable::today()->year, CarbonImmutable::today()->month];
        $from = CarbonImmutable::create($year, $month, 1);
        $period = $from->format('F Y');
        $tc = $ask->question === 'certificate_tc_issued';

        $query = $tc
            ? TransferCertificate::query()->where('status', TransferCertificate::ISSUED)
            : CharacterCertificate::query()->where('status', CharacterCertificate::ISSUED);

        $issued = $query
            ->whereBetween('issue_date', [$from->toDateString(), $from->endOfMonth()->toDateString()])
            ->with('student')
            ->orderBy('issue_date')
            ->orderBy('id')
            ->get();

        $what = $tc ? 'transfer certificate' : 'character certificate';
        $link = $tc
            ? $this->link($ask->user, 'Open transfer certificates', 'students.tc', [], 'students.tc')
            : $this->link($ask->user, 'Open character certificates', 'students.character', [], 'students.character');

        $text = $issued->isEmpty()
            ? 'No '.$what.' was issued in '.$period.'.'
            : $issued->count().' '.$what.($issued->count() === 1 ? ' was' : 's were').' issued in '.$period.': '
                .$this->names($issued->map(fn (Model $c) => trim(($c->getAttribute('student')?->fullName() ?? '').' ('.$c->getAttribute('number').')'))).'.';

        if ($tc) {
            $drafts = TransferCertificate::query()->where('status', TransferCertificate::DRAFT)->count();

            if ($drafts > 0) {
                $text .= ' '.$drafts.' '.($drafts === 1 ? 'TC is' : 'TCs are').' prepared and waiting to be issued.';
            }
        }

        return $this->answered($ask, $text, [$link]);
    }
}
