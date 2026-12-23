<?php

namespace App\Support\Chatbot;

/**
 * One answer from the chatbot - the only thing the engine hands the screen.
 *
 * The engine (App\Services\Chatbot) fills it, the chat drawer and the API only
 * render it, so neither side knows how the other works. Nothing in it was made
 * up: `text` is a written answer or a template filled from the database, under
 * the asking person's own permissions (docs/design/chatbot-no-ai.md).
 */
final class ChatReply
{
    /** A confident answer. */
    public const ANSWERED = 'answered';

    /** Not sure - `suggestions` holds the closest matches to pick from. */
    public const SUGGESTED = 'suggested';

    /** Understood, but a name or a month is missing or matched twice - `text` asks. */
    public const CLARIFY = 'clarify';

    /** Understood, but outside the person's role or classes. */
    public const DENIED = 'denied';

    /** Nothing matched - logged for Settings -> Bot training. */
    public const UNANSWERED = 'unanswered';

    /**
     * @param  string  $outcome  one of the constants above
     * @param  string  $language  the reply's language code: 'en', 'hi-Latn' (Hinglish), 'hi' or any other code Claude saw; the rule engine's own replies are always 'en'
     * @param  string  $text  plain text; may hold line breaks, never HTML
     * @param  list<array{text: string, url: ?string}>  $steps  a process guide, one entry per numbered step; `url` is null when the person may not open that screen, and `text` then already says who does that step
     * @param  list<array{label: string, url: string}>  $links  buttons such as "Open the report" - only screens the person may open
     * @param  list<array{key: string, label: string}>  $suggestions  "Did you mean" choices; sending `key` back to the engine answers it
     * @param  ?string  $matchedKey  the article or intent key that answered, for feedback
     * @param  ?int  $logId  the chat_logs row, so 👍 / 👎 and a picked suggestion can be recorded against it
     * @param  list<string>  $tips  what can go wrong, shown after the steps rather than before them
     * @param  list<array{key: string, label: string}>  $related  other answers that match the question, best first, shown under a sure answer like search results; opening one answers that key and teaches nothing
     * @param  ?string  $correctedTo  the question as the engine read it after fixing its spelling ("mark attendance"), shown as "Showing results for"; null when nothing was corrected
     * @param  ?array{columns: list<string>, rows: list<list<string>>, total: int, truncated: bool}  $table  a data answer's rows (App\Services\Chatbot\Ai\QueryReply), values already strings; a column named `is_rte` is not shown, it marks the row's student name with the RTE badge
     */
    public function __construct(
        public readonly string $outcome,
        public readonly string $language,
        public readonly string $text,
        public readonly array $steps = [],
        public readonly array $links = [],
        public readonly array $suggestions = [],
        public readonly ?string $matchedKey = null,
        public readonly ?int $logId = null,
        public readonly array $tips = [],
        public readonly array $related = [],
        public readonly ?string $correctedTo = null,
        public readonly ?array $table = null,
    ) {}
}
