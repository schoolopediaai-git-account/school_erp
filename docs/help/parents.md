---
module: M03
title: Parents — one Parent ID per family
roles: [super_admin, admin, principal, clerk, receptionist, teacher, class_teacher]
abilities: [parents.view, students.view]
screens:
  - /parents
  - /students/create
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
