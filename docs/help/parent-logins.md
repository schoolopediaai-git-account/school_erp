---
module: M03
title: Parent logins
roles: [super_admin, admin, principal]
abilities: [parents.logins]
screens:
  - /parents/logins
  - /parents/{id}/login
  - /password/first
keywords:
  - parent login
  - parent logins
  - login
  - turn login off
  - turn login on
  - block login
  - make logins
  - reset password
  - default password
  - Password@123
  - first password
  - choose a new password
  - export parent logins
  - sign in
audience: office
---

# Parent logins

## What this page is for

**Parent logins** in the menu (just after **Parents**) shows the login of every father, mother and
guardian on one page. You can tick many parents and change all their logins at
once: turn them on, turn them off, make logins for parents who have none, or
reset passwords.

You need *Manage parent logins*. The admin and the principal have it.

A teacher who is given it sees only the parents of the classes they teach.

## What each column means

| Column | What it shows |
|---|---|
| Parent ID | The family's Parent ID, shared by brothers and sisters |
| Name | The parent; under the name, whether they are the father, the mother or another guardian, their mobile number, and their children with each child's class (two children, then "and 2 more children"). Click the name to open that parent's own login page |
| Signs in with | The email they type on the sign-in page. Grey means they have no login yet, and this is the email a login would use. *No email* means there is none on their record |
| Login | **On**, **Off** or **No login**. A parent with no login also shows why - for example that they need an email. *Phone app only* or *School ERP only* means one of the two is switched off |
| Last seen | The last time the login was used on the School ERP or the phone app, if it is still on record |

"Has not chosen own password yet" under the status means the parent still has
the school's first password.

## Find parents

Use **Search** (a parent's name, mobile, Parent ID or a child's name),
**Class**, **Section**, **Relationship** (father, mother and the school's other
relationships) and **Login** (No login, On, Off, Has not chosen own password
yet).

Pick a **Class** first - then **Section** opens with that class's sections.
Changing the class clears the section.

The filters stay in the address bar, so a link you send opens the same list.

**Export to Excel** (top right) gives every parent the filters leave, ticked or
not: Parent ID, name, mobile, children, login email, whether the login is on,
whether they still have the first password, School ERP / phone app, and when it
was last used. Nobody's own password is ever on it.

## Change many logins at once

1. Tick the parents. The box in the heading ticks every parent on this page.
   After that, **Select all … parents** ticks every parent the filters show, on
   every page.
2. Press one of the buttons in the bar:
   - **Turn login on** - they can sign in again with their old password.
   - **Turn login off** - they are signed out of the School ERP and the phone app
     straight away and cannot sign in until you turn it on again. Nothing is
     deleted.
   - **Make logins** - every ticked parent who has no login gets one (see
     below).
   - **Reset password to Password@123** - their password becomes the school's
     first password, and they are signed out of the phone app.
3. A box tells you exactly what will happen, and to how many parents. Press the
   button in the box to go ahead, or **Cancel**.
4. A message tells you how many were changed and who was skipped and why. The
   full list stays at the top of the table until you press **Close**.

Some parents are always skipped, with the reason shown:

- **Turn on** and **Turn off** skip parents who have no login, or whose login
  is already on (or off).
- **Make logins** skips parents who already have a login, who have **no email**
  on their record, or whose email is **already used by another login**.

## Make logins

**Make logins** gives each ticked parent with no login a login of their own:

- They sign in with the **email on their record**.
- Their first password is **Password@123**.
- Brothers and sisters share one Parent ID, so one login shows the parent every
  one of their children.

A parent with no email shows here as *No login*, with the reason. Add an email
on **Parents** (open the family, change the father's or mother's email, **Save
for all children**), then tick them here and press **Make logins**.

## The first sign-in

Every parent who gets **Password@123** - from **Make logins** or **Reset
password** - must choose their own password the first time they sign in:

- **School ERP**: after signing in they see **Choose a new password**. They cannot
  open any other page until they save a new one. It needs at least 8
  characters, with a letter and a number, and it cannot be Password@123.
- **Phone app**: the app asks for a new password, and nothing else works until
  it is changed.

## One parent's login

Click a name (or **Login access**) to go to that parent's own login page. There
you can change their email, block the login for a while, switch the School ERP or
the phone app off, choose which pages they may open, see where they are signed
in, or take the login away.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| *No login* with "Needs an email on the parent's record." | There is no email to sign in with | Add the email on **Parents**, then **Make logins** |
| "Another login already uses this email." | Two people have the same email | Give this parent their own email on **Parents** |
| A parent is not in the list | They have no child in a class you can see, or a filter hides them | Press **Clear filters**; a teacher sees only their own classes |
| Parent logins is not in the menu | Your role was not given *Manage parent logins* | Ask the admin to tick it on **Settings → Permissions** |
