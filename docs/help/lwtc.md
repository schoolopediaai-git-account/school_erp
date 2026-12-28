---
module: M08
title: LWTC students — students who left without a TC, their due and the money received
roles: [super_admin, admin, principal, accountant, clerk]
abilities: [students.lwtc, fees.lwtc.collect, fees.receipt.cancel]
requires: [students]
screens:
  - /fees/lwtc
  - /students
keywords:
  - lwtc
  - left without tc
  - left without transfer certificate
  - lwtc students
  - lwtc list
  - mark as lwtc
  - student left school
  - student not coming
  - student not paying fees
  - dropout
  - lwtc due
  - change due
  - lwtc receive money
  - lwtc payment
  - lwtc part payment
  - lwtc receipt
  - print lwtc receipt
  - cancel lwtc receipt
  - make active again
  - lwtc balance
  - lwtc fees recovered
audience: office, accounts, principal
---

# LWTC students

**LWTC** means *Left Without TC*. It is a student who took admission but does
not pay fees and does not come to school, and never asked for a Transfer
Certificate. Such a student is marked **LWTC** on **Students**. After that:

- the student is **not active**: they leave the normal Students list, the
  Active list, attendance registers, roll lists and marks lists;
- they show on **Student fees → LWTC students**, where the school types how
  much the student owes (the **Due**) and records money when it comes.

The **Due** here is typed by hand. It starts at 0 and does not change the
normal fee dues of the student. Typing a due puts **nothing** in Accounts.
Money received **does** go to Accounts by itself: a Receipt voucher, Cash (or
the bank account) on one side and **LWTC fees recovered** (under Direct
Incomes, in the fee income group) on the other.

## How to mark a student as LWTC

<!-- ability: students.lwtc -->

1. Go to **Students**.
2. For one student: open the row's **Actions** and press **Mark as LWTC**.
   For many students: select them and press **Mark selected as LWTC** above the list.
3. Check the date and add a note if you like, then press **Mark as LWTC**.
4. The student leaves the Students list and shows on **Student fees → LWTC
   students**.

## How to see the LWTC students

<!-- ability: students.lwtc -->

1. Go to **Student fees → LWTC students**.
2. The **LWTC now** tab shows every student who is LWTC today. The **Made active
   again** tab shows the ones who came back; their due and receipts stay there.
3. Type a name or an admission number in **Search**. Pick a **Class**, then a
   **Section**, to see only those students. Changing the class empties the
   section.
4. Each row shows the **Student** (with the RTE mark if they are RTE),
   **Admission no**, **Class**, **Father**, **Marked on**, **Due**,
   **Received**, **Balance** (Due less Received) and **Last received**. Under
   the balance a tag says **Fully paid**, **Part paid** or **No due typed**.
5. Press a column heading to sort by it; press it again to sort the other way.
6. The last line, **Total (all pages)**, adds Due, Received and Balance for
   every student the filters show, not only this page.

## How to type or change the due

<!-- ability: students.lwtc -->

1. On **LWTC students**, open the row's **Actions** and press **Change due**.
2. Type the amount the student owes, in rupees. Type 0 if nothing.
3. Press **Save**.

The due cannot be less than the money already received from the student.

## How to receive money

<!-- ability: fees.lwtc.collect -->

1. On **LWTC students**, open the row's **Actions** and press **Receive money**.
   A panel opens with the student's Due, Received and Balance on top.
2. Type the **Amount received**. A part payment is fine; it cannot be more than
   the balance.
3. Pick **Paid by** (cash, cheque, UPI and so on). For anything other than
   cash, pick **Paid into** — the school bank account the money goes into —
   and type the **Reference number** (cheque, DD, UPI or transaction number).
4. **Date received** and **Time received** start at now. Change them if the
   money came earlier.
5. Add a **Note** if you like. It is printed on the receipt.
6. Press **Save receipt**. A receipt number is given (for example
   *LWTC/2026-27/0001*) and the money goes to Accounts by itself.

## How to see and print the receipts

1. On **LWTC students**, open the row's **Actions** and press **Receipts**.
2. Every receipt is listed: **Receipt no**, **Received on** (date and time),
   **Amount**, **Paid by**, **Received by**, and — for a cancelled one — who
   cancelled it, when, and why.
3. Press **Print** on a receipt. It opens as a PDF with the school's name, the
   receipt number, the student, the class, the date and time, the amount in
   figures and in words, how it was paid and who received it. There are two
   copies on the page: the school's and the parent's.

## How to cancel a wrong receipt

<!-- ability: fees.receipt.cancel -->

1. On **LWTC students**, open **Receipts** for the student.
2. Press the red **Cancel receipt** button on the wrong receipt.
3. Type why it is cancelled. The reason is needed.
4. Press **Cancel this receipt**.

The receipt keeps its number and shows as **Cancelled**. Its money comes off
Received, and its entry in Accounts is reversed by itself. A printed copy of a
cancelled receipt has CANCELLED across it.

## How to make a student active again

<!-- ability: students.lwtc -->

1. On **LWTC students**, open the row's **Actions** and press **Make active
   again**.
2. Read the message and press **Make active again**.
3. The student goes back on the Students list, registers and rolls, with the
   status they had before. Their due and receipts stay on **LWTC students**,
   under the **Made active again** tab.

## Things that go wrong

- **I cannot see LWTC students in the menu** — you do not have **LWTC
  students** on Settings → Permissions. Ask the admin.
- **There is no Receive money in the Actions** — you do not have **Take money
  from LWTC students**. Ask the admin, or ask the accountant to take the money.
- **There is no Cancel receipt button** — cancelling needs **Cancel a receipt**.
  Ask the admin or the accountant.
- **"Only ₹… is left to pay. Enter that much or less, or change the amount due
  first."** — the student owes less than you typed. Type the balance or less,
  or first press **Change due** if the due is wrong.
- **"Nothing is left to pay. Change the amount due first."** — no due is typed
  yet, or the whole due is received. Press **Change due** first.
- **"… has already been received. The amount due cannot be less than that."** —
  the new due is less than what is already received. Type a bigger amount, or
  cancel the wrong receipt first.
- **"There is no student status for LWTC"** — the school's Student statuses list
  has no LWTC entry. Add one in **Master lists → Student statuses**.
- **The class shows "Not in this session"** — the student has no class in the
  session you are looking at. Switch the session from the header to the year
  they were marked LWTC.
- **A student came back to school** — press **Make active again**. Do not add
  them again as a new student.
- **The student is not on the Students list any more** — that is what LWTC does.
  Find them on **Student fees → LWTC students**.
