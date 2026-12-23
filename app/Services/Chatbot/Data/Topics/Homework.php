<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Homework as HomeworkRow;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\DataTopics;
use App\Services\Chatbot\Data\Topic;
use App\Services\HomeworkService;
use App\Support\Access\TeachingScope;
use App\Support\Chatbot\ChatReply;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Homework, the staff side. A parent's homework is ParentIntents'
 * (parent_homework), so both questions here are staff only.
 *
 * Read through HomeworkService::query - TeachingScope inside it - so a
 * teacher hears only the homework of the sections and subjects she teaches,
 * with the same "done 3 of 30" the Homework page shows (parents mark done).
 */
final class Homework extends Topic
{
    private const HOMEWORK = ['homework', 'homeworks', 'home work', 'assignment', 'assignments'];

    /** How far back "not done yet" looks, in days. */
    private const LOOK_BACK = 14;

    public function __construct(
        private readonly HomeworkService $homework,
        private readonly TeachingScope $scope,
    ) {}

    public function questions(): array
    {
        $props = [
            'class_id' => DataTopics::PROPERTIES['class_id'],
            'section_id' => DataTopics::PROPERTIES['section_id'],
        ];

        return [
            // Before homework_given: "pending homework due today" holds both.
            'homework_not_done' => [
                'label' => 'Which homework is not done by every student yet?',
                'audience' => 'staff',
                'abilities' => ['homework.view'],
                'words' => [
                    self::HOMEWORK,
                    ['not done', 'pending', 'incomplete', 'remaining', 'unfinished', 'undone', 'not submitted', 'overdue', 'due', 'check', 'left'],
                ],
                'examples' => ['Which homework is not done yet?', 'Pending homework in 6 A', 'Homework due today'],
                'description' => 'Homework due in the last two weeks (up to today) that not every student has done yet, with how many have - only in the asking teacher\'s sections.',
                'properties' => $props,
            ],
            'homework_given' => [
                'label' => 'What homework was given today?',
                'audience' => 'staff',
                'abilities' => ['homework.view'],
                'words' => [
                    self::HOMEWORK,
                    ['today', 'yesterday', 'given', 'set', 'assigned', 'list', 'show', 'count', 'what'],
                ],
                'examples' => ['What homework was given today?', 'Homework given in 6 A today', 'Homework set yesterday'],
                'description' => 'The homework set on a day (default today), optionally for one class or section - only in the asking teacher\'s sections.',
                'properties' => $props + ['date' => DataTopics::PROPERTIES['date']],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        $classId = $ask->classId();
        $sectionId = $ask->sectionId();

        $classIds = $this->scope->classIds($ask->user);
        $allowed = $classId === null || ($sectionId === null
            ? $classIds === null || in_array($classId, $classIds, true)
            : $this->scope->allowsSection($ask->user, $classId, $sectionId));

        if (! $allowed) {
            return $this->denied($ask, 'That class is not one of yours. Ask about the classes you teach.');
        }

        $filters = array_filter(['school_class_id' => $classId, 'section_id' => $sectionId]);
        $where = $this->where($classId, $sectionId);
        $link = $this->link($ask->user, 'Open homework', 'homework.index', array_filter(['class' => $classId, 'section' => $sectionId]), 'homework.view');

        return $ask->question === 'homework_not_done'
            ? $this->notDone($ask, $filters, $where, $link)
            : $this->given($ask, $filters, $where, $link);
    }

    /**
     * @param  array<string, int>  $filters
     * @param  array{label: string, url: string}|null  $link
     */
    private function given(Ask $ask, array $filters, string $where, ?array $link): ChatReply
    {
        $day = $ask->date() ?? CarbonImmutable::today();
        $rows = $this->homework->query($ask->user, $filters)->whereDate('assigned_on', $day->toDateString())->get();
        $when = $day->isToday() ? 'today' : 'on '.$day->format('d/m/Y');

        if ($rows->isEmpty()) {
            return $this->answered($ask, 'No homework was given '.$when.$where.'.', [$link]);
        }

        $text = $rows->count().' '.($rows->count() === 1 ? 'homework' : 'homeworks').' given '.$when.$where.':'."\n".$this->lines($rows);

        return $this->answered($ask, $text, [$link]);
    }

    /**
     * @param  array<string, int>  $filters
     * @param  array{label: string, url: string}|null  $link
     */
    private function notDone(Ask $ask, array $filters, string $where, ?array $link): ChatReply
    {
        $today = CarbonImmutable::today();

        $rows = $this->homework->query($ask->user, $filters)
            ->whereNotNull('due_on')
            ->whereDate('due_on', '>=', $today->subDays(self::LOOK_BACK)->toDateString())
            ->whereDate('due_on', '<=', $today->toDateString())
            ->reorder()
            ->orderBy('due_on')
            ->orderBy('id')
            ->get()
            ->filter(fn (HomeworkRow $h) => (int) $h->getAttribute('done_count') < (int) $h->getAttribute('students_count'))
            ->values();

        if ($rows->isEmpty()) {
            return $this->answered($ask, 'Every homework due in the last '.self::LOOK_BACK.' days'.$where.' is done by all students, or none was due.', [$link]);
        }

        $shown = $rows->take(10);
        $text = $rows->count().' '.($rows->count() === 1 ? 'homework is' : 'homeworks are').' not done by every student yet'.$where.':'."\n".$this->lines($shown);

        if ($rows->count() > $shown->count()) {
            $text .= "\n".'and '.($rows->count() - $shown->count()).' more.';
        }

        return $this->answered($ask, $text, [$link]);
    }

    /** @param  Collection<int, HomeworkRow>  $rows */
    private function lines(Collection $rows): string
    {
        return $rows->map(function (HomeworkRow $h) {
            $line = '- '.$h->schoolClass?->code.' / '.$h->section?->name.': '
                .($h->subject?->name ? $h->subject->name.' - ' : '').$h->title;

            if ($h->due_on !== null) {
                $line .= ' (due '.$h->due_on->format('d/m/Y').')';
            }

            return $line.', done '.(int) $h->getAttribute('done_count').' of '.(int) $h->getAttribute('students_count');
        })->implode("\n");
    }

    /** " in VI / A", " in Class VI" or "". */
    private function where(?int $classId, ?int $sectionId): string
    {
        if ($classId === null) {
            return '';
        }

        $class = SchoolClass::query()->find($classId);
        $section = $sectionId !== null ? Section::query()->find($sectionId) : null;

        return $section !== null
            ? ' in '.$class?->code.' / '.$section->name
            : ' in '.($class?->name ?? 'that class');
    }
}
