---
module: M11
title: Exams, exam setup and exam subjects — setting up an exam in three steps
roles: [super_admin, admin, principal]
abilities: [exams.setup, exams.marks, exams.papers, exams.view]
screens:
  - /exams
  - /exams/marks
  - /exams/subjects
keywords:
  - exam
  - exam setup
  - exam subjects
  - class exam subjects
  - copy exam subjects
  - maximum marks
  - theory practical internal
  - periodic test
  - half yearly
  - term exam
  - marks distribution
  - mark distribution
  - periodic test notebook subject enrichment
  - internal assessment
  - theory practical
audience: office, principal
---

# Exams, exam setup and exam subjects

Setting up an exam takes three steps. Each has its own menu under **Examination**:

1. **Exam name** — give the exam a name.
2. **Exam setup** — choose its classes and how the marks are divided.
3. **Exam subjects** — tick each class's subjects. Set once for all its exams.

Marks can be entered when a class has its marks and its subjects.

## 1. Exam name

1. Open **Examination → Exam name**. The form is on the left, the list on the right.
2. Type the **Name**, like *Half Yearly* or *Term 1*.
3. Press **Save**. **Save and next** also opens Exam setup.

The list shows how many classes have their marks and subjects set. **Ready** means
all of them do. Press **Actions** to change the name, open the next pages, enter
marks or remove the exam.

Classes are not asked here. You choose them in step 2.

## 2. Exam setup

Open **Examination → Exam setup**.

Use this page to choose an exam's classes and divide its marks.

1. Under **Exams**, tick one exam or several.
2. Under **Classes**, tick the classes. **All** ticks every class, **Not set**
   ticks classes of the chosen exams that have no marks yet, **None** clears them.
3. **Exam marks** is optional. If you type it, the parts must add up to it.
4. Under **Type**, pick a part, like *Theory*, and type its **Marks**.
   Press **+ Add a part** for another row.
5. Press **Save marks**.

The marks are saved for every ticked exam and class. A class that is not in the
exam yet is put into it. If a class already had marks set, these replace them.
If one class cannot be saved, nothing is saved, and a message tells you why.

**Part not in the list?** Press **+ Add** below the last part.

### The exam list

Every exam and class is in one list. **Show** lists one exam only.

Press **Actions** on a row to see what you can do:

| Option | What it does |
|---|---|
| **Edit** or **Set** | Opens that class in the form |
| **Copy** | Gives the same marks to other classes of that exam |
| **Clear** | Removes the marks division of that class. Subjects with their own numbers lose them too |
| **Remove** | Shown when a class has no marks set. Takes the class out of the exam, with its subjects in that exam |

**Marks entered** means students' marks are already typed. That class's
division cannot be changed.

### Taking marks from earlier tests

Example: PT is the best 2 of PT-1, PT-2 and PT-3.

1. Pick a part whose type is counted as **From earlier tests**.
2. Tick the tests under **Take the marks from**. Only exams that every ticked
   class sits are shown.
3. With more than one test, type how many of the best to count.

## 3. Exam subjects

Open **Examination → Exam subjects**.

### For every exam of a class

1. Pick the **Class**. Keep **Subjects for** on **All exams**.
2. Tick the subjects, or press **Select all subjects**.
3. Type the **Order**. 1 prints first on the marksheet and report card.

Every tick and order saves by itself. Each exam of the class is shown on top:

| What it says | What it means |
|---|---|
| **Same as class** | Uses the subjects you tick here |
| **Has its own subjects** | Set on its own. Your ticks here do not change it. Press **Use class subjects** to make it the same |
| **Marks entered — not changed** | Students' marks are typed, or marks entry is closed. Your ticks here do not change it |

A class added to an exam later gets its subjects automatically. The subjects are
kept for each academic session, so a new session starts with none ticked.

**Copy to other classes** adds these subjects, in the same order, to the classes
you tick. Nothing is taken out of those classes.

Only subjects ticked for **Exams and marks entry** on **Settings → Subjects**, and
run by the class, are listed. **Pass marks** are shown here but changed there.

### For one exam only

Choose the exam in **Subjects for** and change its ticks or order. From then on
that exam keeps its own subjects for that class.

### One subject with different marks

Example: every subject is out of 100 in parts, but IT is Theory 50 + Practical 50.

1. Choose the exam in **Subjects for**.
2. Press **Give it its own** on the subject's row.
3. Type its marks in each part. **0** leaves a part out.
4. To add a part, pick it under **Add a part for this subject only**, type its
   marks and press **Add**.
5. Press **Save**. **Use the class's split** puts it back.

Only that subject, in that exam and class, changes. Once its marks are entered,
it cannot be changed.

## When something does not work

| What you see | What to do |
|---|---|
| A subject is missing from the list | On Settings → Subjects, tick *Exams and marks entry*, and check the class runs it |
| "Marks are already entered for … so it cannot be taken out" | The subject has students' marks in that exam, so it stays |
| "Marks are already entered for … so its marks distribution stays as it is" | Untick that class and save the others |
| "Save these marks first, or press Cancel" | You were typing marks. Save or cancel, then open the other row |
| "The parts add up to …" | Change a part, or the exam marks |
| "Class VI does not sit Periodic Test 2…" | Untick that test, or set that class on its own |
| A subject ticked on All exams is not in one exam | That exam has its own subjects or marks entered. Choose it in *Subjects for* |
| "… takes its marks from …" when removing a class | Change that part in the other exam first |

Who can use these pages is set on **System → Permissions**.
