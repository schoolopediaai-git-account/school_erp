<?php

namespace App\Services\Chatbot\Data\Topics;

use App\Models\Notice;
use App\Services\Chatbot\Data\Ask;
use App\Services\Chatbot\Data\Topic;
use App\Services\NoticeService;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;

/**
 * Notices for staff. A parent's notices are ParentIntents' (parent_notices),
 * so both questions here are staff only.
 *
 * "Latest notices" reads NoticeService::forUser - the dashboard's board, so
 * a teacher hears only the notices meant for her. Drafts and the ones
 * waiting for their day are the notice board's, for notices.manage.
 */
final class Communication extends Topic
{
    private const NOTICE = ['notice', 'notices', 'circular', 'circulars', 'announcement', 'announcements'];

    public function __construct(private readonly NoticeService $notices) {}

    public function questions(): array
    {
        return [
            'notice_latest' => [
                'label' => 'What are the latest notices?',
                'audience' => 'staff',
                'abilities' => ['notices.view'],
                'words' => [
                    self::NOTICE,
                    ['latest', 'recent', 'today', 'current', 'live', 'list', 'show', 'any', 'board', 'count', 'what', 'my'],
                ],
                'examples' => ['What are the latest notices?', 'Any notice today?', 'Show the notice board'],
                'description' => 'The notices on the board now that are meant for the asking member of staff, newest first.',
                'properties' => [],
            ],
            'notice_drafts' => [
                'label' => 'Which notices are still drafts or waiting to go up?',
                'audience' => 'staff',
                'abilities' => ['notices.manage'],
                'words' => [
                    self::NOTICE,
                    ['draft', 'drafts', 'unpublished', 'not published', 'upcoming', 'scheduled', 'waiting'],
                ],
                'examples' => ['Which notices are drafts?', 'Upcoming notices', 'Notices not published yet'],
                'description' => 'Notices saved as drafts, and published notices whose date to go up has not come yet.',
                'properties' => [],
            ],
        ];
    }

    public function answer(Ask $ask): ChatReply
    {
        return $ask->question === 'notice_drafts' ? $this->drafts($ask) : $this->latest($ask);
    }

    private function latest(Ask $ask): ChatReply
    {
        $live = $this->notices->forUser($ask->user, 5);
        $link = $this->link($ask->user, 'Open notices', 'notices.index', [], 'notices.view');

        if ($live->isEmpty()) {
            return $this->answered($ask, 'There is no notice on the board for you right now.', [$link]);
        }

        $lines = $live->map(function (Notice $n) {
            $line = '- '.$n->title.' (from '.$n->publish_on?->format('d/m/Y').')';

            if ($n->kind === Notice::EVENT && $n->event_on !== null) {
                $line .= ' - event on '.$n->event_on->format('d/m/Y');
            }

            return $line;
        })->implode("\n");

        return $this->answered($ask, 'Notices for you now:'."\n".$lines, [$link]);
    }

    private function drafts(Ask $ask): ChatReply
    {
        $drafts = $this->notices->board(Notice::DRAFT);
        // Published with a later date to go up - not yet on anybody's board.
        // (The board's own UPCOMING slice is events still to happen.)
        $upcoming = Notice::query()->published()
            ->where('academic_session_id', app(SchoolContext::class)->sessionId())
            ->whereDate('publish_on', '>', CarbonImmutable::today()->toDateString())
            ->orderBy('publish_on')
            ->get(['id', 'title', 'publish_on']);
        $link = $this->link($ask->user, 'Open the notice board', 'communication.notices', [], 'notices.manage');

        if ($drafts->isEmpty() && $upcoming->isEmpty()) {
            return $this->answered($ask, 'No notice is in draft or waiting to go up.', [$link]);
        }

        $parts = [];

        if ($drafts->isNotEmpty()) {
            $parts[] = $drafts->count().' in draft: '.$this->names($drafts->pluck('title')).'.';
        }

        if ($upcoming->isNotEmpty()) {
            $parts[] = $upcoming->count().' waiting to go up: '.$this->names($upcoming->map(fn (Notice $n) => $n->title.' (on '.$n->publish_on?->format('d/m/Y').')')).'.';
        }

        return $this->answered($ask, implode(' ', $parts), [$link]);
    }
}
