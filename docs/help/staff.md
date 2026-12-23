---
module: M15
title: Staff and roles
roles: [super_admin, admin, principal, clerk]
abilities: [staff.view, staff.create, staff.update, staff.delete, role.manage]
screens:
  - /staff
  - /staff/create
  - /staff/{id}/edit
  - /staff/{id}/login
  - /settings/roles
keywords:
  - staff
  - teacher
  - employee code
  - designation
  - department
  - TET
  - CTET
  - police verification
  - medical fitness
  - role
  - super admin
  - personal file
  - UDISE teacher code
audience: office
---

<!--
  Written with the module, not in a documentation sprint later (ADR-020). The
  teacher assistant will read this file, so every task is phrased the way
  somebody would ask for it out loud.

  Front-matter follows the draft schema; M00-25 may adjust the key names, and
  this file changes with it rather than being rewritten.
-->

# Staff and roles

## What this module is for

Every person the school employs has a record here — teaching and non-teaching.
The record holds what a CBSE or ICSE inspection asks to see in a personal file:
qualification and its certificates, TET or CTET where the post needs it, the
signed appointment letter, police verification, medical fitness, and the UDISE+
teacher code. If it is in the file, it is on the record.

## Add somebody to the roll

1. Open **Staff → Add staff**.
2. Work through the six steps. Each one checks itself before it lets you on, so
   an error appears where the field is, not at the end.
3. Press **Add staff member** on the last step.

The **employee code is issued by the system**, in the form `EMP/2026/0001`, and
you never type it. The form shows you which one is coming next; it is only
decided when you save, so two people adding staff at once cannot both get it.

**What is required and why**

| Field | Why it is required |
|---|---|
| Designation, employment type | The post on the appointment letter, and whether it is permanent, contract or guest |
| Role | What they can open once they sign in — see below |
| Date of joining | Service length is calculated from it, and it appears on the experience certificate |
| Date of birth | Must be 18 or older |
| Mobile, emergency contact | The mobile is required. The emergency contact is optional — somebody the school can reach if this person is taken ill on the premises; a name needs its mobile number |
| Current address | Goes on the police verification form |
| Highest qualification | Asked for at inspection |
| Subjects — teaching staff only | A teaching post with no subjects is an unfinished record. Untick **Teaching staff** and the field goes away |

## The role, and what it is not

A **role** decides what somebody can open once they sign in — Teacher,
Accountant, Principal, Super admin. A **designation** is the post they hold —
PGT, TGT, Librarian. They are different questions, and one person has both.

Roles live in **Settings → Roles**. Students and parents hold roles there too,
because they sign in to the same application.

- **Built-in roles cannot be deleted.** The application branches on them; removing
  Super admin would lock the school out of its own installation. They can be
  renamed.
- **A role you add starts with no special powers.** It behaves like a plain staff
  account until a policy names it.
- **A role somebody still holds cannot be deleted.** Move those people to another
  role first — otherwise they would be left with no role at all, which is a
  silent loss of access rather than an error anybody can read.

The account that first set the school up is its **Super admin**. Somebody has to
be able to hand out the other roles, and on a fresh installation there is nobody
else to do it.

## Give somebody a login, or stop one

On the directory, open the **⋯** menu on their row and choose **Give login** —
or **Login access** once they have one. You need *Manage staff logins* (admin
and principal have it).

- **Give a login**: their email, their role and a password. A password is
  suggested for you; it is shown **once**, right after you save — read it out or
  write it down, because nobody can read it back later, the office included.
- **Reset password**: sets a new one and signs them out of the phone app.
- **Where they can sign in from**: the **School ERP** and the **phone app** are
  separate switches. Turning one off signs them out there at once.
- **Block login**: stops the login everywhere until you unblock it — a
  suspension, a notice period, a lost phone. Nothing is deleted. You cannot
  block your own login or a super admin.
- **Remove login**: for somebody who has left for good. Their staff record,
  attendance and the tasks given to them stay.
- **Pages** tab: tick or untick a page or action for **this one person**, on
  top of what their role gives. *Added for them* and *Taken away* mark each
  change; **Back to role** undoes them all. Needs *Permissions* as well, and
  nobody can change their own.
- **Signed in** tab: every browser and phone using the login now, when each was
  last used, and a **Sign out** for each — or **Sign out everywhere**.

A teacher with no login can still be given tasks on To-do; they wait on their
list and appear the day the login is given.

### New staff get a login by themselves

When you add a staff member - on **Add staff** or by importing an Excel sheet -
they get a login straight away: the **email on their record**, their **role**,
and the first password **Password@123**. The first time they sign in they must
choose their own password. Someone with no email is still added, just without
a login; add the email later and use **Make logins** on **Staff → Staff
logins**. That page also turns many logins on or off at once and resets
passwords - see *Staff logins*.

## The personal file

Open a staff record and go to **Documents**. Upload the photograph first — it
appears next to their name everywhere in the system.

Two documents are asked about with a date: **police verification** and **medical
fitness**. When you pick either of those the form asks when it was issued and
how long it is valid, and the record then shows *Valid until* — or *Expired*, in
red, once the date has passed.

Everything you upload is converted: **any image becomes WebP at least 25 %
smaller**, PDFs are stored as they are. Files sit on a private disk and are only
ever served through the application — there is no link anybody can guess.

## Somebody leaves

Open their record, set **Status** to Resigned, Retired or Terminated, and give
the **date of leaving**. The date cannot be before they joined, and it cannot be
in the future.

Putting somebody back on the roll: set the status to Active and the leaving date
is cleared for you. A record with both an Active status and a leaving date is
how payroll ends up paying a teacher who resigned in March.

**Remove** on the directory takes somebody off the list but keeps their record,
because a payslip, an experience certificate or a signed marksheet may still
need to resolve it years from now.

## Finding people

The directory filters by **department**, **teaching or non-teaching** and
**status**, and searches name, employee code and mobile number. Every filter is
in the address bar, so a link you send a colleague opens the list you were
looking at.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "The subjects field is required" | The post is marked as teaching | Name the subjects, or untick **Teaching staff** |
| "A PAN looks like ABCDE1234F" | Five letters, four digits, one letter | Check the PAN card |
| "An IFSC looks like HDFC0001234" | Four letters, a zero, then six characters | Check the passbook or cheque |
| "Nobody leaves before the day they joined" | The leaving date is earlier than the joining date | Check both dates |
| "Somebody cannot report to themselves" | **Reports to** points at this same person | Pick their actual manager, or Nobody |
| ":name is held by N people" | The role you tried to delete is still in use | Move those people to another role first |
| "That file is larger than 8 MB" | The upload limit | Photograph the document again at a lower resolution, or scan it as a PDF |
