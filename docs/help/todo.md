---
module: M01
title: To-do — your own list, and tasks the principal gives staff
roles: [super_admin, admin, principal, teacher, class_teacher, clerk, accountant, librarian]
abilities: [todo.use, todo.assign]
screens:
  - /todos
  - /dashboard
keywords:
  - to-do
  - todo
  - task
  - assign task
  - give a task
  - task status
  - in progress
  - mark done
  - dashboard
  - bell
  - notification
audience: principal, office, teacher
---

# To-do

Everybody who signs in has a **To-do** list, under **To-do** in the menu. It
holds two kinds of task:

- **Your own.** Things you write down for yourself. Nobody else sees them.
- **Given to you.** Tasks the principal or the admin handed you, each with who
  gave it.

Teachers and staff see these as two tabs: **My list** and **Given to you**. The
number beside **Given to you** counts the ones still open, and the link in the
bell opens that tab directly.

The principal and the admin can also **give tasks** to teachers and other
staff, and follow each one until it is done.

## 1. Adding a task for yourself

On the right, type the **Task**. Everything else is optional:

- **Date** starts on today. Clear it for something with no deadline.
- **Time** needs a date to go with it.
- **Where, or a note** shows under the task, like a room on a timetable.

Anything dated today or earlier also shows on your **dashboard** until you
tick it off.

## 2. Giving a task to a member of staff — principal and admin

1. Open **To-do**. The form on the right has a **Give to** box at the top.
2. Choose the person. The list shows teachers and other staff, with their
   post. It never offers the admin or principal accounts, or yourself.
3. Write the **Task**, and a **Date**, **Time** and **Details for them** if
   they help.
4. Press **Give task**.

The person sees it at once in three places:

- their **bell**, as "*your name* gave you a task";
- their **dashboard**, under *On your list today*, whatever its date;
- their **To-do** page, on the **Given to you** tab.

Leave **Give to** on **Myself** to add a task to your own list as usual.

## 3. Following what you gave — "Given by you"

The principal and the admin see two tabs on To-do: **My list** and **Given by
you**. Given by you shows every task you handed out, the unfinished ones
first:

- who has it, and its status: **Not started**, **In progress** or **Done**;
- when it is due, and **Late** if the date has passed;
- the person's latest note, and how long ago they wrote it.

The three numbers on top count what is waiting, what has been started and what
is done.

Whenever the person changes the status or writes a note, **your bell rings**:
"*name* started …", "*name* finished …", or "*name* reopened …", with their
note underneath.

**Take back** removes a task from the person's list and dashboard, together
with anything they wrote about it. On a finished task the same button says
**Remove**.

## 4. Working on a task you were given — teachers and staff

Open the **Given to you** tab. Each task there has an **Update** button, and
the tasks are grouped the same way as your own: overdue, today, coming up, no
date, and done.

1. Press **Update**.
2. Choose **Not started**, **In progress** or **Done**.
3. Add a **Note** if it helps — "Half the shelves counted", "Report is on
   your desk". It can be up to 255 characters.
4. Press **Save status**.

The person who gave you the task is told straight away. The box on the left
of the task is a shortcut: ticking it marks the task **Done**, and unticking
it puts it back to **Not started**. Both are reported too.

A task that was given to you **cannot be removed** by you. Mark it done
instead. Only the person who gave it can take it back.

## Worth knowing

- **Who may give tasks** is the action **Assign tasks to staff** on
  **Settings → Permissions**. The admin and the principal have it from the
  start. Tick it for another role, such as the vice principal, if they should
  hand out work too. The role also needs **To-do**.
- Tasks go to **people with a login**. A member of staff with no account does
  not appear in **Give to**.
- If the account that gave a task is removed, the task stays on the person's
  list. It just no longer says who gave it.
- A task you wrote yourself has no status to update. Tick it off when it is
  done.

## When something does not work

| What you see | Why, and what to do |
|---|---|
| No **Give to** box, no **Given by you** tab | Your role does not have *Assign tasks to staff*. Ask the admin to tick it on Settings → Permissions. |
| "Tasks can be given to teachers and other staff, not to admin accounts." | The person chosen is an admin or principal account, or no longer has a staff role. Choose someone else. |
| "This task was given to you, so only the person who gave it can remove it." | Use **Update** and mark it **Done** instead. |
| The person says they never saw the task | They need to be signed in to see the bell. Check that the task is still under **Given by you**, and that it was not taken back. |
