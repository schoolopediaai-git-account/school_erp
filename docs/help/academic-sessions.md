---
module: M01
title: Academic sessions — the school year, the default, and your own view
roles: [super_admin, admin, principal]
abilities: [settings.sessions]
screens:
  - /settings/sessions
keywords:
  - academic session
  - session
  - academic year
  - new session
  - add session
  - next year
  - school default session
  - make default
  - switch session
  - change session
  - previous year
  - last year data
  - locked session
  - lock session
  - delete session
  - naya session
  - naya session kaise banaye
  - session badlo
  - session change kaise kare
  - pichla saal
  - purane saal ka data
  - default session
audience: office, principal
---

# Academic sessions

Students' classes, attendance, exams, results and fees all belong to an
**academic session** — the school year, for example *2026-27*, April to March.

Two things decide which session you see:

- the **school default** — one session, set on **System → Academic sessions**.
  Everyone who has not chosen their own session sees this one;
- **your own choice** — the session button in the header. It changes only what
  *you* see, never what anybody else sees.

A brand-new installation has no session. Until one is added, whoever can add it
is brought to **System → Academic sessions** from every page.

Moving the students into the next year is not done here — that is
**Academics → Promotion** (see promotion.md). Promotion needs the new session
to exist first, so add it here before you start.

## Add a new session

<!-- ability: settings.sessions:add -->

1. Go to **System → Academic sessions**. The **New session** form is beside the
   list (under it on a phone).
2. Type the **Session name**, for example *2027-28*. No two sessions can have
   the same name.
3. Choose **Starts on** and **Ends on** (dd/mm/yyyy). Both CBSE and ICSE run
   April to March, so usually 01/04 to 31/03. The end must be after the start.
4. Optionally write a **Note**.
5. Tick **Make this the school default** only if everybody should start
   working in this session now. For next year's session, added in advance,
   leave it unticked.
6. Press **Add session**.

## Make a session the school default

<!-- ability: settings.sessions:edit -->

Do this when the new year begins.

1. Go to **System → Academic sessions**.
2. On the session's row, open **Actions → Make default**.
3. Read the box and press **Make default**.

The **School default** label moves to that session. Everybody who has not
chosen their own session now sees it. Anybody who already switched to a session
of their own keeps their choice.

## Change a session's dates or name

<!-- ability: settings.sessions:edit -->

1. Go to **System → Academic sessions**.
2. On the session's row, open **Actions → Edit**. The form beside the list
   becomes **Edit session**.
3. Change the name, dates or note. The **Locked** tick closes the session for
   edits; a year is normally closed from **Academics → Promotion** instead
   (see promotion.md), so leave it as it is unless you mean to.
4. Press **Save session** (or **Cancel** to leave it as it was).

## Switch the session you are working in

Anybody with a login can do this; it needs no permission.

1. Press the **session button** in the header, at the top right — it shows the
   session's name, for example *2026-27*.
2. The list shows every session; **Default** marks the school default and
   **Locked** marks a closed one. Choose the session you want.
3. The page reloads in that session and a message confirms it (*You are now
   working in 2025-26. No other user is affected.*).

While you are in a session of your own choosing, the button has a copper
border and a small square. To go back, open the button and press **Follow the
school default**.

On **System → Academic sessions**, the line *You are working in this session*
marks the one you are in.

## Remove a session

<!-- ability: settings.sessions:delete -->

1. Go to **System → Academic sessions**.
2. On the session's row, open **Actions → Delete**.
3. Read the box and press **Remove session**.

Only a session that is not the school default and has **no enrolments** can be
removed — in practice, one added by mistake.

## Things that go wrong

- **"This is the school default session. Make another session the default
  first."** — the default cannot be removed. Make another session the default,
  then remove this one.
- **"This session has enrolments in it…"** — a year with students in it is
  never removed; last year's reports depend on it. Leave it.
- **"The session must end after it starts."** — the dates are the wrong way
  round. Correct **Ends on**.
- **"The session name has already been taken."** — another session has that
  name. Use a different one.
- **I changed the default but someone still sees the old year** — they chose a
  session themselves. They press the session button in the header and **Follow
  the school default**.
- **I see last year's data everywhere** — you switched to that session from the
  header. Switch back, or press **Follow the school default**.
- **Nothing can be changed in a session** — it is **Locked** (closed after the
  year ended). Its records can be read and printed but not changed. Closing and
  reopening a year is done on **Academics → Promotion** (see promotion.md).
- **Every page brings me back to Academic sessions** — the school has no
  session yet. Add the current year's session and tick **Make this the school
  default**.
