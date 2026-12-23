# Chatbot RAG + safe queries — build contract

> The shared names and shapes for the build of `chatbot-rag-plan.md`. Every part codes against this file, so the parts fit without waiting for each other. Change it only together with every part that uses it.
> Scope of this build: plan §14 steps 1–5. Step 6 (more datasets) and step 7 (parents) are **not** in it: `query_data` is **staff only**.

---

## Parts and file ownership

No part edits a file another part owns. A part that needs a change in someone else's file says so in its report.

| Part | Owns |
|---|---|
| **P1 Query engine** | `app/Services/Chatbot/Query/**`, `config/chatbot-datasets.php`, `config/database.php` (new `chatbot_readonly` connection only), `composer.json` / `composer.lock` (add `phpmyadmin/sql-parser`), `.env.example` (`DB_READONLY_*`), `tests/Feature/Chatbot/ChatbotQueryWallTest.php`, `tests/Feature/Chatbot/ChatbotQueryScopeTest.php` |
| **P2 Claude side** | `app/Services/Chatbot/AiAnswerer.php`, `app/Services/Chatbot/Ai/**` (incl. new `Ai/QueryTool.php`, `Ai/PhraseMaker.php`), `app/Support/Chatbot/ChatReply.php`, `app/Services/Chatbot/Data/Topic.php` + `Data/DataTopics.php` only if needed for "rows never go to Claude", `tests/Feature/Chatbot/ChatbotQueryPrivacyTest.php`, existing AiAnswerer / AnswerTools tests |
| **P3 Saved queries + languages** | all new migrations (`database/migrations/2026_11_28_*`), `app/Models/ChatbotSavedQuery.php`, `app/Models/ChatbotQueryPhrasing.php`, `app/Models/ChatbotQueryReject.php`, `app/Models/ChatbotPhraseI18n.php`, `app/Models/ChatbotSetting.php`, `app/Models/KbSynonym.php`, `app/Services/Chatbot/Saved/**`, `ChatbotService.php`, `AiAnswers.php`, `Normalizer.php`, `SlotParser.php`, `Transliterator.php`, `Phrases.php`, `QuestionShape.php`, `tests/Feature/Chatbot/ChatbotSavedQueryTest.php`, `ChatbotPhrasingsTest.php`, `ChatbotLanguagesTest.php`, existing ChatbotService / Normalizer / SlotParser tests |
| **P4 Screens + API** | `app/Livewire/Settings/BotTraining.php` + its views, `app/Livewire/Chatbot/ChatDrawer.php` + its views, `app/Livewire/Reports/ChatbotUsageReport.php` + `ChatbotUsageReportService.php` + views, chatbot API controller/resource under `app/Http/**`, `docs/api.md` (+ copy to `E:\others\sbm\school_mobile_app\docs\api.md`), `docs/design/chatbot-rag-update.sql`, `docs/help/` chatbot article, tests for those screens |

Dependencies: P2 and P4 code against this contract from the start, but run their tests only after the parts they need write their done marker (see "Done markers").

---

## Datasets (P1)

```php
namespace App\Services\Chatbot\Query;

abstract class Dataset
{
    abstract public function name(): string;          // 'ds_students' - always ds_ + snake case
    /** @return list<string> abilities; any one lets a person use it (Access::allowsAny) */
    abstract public function abilities(): array;
    abstract public function module(): ?string;       // licence module key, null = always on
    /** @return array<string, array{type: string, meaning: string}> column => type (int|string|date|decimal|bool) + one line */
    abstract public function columns(): array;
    /** The CTE body for this person: already limited to school, session, soft deletes and the person's scope. Its select list is exactly columns(). */
    abstract public function source(User $user): \Illuminate\Database\Query\Builder;
}
```

First four: `ds_students`, `ds_attendance`, `ds_fee_dues`, `ds_classes` (plan §4). Scope through `TeachingScope` (teacher + class_teacher limited, every other staff role sees all classes — see `only-teacher-roles-class-limited`). Student counts and lists follow `Enrollment::onRoll`. Never a board, Aadhaar, phone, password, token, bank or salary column.

```php
final class DatasetCatalogue
{
    /** @return array<string, Dataset> name => dataset, only those this staff person may use (abilities + licence); [] for a parent */
    public function menu(User $user, bool $isParent): array;
    /** Plain text for the system prompt: each dataset, its columns and meanings. Same text for the same menu (prompt cache). */
    public function describe(array $menu): string;
}
```

## Checker (P1)

```php
final class SqlChecker
{
    public function check(string $sql, array $menu): CheckResult;
}

final class CheckResult
{
    public bool $ok;
    public ?string $reason;          // short English reason, safe to show Claude ("column s.aadhaar is not in ds_students")
    /** @var list<string> */ public array $datasets;   // ds_ names used
    /** @var list<string> */ public array $params;     // named params in order of appearance, e.g. ['class_id', 'date']
    public string $sql;              // the checked SQL with LIMIT ensured (≤ 500)
    public string $hash;             // sha1 of the normalised SQL (spaces, case of keywords, alias names) - for dedupe
}
```

Rules: plan §5 wall 2. Allowed named params (anything else is refused):
`:class_id :section_id :date :from :to :month_start :month_end :today :gender :number`.

## Runner (P1)

```php
final class QueryParams
{
    /**
     * @param array{class_id?: ?int, section_id?: ?int, date?: ?string, month?: ?string, from?: ?string, to?: ?string, gender?: ?string, number?: int|float|null} $slots
     *   date: 'today' | 'yesterday' | 'YYYY-MM-DD'; month: 'this_month' | 'last_month' | 'YYYY-MM'
     * @return array<string, mixed> param => value, from the IST app clock (:today always set)
     */
    public static function resolve(array $slots): array;
}

final class QueryRunner
{
    /** Wall 2 again, wall 3 (CTEs from menu datasets' source()), wall 4 (read-only, 5 s). Never throws for a bad query. */
    public function run(User $user, bool $isParent, string $sql, array $slots): QueryResult;
}

final class QueryResult
{
    public bool $ok;
    public ?string $error;            // short English reason (checker refusal, missing param, timeout)
    /** @var list<string> */ public array $columns;
    /** @var list<list<string|int|float|null>> */ public array $rows;   // at most 500
    public int $count;                // rows returned
    public bool $truncated;           // hit the LIMIT
    /** @var list<string> */ public array $datasets;
    public string $hash;
}
```

Read-only: connection `chatbot_readonly` when `DB_READONLY_USERNAME` is set, else the default connection inside `START TRANSACTION READ ONLY` … `ROLLBACK`. Timeout: MariaDB `SET STATEMENT max_statement_time=5 FOR …`, MySQL `/*+ MAX_EXECUTION_TIME(5000) */`, chosen by server version. Named params are turned into positional `?` after the CTE bindings.

---

## Claude side (P2)

### `query_data` tool

Offered only when `ChatbotSetting::current()->answers_with_queries` is true, the person is **staff** (not a parent) and `DatasetCatalogue::menu()` is not empty. The menu text goes into the cached system block (after the class list).

Tool input (all from Claude):

```json
{
  "sql": "SELECT … FROM ds_students s … WHERE s.class_id = :class_id … LIMIT 100",
  "slots": {"class_id": 12, "section_id": 31, "date": "yesterday", "month": null, "from": null, "to": null, "gender": null, "number": null},
  "language": "hi",                     // en | hi-Latn | hi | any other code Claude sees
  "english": "who was absent in 5 A yesterday",
  "summary": {"en": "{count} students were absent in {class} {section} on {date}.", "hi": "{date} को {class} {section} में {count} विद्यार्थी अनुपस्थित थे।"},
  "phrasings": [{"language": "en", "text": "absent list of {class} {section} {date}"}, {"language": "hi-Latn", "text": "{class} {section} mein {date} kaun absent tha"}, …]
}
```

- Phrasings: 15–25 in `en`, about 10 each in `hi-Latn` and `hi` (the languages in `chatbot_settings.phrasing_languages`), same meaning, same `{…}` placeholders as the slots used.
- Placeholders allowed in summary and phrasings: `{class} {section} {date} {month} {from} {to} {gender} {number}`; summary also `{count}`.
- A question that names one student is answered with fixed tools, never `query_data` (no names in saved patterns).

Tool result text sent back to Claude — **never rows**:
`OK: 12 rows, columns: name, roll_no. The table is shown to the person.` or `REFUSED: <reason>. Fix the SQL once.`

### Rows never go to Claude (all data tools)

Every data tool (fixed ones, `DataTopics` ones, `query_data`) returns to Claude only `OK: answer shown to the person (N lines).`, `NOT ALLOWED …` or `NEEDS MORE DETAIL: <the engine's question>`; the engine's own `ChatReply` is what the person sees. `find_student` returns ids with class/section/roll only (no names); when more than one student matches, its CLARIFY reply (with names) is shown to the person and Claude is told `MORE THAN ONE: the person was asked to pick.` `search_help` (help guide, not school data) still returns its text.

Final reply: Claude's own short text (in the language asked, no data) as the first line(s), then the data replies' text / table. If no data tool answered, Claude's text alone (as today).

### `ChatReply` additions

```php
public readonly ?array $table = null,   // {columns: list<string>, rows: list<list<string>>, total: int, truncated: bool}  - values already strings
```
`language` now carries the reply's language code (`en`, `hi-Latn`, `hi`, …) instead of always `en`. Added as the last constructor parameter (named argument), so every existing `new ChatReply(...)` keeps working.

### `AiAnswerer::answer()` return

```php
array{
  reply: ChatReply,
  calls: list<array{name: string, input: array}>,
  readData: bool,
  query: ?array{sql: string, hash: string, datasets: list<string>, slots: array, language: string, english: string, summary: array<string, string>, phrasings: list<array{language: string, text: string}>}
}|null
```
`query` is set when a `query_data` call ran OK (the last OK one). The system prompt says: answer in the language of the question; English only is gone from the prompt.

### Building the table reply (shared helper, P2)

```php
final class QueryReply   // App\Services\Chatbot\Ai\QueryReply
{
    /** @param array<string, string> $summaries language => template */
    public function build(QueryResult $result, array $summaries, string $language, array $slots): ChatReply;
}
```
Fills `{count}` and slot placeholders (class/section names, dates as `j M Y`, month as `F Y`). Template for the asked language, else `en`. Student-name columns get the RTE badge marker in the table (`rte` flag column handled by P4's renderer: a column named `is_rte` is not shown, it marks the row's name).

### `PhraseMaker` (P2)

```php
final class PhraseMaker { /** @return array<string, string> phrase_key => text in $language */ public function make(string $language, array $englishPhrases): array; }
```
One Claude call; P4 calls it from Bot training ("Make phrases").

---

## Saved queries + languages (P3)

### Tables (migrations `2026_11_28_*`, resumable: `Schema::hasTable` / `hasColumn` guards)

```
chatbot_saved_queries
  id, school_id (FK, BelongsToSchool), role_key string(120), pattern string(400),
  english_question string(400), sql text, sql_hash char(40), params json, datasets json,
  summary_templates json, status enum(pending, approved, off) default pending,
  uses_count uint default 0, last_used_at null, created_by_log_id null (chat_logs.id), timestamps
  unique (school_id, role_key, sql_hash)

chatbot_query_phrasings
  id, school_id, saved_query_id FK cascade, phrasing string(400), normalized string(400),
  language string(12), source enum(claude, asked, admin), status enum(on, off) default on,
  uses_count uint default 0, timestamps
  index (school_id, language, normalized)

chatbot_query_rejects
  id, school_id, chat_log_id null, reason string(255), created_at

chatbot_phrases_i18n
  id, school_id, phrase_key string(80), language string(12), text text, timestamps
  unique (school_id, phrase_key, language)

chatbot_settings  + answers_with_queries bool default false
                  + phrasing_languages json default ["en","hi-Latn","hi"]
chatbot_ai_calls  + kind string(20) default 'answer'   ('answer' | 'query' | 'phrases')
                  + language string(12) default 'en'
kb_synonyms       + language string(12) default 'en'
```
`role_key` = the same per-role key `AiAnswers` uses today.

### Services (`app/Services/Chatbot/Saved/`)

```php
final class SavedQueries
{
    /** After Claude: keep as pending (or add phrasings to the row with the same sql_hash). Not for follow-ups or questions naming a student. */
    public function keep(User $user, ?int $logId, string $question, array $query): void;
    /** 👍 on the log row → approved; 👎 → stays pending. Called from AiAnswers::vote. */
    public function vote(int $logId, bool $helpful): bool;
    /** Step 2 of plan §3: exact or close (≥ 0.85) match in the question's language; null when none. */
    public function match(User $user, string $question, string $language): ?SavedMatch;
    /** Run it for this person (QueryRunner) and build the reply (QueryReply). Null when the person lost a dataset or the query fails. */
    public function replay(User $user, SavedMatch $match): ?ChatReply;
    /** 0.2–0.85 matches for "Did you mean" + type-ahead. */
    public function suggestions(User $user, string $text, string $language, int $limit): array;
}

final class SavedMatch { public ChatbotSavedQuery $query; public ?ChatbotQueryPhrasing $phrasing; public array $slots; public float $score; public string $language; }
final class PhrasingChecker { /** @return list<array{language, text, normalized}> kept ones */ public function filter(array $phrasings, array $slotKeys, string $english, int $savedQueryId): array; }
```

`Normalizer::language(string $text): string` — `en`, `hi-Latn`, `hi`, or a script-based code (`bn`, `pa`, `gu`, `ta`, `te`, `kn`, `ml`, `mr`→`hi` script `deva` reports `hi`), `other`.
`Phrases::get($key, $language)` reads `chatbot_phrases_i18n` first, falls back to English.

### `ChatbotService` order (plan §3)

English: rule engine → `SavedQueries::match` → `AiAnswers::saved` → Claude → "Did you mean".
Not English: `SavedQueries::match` (own language) → Claude (if on, within limit) → `english_only` phrase (stored copy in that language shown under the English one).
After Claude: `$answer['query'] !== null` → `SavedQueries::keep(...)`, else `AiAnswers::keep(...)` (as today).

---

## Screens + API (P4)

- Bot training: tabs **Saved queries** (list, search, on/off, drawer with SQL read-only, phrasings by language with remove, clashes red box, "Run as me"), **Languages** (`phrasing_languages`, English always on), **Bot phrases** (per language, editable, "Make phrases" → `PhraseMaker`), plus the `answers_with_queries` switch (off by default). App modal for confirms, `<x-drawer>`, "Cancel".
- Chat window: render `ChatReply::$table` (first 50 rows, "Show all" up to 500), RTE badge beside student names via `is_rte`.
- Usage report: saved-query answers vs Claude, rejects by reason, questions by language (`chatbot_ai_calls.kind`, `.language`, `chatbot_query_rejects`).
- API reply: `type: "table"` with `columns`, `rows`, `total`, `truncated`, `summary`, and `language` on every reply. Update `docs/api.md` and copy it to the mobile app repo.
- `docs/design/chatbot-rag-update.sql`: the P3 migrations as plain incremental SQL for live (guarded, no data loss).

---

## Done markers and tests

- Each part ticks its lines in `docs/design/chatbot-rag-tasks.md` as it goes, and writes `C:\Users\tanma\AppData\Local\Temp\claude\92cf205f6a8c173e\afe6d4c2-4da7-4551-b09e-fd58b793e266\scratchpad\rag\P<n>.done` when its code is in place (before its own tests, so others can start).
- Tests: one test DB (`DB_TEST_DATABASE` in `.env`), never `--parallel`. Only the part's own test files + directly related existing ones. Runs are serialised with the lock dir `…\scratchpad\rag\testlock` (`until mkdir …; do sleep 20; done` … `rmdir`).
- Claude is faked through the existing PSR-18 test client (see existing AiAnswerer tests).
