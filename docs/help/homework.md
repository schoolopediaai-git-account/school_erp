---
module: M06
title: Homework — setting it to a class, and reading it as a parent
roles: [super_admin, admin, principal, class_teacher, teacher, parent]
abilities: [homework.view, "homework.view:add", "homework.view:edit", "homework.view:delete"]
screens:
  - /homework
keywords:
  - homework
  - assign homework
  - class work
  - worksheet
  - assignment
  - due date
  - homework file
  - homework link
audience: teacher, principal, parent
---

# Homework

Set homework to a class and section, with a file, a link, or both. The parents
of that section see it on the mobile app as soon as it is saved, and on this
page if they log in on the web. Find it under **Academics → Homework**.

There is no handing in or grading here. What comes back is one word: once a
child has done the homework and handed it in at school, their **parent marks
it done** (on the app, or with **Mark as done** on this page), and the teacher
who set it gets a notification naming the child, the class, the parent and the
time. The **Done** column shows how many of the section are marked ("3 / 30");
open a homework to see who, by roll number. A parent can **Undo** a wrong tap.

## 1. Assign homework

**Assign homework** (top right) opens a panel on the right.

- **Class**, then **Section** — two lists. Only the classes and sections you
  teach are offered (class teacher, or subject teacher set on *Academics →
  Class teachers*). A class with one section fills the section in for you.
- **Subject** lists only what you may set: every subject of the section you
  are class teacher of, and elsewhere only the subject you teach there. A
  subject teacher must pick their subject; only the class teacher may leave it
  empty. A subject teacher also sees only their own subject's homework.
- **Title** is what a parent reads first. Say the thing itself —
  *"Chapter 4, exercise 2"*, not *"Homework"*.
- **Please write homework details** is the detail: the questions, the pages, what to bring.
- **Set on** is today unless you change it. **Due on** is optional, and cannot
  be before the day it is set.
- **Link** — a video or an online worksheet. It opens in a new tab.
- **File** — a PDF or a Word file (.doc, .docx), up to 10 MB.

**Assign homework** at the bottom saves it.

If the list is filtered to a class and section, the form starts with them
already chosen.

## 2. Find, read and change it

The list is newest first. Narrow it by **Class**, then **Section**, then
**Subject**, or search the title. Click a homework to read all of it; the
file and the link open in a new tab.

**Actions → Edit** changes it. When it has a file, **Remove file** takes it
off when you save — **Keep it** undoes that. Choosing a new file replaces the
old one.

**Actions → Remove** asks first and names the homework. Removed homework no
longer shows to the class or its parents; the record and its file are kept.

You can change or remove homework only of a section you teach.

## 3. For parents

A parent sees the homework of each of their children's sections this session,
and nothing else. With more than one child at the school, the chips at the
top show one child at a time, or **All children**. A parent cannot set,
change or remove homework.

## Permissions

On **Settings → Permissions**, *Homework* has View, and Add, Edit and Delete.
Teachers have all four by default — setting homework is everyday work, like
marking attendance. Parents have View only. Without Add, the **Assign
homework** button is not shown, and the action is refused if tried anyway.

## Files

A homework file is stored privately. The page and the app open it through a
link that works for 30 minutes, so a forwarded link stops working on its own.
