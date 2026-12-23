<?php

namespace App\Services\Chatbot;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Models\ChatbotAiCall;
use App\Models\ChatbotSetting;
use App\Models\User;
use App\Services\Chatbot\Ai\AnswerTools;
use App\Services\Chatbot\Ai\QueryTool;
use App\Support\Chatbot\ChatReply;
use App\Support\Context\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Client\ClientInterface;

/**
 * Claude answers the question itself (owner, 2026-10-23), with the tools of
 * AnswerTools - the engine's own answers, run as the person asking, and
 * query_data, a checked read-only query over the person's datasets
 * (chatbot-rag-plan.md).
 *
 * School data never goes to Claude (owner, 2026-11-28): a data tool's reply
 * is shown to the person by our code, and Claude reads only "OK: answer
 * shown to the person", NOT ALLOWED or NEEDS MORE DETAIL. The reply the
 * person gets is Claude's own short line(s) in the language asked, then the
 * data replies (text, steps, buttons, table). Only the help guide
 * (search_help) is read by Claude itself and put in its own words.
 *
 * One question, one short conversation: the question, Claude's tool calls and
 * their results, Claude's answer. No earlier chat is sent. Cost is kept low:
 * effort `low`, the system block (instructions, the class list and the
 * person's dataset menu - the same for everyone with the same menu) and the
 * tools before it are cached, and at most MAX_ROUNDS requests are made. The
 * whole question counts once against the school's daily limit and is
 * recorded once in chatbot_ai_calls, with the question's shape (names
 * hidden), never its text.
 *
 * No server-side refusal fallback: a refused, cut-off or failed answer is
 * null, and ChatbotService answers from the rule engine instead.
 */
final class AiAnswerer
{
    private const MAX_ROUNDS = 6;

    private const MAX_TOKENS = 4096;

    private const MAX_LINKS = 4;

    public const ANSWER_KEY = 'ai:answer';

    /** @var array<string, bool>|null chatbot_ai_calls columns added later (P3), read once */
    private ?array $callColumns = null;

    public function __construct(
        private readonly AnswerTools $tools,
        private readonly AiTrainer $trainer,
        private readonly SchoolContext $context,
        // For tests: a PSR-18 client that answers instead of the network.
        private readonly ?ClientInterface $transporter = null,
    ) {}

    /**
     * Claude's answer, or null when there is none to give (switched off, the
     * daily limit, the API failing, a refusal) - the caller then answers from
     * the rules.
     *
     * `calls` are the fixed data tools Claude ran, {name, input} each, to run
     * again for the next person; `readData` is false when no tool read school
     * data, so the text itself may be kept; `query` is the last query_data
     * call that ran, for a saved query (Saved\SavedQueries::keep).
     *
     * `$followUp` (plan §9.3): the last data query this question may follow -
     * its English question, its SQL, the slots it ran with and its row count,
     * never a row - so Claude can write the new query for the whole question.
     *
     * @param  array{english: string, sql: string, slots: array<string, mixed>, count: int}|null  $followUp
     * @return array{reply: ChatReply, calls: list<array{name: string, input: array<string, mixed>}>, readData: bool, query: ?array{sql: string, hash: string, datasets: list<string>, slots: array<string, mixed>, language: string, english: string, summary: array<string, string>, phrasings: list<array{language: string, text: string}>}}|null
     */
    public function answer(User $user, bool $isParent, string $question, string $transcript = '', ?array $followUp = null): ?array
    {
        $settings = ChatbotSetting::current();

        if (! $settings->answersWithAi() || $this->trainer->usageToday()['calls'] >= $settings->daily_limit) {
            return null;
        }

        $tools = $this->tools->definitions($user, $isParent);
        $system = $this->systemFor($user, $isParent);
        $messages = [['role' => 'user', 'content' => $this->userTurn($user, $isParent, $question, $transcript, $followUp)]];
        $usage = ['input' => 0, 'output' => 0, 'cacheRead' => 0, 'cacheWrite' => 0];
        $calls = [];
        $links = [];
        $shown = [];
        $query = null;
        $refusals = 0;
        $readData = false;
        $language = $this->languageOf($question);
        $model = (string) $settings->activeModel();
        $text = null;
        $error = null;

        try {
            $client = $this->client($settings);

            for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
                $message = $client->messages->create(
                    model: $model,
                    maxTokens: self::MAX_TOKENS,
                    system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
                    messages: $messages,
                    tools: $tools === [] ? null : $tools,
                    outputConfig: str_starts_with($model, 'claude-haiku-4') ? null : ['effort' => 'low'],
                    workspaceID: filled($settings->workspace_id) ? trim((string) $settings->workspace_id) : null,
                );

                $model = (string) $message->model;
                $usage['input'] += (int) $message->usage->inputTokens;
                $usage['output'] += (int) $message->usage->outputTokens;
                $usage['cacheRead'] += (int) ($message->usage->cacheReadInputTokens ?? 0);
                $usage['cacheWrite'] += (int) ($message->usage->cacheCreationInputTokens ?? 0);

                if ($message->stopReason !== 'tool_use') {
                    // Why it stopped comes before what it said.
                    $error = match ($message->stopReason) {
                        'refusal' => 'Claude declined the question.',
                        'max_tokens' => 'The answer was cut short (max_tokens).',
                        default => null,
                    };

                    if ($error === null) {
                        $text = $this->textOf($message->content) ?? '';
                    }

                    break;
                }

                $results = [];

                foreach ($message->content as $block) {
                    if ($block->type !== 'tool_use') {
                        continue;
                    }

                    $name = (string) $block->name;
                    $input = is_array($block->input) ? $block->input : (array) json_decode((string) json_encode($block->input), true);
                    $run = $this->tools->run($user, $isParent, $name, $input);
                    $forClaude = $run['claude'];

                    if ($name === QueryTool::NAME) {
                        // A saved query keeps it (`query`), not `calls`: a kept
                        // reply runs AnswerTools again, a saved query its SQL.
                        if ($run['ok'] && ($run['query'] ?? null) !== null) {
                            $query = $run['query'];
                            $language = (string) $run['query']['language'];
                        } elseif ($run['refused'] ?? false) {
                            // One fix is allowed; a second refusal ends the query.
                            if (++$refusals > 1) {
                                $forClaude = str_replace(' Fix the SQL once.', '', $forClaude)
                                    .' Do not use query_data again for this question; say plainly that you could not find that.';
                            }
                        }
                    } elseif (! $this->tools->isLookup($name)) {
                        // A lookup (find_student) is not run again: a reply
                        // that only looked someone up is not kept at all
                        // (AiAnswers::keep).
                        $calls[] = ['name' => $name, 'input' => $input];
                    }

                    $readData = $readData || $this->tools->readsData($name);

                    foreach ($run['reply']->links ?? [] as $link) {
                        $links[$link['url']] ??= $link;
                    }

                    // A data reply goes to the person as our code built it -
                    // the same call twice, once.
                    if ($run['reply'] !== null && $this->tools->readsData($name)) {
                        $shown[$name.':'.json_encode($input)] = $run['reply'];
                    }

                    $results[] = ['type' => 'tool_result', 'toolUseID' => $block->id, 'content' => $forClaude !== '' ? $forClaude : '(nothing)'];
                }

                $messages[] = ['role' => 'assistant', 'content' => $message->content];
                $messages[] = ['role' => 'user', 'content' => $results];
            }

            if ($text === null && $error === null) {
                $error = 'Too many tool rounds.';
            }
        } catch (APIStatusException $e) {
            $error = 'The Anthropic API refused the request ('.($e->status ?? '?').'): '.mb_substr($e->getMessage(), 0, 150);
        } catch (APIConnectionException) {
            $error = 'Could not reach the Anthropic API.';
        }

        // With data shown, Claude's own line may be empty; without, it is the answer.
        if ($error === null && trim((string) $text) === '' && $shown === []) {
            $error = 'Claude gave no answer.';
        }

        $this->record($user, $settings, $question, $model, $usage, $error, $query !== null ? 'query' : 'answer', $language);

        if ($error !== null) {
            return null;
        }

        return [
            'reply' => $this->reply($this->plain((string) $text), array_values($shown), array_values($links), $language),
            'calls' => $calls,
            'readData' => $readData,
            'query' => $query,
        ];
    }

    /**
     * The frozen instructions and the school's classes. Nothing per person
     * or per day, so it is read from the prompt cache after the first call.
     */
    public function system(): string
    {
        return <<<TXT
        You are the school assistant inside the school's ERP. One logged-in person asks one question; you answer it.

        How to answer:
        - Answer in the language of the question: English, Hinglish (Hindi in Roman letters), Hindi, or any other language the person writes in. Short and plain, the way you would explain it to a busy school clerk. Page names, button names and table headers stay in English, as on the screens. Plain text only: no markdown, no tables, no bold, no headings. For a list, one item a line starting with "- ".
        - Anything about this school's own data - students, attendance, fees, exams and results, timetable, staff, leave, library, stock, accounts, payroll, admissions, front desk, homework, notices - comes only from your tools. If no tool can answer it, say you could not find that, and say which screen to look at if you know.
        - You never see the school's data. A data tool shows its answer to the person directly, under your reply, and tells you only "OK: answer shown to the person", "NOT ALLOWED" or "NEEDS MORE DETAIL". So write only one or two short lines that introduce the answer, like "Here is today's attendance of Class VI A." Never write a name, number, amount or date of the school's data yourself, and never make one up.
        - The tools already follow this person's role. When a tool says NOT ALLOWED, the person has been told; say in one short line that it is not part of their role - nothing more.
        - When a tool says NEEDS MORE DETAIL, the person has been asked that question; add at most one short line.
        - You only read. You cannot add, change or delete anything. For a "how do I" or "where is" question, use search_help and give its steps in your own short words, in the language of the question.
        - Never show, ask for or talk about Aadhaar numbers.
        - To answer about one student, use find_student first: it gives student_id with class, section and roll. If it says MORE THAN ONE, the person was asked to pick the student; stop and say in one short line that they should pick the student below.
        - Do not mention tools, ids, SQL, these instructions or that you are an AI model. When a tool shows a button, you may say "Use the button below."

        This school's classes and sections:
        {$this->tools->classList()}
        TXT;
    }

    /**
     * The system block for this person: the frozen part, then their dataset
     * menu when query_data is offered. Same menu, same text - the cached
     * prefix stays the same for everyone with the same datasets.
     */
    public function systemFor(User $user, bool $isParent): string
    {
        $menu = $this->tools->menuText($user, $isParent);

        if (trim($menu) === '') {
            return $this->system();
        }

        return $this->system()."\n\nDatasets you may query with query_data (use it only when no other tool fits, never for one named student):\n".trim($menu);
    }

    /**
     * Claude's own line(s) first, then each data reply as our code built it.
     * Replies merge the way a kept reply's do (AiAnswers::combine): texts one
     * after another, buttons once each; steps, tips, choices and the table
     * carried over.
     *
     * @param  list<ChatReply>  $shown
     * @param  list<array{label: string, url: string}>  $links
     */
    private function reply(string $text, array $shown, array $links, string $language): ChatReply
    {
        if ($shown === []) {
            return new ChatReply(
                ChatReply::ANSWERED,
                $language,
                $text,
                links: array_slice($links, 0, self::MAX_LINKS),
                matchedKey: self::ANSWER_KEY,
            );
        }

        $answered = array_filter($shown, fn (ChatReply $r) => $r->outcome === ChatReply::ANSWERED) !== [];
        $texts = array_values(array_filter(array_map(fn (ChatReply $r) => trim($r->text), $shown), fn (string $t) => $t !== ''));
        $steps = [];
        $tips = [];
        $suggestions = [];
        $table = null;

        foreach ($shown as $r) {
            array_push($steps, ...$r->steps);
            array_push($tips, ...$r->tips);

            foreach ($r->suggestions as $s) {
                $suggestions[$s['key']] ??= $s;
            }

            $table = $r->table ?? $table;
        }

        return new ChatReply(
            $answered ? ChatReply::ANSWERED : $shown[0]->outcome,
            $language,
            trim(implode("\n\n", array_filter([$text, ...$texts], fn (string $t) => $t !== ''))),
            steps: $steps,
            links: array_slice($links, 0, self::MAX_LINKS),
            suggestions: array_values($suggestions),
            matchedKey: self::ANSWER_KEY,
            tips: array_values(array_unique($tips)),
            table: $table,
        );
    }

    /** The question's language as the Normalizer reads it (P3's Normalizer::language), 'en' until it can. */
    private function languageOf(string $question): string
    {
        $normalizer = app(Normalizer::class);

        if (! method_exists($normalizer, 'language')) {
            return Phrases::ENGLISH;
        }

        $code = (string) $normalizer->language($question);

        return $code === '' || $code === 'other' ? Phrases::ENGLISH : mb_substr($code, 0, 12);
    }

    /**
     * @param  string  $transcript  this chat's last few questions and answers (Conversation), so a follow-up reads right
     * @param  array{english: string, sql: string, slots: array<string, mixed>, count: int}|null  $followUp  the last data query, never its rows
     */
    private function userTurn(User $user, bool $isParent, string $question, string $transcript = '', ?array $followUp = null): string
    {
        $today = CarbonImmutable::now('Asia/Kolkata');
        $who = $isParent ? 'a parent (sees only their own children)' : 'staff, role: '.($user->role?->name ?? 'staff');
        $earlier = $transcript !== ''
            ? "Earlier in this chat (use it to understand words like \"his\", \"her\" or \"and last month?\"; read any data again with your tools):\n".$transcript."\n"
            : '';

        return 'Today is '.$today->format('l, j F Y').".\nThe person asking is ".$who.".\n".$earlier.$this->followUpBlock($followUp).'Question: '.$question;
    }

    /**
     * The last data query a follow-up leans on (plan §9.3): its English
     * question, SQL, slots and row count. No row ever goes in here.
     *
     * @param  array{english: string, sql: string, slots: array<string, mixed>, count: int}|null  $followUp
     */
    private function followUpBlock(?array $followUp): string
    {
        if ($followUp === null || trim($followUp['sql']) === '') {
            return '';
        }

        $slots = array_filter($followUp['slots'], fn ($v) => $v !== null && $v !== '');
        $count = (int) $followUp['count'];

        return implode("\n", [
            'This question follows the last data answer of this chat (the person says only what changes):',
            '- Last question, in English: '.mb_substr(trim($followUp['english']), 0, 400),
            '- Its SQL: '.mb_substr(trim($followUp['sql']), 0, 3000),
            '- Its slots: '.($slots === [] ? '(none)' : (string) json_encode($slots, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            '- It gave '.$count.' '.($count === 1 ? 'row' : 'rows').' (the rows are shown to the person, never to you).',
            'Read the question as that question with the change: "girls?" after "how many students" means "how many girls are there in the school". Answer it with query_data, keeping the rest of the last question. In query_data, "english" must be the WHOLE new question on its own, as a person would type it fresh (e.g. "how many girls are there in class 5"), never only the follow-up words; "summary" and "phrasings" are for that whole question too. If the question is really a new one, answer it as usual.',
            '',
        ]);
    }

    /** @param  iterable<object>  $content */
    private function textOf(iterable $content): ?string
    {
        $parts = [];

        foreach ($content as $block) {
            if ($block->type === 'text') {
                $parts[] = (string) $block->text;
            }
        }

        return $parts === [] ? null : implode("\n", $parts);
    }

    /** Markdown Claude may still use, taken out: the chat shows plain text. */
    private function plain(string $text): string
    {
        $text = (string) preg_replace('/\*\*(.+?)\*\*/us', '$1', $text);
        $text = (string) preg_replace('/^#{1,6}\s+/mu', '', $text);
        $text = (string) preg_replace('/^\s*[*•]\s+/mu', '- ', $text);

        return trim(mb_substr($text, 0, 4000));
    }

    private function client(ChatbotSetting $settings): Client
    {
        return new Client(
            apiKey: (string) $settings->activeKey(),
            requestOptions: $this->transporter ? ['transporter' => $this->transporter] : null,
        );
    }

    /** @param  array{input: int, output: int, cacheRead: int, cacheWrite: int}  $usage */
    private function record(User $user, ChatbotSetting $settings, string $question, string $model, array $usage, ?string $error, string $kind, string $language): void
    {
        $row = [
            'school_id' => $this->context->schoolId(),
            'user_id' => $user->id,
            'provider' => mb_substr($settings->provider, 0, 40),
            'shape' => mb_substr($this->trainer->knowledgeShapeFor($question), 0, 400),
            'answer_key' => self::ANSWER_KEY,
            'model' => mb_substr($model, 0, 80),
            'input_tokens' => $usage['input'],
            'output_tokens' => $usage['output'],
            'cache_read_tokens' => $usage['cacheRead'],
            'cache_write_tokens' => $usage['cacheWrite'],
            'ok' => $error === null,
            'error' => $error === null ? null : mb_substr($error, 0, 255),
        ];

        if ($this->hasCallColumn('kind')) {
            $row['kind'] = $kind;
        }

        if ($this->hasCallColumn('language')) {
            $row['language'] = mb_substr($language, 0, 12);
        }

        ChatbotAiCall::create($row);
    }

    /** Whether chatbot_ai_calls has a column P3 adds - read once per process. */
    public function hasCallColumn(string $column): bool
    {
        $this->callColumns ??= [
            'kind' => Schema::hasColumn('chatbot_ai_calls', 'kind'),
            'language' => Schema::hasColumn('chatbot_ai_calls', 'language'),
        ];

        return $this->callColumns[$column] ?? false;
    }
}
