---
module: M19
title: Store stock — see the stock, Stock in, Stock out and All entries
roles: [super_admin, admin, principal, store_keeper, accountant]
abilities: [inventory.view, inventory.entry]
screens:
  - /inventory
  - /inventory/stock-in
  - /inventory/stock-out
  - /inventory/entries
keywords:
  - store
  - stock
  - stock in
  - stock out
  - all entries
  - running low
  - low stock
  - out of stock
  - bill
  - shop bill
  - slip
  - print slip
  - give to department
  - give to staff
  - move to another store
  - correct a mistake
  - wrong entry
  - maal aaya
  - maal diya
  - stock kaise dekhe
  - kitna bacha hai
  - saamaan kitna hai
  - bill kaise chadhaye
  - saamaan diya
  - parchi
  - galti sudhaaro
  - galat entry
  - entry kaise mitaye
audience: store, office, principal
---

# Store stock

The store keeps a count of every item: what came in, what went out, and what
is left. You never type the stock by hand. Each **Stock in** adds to it, each
**Stock out** takes from it, and the **Stock** page shows what is left.

Before the first entry, the items must be on **Store → Store setup**.

## See what is in the store

1. Go to **Store → Stock**.
2. The tiles on top show **Items**, **Running low** and **Out of stock**.
   People with the Store reports permission also see **Stock value**.
3. A second row of tiles shows what needs doing: **Waiting to be passed**,
   **Still out past due date**, **Still to give** and **Entries today**. Click
   a tile to open that list.
4. Use **Search** (item name, code or size), **Store** and **Category** to
   narrow the list. Tick **Low stock only** to see only what is running low.
   Click **Running low** on the tile to do the same.
5. Items that are low come first, in red, with a **Low** label. "Low" means
   the stock is at or below the **Remind me below** number set on the item.
6. Click a row. A side panel shows **In stock**, **Remind below** and
   **Recent movements** — every time the item came in or went out.
7. **Export to Excel** downloads the list you see.

## Stock in — things that came into the store

1. Go to **Store → Stock in**.
2. Press **Stock in (Maal aaya)**. A side panel opens.
3. Under **The bill**, choose the **Shop**. If you paid cash and have no shop,
   leave it on **No shop (cash)**.
4. Type the **Bill number**. Check the **Date** (today is filled in). If the
   school has more than one store, choose the **Store**.
5. Under **Items**, type two letters of the item name or code and pick it. If
   it has sizes, **Choose the size**.
6. Type **How many**. The **Rate** fills in from the last time you bought it.
   Change it if the bill says something else. The **Total** adds up by itself.
7. Item not on the list? Press **New item**, type the **Name**, choose what it
   is **Counted in**, and press **Add item**. It is added without leaving the
   page.
8. Under **Bill photo and notes**, you can add a **Photo or PDF of the bill**
   (a phone photo is fine) and **Notes**.
9. Press **Save**. The message says *… saved. Stock is up.* The panel stays
   open and empty for the next bill. Press **Done** when you finish.

Today's bills show under **Entered today**. Click a number to open it on All
entries.

## Stock out — give things to a department or a member of staff

1. Go to **Store → Stock out**.
2. Press **Stock out (Maal diya)**.
3. Under **What are you doing?**, choose **Give to department / staff**.
4. Check the **Date** and the store.
5. Under **Who gets it**, choose **A department** and pick the
   **Department**, or **A member of staff** and type two letters of the name.
6. Add the items and **How many**, the same way as on Stock in. Each line
   shows *In stock: …* so you know how much is there.
7. For things that come back, like lab or sports items, fill in **Back by**
   — the date they are due back. They then show on **Store → Returns**
   under **Still out**.
8. Add a **Note** if you like and press **Save**.
9. Press **Print slip**. The person who takes the things signs it.

Today's slips show under **Given out today**, each with **Slip** to print it
again.

## Move stock to another store

This is only there when the school keeps more than one store.

1. On **Store → Stock out**, press **Move to another store** (or choose it
   under **What are you doing?**).
2. Choose the **From store** and the **To store**.
3. Add the items and **How many**, then press **Save**. The message says
   *… saved. Stock moved.*

## Find any entry — All entries

1. Go to **Store → All entries**.
2. Pick the dates: **Today**, **This month**, **All dates** or **Choose
   dates**.
3. Use **Search** (entry number, shop, bill number or student), **Kind** (Stock
   in, Stock out, sale, return …) and **Store** to narrow the list.
4. Press **Open** on a row to see everything in it: the items, who entered
   it, the shop or the person, the bill photo, and the status.

The status of an entry can be **Done**, **Waiting to be passed**, **Refused**,
**Corrected** or **Correction**.

## Correct a mistake

An entry is never deleted. This keeps the stock right and shows who did what.
To undo a wrong entry, the ERP makes an opposite entry. Both stay on the list:
the old one is marked **Corrected**, and the new one is marked **Correction**.

<!-- ability: inventory.entry -->

1. Go to **Store → All entries** and **Open** the wrong entry.
2. Press **Correct a mistake** at the bottom of the side panel.
3. Read what will happen. Under **Why is it wrong?**, write a few words, such
   as "wrong rate" or "bill entered twice".
4. Press **Correct the entry**. The message says *… corrected. … puts the
   stock back as it was.*
5. If part of the entry was right, enter that part again with Stock in or
   Stock out.

## Things that go wrong

- **"Only … in stock."** / **"None in stock."** — stock can never go below
  zero. Give out less, or bring the stock in first with **Stock in**.
- **"Choose the size."** — the item comes in sizes. Pick one on each line.
- **"Add at least one item."** — an entry needs at least one line.
- **"Choose the department or the member of staff it is given to."** — on
  Stock out, say who gets the things.
- **"Choose a different store to move it to."** — the From and To store are
  the same.
- **"The return date cannot be before the entry date."** — fix the **Back by**
  date.
- **"The date cannot be in the future."** — use today or an earlier date.
- **"Attach a photo or a PDF of the bill."** — the bill file must be a photo
  (JPG, PNG) or a PDF, up to 10 MB.
- **No shops in the Shop list** — Accounts adds the shops. Until then, save
  the bill as **No shop (cash)**.
- **"You do not have permission to add items."** — you cannot use **New
  item**. Ask the admin to add the item on Store setup.
- **"There is only one store. Add another on Store setup to move stock
  between them."** — moving needs two stores. The **Several stores** setting
  must be on.
- **"Only … of … are left in the store, and this correction takes back …"**
  — the things from this entry were already given out. Correct the entries
  that gave them out first.
- **"… has already been corrected."** — it was undone before. Nothing more to
  do.
- **"… is waiting to be passed and has moved no stock. Refuse it instead."**
  — this entry has not touched the stock yet. Refuse it on **Store → Pass or
  refuse**.
- **"… is itself a correction. Enter the stock again instead."** — you cannot
  undo a correction. Make a fresh Stock in or Stock out.
- **"Accounts did not take this entry …"** — usually the month is locked in
  Accounts. Once the month is open, ask the admin to send it to Accounts again.
- **"Correcting an entry needs the “Stock in / Stock out” permission."** — ask
  the admin for the permission on **Settings → Permissions**.
