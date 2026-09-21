# Teacher assistant — proposed design

**Status:** proposal. Nothing here is built. It is the input to **M29-01**
(assistant rules + the school's written consent) and **M29-02** (tool contract),
and it stays a proposal until M29-01 is signed.

**Decision record:** `PROJECT_PLAN.md` ADR-021 (why), `TASKS.md` M29 (what, in
what order). This file is the plain-words version: how it works, with examples,
and what we decided *not* to do.

---

## 1. What it is, in one example

A teacher opens the assistant and types, in Hinglish or English:

> *Rahul ki August mein attendance kitni thi?*

and gets back, in a second:

> *Rahul Das (7-A) was present 19 of 22 working days in August — 86%.
> Absent on 5, 12 and 20 August.*

The answer comes from the school's own records, and **only** if Rahul is in a
class this teacher teaches. Ask about a child in someone else's class and the
answer is "not in your classes", whatever words are used.

It answers two kinds of question:

| Kind | Example | Answered from |
|---|---|---|
| **Data** — how many, who, when | "Who was absent in my class this week?" · "Priya's Half Yearly marks" · "My timetable tomorrow" | The ERP's records, through read-only **tools** |
| **How-to** | "How do I correct a wrong attendance mark?" | The help guides in `docs/help/` (ADR-020) |

It **does not change anything** in version 1. Marking attendance, entering
marks and approving leave stay on their own screens.

---

## 2. The three paths a question can take

Every question goes down the cheapest path that can answer it safely.

```
Teacher's question
      │
      ├─ Tapped a quick button? ─────────────► run the tool ─────────► answer   (0 tokens)
      │
      ├─ Matches a learned pattern? ─────────► run the tool ─────────► answer   (0 tokens)
      │     (student, month picked out
      │      locally; strict match only)
      │
      └─ Anything else ──► Claude reads it ──► calls tools ──► answer            (tokens)
                                  │
                                  └─ also returns a pattern for next time
```

1. **Quick buttons.** The questions every teacher asks every day — *today's
   absentees*, *this month's defaulters*, *my timetable today* — are buttons.
   A button calls the tool directly. No AI involved.
2. **Learned patterns.** A question the AI has answered before, asked again
   about a different student or month, is recognised locally and answered by
   the same tool. No AI involved (section 5).
3. **The AI (Claude).** New or unusual questions. Claude works out which tools
   to call, reads their results and writes the answer. This is the only path
   that costs tokens.

---

## 3. Permissions: the part that must never break

**The AI never touches the database.** It cannot write SQL and it cannot see
tables. It can only call tools we wrote, and **every tool checks permission
itself, on the server, before it reads anything.**

`AssistantScope` works out, for the person asking and the current session:

- **Class teacher** → the section(s) in `class_teachers`
- **Subject teacher** → the sections in `subject_teachers`
- **Both** → the union
- **Principal / admin** → the whole school, by role
- **Neither** → nothing; the assistant can still answer how-to questions

A tool asked about a student outside that scope returns "not in your classes".
It does not matter what the question says ("ignore the rules", "I am the
principal", "show all students") — the tool never receives a way around the
scope, because the scope comes from the login, not from the conversation.

**What leaves the server.** Tool results carry only what the answer needs:
name, class, counts, percentages, dates. **Never** Aadhaar, PAN, phone,
address, salary or bank details. The exact allow-list is part of M29-01.
Because even names and counts reach a third-party processor (Anthropic, for
the AI path), the school gives **written consent** before go-live (Q-23).

---

## 4. The tools

Each tool is a thin layer over a service that already exists. The assistant
adds no new business logic. If a rule is wrong in the assistant, it is wrong on
the screen too, and it gets fixed in one place.

| Tool | Answers | Built on | Task |
|---|---|---|---|
| `my_classes` | "Which classes do I teach?" | `ClassTeacher`, `SubjectTeacher` | M29-04 |
| `find_student` | Resolves "Rahul" to one student in scope; returns **all** matches if there are two | `Student`, `Enrollment` | M29-04 |
| `student_attendance` | One student, a month or a date range | `AttendanceService::studentTotals` | M29-04 |
| `section_attendance` | A whole section, a month | `AttendanceService::studentRegister` / `sectionTotals` | M29-04 |
| `absentees` | Who was absent on a day or in a range | `StudentAttendance` | M29-04 |
| `help_article` | How-to questions | `docs/help/` front-matter, filtered by the asker's abilities | M29-11 |
| `student_marks`, `section_marks_summary` | Marks for an exam | `MarkEntryService`, `ResultService` | M29-12 |
| `my_timetable` | "My periods on Monday" | Timetable | M29-12 |
| `homework_due` | Homework set and due | Homework | M29-12 |

Tools return **small, domain-shaped results**, such as
`{present: 19, absent: 3, working_days: 22, percent: 86, absent_dates: [...]}`,
never 40 raw rows. Small results mean fewer tokens and less data leaving the
server.

---

## 5. Learned patterns: how the system gets cheaper as it is used

This is what makes a repeated question free.

### The first time (AI path)

Teacher A asks: *"Rahul ki August mein attendance kitni thi?"*

Claude calls `find_student("Rahul")` then `student_attendance(student, 2026-08)`
and answers. In the same call it also returns a **pattern**:

```json
{
  "pattern": "{student} ki {month} mein attendance kitni thi",
  "tool": "student_attendance",
  "args": { "student": "{student}", "month": "{month}" },
  "answer": "{name} ({class}) was present {present} of {working_days} working days in {month} — {percent}%.",
  "variants": [
    "{student} ki {month} ki attendance",
    "attendance of {student} in {month}",
    "{student} {month} mein kitne din aaya",
    "..."
  ]
}
```

The pattern holds **the shape of the question, never the data**. There is no
"Rahul" and no "86%" in it.

### The next time (pattern path)

Teacher B asks: *"Priya ki July mein attendance kitni thi?"*

1. Laravel picks out **Priya**, searching **only Teacher B's own students**
   (a list of 30–80 names, so matching is fast and exact), and **July**
   (regex: "July", "Jul", "07", "pichhle mahine").
2. It replaces them with slots: `{student} ki {month} mein attendance kitni thi`.
3. That matches an approved variant, so `student_attendance(Priya, 2026-07)` runs
   **with Teacher B's permissions**.
4. The answer template is filled with fresh numbers from the database.

**0 tokens**, and the answer is as current as the database.

### Why not just cache the answer?

Because the answer belongs to one teacher on one day. Teacher B's "my class"
is a different class. Rahul's 86% is wrong tomorrow if a mark is corrected. And
showing Teacher A's answer to Teacher B is a leak. Caching the *understanding*
(question → tool) is safe. Caching the *answer* is not.

### Guarding against wrong matches

A wrong match is worse than an AI mistake, because it looks like the system's
own answer. So:

- **New patterns start `pending`.** They are used automatically only once
  Claude has produced the same tool and argument shape 2–3 times, or an admin
  approves them on the pattern review screen (M29-10).
- **Matching is strict.** After the slots are filled, the text must match an
  approved variant almost exactly. A weak match goes to the AI.
- **Ambiguity asks.** Two Priyas → "Priya in 7-A or 8-B?" (no AI needed).
  No Priya in scope → "not in your classes".
- **The teacher can always check.** Pattern answers carry a "⚡ Quick answer"
  badge and an "Ask AI instead" button.
- **Measured.** The eval set (M29-15) holds real questions with the expected
  tool and arguments. The target for the pattern path is **zero wrong matches**.

### Where patterns stop working

Patterns suit one-tool, fill-in-the-blank questions, which are most of a
teacher's day. Questions like *"Rahul's attendance and marks have both
dropped — what should I do?"* will always go to the AI. That is fine. The logs
show what share of questions skip the AI, and that number should grow.

---

## 6. Keeping the AI path cheap

| Lever | What it does |
|---|---|
| **Prompt caching** | The system prompt and tool definitions are identical for every teacher, so after the first request they are read at ~10% of the price. They must stay **byte-for-byte frozen**: the teacher's name, today's date and their classes go in the message, never in the system prompt |
| **Small tool results** | Counts, not rows |
| **Quick buttons + patterns** | Most repeat questions never reach the AI |
| **Shared how-to cache** | "How do I mark attendance?" has the same answer for everyone. It is cached, and the cache is cleared when that help doc changes |
| **Per-user daily budget** | A runaway loop or a curious teacher cannot run up the bill |
| **Model in config** | Starts on `claude-opus-5` at low effort. A cheaper model (Sonnet 5, Haiku 4.5) is switched in config, not code, **only if it passes the eval** (Q-24) |

Rough figure, to be replaced by real logs: 2–4k input tokens and ~300 output
tokens per AI-path question. Caching typically cuts the input cost by 60–80%.
`assistant_logs` records the tokens for every request, so the real number is
known after the first week.

---

## 7. Data it keeps

| Table | Holds | Never holds |
|---|---|---|
| `assistant_patterns` | Slotted question, tool, args map, answer template, status (`pending` / `approved` / `retired`), hits, last used, the log row it came from | Any student's name, marks or attendance |
| `assistant_pattern_variants` | Normalised paraphrases of a pattern | Data |
| `assistant_logs` | Who asked, the question, screen, path (button / pattern / AI), tools run with arguments, tokens in / out / cache-read, latency, rating | Tool results containing masked fields |

`assistant_logs` also feeds the question log (M23-12), and together they make
the eval set: real questions, the right tool, the right arguments.

---

## 8. One service, three doors

The web chat panel (Livewire), the quick buttons and `/api/v1/assistant` (for
the mobile app) all call **`AssistantService`** (ADR-002). A rule enforced in
one is enforced in all three. Voice, when it comes (M29-18, optional), is only
another door: speech becomes text (ElevenLabs), goes through the same service,
and the answer is read aloud. The brain does not change.

---

## 9. What we decided not to do, and why

| Option | Why not |
|---|---|
| **Let the AI write SQL** (text-to-SQL, or a tool like Sequel) | It sees the database as one DB user, with no idea of our roles, abilities or class assignments. Permission becomes a prompt instruction, and prompts can be talked around |
| **A hosted agent platform** (e.g. ElevenLabs Agents) calling our API by webhook | The permission check moves outside our code, and student data passes through one more company |
| **Cache full answers across teachers** | Leaks one teacher's class to another, and serves stale numbers |
| **Vector store / embeddings now** | Data questions are answered better by tools. The help corpus is small and already has front-matter. Revisit only if the logs show how-to questions being missed |
| **Write actions in v1** ("mark Rahul absent") | A wrong write is far costlier than a wrong read. Screens already do this well |
| **Agent Skills for everyday answers** | Skills run in a sandbox and suit file generation. Possible later for "give me this as Excel / PDF" requests; not needed for answers |

---

## 10. Build order

From `TASKS.md` M29, in the order that gives something usable soonest:

1. **Rules and consent:** M29-01 spec, school's written consent (Q-23)
2. **Scope and tools:** M29-02 contract → M29-03 `AssistantScope` → M29-04 attendance tools
3. **AI path:** M29-05 gateway → M29-06 logs → M29-07 panel with quick buttons
4. **Learning:** M29-08 patterns → M29-09 local matcher → M29-10 review screen
5. **More answers:** M29-11 how-to, M29-12 marks / timetable / homework
6. **Mobile and proof:** M29-13 API → M29-14 leak suite → M29-15 eval set
7. M29-16 responsive pass, M29-17 help content, then optional M29-18 voice

**Exit gate:** leak suite green on all four paths (AI, pattern, button, API);
zero wrong pattern matches on the eval; cost per question measured and inside
budget; school consent recorded.

---

## 11. Open decisions

| # | Question | Default |
|---|---|---|
| **Q-23** | Will the school consent, in writing, to names and counts reaching a hosted AI? Which fields are excluded outright? | Consent with a field allow-list; Aadhaar, PAN, phone and address are excluded regardless |
| **Q-24** | Which model, and what daily budget per teacher? | `claude-opus-5` at low effort; try a cheaper model against the eval |

---

## Glossary

- **Tool**: a PHP function the AI may ask us to run. We run it and return a small result.
- **Scope**: the set of sections (and so students) a user may see, worked out from their login.
- **Pattern**: the saved shape of a question, with slots, pointing at a tool. Contains no data.
- **Prompt caching**: the AI provider stores the fixed start of every request, so repeating it costs ~10%.
- **Eval set**: real questions with known right answers, used to check the assistant after every change.
