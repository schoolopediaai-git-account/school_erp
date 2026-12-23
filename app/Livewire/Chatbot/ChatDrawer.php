<?php

namespace App\Livewire\Chatbot;

use App\Models\User;
use App\Services\Chatbot\ChatbotService;
use App\Services\Chatbot\Phrases;
use App\Support\Chatbot\ChatReply;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * The school assistant: a round Help button on every staff page, and the chat
 * it opens (docs/design/chatbot-no-ai.md, section 8).
 *
 * Thin on purpose (ADR-002). Every answer - what it says, which steps and
 * links it carries, and whether this person may see any of it - is
 * ChatbotService's; this only keeps the conversation and draws ChatReply. The
 * mobile app asks the same service, so a rule that lived here would be a rule
 * the phone does not obey.
 *
 * Mounted once in the app layout, so it captures the page's route name on
 * mount: a Livewire request is /livewire/update, and asking for the route
 * then would give quick questions for "no page".
 *
 * The conversation is kept in the session as well as in the component, so it
 * survives moving to another page - which is exactly what "Open screen" does.
 *
 * **Not an x-drawer, on purpose** (owner, 2026-10-04): every other side panel
 * is <x-drawer>, filling the page up to the sidebar. This is a chat widget -
 * a messenger window anchored above its button, rounded and shadowed
 * (u-chat-window), the whole screen below sm - because a conversation is
 * held beside the page, not instead of it. The class keeps its name so the
 * layout and tests did not move.
 */
class ChatDrawer extends Component
{
    /** How many messages are kept. Enough for a conversation, small enough to stay well under the payload budget. */
    private const KEEP = 30;

    private const SESSION_MESSAGES = 'chatbot.messages';

    /**
     * A data answer's full rows (up to 500), by message id, for "Show all".
     * Kept beside the conversation, not in it, so only the first TABLE_ROWS
     * of each table ride on every request (payload budget, §8.2).
     */
    private const SESSION_TABLES = 'chatbot.tables';

    /** Rows of a table drawn at first; "Show all" draws the rest. */
    public const TABLE_ROWS = 50;

    /** How many tables' full rows are kept for "Show all". */
    private const KEEP_TABLES = 5;

    /** Whether this person may use the assistant at all; nothing renders when not. */
    #[Locked]
    public bool $enabled = false;

    /** The page the drawer sits on, for its quick questions. */
    #[Locked]
    public ?string $routeName = null;

    public bool $open = false;

    /**
     * The reply that has just arrived, which types itself out on screen.
     * Anything else - history from the session - is drawn at once.
     */
    #[Locked]
    public ?string $freshId = null;

    public string $draft = '';

    /**
     * The conversation, oldest first.
     *
     * @var list<array{id: string, from: string, text: string, outcome: ?string, steps: list<array{text: string, url: ?string}>, links: list<array{label: string, url: string}>, tips: list<string>, suggestions: list<array{key: string, label: string}>, related: list<array{key: string, label: string}>, corrected: ?string, logId: ?int, vote: ?string, picked: bool, language?: ?string, table?: ?array{columns: list<string>, rows: list<list<string>>, total: int, truncated: bool, more: bool}}>
     */
    public array $messages = [];

    public function mount(): void
    {
        $user = Auth::user();

        // It sits on every page: an assistant that cannot start must cost the
        // page its Help button, never the page itself.
        try {
            // chatbot.use is the school's switch on Settings -> Permissions;
            // canUse() is the engine's own (staff and parents, never a student).
            $this->enabled = $user instanceof User
                && Gate::forUser($user)->allows('chatbot.use')
                && $this->bot()->canUse($user);
        } catch (Throwable $e) {
            report($e);
            $this->enabled = false;
        }

        if (! $this->enabled) {
            return;
        }

        $this->routeName = request()->route()?->getName();

        $kept = session(self::SESSION_MESSAGES, []);
        $this->messages = is_array($kept) ? array_values($kept) : [];
    }

    public function openChat(): void
    {
        if ($this->enabled) {
            $this->open = true;
        }
    }

    /** The ✕ and Escape. */
    public function close(): void
    {
        $this->open = false;
    }

    /** The floating button opens and closes the window. */
    public function toggle(): void
    {
        $this->open ? $this->close() : $this->openChat();
    }

    public function clear(): void
    {
        $this->messages = [];
        session()->forget([self::SESSION_MESSAGES, self::SESSION_TABLES]);
        app(ChatbotService::class)->forgetConversation();
    }

    /** The box at the bottom, sent with Enter. */
    public function send(): void
    {
        $text = trim($this->draft);

        if (! $this->enabled || $text === '') {
            return;
        }

        $this->draft = '';
        $this->ask(Str::limit($text, 300, ''));
    }

    /** A question in words: typed, or a quick question chip. */
    public function ask(string $text): void
    {
        $text = trim($text);

        if (! $this->enabled || $text === '' || mb_strlen($text) > 300) {
            return;
        }

        $this->push($this->userMessage($text));
        $this->answer(fn ($bot, User $user) => $bot->ask($user, $text, $this->routeName));
    }

    /** A "Did you mean…?" chip: the engine answers that choice, and learns from it. */
    public function pick(string $messageId, string $key): void
    {
        $index = $this->indexOf($messageId);

        if (! $this->enabled || $index === null || $this->messages[$index]['picked']) {
            return;
        }

        $message = $this->messages[$index];
        $choice = collect($message['suggestions'])->firstWhere('key', $key);

        if ($choice === null || $message['logId'] === null) {
            return;
        }

        $this->messages[$index]['picked'] = true;
        $this->push($this->userMessage($choice['label']));

        $logId = $message['logId'];
        $this->answer(fn ($bot, User $user) => $bot->pick($user, $logId, $key));
    }

    /**
     * A related answer under a reply, as a search result: opened by its
     * key, and nothing is learned from it.
     */
    public function openResult(string $messageId, string $key): void
    {
        $index = $this->indexOf($messageId);

        if (! $this->enabled || $index === null) {
            return;
        }

        $choice = collect($this->messages[$index]['related'] ?? [])->firstWhere('key', $key);

        if ($choice === null) {
            return;
        }

        $this->push($this->userMessage($choice['label']));
        $this->answer(fn ($bot, User $user) => $bot->open($user, $key));
    }

    /** A search-as-you-type suggestion under the box: that answer, and the box empties. */
    public function openHint(string $key): void
    {
        if (! $this->enabled) {
            return;
        }

        $choice = collect($this->hints())->firstWhere('key', $key);

        if ($choice === null) {
            return;
        }

        $this->draft = '';
        $this->push($this->userMessage($choice['label']));
        $this->answer(fn ($bot, User $user) => $bot->open($user, $key));
    }

    /** "Show all" under a table: every row the answer has (at most 500). */
    public function showAll(string $messageId): void
    {
        $index = $this->indexOf($messageId);

        if (! $this->enabled || $index === null || ($this->messages[$index]['table'] ?? null) === null) {
            return;
        }

        $kept = session(self::SESSION_TABLES, []);
        $rows = is_array($kept) ? ($kept[$messageId] ?? null) : null;

        if (! is_array($rows)) {
            // Gone from the session (cleared, or an older table): say so on the table.
            $this->messages[$index]['table']['more'] = false;
            $this->remember();

            return;
        }

        $this->messages[$index]['table']['rows'] = array_values($rows);
        $this->messages[$index]['table']['more'] = false;
        $this->remember();
        $this->dispatch('chatbot-grew');
    }

    /** 👍 or 👎 on an answer - once per answer. */
    public function feedback(string $messageId, bool $helpful): void
    {
        $index = $this->indexOf($messageId);

        if (! $this->enabled || $index === null) {
            return;
        }

        $message = $this->messages[$index];

        if ($message['logId'] === null || $message['vote'] !== null || $message['outcome'] !== ChatReply::ANSWERED) {
            return;
        }

        try {
            $this->bot()->feedback($this->user(), $message['logId'], $helpful);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        $this->messages[$index]['vote'] = $helpful ? 'up' : 'down';
        $this->remember();
    }

    public function render(): View
    {
        $quick = [];
        $hints = [];

        // Only while open: the button alone sits on every page, and asking the
        // engine for chips nobody can see would cost every page load.
        if ($this->enabled && $this->open) {
            try {
                $quick = $this->bot()->quickQuestions($this->user(), $this->routeName);
            } catch (Throwable $e) {
                report($e);
            }

            $hints = $this->hints();
        }

        return view('livewire.chatbot.chat-drawer', [
            'quick' => $quick,
            'hints' => $hints,
        ]);
    }

    /**
     * Search as you type: answers for what is in the box so far.
     *
     * @return list<array{key: string, label: string}>
     */
    private function hints(): array
    {
        if (mb_strlen(trim($this->draft)) < 3) {
            return [];
        }

        try {
            return $this->bot()->autocomplete($this->user(), $this->draft);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Ask the engine and add its reply. A failure is told in the chat rather
     * than as an error page: the person was in the middle of something else.
     *
     * @param  callable(ChatbotService, User): ChatReply  $call  untyped closures - see bot()
     */
    private function answer(callable $call): void
    {
        try {
            $reply = $call($this->bot(), $this->user());
        } catch (Throwable $e) {
            report($e);

            $reply = new ChatReply(
                outcome: ChatReply::UNANSWERED,
                language: Phrases::ENGLISH,
                text: __('The assistant could not answer just now. Please try again in a minute.', [], Phrases::ENGLISH),
            );
        }

        $this->freshId = (string) Str::ulid();

        $table = $this->table($this->freshId, $reply->table);

        $this->push([
            'id' => $this->freshId,
            'from' => 'bot',
            'text' => $reply->text,
            'outcome' => $reply->outcome,
            'steps' => array_values($reply->steps),
            'links' => array_values($reply->links),
            'tips' => array_values($reply->tips),
            'suggestions' => array_values($reply->suggestions),
            'related' => array_values($reply->related),
            'corrected' => $reply->correctedTo,
            'logId' => $reply->logId,
            'vote' => null,
            'picked' => false,
            'language' => $reply->language,
            'table' => $table,
        ]);

        // The view scrolls to the newest message and puts the cursor back in the box.
        $this->dispatch('chatbot-replied');
    }

    /** @return array{id: string, from: string, text: string, outcome: ?string, steps: list<array{text: string, url: ?string}>, links: list<array{label: string, url: string}>, tips: list<string>, suggestions: list<array{key: string, label: string}>, related: list<array{key: string, label: string}>, corrected: ?string, logId: ?int, vote: ?string, picked: bool, language?: ?string, table?: ?array{columns: list<string>, rows: list<list<string>>, total: int, truncated: bool, more: bool}} */
    private function userMessage(string $text): array
    {
        return [
            'id' => (string) Str::ulid(),
            'from' => 'user',
            'text' => $text,
            'outcome' => null,
            'steps' => [],
            'links' => [],
            'tips' => [],
            'suggestions' => [],
            'related' => [],
            'corrected' => null,
            'logId' => null,
            'vote' => null,
            'picked' => false,
            'language' => null,
            'table' => null,
        ];
    }

    /**
     * A reply's table for the conversation: the first TABLE_ROWS rows; the
     * full set waits in the session for "Show all". Values are strings.
     *
     * @param  ?array{columns: list<string>, rows: list<list<string>>, total: int, truncated: bool}  $table
     * @return ?array{columns: list<string>, rows: list<list<string>>, total: int, truncated: bool, more: bool}
     */
    private function table(string $id, ?array $table): ?array
    {
        if ($table === null || ($table['columns'] ?? []) === []) {
            return null;
        }

        $rows = array_map(
            fn ($row) => array_values(array_map(fn ($v) => $v === null ? '' : (string) $v, (array) $row)),
            array_slice(array_values($table['rows']), 0, 500),
        );
        $more = count($rows) > self::TABLE_ROWS;

        if ($more) {
            $kept = session(self::SESSION_TABLES, []);
            $kept = is_array($kept) ? $kept : [];
            $kept[$id] = $rows;
            session([self::SESSION_TABLES => array_slice($kept, -self::KEEP_TABLES, null, true)]);
        }

        return [
            'columns' => array_values(array_map('strval', $table['columns'])),
            'rows' => array_slice($rows, 0, self::TABLE_ROWS),
            'total' => (int) $table['total'],
            'truncated' => (bool) $table['truncated'],
            'more' => $more,
        ];
    }

    /** @param  array{id: string, from: string, text: string, outcome: ?string, steps: list<array{text: string, url: ?string}>, links: list<array{label: string, url: string}>, tips: list<string>, suggestions: list<array{key: string, label: string}>, related: list<array{key: string, label: string}>, corrected: ?string, logId: ?int, vote: ?string, picked: bool, language?: ?string, table?: ?array{columns: list<string>, rows: list<list<string>>, total: int, truncated: bool, more: bool}}  $message */
    private function push(array $message): void
    {
        // An older table opened with "Show all" goes back to its first rows,
        // so the conversation never carries more than one long table.
        foreach ($this->messages as $i => $old) {
            if (isset($old['table']['rows']) && count($old['table']['rows']) > self::TABLE_ROWS) {
                $this->messages[$i]['table']['rows'] = array_slice($old['table']['rows'], 0, self::TABLE_ROWS);
                $this->messages[$i]['table']['more'] = true;
            }
        }

        $this->messages[] = $message;
        $this->messages = array_values(array_slice($this->messages, -self::KEEP));
        $this->remember();
    }

    private function remember(): void
    {
        session([self::SESSION_MESSAGES => $this->messages]);
    }

    private function indexOf(string $messageId): ?int
    {
        foreach ($this->messages as $i => $message) {
            if ($message['id'] === $messageId) {
                return $i;
            }
        }

        return null;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * The engine, from the container. No native return type on purpose:
     * ChatbotService is final, and the screen's tests hand the container a
     * stand-in with the same methods (tests/Feature/Livewire/Chatbot).
     *
     * @return ChatbotService
     */
    private function bot()
    {
        return app(ChatbotService::class);
    }
}
