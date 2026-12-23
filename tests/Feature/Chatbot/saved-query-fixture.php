<?php

use App\Models\ChatbotSetting;
use App\Models\ChatLog;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Normalizer;
use App\Services\Chatbot\Saved\SavedQueries;
use App\Support\Chatbot\ChatReply;
use Tests\TestCase;

require_once __DIR__.'/fixture.php';

/*
| Saved queries for the chatbot tests (chatbot-rag-plan.md §6-§8), on the
| school of fixture.php (Wednesday 9 September 2026). A saved query is kept
| the way ChatbotService keeps one after Claude ran query_data - the `query`
| array AiAnswerer returns - so these tests need no Claude at all.
*/

if (! function_exists('savedQuerySchool')) {
    /** The chatbot school, with safe queries switched on and Claude off. */
    function savedQuerySchool(TestCase $test): void
    {
        chatbotSchool($test);
        ChatbotSetting::current()->forceFill(['answers_with_queries' => true])->save();
    }

    /** "Who was absent in {class} {section} on {date}" over ds_attendance. */
    function absentQuery(TestCase $test, array $more = []): array
    {
        return array_replace([
            'sql' => "SELECT a.name, a.roll_no, a.is_rte FROM ds_attendance a WHERE a.class_id = :class_id AND a.section_id = :section_id AND a.date = :date AND a.status = 'A' ORDER BY a.roll_no LIMIT 100",
            'hash' => sha1('absent-by-section-day'),
            'datasets' => ['ds_attendance'],
            'slots' => ['class_id' => $test->six->id, 'section_id' => $test->a->id, 'date' => 'today', 'month' => null, 'from' => null, 'to' => null, 'gender' => null, 'number' => null],
            'language' => 'en',
            'english' => 'who was absent in 6 A today',
            'summary' => [
                'en' => '{count} students were absent in {class} {section} on {date}.',
                'hi' => '{date} को {class} {section} में {count} विद्यार्थी अनुपस्थित थे।',
                'hi-Latn' => '{date} ko {class} {section} mein {count} bachche absent the.',
            ],
            'phrasings' => [
                ['language' => 'en', 'text' => 'absent students in {class} {section} {date}'],
                ['language' => 'en', 'text' => 'list of absentees {class} {section} {date}'],
                ['language' => 'en', 'text' => '{class} {section} absent list {date}'],
                ['language' => 'hi-Latn', 'text' => '{class} {section} mein {date} kaun absent tha'],
                ['language' => 'hi-Latn', 'text' => '{date} {class} {section} ke gayab bachche'],
                ['language' => 'hi', 'text' => '{class} {section} में {date} कौन अनुपस्थित था'],
                ['language' => 'hi', 'text' => '{date} {class} {section} के अनुपस्थित छात्र'],
            ],
        ], $more);
    }

    /** A chat log row for a question, as ChatbotService writes one before keeping. */
    function savedQueryLog(User $user, string $text, string $language = 'en'): int
    {
        return (int) ChatLog::create([
            'user_id' => $user->id, 'text' => $text, 'normalized' => '', 'language' => $language,
            'outcome' => ChatReply::ANSWERED,
        ])->id;
    }

    /**
     * Keep a query for this user's role as if Claude had just answered the
     * question with it; returns the chat log id.
     *
     * @param  array<string, mixed>  $query
     */
    function keepQuery(User $user, string $question, array $query): int
    {
        $logId = savedQueryLog($user, $question, Normalizer::language($question));
        app(SavedQueries::class)->keep($user, $logId, $question, $query);

        return $logId;
    }

    /** Keep and approve (the asker's 👍). */
    function approvedQuery(User $user, string $question, array $query): int
    {
        $logId = keepQuery($user, $question, $query);
        app(SavedQueries::class)->vote($logId, true);

        return $logId;
    }

    function savedAsk(User $user, string $text): ChatReply
    {
        test()->actingAs($user);

        return app(ChatbotService::class)->ask($user, $text);
    }
}
