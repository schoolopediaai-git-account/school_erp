---
module: M19
title: Store reports — stock, buying, giving, selling and losses
roles: [super_admin, admin, principal, store_keeper, accountant]
abilities: [inventory.view, inventory.reports]
screens:
  - /inventory/reports
keywords:
  - store reports
  - stock report
  - stock value
  - low stock report
  - running low
  - item history
  - one item's story
  - bought register
  - given out register
  - sold register
  - department use
  - damaged report
  - lost report
  - not moving
  - not moved
  - still out
  - pdf
  - excel
  - stock ki report
  - kitne ka maal hai
  - kya kharida
  - kisko diya
  - kya becha
  - kaun sa department kitna use karta hai
  - nuksaan kitna hua
  - pada hua saamaan
  - kiske paas kya hai
audience: store, office, principal
---

# Store reports

Every store report works the same way: pick a report, pick the dates, and
look at it on screen, or download it as a PDF or an Excel file. Click a line
or a total to see the entries behind it.

Money figures (the value of the stock, what it cost, what was spent) show
only to people with the **Store reports** permission - the principal, the
admin and the accountant. A store keeper sees the same reports with
quantities only, on the screen and in the files.

## The reports

| Report | What it tells you |
|---|---|
| Stock now | How much of each item there is, in which store, and its value |
| Running low | What is at or below its **Remind me below** number, how short it is, and the cost to fill up |
| One item's story | Every time one item came in or went out, and with whom |
| Bought | What was bought, from which shop, and what was spent |
| Given out | What each department or member of staff was given |
| Sold to students | What students bought - paid now, added to fees, or money given back |
| What each department used | What each department was given, less what came back |
| Damaged or lost | How much was lost, and why |
| Not moved | Things in stock that have not moved for 90, 180 or 365 days |
| Still out with staff | Who has lab or sports things that must come back, and which are late |

On a phone the report names are shorter: Stock, Low, One item, Bought, Given,
Sold, Used, Damaged, Not moved, Still out.

## See a report

1. Go to **Store → Store reports**.
2. Pick the report you want from the row of names at the top.
3. Choose the dates with **From** and **To**, or pick **Any month**. Or press
   **Today**, **This month**, **Last month** or **This year** (April to
   March).
   - **Stock now** and **Not moved** show the stock on one day - pick the
     **As on** date.
   - **Running low** and **Still out with staff** always show today. Dates do
     not change them.
4. Narrow it by **Store** (when the school has more than one) and
   **Category**. For **One item's story**, pick the **Item**, and a **Size**
   if you want one size only. For **Not moved**, pick how long under **Not
   moved for**.
5. The report shows on the screen, with its main figures on top.
6. Click a line or a total to see the entries that make it up. Press **See on
   All entries** to see them all on **Store → All entries**.

## Save or print a report

1. Open the report and set the dates and filters.
2. Press **Download PDF** to print it or keep it as a file.
3. Press **Download Excel** to work with the figures in a sheet.

The PDF and the Excel file hold the same report, with the same dates and
filters. The screen shows 100 lines a page; the files hold every line.

## Quick answers without a report

- **How much is left of an item?** — **Store → Stock**. Click the row to see
  its **Recent movements**.
- **What did we get or give today?** — the **Entries today** tile on
  **Store → Stock**, or **Store → All entries** with **Today**.
- **What must we buy for the sets still to give?** — **Store → What to
  order**.
- **Who has lab or sports things?** — **Store → Returns**, under **Still
  out**.

## Things that go wrong

- **No value or money columns** — they need the *Store reports* permission.
  Ask the admin on **Settings → Permissions**.
- **A figure looks wrong** — click it to see its entries. A wrong entry is
  fixed with **Correct a mistake** on **Store → All entries**, never by
  deleting it. Both entries then show in the report.
- **"Nothing to show"** — widen the dates, or press **Clear filters** to clear
  the store and category.
- **"Pick an item to see every time it came in or went out."** — on **One
  item's story**, choose the item first.
- **"Nothing is running low. Only items with a “Remind me below” number are
  checked."** — set **Remind me below** on the item in **Store → Store
  setup** if you want it checked.
- **A damaged or lost entry is missing** — it may still be waiting to be
  passed. The report says "Entries still waiting to be passed are not counted
  until they are passed." It counts only after it is passed on
  **Store → Pass or refuse**.
