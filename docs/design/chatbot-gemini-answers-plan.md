# Chatbot — Google Gemini in place of OpenRouter

> **Status:** Plan only, 2026-11-28. Build when the owner says so.
> **Owner, 2026-11-28:** "OpenRouter hata do, iske badle Gemini API add ka option add kardo." Replaces `chatbot-openrouter-answers-plan.md` (dropped).
> **Builds on:** `chatbot-rag-plan.md` (datasets, safety wall, saved queries, languages, follow-ups). Nothing in the safety wall changes.

---

## 1. Goal

1. Bot training → AI learning offers two providers: **Claude** and **Google Gemini**. OpenRouter is gone from the screen.
2. With Gemini chosen, the bot does everything it does with Claude: learning (match a question to a written answer) **and** answers with tools and safe queries (datasets → one SELECT → safety wall → table; saved after 👍; phrasings; languages; follow-ups).
3. Gemini's **free tier** works too, with its lower limits and speed handled (§5).
4. School data (rows) never goes to Gemini — same rule as Claude.

---

## 2. What exists

| Piece | Today |
|---|---|
| `ai_provider` lookup | values Claude (`maps_to claude`) and OpenRouter (`maps_to openrouter`) |
| `ChatbotSetting` | `provider`; `api_key` + `model` (Claude); `openrouter_api_key` + `openrouter_model`; `answersWithAi()` is Claude only |
| `ClassifierDrivers` | `CLAUDE` → `ClaudeDriver`, `OPENROUTER` → `OpenRouterDriver` (AI learning, queued job `LearnChatbotQuestion`) |
| `AiAnswerer`, `PhraseMaker` | Claude only (Anthropic SDK) |
| Bot training screen | provider dropdown, key + model per provider, key check, free-limit line for OpenRouter |

---

## 3. Removing OpenRouter

- The **OpenRouter** value in `ai_provider` is switched **off** (inactive), not deleted, so old `chatbot_ai_calls` rows still show their provider name in the usage report.
- A school that has OpenRouter selected: the update moves it to **no AI** (`ai_enabled` stays as it is but `isReady()` is false until Claude or Gemini is chosen) and Bot training shows a yellow line "OpenRouter is no longer offered. Choose Claude or Google Gemini and add its key."
- Code removed: `OpenRouterDriver`, its branch in `ClassifierDrivers`, the OpenRouter fields, free-limit line and key check on the screen, OpenRouter config in `config/chatbot.php`, its tests (replaced by Gemini tests).
- The columns `openrouter_api_key` / `openrouter_model` stay in the database, unused (live gets update SQL only, no DROP). They are left out of the model's fillable list and never shown.

---

## 4. Adding Gemini

### 4.1 What the school sets

- **Provider:** new `ai_provider` value **Google Gemini** (`maps_to gemini`), added per school by the update (INSERT IGNORE).
- **Gemini API key** — from Google AI Studio → Get API key; stored encrypted, shown masked, "Leave empty to keep the current key", **Check key** button.
- **Model** — typed (hint: "e.g. a Gemini Flash model — see Google's model list"); **Check this model** button (§6).
- **Use AI to learn**, **AI answers**, **AI answers with safe queries** — the same switches as for Claude.
- One line under the key: "On Google's free tier, Google may use the questions to improve its products. On a paid key it does not. School data (names, marks, fees) is never sent."

### 4.2 How it is called

- One small interface for both providers so the loop stays in one place:
  - `AnswerDriver::round(AnswerRound): AnswerTurn` — `ClaudeAnswerDriver` (today's Anthropic SDK code, moved as it is, prompt cache kept) and `GeminiAnswerDriver`.
  - `ClassifierDriver` (AI learning) gets `GeminiDriver`; `ClassifierDrivers::GEMINI`.
  - `PhraseMaker` goes through the same `AnswerDriver`.
- `GeminiAnswerDriver` uses Gemini's **OpenAI-compatible endpoint** (`https://generativelanguage.googleapis.com/v1beta/openai/chat/completions`, Bearer key) with function calling and JSON output, through Laravel's HTTP client. If something needed is missing there when we build it, that call uses Gemini's own `generateContent` API instead — decided while building, invisible to the school.
- `ChatbotSetting::answersWithAi()` becomes true for Claude, and for Gemini when the model passed the check (§6).

### 4.3 Two ways of asking

| Mode | When | How |
|---|---|---|
| **Tools** | the model passes the tools exam | the same multi-round tool loop as Claude |
| **One-shot JSON** | the model is weak at tools but returns good JSON | one call: instructions + class list + datasets menu + question (+ last query for a follow-up) → `{kind: "query" \| "help" \| "none", sql, slots, language, english, summary}`; our code runs it like a `query_data` call; `help` → `search_help`, `none` → rule engine |

### 4.4 Phrasings later

With Gemini, the answer call asks only for `sql, slots, language, english, summary`. The 15–25 phrasings are asked **after 👍** in a small queued call (`LearnQueryPhrasings`, through SelfTick), checked by `PhrasingChecker`, retried on a limit. The saved query works meanwhile. Claude keeps doing it in one call.

---

## 5. Free tier

- **Time (live cuts requests at 30 s):** one 20 s deadline for the whole answer. Past it: the person gets the rule-engine reply plus "I am still learning this question — ask again in a few minutes"; a queued job (`AnswerLater`) asks Gemini with more time, runs the query through the wall **as the person who asked**, and keeps it as a **pending** saved query. The next person of that role who asks gets it; their 👍 (or an admin on Saved queries) approves it.
- **Limits (429):** after a 429, no Gemini call until the reset time (cache per provider, like OpenRouter's today); Bot training shows "Free limit used up until …". Our own `daily_limit` still applies.
- Saved queries, phrasings and follow-ups cost no calls, so the limit is spent only on new questions.
- **Names masked:** student names the `StudentFinder` recognises are replaced by `{student}` before a question goes to Gemini.

---

## 6. Model check (Bot training → AI learning)

**Check this model** (also run when the provider, key or model is saved; it says first that it uses about 7 calls):
1. `GET /v1beta/models/<model>` — the model exists and the key can use it.
2. A 6-question exam against a demo menu (no school data): student count, absent yesterday in a class, girls in a section, fees due this month, one Hinglish, one Hindi. Each SQL is checked by `SqlChecker` only, never run.
3. Result: ≥ 5/6 with tools → **Tools mode**; ≥ 4/6 as JSON → **One-shot mode**; else "too weak for answers — used only for learning".
Stored in `chatbot_settings` (`answer_mode`, `model_checked_at`, `model_check_result`), re-run when the model changes. Claude models skip the exam (Tools mode).

---

## 7. Screens

- **AI learning tab:** Provider = Claude / Google Gemini; Gemini key + model + checks; privacy line; free-limit line; "Claude answers with safe queries" becomes **"AI answers with safe queries"**; model check result and mode.
- **Saved queries tab:** "Learnt in background — approve or switch off" on pending ones from `AnswerLater`.
- **Usage report:** calls by provider and model, timeouts, limits hit, background answers.
- App's own modals, "Cancel", easy English.

---

## 8. Tables / settings

```
chatbot_settings  + gemini_api_key text null (encrypted)
                  + gemini_model string(120) null
                  + answer_mode string(12) null          ('tools' | 'json' | null)
                  + model_checked_at timestamp null
                  + model_check_result json null
chatbot_ai_calls  + timed_out bool default 0
chatbot_saved_queries + learnt_in_background bool default 0
lookups           ai_provider: + "Google Gemini" (maps_to gemini); "OpenRouter" set inactive
```
Live: incremental update SQL (guarded, no DROP), as always.

---

## 9. Tests

- Provider list shows Claude and Google Gemini only (from the lookup); OpenRouter inactive; a school on OpenRouter sees the yellow line and no AI calls.
- Gemini key saved encrypted and masked; key check; model check (exam scoring, mode stored, weak model → learning only).
- Tools mode on a faked Gemini endpoint: tool-call round trip, REFUSED fixed once, `query` key returned, **no rows in any request body**, names masked.
- One-shot mode: one call, loose JSON (code fences, extra text), `help` / `none`, wall still runs.
- Deadline → `AnswerLater` → pending query under the asker's scope → next ask answers → 👍 approves.
- 429 → no calls until reset; phrasings job after 👍, retried.
- AI learning classify through Gemini.
- Claude path unchanged: existing AI tests stay green (`ChatbotAiLearningTest`, `BotTrainingTest` updated where they used OpenRouter).

---

## 10. Build split (when told)

- A: `AnswerDriver` + `ClaudeAnswerDriver` (move only) + `GeminiAnswerDriver` (tools) + `GeminiDriver` (learning) + `answersWithAi()` + name masking + remove OpenRouter code + tests.
- B: one-shot mode + 20 s deadline + `AnswerLater` + phrasings job + tests.
- C: Bot training / usage screens, model check, settings migration, lookup changes, update SQL, help text + tests.
B and C start after A's interface exists.

---

## 11. Questions for the owner

1. **Slow free model:** first person gets "ask again in a few minutes", the answer stays pending until a 👍 or an admin approves it — OK?
2. **Weak model:** if a Gemini model fails the check, use it only for learning — or let the admin force answers anyway?
3. **Gemini key:** free or paid key at the school? Both work; only the privacy line differs.
