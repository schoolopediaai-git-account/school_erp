---
module: M23
title: Notice board — telling the staff, and the school diary
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department]
abilities: [notices.manage, notices.view]
screens:
  - /communication/notices
  - /notifications?show=notices
keywords:
  - notice
  - notice board
  - circular
  - announcement
  - event
  - upcoming event
  - school diary
  - staff notice
audience: office, principal, teacher
---

# Notice board

One board for everything the school tells its own staff, under
**Communication → Notice board**. What you put up here appears on every
relevant person's **dashboard** and rings their **bell** the moment it goes up.

**Notices and events are the same thing here**, on purpose. Give a notice the
date it happens on and it becomes an event: it shows under *Coming up* on the
dashboard, sorted by when it happens rather than when you wrote it.

## 1. Write it

**Write a notice** (top right).

- **Title** is the line everybody reads on their dashboard. Say the thing
  itself — *"School closes at 12:30 on Saturday"*, not *"Important notice"*.
- **The notice** is the detail behind it, and is optional.
- **Kind** — *a notice*, or *an event* which then asks for the date, the time
  and the place.
- **Who it is for** — see below.
- **Show from** lets you write today and show on Monday. **Take down on**
  clears it by itself; leave it blank and it stays until somebody removes it.
- **Pin it to the top** for the one thing everybody must see. Pin everything
  and nothing stands out.

**Save and publish** saves it, publishes it and tells everybody it is for. **Save as a draft**
keeps it to yourself — a draft is on nobody's dashboard.

## 2. Who it is for

| Choice | Who sees it |
|---|---|
| **Everybody with a login** | All staff, and office logins that belong to no one person |
| **Teaching staff** | Anybody whose staff record says they teach |
| **Office staff** | Non-teaching staff |
| **Heads only** | Super admin, admin, principal, vice principal, coordinator, head of department |

Teaching and office come from the **staff record**, not the login role — a
teacher who is also the exam coordinator still teaches, and it is the staff
row that says so.

## Reading notices — everybody

**Communication → Notifications**, on its **Notices** tab, is where every member
of staff reads the board. It is where the bell and the dashboard send them:
tapping a notice there opens it on that tab, already expanded. Everything on the
board for *them* is listed, pinned first, with *Coming up* beside it. The old
address, `/notices`, still works and lands on the same tab.

Only the admin and the principal see **Notice board** in the sidebar — the
writing page. Everybody else sees **Notifications** and nothing more. Who may
read notices is the action **Read notices**, and who may write is **Notice
board**; both can be changed on **System → Permissions**.

## 3. What happens next

- It appears on the **Notice board panel** of every relevant dashboard, pinned
  ones first.
- An event appears under **Coming up**, with its date, time and place.
- The **bell** in the top bar rings for everybody it is for — never for you,
  who just wrote it.
- On the day after **Take down on**, it comes off by itself.

## 4. Changing and taking down

- **Change** edits it. A published notice stays published.
- **Pin to the top** / **Unpin** at any time.
- **Take it down** removes it from every dashboard but keeps it in the list —
  what the school announced is part of its record.
- **Remove** deletes a draft outright. A notice that has been on the board
  cannot be deleted; take it down instead.

## On a phone

Staff read the board on their dashboard. The app also reads it over
`/api/v1/notices` and `/api/v1/notices/upcoming` — **read only**: writing a
notice is a considered act done at a desk, and a phone that could publish to
the whole staff is a phone that will.

## Worth knowing

- Notices are **staff-facing**. Telling parents and students is the messaging
  half of this module and is not built yet.
- **Show from** and **It happens on** are different dates and neither stands
  in for the other: a notice about a meeting on the 20th usually goes up on
  the 5th.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "A notice needs a title" | The title is blank | Write the line staff will read |
| "An event needs the date it happens on" | Kind is *event* with no date | Give it the date, or make it a plain notice |
| "A notice cannot come down before it goes up" | Take-down date is before the show-from date | Fix either date |
| "This notice is on the board…" | You tried to delete a published notice | **Take it down** — it stays in the list |
| Staff say they did not see it | Wrong audience, or it has not started showing | Check *Who it is for* and *Show from* |
