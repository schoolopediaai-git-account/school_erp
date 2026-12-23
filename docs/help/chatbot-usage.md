---
module: M22
title: Chatbot usage — who asks the chatbot how much
roles: [super_admin, admin, principal]
abilities: [reports.chatbot]
screens:
  - /reports/chatbot-usage
keywords:
  - chatbot usage
  - chatbot report
  - bot usage report
  - assistant usage
  - who uses the chatbot
  - who asks the chatbot
  - chatbot questions by person
  - ai calls
  - ai tokens
  - thumbs up
  - thumbs down
  - chatbot kaun use karta hai
  - chatbot sabse zyada kaun use karta hai
  - bot kitna use hua
  - bot se kisne poocha
  - chatbot ka report
audience: principal, admin
---

# Chatbot usage

**Reports → Chatbot usage** shows who on the staff asks the school chatbot
questions, how many, and how often the chatbot could answer them. It is
read-only. It is given to the admin and the principal; another role gets it
only when it is ticked on **System → Permissions** (*Chatbot usage*).

Only the questions are kept, never the chatbot's answers, so the report never
shows an answer. A question can name a student — that is why the page starts
with the admin and the principal only.

## See the report

1. Go to **Reports → Chatbot usage**.
2. **From** and **To** — the days to count. It opens on the first of this month
   up to today. Days are India days: a question asked at 11:30 pm on the 5th
   counts on the 5th.
3. **Role** — show only the people of one role, such as *Teacher*. *All roles*
   shows everybody.
4. **Search** — type part of a person's name to find them.
5. The four figures at the top count everybody the filters let in, not just
   the page on screen:
   - **Questions asked** — every question typed to the chatbot in the range.
   - **People who used it** — how many different people asked at least one.
   - **Answered for sure** — the share of questions the chatbot answered
     straight away, without asking anything back.
   - **AI calls** — how many times the chatbot asked the AI for help, with the
     tokens sent and received under it.
6. The table has one line for each person who asked at least one question:
   - **Person** — their name, with their role under it.
   - **Questions** — how many questions they asked.
   - **Answered** — answered straight away.
   - **Did you mean** — the chatbot offered choices, or asked back which student
     or class was meant.
   - **Not answered** — the chatbot did not know. These are the questions
     **System → Bot training** can teach it.
   - **Not in role** — they asked for something their role cannot open, so the
     chatbot refused.
   - **Up / down** — how many answers they marked helpful and not helpful.
   - **AI calls** — how many of their questions went to the AI.
   - **Last used** — the date and time (India time) of their latest question.
7. Click a column heading to sort by it; click it again to turn the order
   round. It opens with the most questions first.
8. Click a person to open their side panel: their counts, their questions day
   by day, and their last 20 questions with what the chatbot did with each.
   Press **Esc** or the **X** to close it.
9. **Click any number** — a count on a person's line, on the **Total** line
   under the table, in their side panel, or the *Questions asked*, *Answered for
   sure* and *AI calls* tiles — to see what is behind it: the questions (who
   asked, what they typed, what the chatbot did, the answer it matched, the time
   and any thumbs up or down), 25 a page, newest first. A person's number shows
   only their questions; a Total shows everybody's. The From, To, Role and
   Search filters still apply. *AI calls* lists each call to the AI: the
   provider, the question's shape with names taken out, the answer it chose,
   whether it worked and the tokens. Opened from a person's side panel, the list
   has **Back to** their name at the top. A 0 has nothing behind it and is not
   a link.
10. **Export to Excel** downloads every person for the same filters, not just
   the page on screen, with the AI tokens in and out as extra columns.

## Remove questions

<!-- ability: reports.chatbot:delete -->

1. Go to **Reports → Chatbot usage** and click a number — for example a
   person's **Not answered** count — to open the list of questions behind it.
2. To remove one question, press the red **Remove** at the end of its line,
   then **Remove** again to confirm.
3. To remove every question in the list, press the red **Remove all N in this
   list** above it. The confirmation names exactly what goes — the kind of
   question, whose, and the dates — and only those go: the From, To, Role and
   Search filters apply, as on the list.
4. The list and every count on the page update at once, and the side panel
   stays on the same list.

A removed question is kept in the records, but it no longer counts anywhere on
this report and no longer appears in **System → Bot training**'s unanswered
queue. AI calls cannot be removed. Each removal is written to the **Activity
log** with how many questions went — never their text. Removing needs the
*Delete* tick of *Chatbot usage* on **System → Permissions**; the admin and the
principal have it.

## Things that go wrong

- **The page is not in the menu.** Your role does not have *Chatbot usage*.
  Ask the admin to tick it on **System → Permissions**.
- **Somebody is missing.** They asked nothing in these dates, or the Role or
  Search filter hides them. Press **Clear filters**.
- **The figures look low.** A login that has been removed no longer has a name,
  so its questions are not counted here.
- **No AI calls at all.** The AI is switched off, or every question was
  answered without it. The AI settings are on **System → Bot training**.
- **Today's questions are not there yet.** The page counts up to the end of
  the **To** day; move **To** to today.
