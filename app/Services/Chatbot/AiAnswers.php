<?php

namespace App\Services\Chatbot;

use App\Models\ChatbotAiAnswer;
use App\Models\ChatLog;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\Saved\SavedQueries;
use App\Support\Chatbot\ChatReply;
use Illuminate\Support\Collection;

/**
 * The replies Claude gave that people marked 👍 - the chatbot's own
 * knowledge base of Claude's answers (owner, 2026-10-23: "sahi reply pe
 * knowledge base main add karo taki next time same question ke liye token
 * use na ho").
 *
 * Kept per role: a reply is answered again, and offered while typing, only
 * to people of the role it was given to. A reply built from the school's
 * data is kept as the tools Claude ran, and those run again for the person
 * asking now - under their own scope, so a teacher of another class gets
 * their own class or "not in your role", and today's absentees are today's.
 * Only a reply that read no data keeps its text.
 *
 * The same question means the same words after the Normalizer (synonyms,
 * spelling, stop words), in order - "Who is absent today?" and "who absent
 * today" are one question.
 */
final class AiAnswers
{
    public const KEY_PREFIX = 'ai:';

    /** How many kept questions are scored for one search-as-you-type. */
    private const SCAN = 300;

    public function __construct(
        private readonly Normalizer $normalizer,
        private readonly AnswerTools $tools,
        private readonly SavedQueries $savedQueries,
    ) {}

    public function normalized(string $text): string
    {
        $words = $this->normalizer->words(mb_substr($text, 0, 300));

        return mb_substr($words !== [] ? implode(' ', $words) : mb_strtolower(trim($text)), 0, 300);
    }

    /** The approved reply this role has for this question, if any. */
    public function saved(User $user, string $text): ?ChatbotAiAnswer
    {
        if ($user->role_id === null) {
            return null;
        }

        return ChatbotAiAnswer::query()
            ->where('role_id', $user->role_id)
            ->where('status', ChatbotAiAnswer::APPROVED)
            ->where('normalized', $this->normalized($text))
            ->latest('id')
            ->first();
    }

    /** One approved reply by its suggestion key ("ai:12"), for this person's role only. */
    public function byKey(User $user, string $key): ?ChatbotAiAnswer
    {
        if (! str_starts_with($key, self::KEY_PREFIX) || ! ctype_digit(substr($key, 3)) || $user->role_id === null) {
            return null;
        }

        return ChatbotAiAnswer::query()
            ->where('role_id', $user->role_id)
            ->where('status', ChatbotAiAnswer::APPROVED)
            ->find((int) substr($key, 3));
    }

    /**
     * A kept reply, for this person, without Claude. Data replies run their
     * tools again; null when none of them can run any more.
     */
    public function replay(User $user, bool $isParent, ChatbotAiAnswer $row): ?ChatReply
    {
        $key = self::KEY_PREFIX.$row->id;
        $reply = null;

        if ($row->tool_calls) {
            $replies = [];

            foreach ($row->tool_calls as $call) {
                $run = $this->tools->run($user, $isParent, (string) ($call['name'] ?? ''), (array) ($call['input'] ?? []));

                if ($run['reply'] !== null) {
                    $replies[] = $run['reply'];
                }
            }

            $reply = $this->combine($replies, $key);
        } elseif (filled($row->answer_text)) {
            $reply = new ChatReply(ChatReply::ANSWERED, Phrases::ENGLISH, (string) $row->answer_text, links: $row->links ?? [], matchedKey: $key);
        }

        if ($reply !== null) {
            $row->forceFill(['uses_count' => $row->uses_count + 1, 'last_used_at' => now()])->saveQuietly();
        }

        return $reply;
    }

    /**
     * Keep a fresh Claude reply as pending, against its chat log - it is
     * approved by the asker's 👍.
     *
     * @param  array{reply: ChatReply, calls: list<array{name: string, input: array<string, mixed>}>, readData: bool}  $answer
     */
    public function keep(User $user, ?int $logId, string $question, array $answer): void
    {
        if ($user->role_id === null || $logId === null) {
            return;
        }

        // A data reply with no data tool to run again cannot be kept honestly.
        if ($answer['readData'] && $answer['calls'] === []) {
            return;
        }

        ChatbotAiAnswer::create([
            'role_id' => $user->role_id,
            'chat_log_id' => $logId,
            'user_id' => $user->id,
            'question' => mb_substr(trim($question), 0, 300),
            'normalized' => $this->normalized($question),
            'answer_text' => $answer['readData'] ? null : $answer['reply']->text,
            'tool_calls' => $answer['readData'] ? $answer['calls'] : null,
            'links' => $answer['readData'] ? null : $answer['reply']->links,
            'status' => ChatbotAiAnswer::PENDING,
        ]);
    }

    /**
     * 👍 or 👎 on a reply that came from Claude or from a kept reply. True
     * when the log was one of these (the caller then does nothing else).
     *
     * 👍 on a fresh reply approves it: the role's older reply to the same
     * question goes. 👎 on a fresh reply drops it; 👎 on a kept one takes it
     * back out of the knowledge base, so the next asker gets Claude again.
     */
    public function vote(ChatLog $log, bool $helpful): bool
    {
        // A reply from a safe query Claude wrote, or a saved query run again:
        // its own store (SavedQueries) - 👍 approves it, a "Did you mean"
        // pick answered 👍 teaches it the question asked.
        if ($this->savedQueries->vote((int) $log->id, $helpful)) {
            return true;
        }

        $fresh = ChatbotAiAnswer::query()->where('chat_log_id', $log->id)->first();

        if ($fresh !== null) {
            if (! $helpful) {
                $fresh->delete();

                return true;
            }

            ChatbotAiAnswer::query()
                ->where('role_id', $fresh->role_id)
                ->where('normalized', $fresh->normalized)
                ->where('status', ChatbotAiAnswer::APPROVED)
                ->whereKeyNot($fresh->id)
                ->delete();

            $fresh->forceFill(['status' => ChatbotAiAnswer::APPROVED])->save();

            return true;
        }

        $key = (string) $log->matched_key;

        if (! str_starts_with($key, self::KEY_PREFIX)) {
            return false;
        }

        if (! $helpful && ctype_digit(substr($key, 3))) {
            ChatbotAiAnswer::query()->whereKey((int) substr($key, 3))->update(['status' => ChatbotAiAnswer::PENDING]);
        }

        return true;
    }

    /**
     * Search as you type: kept questions of this role that hold the typed
     * words, the last one as half-typed. A question about one named student
     * is not offered to others - its name is that student's.
     *
     * @param  list<string>  $words  canonical words already typed
     * @return list<array{key: string, label: string}>
     */
    public function suggestions(User $user, array $words, string $prefix, int $limit): array
    {
        if ($user->role_id === null || ($words === [] && mb_strlen($prefix) < 2)) {
            return [];
        }

        $prefix = mb_strtolower($prefix);

        /** @var Collection<int, ChatbotAiAnswer> $rows */
        $rows = ChatbotAiAnswer::query()
            ->where('role_id', $user->role_id)
            ->where('status', ChatbotAiAnswer::APPROVED)
            ->orderByDesc('uses_count')
            ->orderByDesc('id')
            ->limit(self::SCAN)
            ->get(['id', 'question', 'normalized', 'tool_calls', 'uses_count']);

        $scored = [];

        foreach ($rows as $row) {
            if ($this->namesAStudent($row)) {
                continue;
            }

            $have = explode(' ', $row->normalized);
            $asTyped = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($row->question)) ?: [];
            $hits = count(array_intersect($words, $have));

            if ($hits < count(array_unique($words))) {
                continue;
            }

            if ($prefix !== '') {
                $starts = array_filter([...$have, ...$asTyped], fn (string $w) => str_starts_with($w, $prefix));

                if ($starts === []) {
                    continue;
                }

                $hits++;
            }

            $scored[] = ['hits' => $hits, 'uses' => $row->uses_count, 'key' => self::KEY_PREFIX.$row->id, 'label' => $this->label($row->question)];
        }

        usort($scored, fn (array $a, array $b) => [$b['hits'], $b['uses']] <=> [$a['hits'], $a['uses']]);

        $out = [];

        foreach ($scored as $s) {
            $out[$s['label']] ??= ['key' => $s['key'], 'label' => $s['label']];

            if (count($out) === $limit) {
                break;
            }
        }

        return array_values($out);
    }

    public function label(string $question): string
    {
        $question = trim((string) preg_replace('/\s+/u', ' ', $question));

        return mb_strtoupper(mb_substr($question, 0, 1)).mb_substr($question, 1);
    }

    private function namesAStudent(ChatbotAiAnswer $row): bool
    {
        foreach ($row->tool_calls ?? [] as $call) {
            if (isset($call['input']['student_id']) || isset($call['input']['child_name'])) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<ChatReply>  $replies */
    private function combine(array $replies, string $key): ?ChatReply
    {
        if ($replies === []) {
            return null;
        }

        if (count($replies) === 1) {
            $r = $replies[0];

            return new ChatReply($r->outcome, $r->language, $r->text, $r->steps, $r->links, $r->suggestions, $key, null, $r->tips, table: $r->table);
        }

        $answered = array_values(array_filter($replies, fn (ChatReply $r) => $r->outcome === ChatReply::ANSWERED));
        $links = [];
        $suggestions = [];
        $table = null;

        foreach ($replies as $r) {
            foreach ($r->links as $link) {
                $links[$link['url']] ??= $link;
            }

            foreach ($r->suggestions as $s) {
                $suggestions[$s['key']] ??= $s;
            }

            // One table a reply: the first data answer that has one.
            $table ??= $r->table;
        }

        return new ChatReply(
            $answered !== [] ? ChatReply::ANSWERED : $replies[0]->outcome,
            Phrases::ENGLISH,
            implode("\n\n", array_map(fn (ChatReply $r) => $r->text, $replies)),
            links: array_values($links),
            suggestions: array_values($suggestions),
            matchedKey: $key,
            table: $table,
        );
    }
}
