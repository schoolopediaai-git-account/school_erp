---
module: M22
title: Activity log — who changed what, when, and on which screen
roles: [super_admin, admin, principal]
abilities: [settings.activity]
screens:
  - /settings/activity
keywords:
  - activity log
  - audit log
  - audit trail
  - history
  - who changed
  - who deleted
  - who removed
  - who collected
  - changed by
  - old value
  - new value
  - receipt cancelled
  - kisne badla
  - kisne change kiya
  - kisne delete kiya
  - kisne hataya
  - kab badla
  - purana record
  - log dekhna
audience: principal, admin
---

# Activity log

**System → Activity log** lists every change the application has recorded: who
made it, when, what happened, and on which screen. It is read-only — nothing on
it can be edited or removed, by anybody. The badge at the top right counts the
actions recorded today.

## What is recorded

Every add, change and remove of:

- **Students** and their **enrolments** (class, section, roll number for the
  year), **staff**, and **logins** (users). A password change shows only that the
  password changed, as *•••*, never the password itself.
- **Fee setup** — fee heads, fee groups, plans and instalments, price lists,
  which students a fee is assigned to, and concessions.
- **Masters and settings** — school details, academic sessions, classes,
  sections, subjects, roles, the master lists (and districts), and the wording
  changed on **System → Content**.
- **Accounts setup** — ledgers and ledger groups, accounts settings, where each
  payment mode lands, and month locks.

And these actions, each with its own line:

- **Fees** — fees billed and re-billed, fees collected, waivers, late fines
  waived, balances written off, concessions granted, approved and revoked, and
  receipts cancelled.
- **Transfer certificates** — prepared, discarded, issued, printed, reprinted,
  cancelled.
- **Character certificates** — issued (one or a whole class), printed,
  reprinted, cancelled, and the certificate template changed.

Not here: marks (see **Marks register → Log**) and attendance marking.

## Find who changed something

1. Go to **System → Activity log**.
2. In **Search**, type the student's or staff member's name, an admission
   number, the name of the person who made the change, or a screen's name such
   as *Fee setup*. The search looks in the sentence, the record's name, the
   person's name and the screen.
3. Narrow it if you need to:
   - **Who** — one person; *Anyone* for everybody.
   - **What** — *Everything*, *Money moved*, *Fees*, *Students*, *Staff*,
     *Settings & masters* or *Sign-ins*.
   - **From** and **To** — the dates, typed as dd/mm/yyyy.
4. Read the list, newest first. Each row has **When** (date and time), **Who**
   (name and role — *System* when nobody was signed in), **What happened** (a
   sentence such as *Changed student "Riya Sharma (A-1024)" — dob*; field
   names are shown as the database calls them) and **Screen** (the screen it
   was done on, such as *Fees · Fee setup*; *console* for a command run on the
   server).
5. Where the **Detail** column shows a button such as **3 fields**, press it to
   see **What moved**: each field with the old value struck through and the new
   value beside it, and the full address of the screen. Press it again to close.
6. **Clear filters** puts every filter back.

The filters stay in the page's address, so you can copy the link and send it
to somebody — they see the same list (if they have the Activity log too).

## Things that go wrong

- **"Nothing matches"** — try a wider date range, a shorter search word, or
  **Clear filters**.
- **Money moved shows almost nothing** — at present it only catches cancelled
  receipts. Choose **Fees** to see collections, waivers, write-offs and
  concessions.
- **Fees does not show a change to a fee head or price list** — **Fees** shows
  fee *actions* (billing, collecting, relief). Changes to the fee setup itself
  are under **Everything**: search for the fee head's or plan's name.
- **Sign-ins shows nothing** — sign-ins are not written to the log yet.
- **A row says *System*** — the change was made by the application itself (a
  scheduled job or a command), not by a signed-in person.
- **A change you expected is missing** — it may not be one of the things listed
  under *What is recorded* (marks and attendance are not). Or the log could not
  be written at that moment: the work itself is never stopped because of the
  log, so a rare gap is possible.
- **You cannot open the page** — it needs the *Activity log* permission (admin
  and principal by default), given on **System → Permissions**.
