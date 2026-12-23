---
module: M22
title: Bot training — saved queries and languages
roles: [super_admin, admin]
abilities: [chatbot.train]
screens:
  - /settings/bot-training
keywords:
  - saved queries
  - saved query
  - bot saved query
  - run as me
  - phrasings
  - clash
  - bot languages
  - hindi questions
  - hinglish questions
  - bot phrases
  - make phrases
  - safe queries
  - claude answers with safe queries
  - bot ki language
  - bot hindi mein
  - saved query band karo
  - follow-ups
  - follow-up questions
audience: admin
---

# Bot training — saved queries and languages

When Claude answers a question with figures from the records ("who was absent
in 5 A yesterday?"), it writes one small read-only query. The bot checks it,
limits it to the person's own school, session and classes, and shows the
result as a table. Claude never sees the rows.

Once the person who asked marks that answer 👍, the bot **keeps the query**.
The next time someone asks the same thing — in the same words or in one of
the other ways Claude wrote down — the bot runs the query again by itself,
without Claude, for that person's own classes.

**Settings → Bot training** has two tabs for this: **Saved queries** and
**Languages**.

## Switch it on

<!-- ability: chatbot.train:edit -->

Only the super admin can do this, on the **AI learning** tab.

1. Open **Settings → Bot training → AI learning**.
2. Tick **Claude answers with safe queries**. It is off until you tick it.
3. Press **Save**.

It works for staff only. Parents keep getting the fixed answers about their
own children.

## See the saved queries

1. Open **Settings → Bot training → Saved queries**.
2. Each row shows the **question pattern** (for example *who absent in
   {class} {section} {date}*), the **role** it was saved for, what it
   **reads** (students, attendance, fee dues, classes), how many **times** it
   was used, and its **status**:
   - **On** — the bot answers it without Claude.
   - **Waiting for 👍** — Claude wrote it, but nobody has marked it helpful yet.
   - **Off** — switched off; the bot asks Claude again.
3. Use **Status** and **Search** to find one. Search looks in the pattern, the
   first question and every phrasing.
4. A red **Clash** label means one of its phrasings also belongs to another
   saved query.

## Open one

Press the pattern or **Open**. The panel shows:

- **First asked as** — the question in plain English.
- **Summary line** — the line shown above the table.
- **The query (read only)** — what the bot runs. It cannot be changed here,
  and it can only read, never change anything.
- **Other ways of asking it** — the phrasings, by language (English, Hinglish,
  Hindi).
- A red box when a phrasing **clashes** with another saved query. The bot
  cannot tell which one is meant, so remove the phrasing from the query it
  does not fit. The other query's name in the box opens it.
- **Follow-ups** — short questions people ask right after this one, such as
  *girls kitni hain?* after *total number of students?*. Each shows its
  language, the saved query it leads to (after →; press it to open that
  one), how many times it was used, and whether it is on. Once a follow-up
  answer gets 👍, the bot answers the same follow-up without Claude.

## Run as me

Press **Run as me** in the panel to see what the chat would show **you**. If
the query needs a class, section, date or month, fill those boxes first. It
runs with your own classes — a teacher sees only their own sections.

## Switch a saved query on or off, or remove a phrasing

<!-- ability: chatbot.train:edit -->

- **Switch off** stops the bot from answering with that query; the question
  goes to Claude again. **Switch on** puts it back (it also approves a query
  still waiting for 👍).
- **Remove** beside a phrasing asks first, then takes that phrasing off the
  query. Questions asked that way go to Claude again.
- **Remove** beside a follow-up asks first, then switches it off. The next
  time, Claude answers that follow-up again.

## Languages

<!-- ability: chatbot.train:edit -->

Claude reads a question in any language and answers in the same language.
For the languages ticked here, it also writes other ways of asking, so the
next question in that language is answered without Claude.

1. Open **Settings → Bot training → Languages**.
2. Tick **Hinglish** and **Hindi** as needed. **English** is always on.
3. Press **Save**.

Table headings stay in English in every language.

## Bot phrases

<!-- ability: chatbot.train:edit -->

These are the bot's fixed sentences — when it cannot answer, may not answer,
or needs one more detail (which class?). A Hindi question gets them in Hindi.

1. On the **Languages** tab, choose the language above the list.
2. Press **Make phrases**. A box says what it does; press **Make phrases**
   again. Claude writes all of them at once (one question from today's AI
   limit). It replaces any phrase you corrected before.
3. Read them. Press **Edit** beside one to correct it, then **Save**.
   Leave it empty and save to have the bot say that one in English.

## If something goes wrong

- **No saved queries yet** — switch on *Claude answers with safe queries* on
  AI learning (super admin), and make sure an API key and a daily limit are
  set. A query is saved only after its answer gets 👍.
- **Run as me says it did not run** — the reason is shown. You may not have
  the page the query reads (for example Fee dues), or a box was left empty.
- **Make phrases fails** — check the key and the daily limit on AI learning,
  then try again in a minute.
