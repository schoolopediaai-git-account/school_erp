---
module: M14
title: Transfer certificates — prepare, issue, print and cancel a TC
roles: [super_admin, admin, principal, clerk]
abilities: [students.tc, students.tc.dues]
screens:
  - /students/transfer-certificates
  - /students/transfer-certificates/{id}/pdf
keywords:
  - tc
  - transfer certificate
  - school leaving certificate
  - leaving certificate
  - issue tc
  - prepare tc
  - print tc
  - reprint tc
  - cancel tc
  - discard draft
  - tc number
  - tc register
  - fees due tc
  - tc with dues
  - student left
  - transferred
  - tc kaise banayein
  - tc kaise
  - tc nikalna
  - tc banana
  - tc print kaise
  - tc cancel kaise
  - school chhod raha hai
  - bachcha school chhod raha
  - fees baaki tc
audience: office, principal
---

# Transfer certificates

**Academics → Transfer certificates** is where a TC is prepared, issued,
printed and, if needed, cancelled. A TC goes through three states: **Draft**
(prepared, not issued yet), **Issued** (numbered and handed over) and
**Cancelled** (the number is kept and never reused).

The three tiles at the top — **Drafts**, **Issued**, **Cancelled** — show how
many there are; click a tile to list only those.

## Prepare a TC

<!-- ability: students.tc:add -->

1. Go to **Academics → Transfer certificates**.
2. In **Prepare a TC**, type at least two letters of the student's name or
   their admission number in **Student** — or pick the **Class** and then the
   **Section** to list a whole section.
3. Next to the student, press **Prepare TC**. (If they already have a draft,
   the button says **Open draft**; if they already have an issued TC, it shows
   that TC's number instead.)
4. The TC opens in a side panel with every item already filled in from the
   student's record — subjects, attendance, result and fees included. It is
   saved as a **Draft**; nothing is numbered yet.

You can also start from **Academics → Students**: open **Actions** on the
student's row (or their side panel) and choose **Transfer certificate**. It
opens their TC, or prepares a new draft if they have none.

## Check and correct a draft

<!-- ability: students.tc:edit -->

1. Open the draft: click its row in the register (or **Actions → Open**).
2. Check each numbered item against the student's file and correct what is
   wrong. Fill the **PEN** if it is empty. Where an item offers ready answers
   under it, click one to fill it in.
3. Under the subjects item, remove a subject with **×**, move it up with
   **↑**, or type one in **Add a subject** and press **Add**.
4. The pupil's name, date of birth, class last studied, date of application,
   date of issue and reason for leaving must be filled before the TC can be
   issued.
5. Press **Save draft**. While there are changes not yet saved, the bar shows
   *Unsaved changes*.
6. Press **Preview** to see the PDF as it will print. A preview is not counted
   as a print.

If the student's record was corrected after the draft was made, press **Fill
again from record** and confirm. Every item is filled again from the record;
what you typed in items 17 to 23 stays.

## Issue a TC

<!-- ability: students.tc:edit -->

1. Open the draft and check it (see above).
2. If a red box says *… in fees is due*, collect the fees first with **Collect
   fees**, or ask someone allowed to issue with fees due. <!-- step-ability: fees.collect -->
3. Press **Issue TC**.
4. The dialog **Issue TC no. …?** shows the number the TC will get, and says
   the student will be marked Transferred and taken off the class roll.
5. If fees are due and you are allowed to issue anyway, write the reason in
   **Why issue it anyway?** (at least a few words). <!-- step-ability: students.tc.dues -->
6. Press **Issue TC**. A message confirms *TC … issued to …*.

Once issued, the TC is numbered and cannot be changed — the panel shows it
exactly as printed. The student's status becomes *Transferred* and they leave
the class roll, so they no longer appear in registers, marks lists or fee
runs. A mistake on an issued TC means cancelling it and preparing another.

## Print or reprint a TC

1. Go to **Academics → Transfer certificates**.
2. Find the TC in the register — use **Search** (TC no., name or admission no.),
   **Status**, **Class** and **Section**.
3. Open **Actions** on its row and choose **Print** — or open the TC and press
   **Print** at the bottom of the panel.
4. The PDF opens in a new tab. Print it from there.

The **Printed** column shows *Not yet*, *Once*, or how many times it has been
reprinted. Every print of an issued TC is the same file made when it was
issued. A draft only has **Preview**, and a cancelled TC cannot be printed.

## Cancel an issued TC

<!-- ability: students.tc:delete -->

1. Go to **Academics → Transfer certificates** and find the TC.
2. Open **Actions** on its row and choose the red **Cancel TC** — or open the
   TC and press **Cancel TC** at the bottom right of the panel.
3. The dialog **Cancel TC no. …?** explains what happens. Write the **Reason**
   (required, at least a few words).
4. Press **Cancel TC**. A message confirms the TC is cancelled and the student
   is back on the roll.

The cancelled TC keeps its number in the register — the number is never given
to another TC — and it cannot be printed again. The student goes back to the
status and class they had before the TC was issued. You can then prepare a
new TC for them if needed.

## Discard a draft

<!-- ability: students.tc:delete -->

1. Open the draft.
2. Press the red **Discard draft** at the bottom right of the panel.
3. Confirm with **Discard draft**.

A draft was never numbered or issued, so nothing is lost from the register.
Only a draft can be discarded; an issued TC is cancelled instead.

## Things that go wrong

- **"… already has TC …, issued on …. Cancel it before preparing another."** —
  a student can have only one live TC. Open the issued one; cancel it first if
  a new one is really needed.
- **"… owes ₹… in fees due by …. Collect it before issuing the TC."** — fees
  that have fallen due by today are unpaid (the date typed on the TC does not
  change this). Collect them on **Collect fees**, or ask someone who has
  *Issue a TC with fees due* on **System → Permissions** to issue it with a
  reason.
- **"₹… is outstanding. Say why the TC is issued anyway."** — the reason under
  **Why issue it anyway?** is empty or too short. A TC issued this way shows
  a red **Fees due** mark in the register, and the reason and amount are kept
  on it.
- **"Fill in … before issuing."** — one of the required items is empty: name,
  date of birth, class last studied, date of application, date of issue, or
  reason for leaving.
- **"The TC cannot be issued before it was applied for."** — the date of issue
  is earlier than the date of application.
- **"This date cannot be in the future."** — dates on a TC must be today or
  earlier.
- **"No student status works as “Transferred”."** — the school's student
  statuses have none meaning Transferred. An administrator adds one under
  Student statuses in the master lists first.
- **"Say why the TC is being cancelled."** — write a reason before pressing
  **Cancel TC**.
- **I can't see Prepare a TC, Issue TC or Cancel TC** — your role can only view
  TCs. Preparing (Add), issuing (Edit) and cancelling or discarding (Delete)
  are given on **System → Permissions**.
- **Nobody matches when I search** — type at least two letters, or pick the
  class. A teacher sees only the students of the classes they teach.
