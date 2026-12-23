---
module: M19
title: Selling to students — Sell to a student, Still to give and What to order
roles: [super_admin, admin, principal, store_keeper, accountant]
abilities: [inventory.entry, inventory.view]
screens:
  - /inventory/sale
  - /inventory/still-to-give
  - /inventory/what-to-order
keywords:
  - sell to a student
  - sell uniform
  - sell books
  - sell stationery
  - uniform set
  - book set
  - add to fees
  - paid now
  - store receipt
  - still to give
  - hand over
  - set paid with fees
  - kit
  - what to order
  - how much to order
  - size
  - uniform becha
  - kitaab becha
  - becha
  - fees mein jodo
  - dena baaki
  - saamaan baaki hai
  - uniform dena hai
  - kitna mangwana hai
  - kaunsa size mangwana hai
audience: store, office, principal
---

# Selling to students

The store can sell uniforms, books and stationery to students. The parent
pays at the counter, or the amount is added to the student's fees. Some
schools take the money for a set with the fees at admission and hand the
things over later. Those children show on **Still to give** until they get
everything.

Selling must be switched on in store settings (**The school sells items to
students**).

## Sell to a student

1. Go to **Store → Sell to a student**.
2. Press **Sell (Becha)**. A side panel opens on **Who is buying?**.
3. Choose the **Class**, then the **Section**. These are two separate lists —
   Section opens after you pick a class. Press **Choose** on the student.
   Or type two letters of the name, or the admission number, in **Or find by
   name or admission number**.
4. To sell a whole set, press **Add** next to it under **Add a set**. All its
   items come in at once.
5. Or add items one by one: type two letters of the name and pick it.
6. **Choose the size** on each line that has sizes, and check **How many**.
   The **Price** is the item's selling price. You may change it for this sale.
7. Under **How is it paid?**, choose:
   - **Paid now** — choose **Paid by** (cash, UPI …) and add a **Reference
     (optional)** for UPI or cheque.
   - **Add to fee dues** — the amount goes on the student's fees and is paid
     later at **Student fees → Collect fees**.
8. Check the **Date** and **From store**, add a **Note (optional)**, and press
   **Save**.
9. For a sale paid now, press **Print receipt** and hand it to the parent.

Today's sales show under **Sold today**, with **Receipt** and **Slip** to
print again. To undo a wrong sale, use **Correct a mistake** on
**Store → All entries**.

## Give a set that was paid with the fees

When a set is linked to a fee head (on Store setup → Sets), a student who
pays that fee at Collect fees shows here. No money is asked again.

1. Go to **Store → Still to give**.
2. The tiles show **Students waiting**, **Items waiting** and **Check first**.
3. Narrow the list with **Search**, **Class**, **Section**, **Set** and
   **Item**. Class and Section are two separate lists.
4. Press **Give** on the student's row.
5. Check the **Date** and **From store**.
6. Under **What is given**, **Choose the size** for each item. Untick what is
   not being given today, or give fewer. The rest stays owed.
7. Size not in stock today? Tick **Keep this size for later** to note the
   child's size. It then counts on **What to order**.
8. Press **Save**, then **Print slip** for the parent or child to sign.

A child given only part of the set stays on the list until everything is
given.

## Lines marked "Check first"

A line is marked **Check first** when the fee receipt was cancelled, or a
refund was made. Look before you give anything.

1. On **Store → Still to give**, tick **Only the ones to check** (or click
   the **Check first** tile).
2. Read the note on the line: **Receipt cancelled** or **Refund made**.
3. If the child should still get it, press **Mark as checked**.
4. If the child should not get it, press **Cancel**. Under **Why is it no
   longer owed?** write a few words, such as "left the school", and confirm.
   The line shows **Not owed any more**.

## What to order

This page shows how much more you need to buy so that every child waiting
for a set can get it, size by size.

1. Go to **Store → What to order**.
2. The line on top says how many students are waiting and how much to order.
3. The table shows each **Item** and **Size**, how many are **Still to give**,
   how many are **In stock**, and how many **To order**.
4. Tick **Show every size** to also see sizes that are fully in stock.
5. **Size not noted** counts the children whose size is not known yet. Note
   the size on Still to give and it moves to that size.
6. Press **Export to Excel** to send the list to the shop.

## Things that go wrong

- **"Selling to students is switched off in store settings."** — ask the
  admin to switch on **The school sells items to students** on Store setup →
  Settings.
- **"Adding a sale to the fees is switched off in store settings. Take the
  money now."** — choose **Paid now**.
- **"Choose a student enrolled this session."** / **"No students in this
  class this session."** — the student is not on this session's roll. Check
  the class and section, or the session at the top of the page.
- **"Choose how it is paid: now, or added to the fees."** — pick **Paid now**
  or **Add to fee dues**.
- **"Choose how the money was paid - cash, UPI..."** — fill **Paid by**.
- **"“…” has no sale price. Enter the price."** — type the price on the line,
  or set a **Selling rate** on the item in Store setup.
- **"Nothing to add to the fees: the total is ₹0."** — check the prices.
- **"Only … in stock."** — the size is short. Sell another size, or bring the
  stock in first.
- **"“…” has no items."** — the set is empty. Add items to it on Store setup →
  Sets.
- **"Nothing is still to be given to this student."** — everything is handed
  over already.
- **"Tick at least one thing to give."** / **"Choose the size given."** —
  tick what you are giving and pick its size.
- **"Only … of “…” is still to be given."** — you are giving more than the
  child is owed.
- **"This is no longer owed: …"** — the line was cancelled. Read the reason.
- **"Nothing is owed yet"** on Still to give — no set is linked to a fee head
  yet, or nobody has paid that fee. Link the set on Store setup → Sets.
- **A child paid but is not on Still to give** — if **Hand items over only
  when fully paid** is on, the child shows only when that fee is fully paid.
- **Wrong size given** — take it back and give the right size on
  **Store → Returns** (From a student). No money changes hands.
