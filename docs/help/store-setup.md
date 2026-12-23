---
module: M19
title: Store setup — items and sizes, categories, units, stores, sets, settings and starting stock
roles: [super_admin, admin, principal, store_keeper]
abilities: [inventory.entry, inventory.settings]
screens:
  - /inventory/setup
  - /inventory/opening-stock
keywords:
  - store setup
  - add item
  - new item
  - item size
  - uniform size
  - category
  - unit
  - box of 10
  - dozen
  - add store
  - lab store
  - set
  - uniform set
  - book set
  - kit
  - store settings
  - remind me below
  - starting stock
  - opening stock
  - excel upload
  - entry numbers
  - item kaise banaye
  - naya item
  - size kaise daale
  - uniform ka set
  - pehli baar ka stock
  - excel se stock
  - shuru ka stock
  - kam stock par yaad
audience: store, office, principal
---

# Store setup

Do this once, before the first entry. Tell the ERP what the school keeps
(items), what they are counted in (units), where they are kept (stores), and
how the store works here (settings). Then load what each store already holds
with **Starting stock**.

Common units (pcs, box, dozen, kg …), some categories (Stationery, Uniform,
Books …) and a Main store are ready on day one. Change them any time.

Nothing here is ever deleted for good. **Remove** (the red button inside the
form) only hides it, and its history stays.

## Add an item

1. Go to **Store → Store setup**. The **Items** tab opens.
2. Press **Add item**.
3. Type the **Name** (for example "Copy 100 pages" or "School shirt") and
   choose what it is **Counted in** (pcs, kg …). Only these two are needed.
4. You may also choose a **Category** and type your own short **Code**.
5. For uniforms, shoes and the like, add **Sizes**. Type one size, or many
   with commas (26, 28, 30), and press Enter or **Add size**. Stock is then
   counted size by size. Leave it empty if the item has no sizes.
6. Under **Rates and reminder**, you can fill **Buying rate**, **Selling rate**
   (only if the school sells it to students) and **Remind me below** — the
   item shows as low stock when it falls under this number.
7. Under **More**, switch on **It comes back after use** for things like a
   microscope or a cricket bat. Leave it off for things that get used up, like
   chalk.
8. Press **Save item**.

To change an item, press **Edit** on its row and then **Save changes**.
Switch off **In use** to stop it showing on new entries. It keeps its stock
and history.

## Add a category, a unit or a store

1. Go to **Store → Store setup** and open the **Categories**, **Units** or
   **Stores** tab.
2. Press **Add category**, **Add unit** or **Add store**.
3. For a category, type the **Name** and press **Save category**.
4. For a unit, type the **Short name** (pcs, box) and **Full name**. If it is
   a pack, like a box of 10 pcs, answer **Is it a pack of another unit?**:
   choose what it is **Counted in** and how many it holds. Switch on **Can be
   counted in parts** for things like 1.5 kg. Press **Save unit**.
5. For a store, type the **Name** (Main store, Lab room), choose who is **In
   charge**, and press **Save store**.

A pack, like a box, can be typed on Stock in. The stock is still counted in
the plain unit (pcs).

A school starts with one store. To add more, the **Several stores** setting
must be on (see Settings below).

## Make a set

<!-- ability: inventory.settings -->

A set puts many items on a sale with one tap — for example "Class 5 uniform
set" with shirt, pant, tie and belt.

1. Go to **Store → Store setup** and open the **Sets** tab.
2. Press **Add set**.
3. Type the **Name** and choose the **Class** (or **Every class**). A set for
   a class is offered first when selling to a student of that class.
4. If parents pay for the set with the fees, choose it in **Paid through fee
   head (optional)** — for example "Uniform + Books". Once that fee is paid at
   Collect fees, the student shows on **Store → Still to give**. Leave it
   empty if the set is only sold at the counter.
5. Under **Items in the set**, add each item and how many. Do not choose a
   size here — the size is chosen when it is sold or handed over.
6. Press **Save set**.

## Change how the store works — Settings

<!-- ability: inventory.settings -->

1. Go to **Store → Store setup** and open the **Settings** tab.
2. Press **Change settings**.
3. **Must be passed above** — a damaged or lost entry worth more than this
   amount waits for the principal to pass it. 0 means every one waits.
4. **Several stores** — switch on if stock is kept in more than one place.
   **Usual store** is chosen first on Stock in and Stock out.
5. **The school sells items to students** — switch on to use Sell to a
   student. **A sale can go on the student’s fees** — switch off if every
   sale must be paid on the spot.
6. **Hand items over only when fully paid** — for sets paid through the fees.
   On: the child gets the set only when that fee is fully paid. Off: on the
   first payment.
7. **Staff can ask the store for items** — teachers can send a request from
   **Store → Ask for items**.
8. **Entry numbers** — the letters each kind of entry's number starts with.
   A change applies to the next entry only.
9. Press **Save settings**. The message says *Store settings saved. They
   apply from the next entry.*

## Load the starting stock from Excel

<!-- ability: inventory.settings -->

Use this once, on the day you start, to bring in what each store already
holds.

1. Go to **Store → Starting stock**.
2. Press **Download the sheet**. It already lists your items, with the columns
   Item, Size, Category, Unit, Store, Quantity and Rate.
3. Type how many you have on each line. Leave a line blank if you have none —
   blank lines are simply left out.
4. A new item can go on a line of its own: write its name and unit. Its unit
   and category must already be on Store setup.
5. Leave **Store** blank for the store chosen on the page, or write another
   store's name.
6. Back on the page, choose the **Store, where the Store column is blank**
   and the **Date of the stock**. Choose the file and press **Check the
   sheet**.
7. Nothing is saved yet. Look at **Lines ready**, **New items**, **Left
   blank** and **Lines to fix**.
8. If some lines need fixing, press **Download rows not imported (Excel)**.
   The file has your sheet's columns and a last column, **Why not imported**.
   Fix the lines in that file and upload it again later.
9. Press **Save … good lines**, then **Save** in the box that asks *Save this
   starting stock?*. A big sheet keeps saving by itself — you can leave the
   page.
10. Wrong file? Press **Throw this sheet away** instead.

Starting stock is set only once for an item in a store. After that, use
**Store → Stock in** to add more, or **Store → Stock count** to correct it.

## Things that go wrong

- **"There is already an item called “…”, or with that code."** — use another
  name or code, or edit the item that is there.
- **"“…” is still in stock. Give it out or mark it damaged or lost first."** —
  an item with stock cannot be removed. Switch off **In use** instead.
- **"Size … is still in stock, so it cannot be taken off."** — give it out or
  mark it damaged or lost first.
- **"This item already has stock entries in “…”, so its unit cannot change."**
  — make a new item with the right unit.
- **"Count the item in a plain unit, such as pcs. Boxes can still be typed on
  Stock in."** — pick pcs, not box, as what the item is counted in.
- **"Items are still in “…”. Move them to another category first."** — edit
  those items before removing the category.
- **"“…” still holds stock. Move it to another store first."** — use Stock out
  → **Move to another store**, then remove the store.
- **"This school keeps one store. Switch on “Several stores” in store
  settings to add another."** — turn the setting on first.
- **"“…” is in the set twice. Put the total on one line."** — one line per
  item in a set.
- **"Each kind of entry needs its own starting letters …"** — two kinds of
  entry have the same letters. Change one.
- **"The first row must name the columns …"** — start again from the sheet
  you download with **Download the sheet**.
- **"“…” has no size “…”. Add it on Setup first."** — add the size to the
  item on Store setup, then upload the lines again.
- **"“…” comes in sizes (…). Write the size."** — fill the Size column.
- **"Unit “…” is not set up. Add it on Setup first."** / **"Store “…” is not
  set up."** — add it on Store setup, or fix the spelling in the sheet.
- **"“…” already has stock entries in …, so its starting stock cannot be set
  again."** — use Stock in to add more, or a stock count to correct it.
- **"Another starting stock sheet is still saving."** — wait for it to finish,
  then save this one.
- **"Saving starting stock needs the “Stock in / Stock out” permission as
  well."** — ask the admin on **Settings → Permissions**.
- **No Settings tab, or no Add set button** — these need the *Starting stock
  and store settings* permission. Ask the admin.
