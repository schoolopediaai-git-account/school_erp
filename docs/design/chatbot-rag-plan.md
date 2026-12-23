# Chatbot — data answers with Claude (RAG + safe queries)

> **Status:** Plan only, 2026-11-28. Nothing built yet. Build only when the owner says so.
> **Builds on:** `chatbot-no-ai.md` (rule engine), `App\Services\Chatbot\AiAnswerer` (Claude with tools, owner 2026-10-23), `AiAnswers` (👍 replies kept per role).
> **Stays as it is:** read-only, answers by role and page permission, works for parents too.
> **Changes:** the chatbot is English only today (owner, 2026-10-22). With Claude, questions may come in **any language** (owner, 2026-11-28, §8). The rule engine without Claude stays English only.

---

## 1. Goal

1. A person types a question in their own words and language ("who was absent in 5 A yesterday?", "class 9 mein kitni ladkiyan hain?", "कक्षा 7 की इस महीने की बकाया फीस"), and gets the answer in the same language (§8).
2. Claude does not see the database. It sees a short list of **datasets** that the person may use, and writes **one SELECT query** over them.
3. Our code checks the query, applies the person's own scope (school, classes, own children), runs it read-only, and shows the result as a table. **School data never goes to Claude.**
4. The query is saved as a **pattern** ("absent in {class} {section} on {date}"). The next time a question has the same pattern, the saved query runs again **without Claude**.
5. When a query is saved, Claude also writes **many other ways to ask the same thing**. Those phrasings are linked to the same saved query, so those questions are also answered without Claude (§7).

What "RAG" means here:

| Part | What is retrieved | From where |
|---|---|---|
| Datasets | The datasets (and columns) this person may use | `config/chatbot-datasets.php`, filtered by `Abilities::allows` and the licence modules |
| How-to answers | Help articles for the pages this person can open | `docs/help` through the existing `search_help` tool and `KnowledgeIndex` |
| Earlier answers | Saved queries + their phrasings for this role | `chatbot_saved_queries`, `chatbot_query_phrasings` |

No embeddings and no vector database: Claude has no embeddings API, the live host cannot run a vector server, and the lists are small enough for the keyword scoring we already have.

---

## 2. What exists and is reused

| Piece | File | Used for |
|---|---|---|
| Claude client, daily limit, call log | `AiAnswerer`, `ChatbotSetting` (`ai_enabled`, `daily_limit`), `chatbot_ai_calls` | The new query step runs inside the same loop and limit |
| Permission check | `Chatbot\Access` → `Abilities::allows` | Which datasets a person sees |
| Scopes | `Support\Access\TeachingScope`, `ParentScope`, `StaffSelfScope` | The WHERE that limits each dataset (§5, wall 3) |
| Slots | `SlotParser` (class, section, date, month, number, gender, name) | Turning a question into a pattern (§6) |
| Word cleaning | `Normalizer` (synonyms, spelling, stop words, roots) | Matching patterns and phrasings |
| Scoring | `KnowledgeIndex` scoring style (root overlap weighted by rarity) | Fuzzy match on phrasings (§7) |
| 👍 / 👎 | `AiAnswers::vote` | A saved query goes live only after 👍 |
| Fixed tools | `Ai\AnswerTools` (attendance, students, reports, parent answers, help) | Stay. Claude uses a fixed tool when one fits, a query when none does |

---

## 3. Order of answering

`ChatbotService::reply` keeps its order. The new parts are marked **new**.

1. Rule engine answers that match exactly (as today).
2. **new:** Saved query whose pattern or phrasing matches (§6, §7). No Claude.
3. Saved Claude reply (`AiAnswers::saved`, as today).
4. Claude (when `ai_enabled`, within `daily_limit`) with the fixed tools **plus the new `query_data` tool**.
5. If Claude fails, refuses or the query is rejected: rule engine "Did you mean" (as today).

Follow-up questions ("girls kitni hain?" after "total number of students?") are answered through §9: the last query again with the new slot, a learnt follow-up, or Claude with the last query's SQL. They are saved under their whole English question, never as the bare follow-up text.

A question that is not in English skips step 1 (the rule engine reads English only), tries step 2 against phrasings in its own language, then goes to Claude. When Claude is off or the daily limit is used up, it gets today's `english_only` reply, shown in English and in the language asked if a stored copy exists (§8.6).

---

## 4. Datasets (the menu Claude sees)

A dataset is a named, safe view of one or more tables. It is defined once in code (`config/chatbot-datasets.php` + one class per dataset in `App\Services\Chatbot\Query\Datasets\`), never by Claude.

Each dataset has:

- `name`: always starts with `ds_` (e.g. `ds_students`)
- `ability`: the page permission needed (e.g. `students.view`); `allowsAny` for a list
- `module`: the licence module (dataset hidden when the module is off)
- `columns`: name, type, one-line meaning; **sensitive columns are simply not listed** (Aadhaar, passwords, tokens, bank details, salary unless Payroll permission)
- `scope`: which scope builds its WHERE (teaching / parent / staff-self / whole school)
- `source`: the SQL inside the CTE (joins, `school_id`, `deleted_at IS NULL`, current session, `Enrollment::onRoll` rules)

First set (more added module by module, same as `Data/Topics/<X>.php`):

| Dataset | Ability | Scope |
|---|---|---|
| `ds_students` | students page | teacher: own classes; parent: own children; other staff: all |
| `ds_attendance` | student attendance | same as students |
| `ds_staff` | staff page | whole school |
| `ds_staff_attendance` | staff attendance | whole school; staff-self for own record |
| `ds_fee_dues` | collect fees / fee reports | parent: own children; staff: all |
| `ds_receipts` | fee receipts | parent: own children; staff: all |
| `ds_marks` | marks register / report cards | teacher: own classes; parent: own children |
| `ds_classes` | any student page | whole school (names only) |

Board is never a column (`board-entered-never-shown`). Names and dates use the app's IST clock.

---

## 5. The safety wall

Five walls, one behind the other. Each one alone stops a wrong query; together, a bug in one is caught by the next.

### Wall 1 — Claude sees only the allowed menu

The system prompt lists only the datasets this person may use, with only the safe columns. A dataset the person has no permission for is not mentioned at all. The list is the same for everyone with the same abilities, so it is cached (prompt caching).

### Wall 2 — The checker

Claude's SQL is parsed with `phpmyadmin/sql-parser` before anything runs. It is refused unless all of these hold:

| Rule | Refused example |
|---|---|
| Exactly one statement, and it is SELECT | `DELETE …`, `UPDATE …`, `…; DROP …` |
| Every table name is a `ds_` dataset in this person's menu | `FROM users`, `FROM students` |
| Every column is in that dataset's column list | `s.aadhaar`, `s.password` |
| Only allowed functions (COUNT, SUM, AVG, MIN, MAX, ROUND, DATE, MONTH, YEAR, CONCAT, COALESCE, IF, CASE) | `SLEEP()`, `BENCHMARK()`, `LOAD_FILE()` |
| No `INTO`, `OUTFILE`, `LOCK`, `FOR UPDATE`, variables `@x`, comments, `information_schema` | `SELECT … INTO OUTFILE` |
| No `NOW()` / `CURDATE()`: dates come as parameters (`:today`, `:from`, `:to`) from the IST app clock | `WHERE date = CURDATE()` |
| LIMIT present and ≤ 500 | missing LIMIT is added by the code |

A refused query is logged (reason only), and the person gets the rule-engine answer.

### Wall 3 — Scope is added by our code, not by Claude

The `ds_` names do not exist in the database. Just before running, the code puts one CTE per dataset in front of Claude's query, built from the person's scope:

```sql
WITH ds_students AS (
    SELECT st.id, st.name, c.name AS class, s.name AS section, e.roll_no, st.gender
    FROM students st JOIN enrollments e ON … JOIN classes c ON … JOIN sections s ON …
    WHERE st.school_id = :school_id AND st.deleted_at IS NULL
      AND e.session_id = :session_id
      AND e.section_id IN (:allowed_sections)     -- from TeachingScope / ParentScope
)
SELECT …   -- Claude's query, unchanged
```

So even if Claude is tricked into `WHERE class = '7'`, the teacher of 5 A gets 0 rows. The scope comes from the same classes the screens use, so the chatbot and the screens never disagree. `school_id` handles multi-company schools.

### Wall 4 — The database itself refuses

- Queries run on a separate connection `chatbot_readonly` with a DB user that has **SELECT only** (`DB_READONLY_USERNAME` / `DB_READONLY_PASSWORD` in `.env`). Fallback when the host cannot make a second user: `START TRANSACTION READ ONLY` … `ROLLBACK` on the normal connection.
- Time limit 5 s: MariaDB `SET STATEMENT max_statement_time=5 FOR …`, MySQL `/*+ MAX_EXECUTION_TIME(5000) */`. Far below the live host's 30 s cut.

### Wall 5 — Data does not go back to Claude

The `query_data` tool runs the query and tells Claude only `ok, 12 rows, columns: name, roll_no` (or the checker's refusal reason, so it can fix the query once). The rows go straight to the person's screen. Claude also returns a one-line summary template with placeholders (`{count} students absent in {class} {section} on {date}`) which our code fills in.

---

## 6. Saved queries and patterns

When Claude writes a query that passes the wall and the person marks the reply 👍:

1. The question goes through `Normalizer` and `SlotParser`. Slot values become placeholders:
   "who was absent in 5 A yesterday" → `who absent in {class} {section} {date}`.
2. Claude's SQL is saved with matching named parameters (`:class_id`, `:section_id`, `:date`). Relative dates stay relative (`yesterday`, `this_month`), so a saved query run tomorrow reads tomorrow.
3. The saved query is kept **per role set**, like `AiAnswers` today, and stores the datasets it uses. Before every replay the person's menu is checked again; if they lost a permission, the query does not run for them.
4. Same SQL twice is not saved twice: the SQL is normalised (spaces, aliases, parameter names) and hashed. If the hash already exists, the new question is added as a phrasing of the existing query (§7) instead.

Replay = slots from the new question → parameters → wall 2 again (cheap, guards against hand-edited rows) → wall 3 with the **new person's** scope → wall 4 → table. No Claude, no daily-limit count.

If the pattern needs a slot the question does not have (e.g. `{class}` missing), the bot asks for it ("Which class?") instead of guessing.

---

## 7. Similar questions linked to the same answer

Goal: one Claude call teaches the bot every common way of asking the same thing.

### 7.1 Claude writes the phrasings

In the same reply that carries the SQL, Claude also returns 15–25 other ways a school user would ask the same question, in simple English including common Indian-English forms. Example for `who absent in {class} {section} {date}`:

- absent students in {class} {section} {date}
- list of absentees {class} {section} {date}
- who did not come to school {date} in {class} {section}
- {class} {section} absent list {date}
- which students were missing {date} {class} {section}
- …

Rules given to Claude: same meaning only (no "present" for "absent", no "count" for "list"), same slots as the original, English only.

### 7.2 Our code checks them before keeping

Each phrasing is normalized and slot-replaced the same way as a real question. It is dropped if:

- its slots differ from the original pattern (a phrasing with `{class}` cannot link to a pattern without it);
- it contains a word that flips meaning against the original (a small opposite list: present/absent, paid/due, boys/girls, above/below, more/less);
- it already belongs to another saved query (then neither link is kept, and the clash shows on Bot Training).

### 7.3 Matching a new question

1. **Exact:** normalized pattern equals a pattern or phrasing → answer at once.
2. **Close:** scored with the `KnowledgeIndex` method against all phrasings of this role. Score ≥ 0.85 → answer, with "Showing results for: …" so the person sees what was understood. 0.2–0.85 → shown as "Did you mean" choices. Below 0.2 → next step (Claude).
3. A real question that a person answered with 👍 through a "Did you mean" choice is added as a new phrasing of that query, so the bot keeps learning without Claude.

Phrasings also feed the type-ahead suggestions (`AiAnswers::suggestions`), only for the person's role.

### 7.4 Status

Phrasings follow their saved query: live when the query is approved (👍), off when the query is switched off. An admin can remove a single phrasing on Bot Training.

---

## 8. Many languages

Claude understands most languages, so the Claude path does not need to be English only. The rest of the system (patterns, slots, matching) keeps working in one **pivot language: English**.

### 8.1 Languages

Any language Claude reads is accepted. The languages that also get **stored phrasings** (so they are answered without Claude) are a school setting on Bot training, default: English, Hinglish (Hindi in Roman letters), Hindi (Devanagari). **Decided (owner, 2026-11-28): these three.** Questions in other languages are still answered through Claude, only without stored phrasings.

### 8.2 Finding the language

`Normalizer::isEnglish` grows into `Normalizer::language()`: the script of the letters (Devanagari, Bengali, Gurmukhi, Tamil …) gives the language at once; Latin letters are English or Hinglish by the grammar-word count already used today. Claude also returns the language code it saw, and that one wins when the two differ.

### 8.3 What Claude returns for a new question

Along with the SQL (§5) and the phrasings (§7), Claude returns:

- `language`: the code of the question (`en`, `hi`, `hi-Latn`, `bn` …);
- `english`: the question in plain English. **The pattern is always built from this English form**, so "class 9 mein kitni ladkiyan hain", "कक्षा 9 में कितनी लड़कियां हैं" and "how many girls in class 9" all become one saved query;
- `slots`: class, section, date, month, number, gender and name read from the question, in English/Roman form (names in Roman letters as the database keeps them);
- `summary`: the one-line summary template in **English and in the asked language**, with the same placeholders.

### 8.4 Phrasings per language

The 15–25 phrasings of §7.1 are written for **every language in the setting** (about 10 per extra language), each marked with its language. `chatbot_query_phrasings.language` stores it. Matching (§7.3) compares a question only with phrasings of its own language.

So a Hindi question that was never asked before but means the same as a saved one is answered without Claude, as long as one of the stored Hindi phrasings matches.

### 8.5 Words and slots in other languages

- `Normalizer` gets per-language synonym and stop-word lists (`kb_synonyms` gains a `language` column). Hinglish already has many of these (`aaj`, `kal`, `ladkiyan` in `SlotParser`).
- `SlotParser` learns Devanagari digits (५ = 5), Hindi month names, `कक्षा` / `class`, `सेक्शन` / `section`, `आज` / `कल`.
- Names in another script are matched through the existing `Transliterator` (रोहन → Rohan) before `StudentFinder`.
- The opposite-word check of §7.2 gets the same pairs per language (उपस्थित / अनुपस्थित, hazir / gayab, जमा / बकाया).

When the slots cannot be read without Claude, the question goes to Claude instead of guessing.

### 8.6 Replies

- The summary line is shown in the language asked (the stored template for that language, or English if there is none).
- Table column headers, page names and links stay English, as on every screen (Hindi is off in the app since 2026-11-17). **Decided (owner, 2026-11-28).**
- How-to answers through `search_help`: the help article is English. Claude writes the reply in the asked language. A kept text reply (`AiAnswers`) is stored per language.
- Fixed bot phrases (limit reached, not allowed, which class?) get a copy per language in the setting, written once by Claude on Bot training ("Make phrases") and editable there.

### 8.7 Safety is the same in every language

The wall (§5) checks the SQL, not the question, so the language changes nothing: the menu, the checker, the scope CTE, the read-only user and "no data to Claude" all stay. A trick written in another language ("सब कक्षाओं का दिखाओ") still meets the scope CTE.

---

## 9. Follow-up questions

Owner, 2026-11-28: the chat must follow the talk. A person asks once what it is about, then only says what changes:

| # | Person types | Bot understands |
|---|---|---|
| 1 | total number of students? | how many students are there in the school |
| 2 | girls kitni hain? | how many **girls** are there in the school |
| 3 | aur class 5 mein? | how many girls are there in **class 5** |
| 4 | section B? | how many girls are there in class 5 **section B** |
| 5 | who were absent yesterday? | a new question (it names its own subject) |

### 9.1 What the chat remembers

`Conversation` (same session store, 30 minutes, Clear forgets) also keeps, for the last answer that came from a query:
- the saved query id (or, when it is still pending, its checked SQL, datasets and params - only this person's own chat sees it);
- the slots it ran with, and its English question (`english`);
- how many rows came and, when exactly one student came, that student id (for "his attendance?").

Never the rows themselves.

### 9.2 Is it a follow-up?

A question is a follow-up when the last answer came from a query (within 30 minutes) and the question:
- has no subject of its own (no dataset word such as student, attendance, fee, absent, due, class list), **or**
- starts with a joiner: `and`, `what about`, `only`, `of them`, `aur`, `sirf`, `inmein`, `उनमें`, `और`, `सिर्फ`, `कितने`, `कितनी` (per-language list next to the existing `Conversation::JOINERS`).

A question that names its own subject (row 5) is a new question, even inside 30 minutes. When it is unclear, it is treated as new.

### 9.3 How a follow-up is answered

1. **Only a slot changes, and the last query already has that parameter** (rows 3-4 when the query has `:class_id` / `:section_id`): the same query runs again with the new slot and the rest kept. No Claude.
2. **A learnt follow-up** (§9.4) matches: the linked query runs. No Claude.
3. **Otherwise Claude** (rows 2 and the first time of 3): Claude gets the last query's English question, its SQL and its slots - never rows, only the row count - and writes a new query. Its `english` must be the **whole** question ("how many girls are there in the school"), so the new query is saved as a normal pattern too: next time someone types that whole question, it is answered without Claude.

All safety walls (§5) run again for every follow-up, under the person asking now.

### 9.4 Learning follow-ups

When a Claude-written follow-up gets 👍, a link is kept: *from* query + follow-up pattern (with placeholders, per language) → *to* query. Example: from "how many students" + "{gender} kitni hain" → "how many {gender} students". The next person who asks the same two steps gets step 2 without Claude.

```
chatbot_query_followups
  id, school_id, from_saved_query_id FK, to_saved_query_id FK, pattern string(400),
  normalized string(400), language string(12), status (on|off), uses_count, timestamps
  unique (school_id, from_saved_query_id, language, normalized)
```

Bot training → Saved queries shows a query's follow-ups in its drawer, with remove.

### 9.5 Students in a table

"his attendance?", "uski fees?" after a table with exactly one student → that student (as `Conversation::noteStudent` does today). With more students the bot asks which one, showing their names as choices. Every pick is re-checked against the person's scope.

### 9.6 Tests

`ChatbotFollowUpTest`: rows 1-5 above in English, Hinglish and Hindi; slot-only reuse makes no Claude call; Claude follow-up gets the SQL but no rows; whole-question `english` saved as its own pattern; a learnt follow-up answers without Claude for another person in the same role and under their scope; a teacher's follow-up "class 7?" outside their classes gives 0 rows / not allowed; Clear and 30 minutes forget; one-student table → "his attendance".

---

## 10. Tables

```
chatbot_saved_queries
  id, school_id, role_key, pattern, sql, sql_hash, params (json: name → slot),
  datasets (json), english_question, summary_templates (json: language → template),
  status (pending|approved|off),
  uses_count, last_used_at, created_by_log_id, timestamps

chatbot_query_phrasings
  id, school_id, saved_query_id, phrasing, normalized, language, source (claude|asked|admin),
  status (on|off), uses_count, timestamps
  index (school_id, language, normalized)

chatbot_phrases_i18n
  id, school_id, phrase_key, language, text, timestamps   -- fixed bot phrases per language (§8.6)

chatbot_query_rejects
  id, school_id, chat_log_id, reason, created_at        -- no SQL text with names, no data
```

`chatbot_ai_calls` gets a `kind` value `query` and a `language` column, so the usage report can split by both.
`kb_synonyms` gets a `language` column (default `en`).
`chatbot_settings` gets `phrasing_languages` (json list, default `["en", "hi-Latn", "hi"]`).
Live gets an incremental update SQL (`docs/design/chatbot-rag-update.sql`), never a DB replace.

---

## 11. Screens

**Settings → Bot training** gets a **Saved queries** tab:
- list: pattern, role, datasets, uses, status; search; switch on/off;
- open one: the SQL (read-only), its phrasings with remove buttons, "Run as me" to test;
- phrasings grouped by language;
- clashes from §7.2 shown in a red box.

Bot training also gets: the **Languages** choice (which languages get stored phrasings) and the **Bot phrases** list per language with "Make phrases".
Uses the app's own modal for every confirm, a drawer for the detail view, "Cancel" to dismiss.

**Reports → Chatbot usage**: new columns for answers from saved queries vs. Claude, rejects by reason, and questions by language.

**Chat window**: data answers show a table (first 50 rows, "Show all" up to 500) and the summary line. Student lists show the RTE badge beside the name.

---

## 12. Mobile app

The app uses the same chat API, so it gets the same answers. Table replies need a new reply type in the API (`type: table`, `columns`, `rows`, `summary`). Replies carry `language`. Update `docs/api.md` and copy it to `school_mobile_app`.

---

## 13. Cost and limits

- One Claude call per **new** question pattern. Saved queries and phrasings cost nothing.
- The menu prompt is cached per ability set, so repeat calls are cheaper.
- Model and daily limit come from `ChatbotSetting` (Bot training), as today.
- Other languages add a little to the first call (extra phrasings and summary), nothing to replays.
- Expected: Claude use falls quickly as phrasings collect, because most school questions repeat.

---

## 14. Tests (only these files after each step)

- `ChatbotQueryWallTest`: a list of bad queries (writes, other tables, sensitive columns, banned functions, two statements, comments, `CURDATE()`), each refused.
- `ChatbotQueryScopeTest`: teacher sees only own sections, parent only own children, other staff all; `WHERE class = …` outside scope returns 0 rows.
- `ChatbotQueryPrivacyTest`: the request sent to Claude (faked client) has no row data.
- `ChatbotSavedQueryTest`: pattern from slots, replay with another person's scope, permission lost → no replay, SQL hash dedupe.
- `ChatbotPhrasingsTest`: slot mismatch dropped, opposite-word dropped, clash detection, exact and close matching, "Did you mean" learning.
- `ChatbotLanguagesTest`: Hindi, Hinglish and English forms of one question end in one saved query; a Hindi question matches only Hindi phrasings; Devanagari digits and Hindi month names read as slots; a Devanagari name finds the Roman-letter student; Claude off → `english_only` reply; summary shown in the asked language.

All in `sbm_db_test`, Claude faked through the existing PSR-18 test client.

---

## 15. Build order

1. Datasets (`ds_students`, `ds_attendance`, `ds_fee_dues`, `ds_classes`) + wall 1–5 + `query_data` tool for staff only, fixed tools moved to "rows never go to Claude", behind a new setting `answers_with_queries` (off by default).
2. Saved queries + patterns + 👍.
3. Phrasings from Claude + checks + matching + type-ahead.
4. Many languages (§8): language detection, `english` pivot, phrasings and summaries per language, slots and synonyms per language.
5. Bot training tab, usage report columns, table reply in the API, update SQL for live.
6. Follow-up questions (§9).
7. More datasets module by module.
8. Parents (`ParentScope`), after the owner's go-ahead.

---

## 16. Owner decisions (2026-11-28)

1. **Read-only DB user on live:** make a SELECT-only user where the host allows it; where it does not, use the read-only transaction fallback (§5, wall 4).
2. **Fixed tools:** move them to the same rule as `query_data` - rows never go to Claude; Claude gets only a short "ok, N rows" note and the reply is built by our code.
3. **Approving a saved query:** the person who asked approves it with 👍, as today; an admin can switch any saved query or phrasing off on Bot training.
4. **Parents:** staff first. Parents get `query_data` only after it runs well for staff (a later step, its own go-ahead).
5. **First datasets:** `ds_students`, `ds_attendance`, `ds_fee_dues`, `ds_classes`. The rest of §4 comes later, module by module.
6. **Languages with stored phrasings:** English, Hinglish, Hindi.
7. **Table headers:** English in every language.
8. **Claude off or daily limit used up:** a non-English question gets "please ask in English", as today.

No open questions left. Build starts only on the owner's go-ahead.

---

## 17. Additions (owner, 2026-11-28, after the build)

1. **LWTC dues in the chat:** a new dataset `ds_lwtc_dues` (student, class, section, typed due, received, balance, marked on) for anyone with the **LWTC students** page (`students.lwtc`) - principal and admin by default, set on Settings → Permissions like every page. Normal `ds_fee_dues` stays on-roll only. Teachers' class limit stays on `ds_fee_dues`.
2. **Hindi section letters:** अ/ब/स/द read as A/B/C/D when they follow a class (कक्षा 6 ब → 6 B); a lone स elsewhere stays a word.
3. **Loose Hinglish spellings:** kaise / keyse / kese / kesay, kitne / kitane / ketne, aaj / aj, kal / kl, nahi / nhi / nehi … read as one word (Normalizer synonym list, language `hi-Latn`).
4. **Small talk:** "keyse ho", "kaise ho", "hello", "thank you", "कैसे हो" get a short friendly reply in the same language and a line on what the bot can do. No Claude call.
5. **Mobile app chat screen:** not now.
