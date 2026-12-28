---
module: M15
title: Staff logins
roles: [admin, principal]
abilities: [staff.logins]
screens:
  - /staff/logins
  - /staff/{id}/login
  - /password/first
keywords:
  - staff logins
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
  - sign in
audience: office
---

# Staff logins

## What this page is for

**Staff → Staff logins** shows the login of every staff member on one page.
You can tick many people and change all their logins at once: turn them on,
turn them off, make logins for people who have none, or reset passwords.

You need *Manage staff logins*. The admin and the principal have it.

A super admin login is never shown here and never changed here, so somebody
can always get back in.

## What each column means

| Column | What it shows |
|---|---|
| Code | The employee code |
| Name | The person, and their department under the name. Click the name to open their own login page |
| Role | What they can open after they sign in |
| Signs in with | The email they type on the sign-in page. Grey means they have no login yet, and this is the email a login would use |
| Login | **On**, **Off** or **No login**. A person with no login also shows why - for example *Needs an email* |
| Last seen | The last time the login was used on the School ERP or the phone app, if it is still on record |

"Has not chosen own password yet" under the status means the person still has
the school's first password.

## Find people

Use **Search** (name, employee code or mobile), **Department**, **Role** and
**Login** (No login, On, Off, Has not chosen own password yet). The filters stay
in the address bar, so a link you send opens the same list.

**Export to Excel** (top right) gives everybody the filters leave, ticked or
not: employee code, name, designation, department, mobile, role, login email,
whether the login is on, whether they still have the first password,
School ERP / phone app, when it was last used, and why somebody has no login.
Nobody's own password is ever on it.

## Change many logins at once

1. Tick the people. The box in the heading ticks everybody on this page. After
   that, **Select all … people** ticks everybody the filters show, on every page.
2. Press one of the buttons in the bar:
   - **Turn login on** - they can sign in again with their old password.
   - **Turn login off** - they are signed out of the School ERP and the phone app
     straight away and cannot sign in until you turn it on again. Nothing is
     deleted.
   - **Make logins** - everybody ticked who has no login gets one (see below).
   - **Reset password to Password@123** - their password becomes the school's
     first password, and they are signed out of the phone app.
3. A box tells you exactly what will happen, and to how many people. Press the
   button in the box to go ahead, or **Cancel**.
4. A message tells you how many were changed and who was skipped and why. The
   full list stays at the top of the table until you press **Close**.

Some people are always skipped, with the reason shown:

- **Your own login** is never turned off and its password is never reset here.
  Change your own password from **My profile**.
- **Turn on** and **Turn off** skip people who have no login, or whose login is
  already on (or off).
- **Make logins** skips people who already have a login, who have left the
  school, who have no email or no role on their staff record, or whose email is
  already used by another login.

## Logins are made by themselves

When you **add a staff member** or **import staff from Excel**, each new person
gets a login straight away:

- They sign in with the **email on their staff record**.
- Their first password is **Password@123**.
- Their role is the role on their staff record.

If the new person has **no email** (or no role), they are still added - only the
login is not made. They show on this page as *No login - Needs an email*. Add an
email on their staff record, then tick them here and press **Make logins**.

An import shows **Logins made** and **No login yet** for each file.

Staff who were already on the system before this page came are **not** given a
login by themselves. Tick them here and press **Make logins** when you are ready.

## The first sign-in

Everybody who gets **Password@123** - a new login, **Make logins** or **Reset
password** - must choose their own password the first time they sign in:

- **School ERP**: after signing in they see **Choose a new password**. They cannot
  open any other page until they save a new one. It needs at least 8
  characters, with a letter and a number, and it cannot be Password@123.
- **Phone app**: the app is told to ask for a new password, and nothing else
  works until it is changed.

## One person's login

Click a name (or **Open**) to go to that person's own login page. There you can
change their email or role, choose which pages they may open, see where they are
signed in, or take the login away.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "Needs an email. Add one on their staff record." | There is no email to sign in with | Edit the staff record, add the email, then **Make logins** |
| "Needs a role. Choose one on their staff record." | The record has no role | Edit the staff record and choose a role |
| "Another login already uses this email." | Two people have the same email | Give this person their own email on their staff record |
| "This is your own login." | You ticked yourself | Nothing - your own login is safe |
| "Has left the school." | The staff record's status is Resigned, Retired or Terminated | Logins are only made for staff still on the roll |
