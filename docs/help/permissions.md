---
module: M01
title: Permissions — which pages each role may open
roles: [super_admin, admin, principal]
abilities: [settings.permissions]
screens:
  - /settings/permissions
keywords:
  - permission
  - access
  - role permission
  - page access
  - who can see
  - 403
  - not allowed
  - hide menu
audience: office, principal
---

# Permissions

**System → Permissions** decides which pages the people in each role can open.
Only the **admin**, the **principal** and the **super admin** can reach it.

## 1. Pick a role

Choose the role at the top — *Teacher*, *Office clerk*, *Accountant*. The list
says how many people sign in with each, so you know who a change reaches.

Beside it:

- **12/34 pages and actions** — how much this role can use.
- **Shipped defaults** — nobody has changed this role; it has what the
  application starts every school with.
- **Changed by the school** — somebody has. **Reset to defaults** undoes every
  change for this role.

## 2. Tick the pages

The pages are listed **under the same headings as the sidebar**, in the same
order, so *Leave* is found here where it is found there.

- **Tick** a page and people with that role can open it.
- **Untick** it and they can't — **on their very next click**. The page itself
  refuses them, its sidebar entry disappears, and so does every button on it.
- **All** / **None** beside a heading does the whole group at once.

Every change saves itself and says so.

### View, Add, Edit, Delete

The box beside a page's name is **View** — opening the page and reading it.
Under a page that lets you change things are its own boxes, only the ones that
page has:

- **Add** — adding something new: a student, a room, an exam.
- **Edit** — changing what is there: saving a record, marking attendance,
  entering marks, publishing.
- **Delete** — removing something.

A page that only shows things (reports, the timetable) has View alone. Add,
Edit and Delete need View first; unticking View takes them away too. Somebody
with View only can open the page, and a button that would change something
tells them they do not have permission — nothing is saved.

**What each role starts with.** Admin and principal: everything on their pages.
Every other role — teachers, the office, parents: **View**, plus the everyday
work a teacher cannot do without — marking attendance, entering marks and
exam attendance, their own to-do list. Anything more is ticked here.

**Actions inside pages** are the last group: things a role can be allowed to do
that are not a page of their own, like *approve or refuse leave*.

### Accounts, Exam reports and Payroll, entry by entry

Every entry in these dropdowns is its own tick:

- **Accounts** — each voucher type (Payment, Receipt, Contra, Journal, Sales,
  Purchase, Debit Note, Credit Note), each master (Groups & Ledgers, Sundry
  Creditors, Bank accounts, Opening balances, Opening bills, Fixed assets,
  Budgets), each report (Balance Sheet, Trial Balance, Cash Book and the rest),
  each Banking tab (Bank reconciliation, Cheque register, Cash closing, Petty
  cash) and each Setup page. On a voucher type, **Add** is posting a new
  voucher, **Edit** is altering one and **Delete** is cancelling one. Reports
  have View alone. *Approve vouchers* sits under Day Book, *Lock and unlock
  months* under Year-end.
- **Exam reports** — the *Exam reports* tick is the first entry
  (Consolidated — all class), and its **Edit** is the report layouts, rules
  and notes. Every other report is a tick of its own.
- **Payroll** — the *Payroll* tick is the salary sheets and payslips. Staff
  advances, PF/ESI/PT/TDS and Payroll reports are ticks of their own.

A dropdown shows in the sidebar while at least one of its entries is ticked.
Schools that updated kept everybody's access as it was: whoever had the old
single tick was given every entry it covered.

## What cannot be changed

| What | Why |
|---|---|
| **Super admin** | Always has every page. However the other roles are set, somebody can always get back in. |
| **Dashboard** | Everybody who signs in lands there, so it is always on. |
| **Permissions, for your own role** | Unticking it — or its Edit — would take this page away from you mid-click, with no way back. Another admin or the super admin can. |

## Worth knowing

- **Soon** marks a page that is in the sidebar but not built yet. You can decide
  its access now; it takes effect when the page arrives.
- **Taking something away signs that role out of the mobile app.** A phone
  carries the access its owner had when they signed in; signing it out makes
  them sign in again and get the new answer. Giving something does not sign
  anybody out — they get it the next time they sign in on the phone.
- A role you add under **Roles** starts with nothing but the dashboard until you
  tick its pages here.
- **Roles → Permissions** on any row opens this page on that role.
- **See every class** is for the **Teacher** and **Class teacher** roles. Every
  other staff role — an office clerk, say — sees every class on whichever pages
  it is given, ticked or not. Without the tick, a teacher sees only the
  students of the section they are **class teacher** of (Academics → Class
  teachers), this session. That holds on Students, Parents, attendance,
  optional subjects, ID cards, admit cards, attendance reports, results, the
  dashboard's counts and the mobile app. A teacher who is class teacher of no
  section sees nobody there.
- A **subject teacher** gets only their own subject, in the sections they teach
  it: that subject's homework and its marks (Marks entry and Marks register).
  They do not get the class's student records. The class teacher may also set
  homework and type marks for every subject of their own section.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Super admin always has everything…" | Super admin cannot be edited | Nothing — that is the safety net |
| "You cannot take Permissions away from your own role…" | You tried to lock yourself out | Ask another admin or the super admin |
| A member of staff gets **403 — This action is unauthorized** | Their role has not been given that page | Tick it for their role here |
| Somebody still sees a page after you unticked it | Their page was already open | It is refused on their next click; a refresh shows the new sidebar |
| Somebody's phone asks them to sign in again | Their role lost a permission | Expected — they sign in and carry the new access |
