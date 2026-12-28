---
module: M08
title: Fee dues and the fee collection report — who owes what, and what came in
roles: [super_admin, admin, principal, accountant]
abilities: [fees.dues]
requires: [fee-setup]
screens:
  - /fees/dues
  - /reports/fees/collection
  - /fees/students/{student}
keywords:
  - fee dues
  - dues
  - outstanding
  - pending fees
  - balance
  - defaulters
  - defaulter list
  - overdue
  - aging
  - 90 days
  - fee collection report
  - collection report
  - daily collection
  - day collection
  - monthly collection
  - receipts list
  - cash collected
  - payment mode
  - export fee collection
  - fee record
  - baki fees
  - bakaya fees
  - kiski fees baki hai
  - fees kisne nahi di
  - defaulter list dikhao
  - aaj ka collection
  - aaj kitni fees aayi
  - mahine ka collection
  - fee collection report dikhao
  - concession in collection report
  - waive off in collection report
  - receipts and relief
  - relief only
  - fees settled
  - collection report mein concession
  - collection report mein waive off
  - waive off bhi dikhao
  - concession bhi dikhao
  - sirf receipt dikhao
  - rte dues
  - rte defaulter
audience: accounts, principal
---

# Fee dues and the fee collection report

Two read-only screens. **Student fees → Fee dues** answers *who owes what, and for
how long*. **Reports → Fee collection** answers *what came in between two
dates* — the day's takings a cashier hands over, or the month an accountant
closes. Both work on fees assigned on **Student fees → Fee setup**; with nothing
assigned they show nothing.

## See who owes what

1. Go to **Student fees → Fee dues**. It opens on **All dues**: every student with a
   balance, including instalments not yet due.
2. The list shows each student's **Class**, **Oldest due** date, **Age** (how
   late, or *Not due yet*), how many bill **Lines** are open, and the
   **Balance**. The total for the list is at the top right.
3. Narrow it with the filters (see *See the report — Fee dues* below).
4. Click a row (or **Actions → Show lines**) to see its instalments — each
   head, instalment, due date and balance — without leaving the list. Paid
   instalments are listed too, with a **Paid** badge. Click the row again (or
   **Hide lines**) to close it.
5. **Actions → Collect** opens the student at the counter. <!-- step-ability: fees.collect -->
6. **Actions → Print demand slip** opens, in a new tab, the student's fee
   demand slip for every unpaid fee on the row (only the late ones on
   **Defaulters**). For some instalments only, open **Show lines**, tick them
   and press **Print demand slip** above the lines. See *Print a fee demand
   slip for parents* below. <!-- step-ability: reports.fees.demand-slip -->
6. Click a student's name to open their full fee record: every charge,
   concession, fine and payment for the session, and their receipts.

## See the defaulters, by how late they are

1. On **Student fees → Fee dues**, press **Defaulters** at the top right. Only money
   that is actually late is listed.
2. The four boxes on top are the aging bands — **0-30 days**, **31-60 days**,
   **61-90 days** and **90+ days** — each with the amount and how many students.
3. Click a band to list only the defaulters in it. Click the same band again to
   let go of it.
4. Use **Actions → Show lines** on a row to see which instalments are late.

Late fees are posted nightly, and again whenever money is taken, so a balance
can grow overnight.

## RTE students in the dues

The instalments marked as paid by the government for an RTE student (on
Collect fees) are never a due: they are
left out of **All dues**, **Defaulters**, the aging bands and every balance,
and never get a late fee. An RTE student appears here only for what RTE does
not cover (transport, say, or a month nobody ticked). What the government owes is on **Student fees → RTE
claims**. <!-- step-ability: fees.rte -->

## See the report — Fee dues

Every filter on **Student fees → Fee dues**, and what it does:

- **All dues / Defaulters** — everyone with a balance, or only money already
  past its due date.
- **Aging bands** (**0-30**, **31-60**, **61-90**, **90+ days**) — counted from
  each student's oldest unpaid due date. Clicking a band switches to
  **Defaulters** in that band. The bands always count everything overdue under
  the chosen class, section and search, so they do not empty when you pick
  one.
- **Search** — a student's name or admission number.
- **Class** — one class (*Every class* for all).
- **Section** — one section. Changing the class clears it.
- **At least** — hides balances under this amount, e.g. 1000 to skip small
  leftovers.
- **Clear filters** — appears once any filter is set; resets them all.
- **Sorting** — click the **Student**, **Class**, **Oldest due** or
  **Balance** heading to sort; click again to reverse. The list opens in class
  order.

The filters are kept in the page address, so a filtered list can be
bookmarked or sent to somebody with the same permission. The whole list is on
one page. Fee dues has no export; for a spreadsheet of who carries which fees
and what is due, use **Export to Excel** on **Student fees → Fee setup → Who pays
what**. <!-- step-ability: fees.setup -->

## Print a fee demand slip for parents

A demand slip tells a parent which fees to pay and by when. Print it from
**Reports → Fee dues report** or **Reports → Fee defaulters report**.
<!-- step-ability: reports.fees.demand-slip -->

1. Open the report and narrow the list with the filters (class, section, due
   dates or a name).
2. Tick the unpaid fees to put on the slip, or press **Select all** to
   take the whole list, not only the page on screen.
   Fees already paid are not on the list, so they cannot be ticked.
3. Press **Print demand slip**. The print view opens in a new tab. Press
   **Print**, or save it as a PDF. **Close** closes the tab.

Each student gets one A4 page (landscape) with three same copies side by side,
one each for the parent, the school and the bank. Every copy shows:

- The school header. For a student of the second school it is that school's
  header.
- **Fee period**: from the first ticked instalment's month to the month
  before the next instalment falls due. The last instalment runs to the end
  of the session.
- **Date** (today) and **Last date**: the first day, today or later, on which
  a ticked fee is still free of a late fee. If every ticked fee is late
  already, it is today.
- Admission no., class and section, the student, the father (or mother) and
  the parent's mobile.
- Each ticked fee on its own line, then **Net payable**, **Late fee (as of
  today)** and **Total**.
- Blank lines for the cheque or DD number, the cheque date, the bank and
  branch, and the depositor's sign.
- A barcode of the admission number and the total in rupees, for example
  *SJPS-10906-11259*.

All the ticked fees of a student are on that student's one slip: three unpaid
instalments are three lines on it. You can print for up to 1,000 students at a
time. Nothing is saved; print again
at any time for the figures as they stand that day.

## See the report — Fee collection

1. Go to **Reports → Fee collection**. It opens on this month.
2. Set the filters (below). The figures and the list follow at once.
3. Read the four figures on top: **Collected** (with the number of receipts),
   **Fees**, **Late fee** and **Advance held**. If any receipts in the range
   were cancelled, the last box says how many — they are not counted.
4. Under them, a second row headed **Relief given - not money, not in
   Collected** shows **Concessions** (from the list and at the counter),
   **Waive off** (fees and late fees), **Total relief** and **Fees settled**
   (collected + relief). Relief is never added into **Collected**. The link
   **See the concessions and waivers report** opens that report for the same
   dates and class.
5. **By mode** (Cash, UPI, Cheque …) gives each mode's receipts and
   total, to check against the cash drawer and the bank. **By class** shows
   only when no class is chosen. Both count money only.
6. The list shows, by date, every receipt and every concession or waive off.
   The **Type** tag on each line says which it is: **Receipt**,
   **Concession**, **Concession at counter**, **Waive off — fee** or
   **Waive off — late fee**. Relief lines sit on a lighter band; their amount
   is in italics in the **Relief** column, never in **Collected**, and they
   show the fee head and instalment, the reason and who gave it. Mode, Fees,
   Fine and Collected show "—" on a relief line.
7. Under the table, **Receipts - collected (all pages)** totals the money, and
   one line for each kind of relief plus **Total relief** totals the relief —
   kept apart. On a phone each line is a card with its type tag above the
   student's name.
8. Click a **Receipt no** to open the receipt PDF in a new tab. <!-- step-ability: fees.collect -->
9. Click a student's name to open their fee record.
10. Press **Export to Excel** (top right) to download every matching line —
    all pages, not just the one on screen — with the same filters. The first
    sheet has a **Type** column and a separate **Relief (not cash)** column,
    with **Total collected** and **Total relief** on their own lines; the
    **Summary** sheet lists collected and relief apart.

Every filter, and what it does:

- **From** and **To** — the receipt dates to include, both days counted. Today
  for both gives the day's collection. Dates entered the wrong way round are
  read the right way round.
- **Class** — receipts of students in one class (*All classes* for all).
- **Section** — one section of that class. It opens only after a class is
  chosen (*Pick a class first*).
- **Payment mode** — one mode only (*Every mode* for all). It narrows receipts
  only: relief has no mode, so it stays listed.
- **Show** — **Receipts and relief** (the default), **Receipts only** or
  **Relief only**. Concessions and waive offs follow the dates, class and
  section; a concession or waive off that was later reversed is not listed.
- **Show cancelled receipts** — off by default. Ticked, cancelled receipts are
  listed too, struck through and marked *Cancelled*, but they are still left
  out of every total.
- **Rows a page** — 25, 50 or 100 receipts on each page.
- **Clear filters** — back to this month, every class and mode, cancelled
  hidden, receipts and relief shown.

The filters are kept in the page address, so a report can be bookmarked — for
example the same view every month-end.

## Things that go wrong

- **"Nothing outstanding" / "Nobody is late"** — try a wider filter (clear
  **At least**, the class or the band), or check that fees have been assigned
  on **Student fees → Fee setup → Assign fees to students**.
- **"No receipts in this range"** (or *No receipts, concessions or waive offs
  in this range*) — check **Show**, widen the dates or clear the filters.
  Check **From** and **To** are in the right month.
- **A student paid but still shows a balance** — a late fee may have been added
  since, or the payment went to the oldest instalment first. Press **Actions → Show lines**,
  or open the student's fee record to see every entry.
- **The Fee collection total does not match the drawer** — cancelled receipts
  are left out of every total; tick **Show cancelled receipts** to see them.
  Check **By mode** for cheques and UPI that are not cash. Concessions and
  waive offs are never in **Collected** — pick **Show → Receipts only** to
  hide them from the list.
- **Clicking a receipt number says you do not have permission** — opening a
  receipt needs the Collect fees permission; the report itself only needs Fee
  dues.
- **The figures are for the wrong year** — Fee dues reads the session chosen
  at the top of the page. Switch the session there.
- **An RTE student is on the defaulter list for tuition** — those instalments
  are not on RTE: press **Govt pays (RTE)** on those rows on Collect fees.
- **A student's quarter shows as three monthly bills** — the parent was moved
  to **Pay monthly** on Collect fees. Each month is due on its own date.
- **There is no Print demand slip button or no ticks** — it needs the *Print
  fee demand slip* permission, listed under Fee dues report on **Settings →
  Permissions**. Accountant, admin and principal have it to start with.
- **The late fee on the slip is out of date** — it is worked out on the day
  you print. Print the slip again.
- **The menu item is missing** — both screens need the *Fee dues* permission,
  given on **Settings → Permissions**.
