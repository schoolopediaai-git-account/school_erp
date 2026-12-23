---
module: M23
title: Complaints — writing them down, giving them to somebody, and solving them
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, receptionist, clerk, teacher]
abilities: [frontdesk.complaints, "frontdesk.complaints:add", "frontdesk.complaints:edit", "frontdesk.complaints:delete", frontdesk.complaints.resolve]
screens:
  - /front-desk/complaints
  - /front-desk/complaints/given-to-me
keywords:
  - complaint
  - grievance
  - parent complaint
  - shikayat
  - resolve complaint
  - close complaint
  - complaint register
audience: receptionist, clerk, principal, teacher
---

# Complaints

Every complaint that comes to the school — in person, on the phone, by letter —
is written down here, given to somebody to look into, and kept with a note of
what was done. Find it under **Front desk → Complaints**.

## 1. The tabs

**Open**, **Being worked on**, **Solved** and **Closed**. The number on each
tab is how many complaints are in it. Open and Being worked on show how many
days the complaint has been waiting — **in red from 7 days**, so the oldest are
dealt with first.

Search finds a name, a mobile number or words of the complaint. You can narrow
the list by **Type**, by **Given to** (or "Nobody yet"), and by dates.

## 2. Write a new complaint

**New complaint** opens a panel on the right.

- **Who complained** — Parent, Student, Staff or Someone else.
  - *Parent*: type two letters of the name or mobile and pick the parent.
  - *Student*: pick the **Class**, then the **Section**, then the student.
  - *Staff*: pick from the list.
  - *Someone else*: type the name.
  The **mobile** fills in by itself from their record; you can change it.
- **Type** (Transport, Fees, Canteen…) and **Came in by** (In person, Phone…)
  come from *Settings → Lists*, where the school can add its own.
- **What is the complaint?** — in their words. **Date** is today unless you
  change it; it cannot be in the future.
- **Give to** — the staff member who should look into it. They get a message
  in their **bell**.
- **Photo or file** — optional: a photo, PDF or Word file up to 10 MB.

**Save complaint** keeps it as **Open**.

## 3. Open a complaint

Press a complaint to open it. You see who complained, what they said, who it
is given to, any file, and the **history** — every note and change, newest
first, with who wrote it and when. **Nothing in the history can be changed or
removed.** A wrong note is put right by writing a new one.

- **Give it to somebody** — pick a staff member and press **Give**. They are
  told in the bell. Only the front desk can do this.
- **Write what happened** — write a note, or choose a new status:
  - **Being worked on** — anyone at the front desk.
  - **Solved** — you must write **what was done to solve it**.
  - **Closed** — shut without a fix; you must write **why**.
  Solved and Closed (and opening one again) are for the heads, or for the
  person the complaint is given to.

If somebody else changed the complaint while you had it open, the page tells
you to look again instead of saving over their change.

## 4. A complaint given to you

If you are a teacher or other staff member and a complaint is given to you,
the bell shows **"… gave you a complaint to look into"**. Press it: the page
opens on that complaint. You see **only the complaints given to you** — never
anybody else's — and you can write notes, mark it as being worked on, solve it
or close it.

## 5. Remove

**Remove** (red, in the Actions menu or at the bottom of the panel) takes the
complaint off the list after asking you. It is not erased — its history and
files are kept. Removing is for the admin and the principal.

## Who can do what

| Ability | What it allows |
|---|---|
| Complaints (View) | See every complaint |
| Add / Edit | Write a complaint; change its details; give it to somebody; write notes |
| Delete | Remove a complaint |
| Resolve or close complaints | Mark Solved or Closed, or open again |
| — (given to you) | See only yours; write notes; solve or close yours |

The page belongs to the **front desk** licence module. When it is switched off,
nobody — not even a person given a complaint — can open it.
