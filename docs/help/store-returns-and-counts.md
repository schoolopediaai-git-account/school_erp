---
module: M19
title: Returns, damaged or lost, stock count, and pass or refuse
roles: [super_admin, admin, principal, store_keeper]
abilities: [inventory.entry, inventory.approve]
screens:
  - /inventory/returns
  - /inventory/write-offs
  - /inventory/stock-counts
  - /inventory/approvals
keywords:
  - returns
  - take back
  - still out
  - mark lost
  - lab item back
  - sports item back
  - student return
  - size exchange
  - money back
  - return to shop
  - damaged
  - lost
  - broken
  - expired
  - stock count
  - count the store
  - stock check
  - march count
  - pass or refuse
  - waiting to be passed
  - wapas aaya
  - saamaan wapas
  - size badalna
  - kharab saamaan
  - toota
  - kho gaya
  - ginti
  - ginti karo
  - stock milana
  - pass karna
audience: store, principal
---

# Returns, damaged or lost, and stock count

These screens keep the stock right when things come back, break or go
missing, and when the real shelf count does not match the computer.

Some of these entries wait for the principal or admin. They show on
**Store → Pass or refuse**, and nothing moves in the stock until they are
passed.

## Take back something lent to staff or a department

Lab or sports items given out on Stock out with a **Back by** date show here
until they come back.

1. Go to **Store → Returns**. **From staff / department** is open.
2. The **Still out** list shows **Who has it**, the **Item**, how many are
   **Out** and **Back**, and the **Due back** date. Late ones say **Late**.
   Tick **Only what is late** to see just those.
3. Press **Take back** on the row (or **Take something back** at the top and
   choose who is giving it back).
4. Each box under **How many came back** starts with everything still out.
   Change it for a part return. Clear it for something not back yet.
5. Check the **Date** and **Back into store**, and press **Save**. The
   message says *… saved. Stock is back in the store.*

If it will not come back, press **Mark lost**, write what happened (for
example "broken in the lab") and press **Mark lost** again. It leaves the
Still out list.

## Take back from a student, or change the size

1. On **Store → Returns**, choose **From a student**.
2. Under **Find the student**, choose the **Class** and then the **Section**
   (two separate lists), or type the name or admission number. Press
   **Choose**.
3. **What this student bought** lists what can come back. Put **How many**
   against what came back.
4. Under **What happens**, pick **Choose the new size** to change the size,
   or leave it as money back.
5. For money back, choose **Handed back as** (cash, UPI …).
6. Check the **Date** and **Back into store**, and press **Save**. The message
   says how much to hand back.

Money goes back only for things paid for at the counter. Something added to
the fees, or paid through the fees, can only be changed for another size
(marked **Exchange only**).

## Send things back to the shop

1. On **Store → Returns**, choose **Back to the shop**.
2. Press **Return to a shop**.
3. Choose the **Shop** and type the **Shop’s return slip or bill number**.
4. Check the **Date** and **From store**, add the **Items going back**, and
   press **Save**. The stock goes down.

## Damaged or lost

1. Go to **Store → Damaged or lost**.
2. Press **Damaged or lost (Kharab)**.
3. Under **When and where**, check the **Date** and **Store**.
4. Add the items and how many.
5. Under **Why**, pick a **Reason** for each item. Use **Same reason for every
   item** to fill them all at once.
6. You can add a **Photo (optional)** and a **Note (optional)**.
7. Press **Save**. Small amounts go off the stock at once.
8. If the value is above the limit in store settings, the form shows **Above
   the limit** and the button says **Send to be passed**. The entry then waits
   on Pass or refuse, and no stock moves until it is passed.

The list below shows each entry's status: **Done**, **Waiting to be
passed**, **Refused** or **Corrected**.

## Count the stock

Count each store at least once a year — in March, before the year closes.
**Accounts → Year-end** shows **Store count done** as *Check* until every
store that holds stock has a count passed on or after mid-February (45 days
before 31 March). It is only a reminder: the year can still be closed.

1. Go to **Store → Stock count** and press **Start a count**.
2. Choose **Which store** and the **Date**, and press **Start counting**. The
   sheet lists everything the store should have right now.
3. Count with the store shut. Anything given out or received while you count
   makes the difference wrong.
4. Type what you find in **Counted** on each line. Use **Find an item**, the
   category list, or **Not counted yet** to find lines. Tick **Hide the
   computer’s figures while counting** for a fair count.
5. Press **Save progress** to carry on later. The count shows on the list
   with **Carry on counting**.
6. When a line is **Counted differently**, count again, or write **Why it
   differs**. Press **Only differences** to see just those lines.
7. Press **Send to be passed**. Nothing in the stock changes until it is
   passed.

## Pass or refuse

<!-- ability: inventory.approve -->

Damaged or lost entries above the limit, and stock counts, wait here.

1. Go to **Store → Pass or refuse**. **Waiting for you** lists them.
2. Press **Review** on a row. The side panel shows the items, why, the value,
   and the photo (**Open the photo**). For a count it shows **Computer**,
   **Counted** and **Difference** for each item.
3. Lines marked **Moved since the count began** had stock in or out while
   counting. Their difference may be off.
4. Press **Pass**. A damaged or lost entry is taken off the stock. A count
   puts the stock right to match what was counted.
5. Or press **Refuse**, write **Why?**, and confirm. Nothing in the stock
   changes. A refused count stays on the record, and the store can be counted
   again.

## Things that go wrong

- **"Only … of “…” are still out with them."** — you typed more than is out
  with that person.
- **"This was given to a member of staff. Choose “From staff”."** / **"This was
  given to a department …"** — pick the right one in **Staff or department**.
- **"One return is from one person or one department."** — enter the others
  separately.
- **"Put how many came back against at least one thing."** — fill at least one
  box.
- **"This was added to the fees, so no money is handed back here."** —
  exchange the size, or correct the sale on **Store → All entries**.
- **"Exchange it for another size of “…” only."** — for something else, take
  it back and sell the new thing.
- **"“…” sells at … but this was sold at …"** — the price is not the same.
  Take it back and sell the new size instead.
- **"Choose the shop it goes back to."** — pick the **Shop**. No shops yet?
  Accounts adds them.
- **"Choose why it is damaged or lost."** — every item needs a reason.
- **"Only … of … can be marked damaged or lost: … more are in an entry
  waiting to be passed."** — part of the stock is already in a waiting entry.
- **"A count of … is already going on. Finish or refuse it first."** — one
  count per store at a time. Open it with **Carry on counting**.
- **"Nothing has been counted yet. Type what was found first."** — fill
  **Counted** before sending.
- **"This count has been sent to be passed and cannot be changed."** — wait
  for it to be passed or refused.
- **"… The stock is no longer there - something else used it after this was
  entered."** — refuse this one, and enter Damaged or lost again for what is
  really left.
- **"… Something used this stock after the count was taken."** — refuse the
  count and count the store again, with the store shut.
- **No Pass or refuse menu** — it needs the *Pass or refuse store entries*
  permission. Ask the admin.
