---
module: M03
title: Parents — one Parent ID per family
roles: [super_admin, admin, principal, clerk, receptionist, teacher, class_teacher]
abilities: [parents.view, students.view]
screens:
  - /parents
  - /students/create
  - /parents/{id}/login
  - /parents/logins
keywords:
  - parent
  - parents
  - parent id
  - father
  - mother
  - guardian
  - sibling
  - brother
  - sister
  - family
  - change mobile number
  - change address
  - parent logins
  - export parent logins
audience: office, principal, teacher
---

# Parents

Every student belongs to a family, and every family has a **Parent ID** such as
*SPH-PAR-00001*. Brothers and sisters share one Parent ID, and their father and
mother are kept **once**, for all of them.

**Parents** in the menu, under Students, lists every family: the Parent ID, the
father and mother with their mobile numbers, and the children.

## Change a parent's details

1. Find the family. Search by Parent ID, a parent's name or mobile number, or
   a child's name or admission number.
2. Click the row, or **Edit**.
3. Change the father, the mother or the home address.
4. **Save for all children.**

Every child in the family has the change at once — there is no need to open
each child's record.

- A **photograph** of the father and of the mother can be chosen in the same
  panel; it is saved with **Save for all children**, shown in the Parents list
  and on every child's record. **Remove photograph** takes it off at once.
  Images are stored as WebP, up to 4 MB.
- The **home address** is saved on every child in the family.
- A child whose emergency contact was that parent keeps calling them: the
  emergency number follows the new mobile number.
- The same details can still be changed from any one child's record
  (Students → Edit → Parents); that changes them for the whole family too.

## Give a parent a login

On **Parents**, open a family's **⋯** menu and choose **Login access** (you
need *Manage parent logins* — admin and principal have it).

- The father and the mother each get **their own login**: pick one on the left,
  then **Give login** — their email, and a password shown **once**. The
  password filled in is the school's **first password** (*Password@123*), the
  same one staff logins start with; the parent must choose their own the first
  time they sign in. **Suggest** gives a random one instead, which they keep.
  **Reset password** fills in the first password too.
- **Parent logins** (in the menu just after Parents, or the button at the top
  right of **Parents**) shows every parent's login on one page. Tick parents to
  turn their logins on or off, make logins for those who have none, or reset
  passwords to the first password - all at once. See *Parent logins*.
- **Export to Excel** of every parent's login is now on **Parents → Parent
  logins** (top right): one row per parent the filters leave, with Parent ID,
  name, mobile, children, login email, whether the login is on, whether they
  still have the first password, School ERP / phone app, and when it was last
  used. Nobody's own password is ever on it.
- After signing in, a parent can change their own **name, mobile, photograph
  and password** on **My profile** (School ERP) or in the phone app, just like
  staff. Every child in the family has the change.
- The same controls as a staff login: reset the password, **block** it for a
  while, the **School ERP** and the **phone app** as separate switches, the pages
  for this one parent, and where they are signed in.
- **Remove login** takes the login away; the parent's record and the children's
  stay.

**What a parent sees.** A parent's login has the **Parent / guardian** role.
Which pages it opens is set on **Settings → Permissions** (it starts with the
students' records). Whatever pages it is given, a parent sees **only their own
children** — every child under this Parent ID, in whatever class — and never a
class as a whole: no class list, no class register. Their dashboard shows their
children, today's attendance and this month's. They cannot admit or remove a
student.

## Where a Parent ID comes from

- The first child admitted gets a new Parent ID.
- A brother or sister admitted later is linked to it on the **Parents** step of
  the admission form: search the parent's mobile number and press **Link**.
- **Unlink** on a child's record moves that child to a Parent ID of their own,
  with a copy of the parents.

## When something does not work

| What you see | Why | What to do |
|---|---|---|
| Parents is not in the menu | Your role was not given it | Ask the admin to tick **Parents** under System → Permissions |
| A family shows two children who are not related | They were linked by mistake | Open one child's record, Parents step, **Unlink** |
| "An Indian mobile number starts with 6, 7, 8 or 9" | The number is not a mobile | Type the ten-digit mobile number, without +91 |
