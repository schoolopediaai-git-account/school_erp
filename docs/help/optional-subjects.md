---
module: M04
title: Optional subjects — each student's normal and optional subjects
roles: [super_admin, admin, principal, coordinator, class_teacher]
abilities: [academics.optionals]
screens:
  - /academics/optional-subjects
keywords:
  - optional subject
  - normal subject
  - change subject of one student
  - does not take
  - elective
  - third language
  - skill subject
  - subject choice
  - student wise subject
audience: office, teacher
---

# Optional subjects

This page shows, student by student, which subjects they take:

- **Normal subjects** — every student of the section takes these.
- **Optional subjects** — only the students who choose them (XI and XII). In a
  class with no optional subjects this column does not show.

## 1. Pick the class and section

Choose **Class**, then **Section**. The students show below with their roll
number, admission number and stream.

## 2. Change one student's normal subjects

Every student has all the normal subjects of the section to start with.

1. Open the dropdown under **Normal subjects** beside the student.
2. **Untick** the subject this student does not take. It saves at once, and
   *Does not take: …* shows under their subjects.
3. **Tick** it again to give it back.

If the student already has marks in that subject, the page asks first. The
marks are not deleted: they stop showing, and come back when you tick it again.

A subject that is not taught in the section is not in the list. Add it to the
section on **Subjects** first.

## 3. Give optional subjects

Open the dropdown under **Optional subjects** and tick one or more. Where
subjects are one choice (*Only one from Third language*), the new one takes the
place of the old one.

To make a subject optional, press **Subjects**, edit it and pick *Optional
subject*.

## 4. Assigned list

The students who have an optional subject, and which. Leave **Section** empty to
see the whole class. Nothing can be changed here.

## What follows it

A subject a student does not take is left out for that student in:

- **Marks register** and **Marks entry** — no box, and nobody waits for it; the
  same in the app
- **Results, report cards and exam sheets** — not listed and not in the total
- **Admit cards**
- **Transfer certificates**, and the student's own page

A result that was already made does not change by itself: make it again.

The choice is for the session picked at the top. A new session starts with
every normal subject for everybody.

## Who can change it

**Settings → Permissions → Optional subjects**: with only the page selected a
person can look; with **Edit** they can change normal and optional subjects.

## When something does not work

| What you see | What it means | What to do |
|---|---|---|
| "… is not a normal subject in …" | It is optional there, or not taught in the section | Refresh the page, or check it on Subjects |
| "… is not optional in …" | The subject is a normal one there | Edit it on Subjects |
| "… is not enrolled in a class this session" | The student has no active class this session | Put them in a class first |
| No dropdown, only names | You do not have **Edit** | Ask for it on Permissions |
