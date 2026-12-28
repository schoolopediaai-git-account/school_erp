---
module: M08
title: Collect fees — taking a payment at the counter, the receipt, and waiving off
roles: [super_admin, admin, principal, accountant]
abilities: [fees.collect]
requires: [fee-setup]
screens:
  - /fees/collect
  - /fees/receipts/{receipt}
  - /fees/students/{student}
keywords:
  - collect fees
  - fee collection
  - take payment
  - fee payment
  - receipt
  - print receipt
  - fee receipt
  - part payment
  - advance
  - credit
  - cheque
  - upi
  - cash
  - waive off
  - waive fine
  - late fee waive
  - lower late fee
  - pay now
  - cancel receipt
  - wrong receipt
  - fees kaise jama kare
  - fees jama karna
  - fees lena
  - fees kaise le
  - receipt kaise nikale
  - receipt print
  - fine maaf karna
  - late fee maaf
  - receipt cancel kaise kare
  - rte
  - rte student
  - rte covers
  - paid by govt
  - government pays
  - rte bachche ki fees
  - rte fees kaise mark kare
  - sarkar kaunsi fees degi
  - pay monthly
  - monthly installment
  - monthly instalment
  - quarter to monthly
  - quarterly to monthly
  - quarter ko monthly
  - quarter ko mahine mein todna
  - sibling monthly
  - brothers and sisters monthly
  - undo monthly
  - back to quarterly
  - monthly kaise kare
  - wapas quarterly
  - concession at counter
  - give concession
  - collect karte waqt concession
  - fees mein chhoot
  - discount at counter
  - fees discount
  - chhoot kaise de
  - collect fees in order
  - fees in order
  - instalment order
  - serial wise fees
  - pay first instalment first
  - cannot take instalment
audience: accounts
---

# Collect fees

**Student fees → Collect fees.** The counter: find the student, see what is owed,
take the payment and print the receipt. The fees and the late fees are worked
out from the fee setup. You tick the months being paid and type the amount;
a concession or a waive off is typed in the side panel, under the amount.

Fees must be set up and assigned to the student first (**Student fees → Fee
setup**). A student with nothing assigned shows *No fees are assigned to this
student this session.*

## Find the student

1. Go to **Student fees → Collect fees**.
2. Type in **Student** — a name, admission number, or a mobile number (the
   student's or a parent's). Two letters are enough to start the list.
3. Or choose a **Class**, and then a **Section**, to list that class without
   typing — useful when taking one class's fees in turn. **Section** opens
   only after a class is chosen. **Fee status** narrows the list to *Full
   payment done*, *Some instalments due* or *Full due (nothing paid)*.
4. **Clear** empties the search and the filters.
5. Click a student's row (**Details →**) to open the side panel on **Assigned
   fees & dues** (a read-only report of what is charged, paid and owed), or
   press **Collect** on the row to open it ready to take a payment.

The list stays behind the side panel; close the panel and you are back where
you were.

Click a student's name (or photograph) in any side panel to open their record
in a new tab — the panel you are in stays open.

## Take a payment and print the receipt

<!-- ability: fees.collect:add -->

1. Find the student and press **Collect** on their row (or the **Collect** tab
   in the side panel).
2. The cards on top read as the sum: **Assigned**, **Concession**, **Waived
   off**, **Paid** and **Outstanding** (with how much of it is overdue).
3. Check the **Date** under **Take the payment**. It is today unless you
   change it. The late fees and the days late are worked out to this date, so
   for a payment taken on an earlier day, change it first.
4. In **Fees assigned**, tick the months being paid now. The tick box in the
   heading (**Tick every month still owed**) ticks them all; **Unselect all**
   clears them. **Collect** stays off until at least one month is ticked.
5. Under **Take the payment**, **Left to pay on the ticked months** shows what
   the ticked months owe. Type the money received in **Amount to pay (₹)**. It
   starts at 0 and is never filled in for you.
6. Fill in how the money comes in:
   - **Mode** (Cash, Cheque, Demand draft, Bank transfer, UPI, Card, Online).
   - **Date**, and a **Remark** if needed.
   - For anything but cash: **Paid into** (the school's bank account) and
     **Reference no.** (cheque, DD, UPI or transaction number).
   - For a cheque or DD: **Cheque / DD bank** as well.
7. Press **Collect & issue receipt**. A box asks **Save this for …?** and shows
   the **Amount to pay**, the **Concession** and the **Waive off** so you can
   check them. Press **Save**, or **Cancel** to change nothing. With all three
   empty, the box says *Nothing will be saved, and no receipt will be issued.*
8. The message says *Receipt … — ₹… collected.* and a **Receipt issued** box
   shows the receipt number. Press **Print receipt**: the receipt opens as a
   PDF in a new tab to print or save.

The amount can be no more than the ticked months owe; tick more months to take
more. Every receipt the student has (the last eight) is listed under
**Receipts** in the side panel, each with **Print**. Cancelled ones are marked
*Cancelled*.

### Part payments

An amount smaller than what the ticked months owe is a part payment. It is
put on the ticked months oldest first, and it goes to the fee, never to the
late fee. The printed receipt shows **Still due (part paid)** with its due
date, and **Next instalment** with its due date and amount.

## Fees are taken in order

<!-- ability: fees.collect:add -->

Most schools take fees **in order**. When **Collect fees in order** is on
(it is on unless the school turned it off in **Fee setup → Settings**), the
list says *Fees are taken in order: previous year first, then instalment by
instalment.*

- **Previous year pending fees** come first, the oldest year first.
- Then this year's instalments, one by one: Instalment 1, then 2, then 3. A
  quarter paid month by month goes month by month.
- Ticking a later month ticks every earlier month that still owes too.
  Unticking a month unticks every month after it.
- Lines of the same instalment — say Tuition 1 and Transport 1 — can be
  ticked in any order.
- Lines that owe nothing do not hold anything back: paid, covered by
  concession or RTE, waived, or written off.
- **Library fines** and **store sales added to the fees** are never held back.
  They can be paid any time.

When the school turns the setting off, any month can be ticked and paid first.

## The late fee

<!-- ability: fees.collect:add -->

A fee paid after its due date has a late fee, shown in the **Fine** column,
with how many days late under the due date.

- A part payment goes to the fee, never to the late fee.
- The late fee is settled only by paying it in full with the fee, or by
  waiving it (see the next section).
- If the amount clears the fee but not the late fee, a box in the middle,
  **Late fee not paid or waived**, stops it and nothing is saved. Either waive
  the fine first, or collect the full amount with the late fee. A smaller part
  payment (less than the fee) is taken as it is.

## Waive a late fee

<!-- ability: fees.waive -->

1. Open the student with **Collect**.
2. On the month with a late fee, press **Waive fine** under the figure in the
   **Fine** column.
3. Type **Why is the ₹… fine waived?** It is required.
4. Press **Waive fine**. The late fee on that month is waived; the fee itself
   is still owed. **Cancel** changes nothing.

## Waive off part of the fees

<!-- ability: fees.waive -->

To give up part of what is owed (not a discount — for that, give a concession,
below):

1. Tick the months, and press **+ Waive off** under the payment details.
2. Type the **Waive off (₹)** and the **Reason**. It is given up on the ticked
   months, oldest first.
3. Type any amount paid now in **Amount to pay**, or leave it at 0 if only a
   waiver is given.
4. Press **Collect & issue receipt**, check the box and press **Save**. With
   nothing paid, no receipt is made; the message says *… Nothing was left to
   pay.*

## Give a concession at the counter

<!-- ability: fees.concession -->

A concession takes part of the fee off for good - it is a discount, and it is
named on the receipt. Paid amounts are never touched, no fee goes below
nothing, and a concession never lowers the late fee. Lines the government pays
(RTE), a quarter made monthly (its months take it instead) and one-off charges
are left out.

1. Tick the months, and press **+ Concession** under the payment details.
2. Type the **Concession (₹)** and the **Reason**. The reason is required, and
   kept with the concession on the student's fee record. It is taken off the
   ticked months, oldest first.
3. Type what is paid now in **Amount to pay**, or leave it at 0 if nothing is
   paid now.
4. Press **Collect & issue receipt**. The box shows the **Amount to pay**, the
   **Concession** and the **Waive off**; press **Save**. The concession and the
   payment are saved together — if either is refused, nothing is saved and no
   money is taken. The message says *Receipt … — ₹… collected, ₹…
   concession*.

If the concession covers everything, nothing is left to pay. No receipt is
made; the message says *₹… concession. Nothing was left to pay.*
<!-- step-ability: fees.collect:add -->

The concession and the waiver together cannot be more than the ticked months
owe; the screen says *The concession and the waiver come to ₹…, but only ₹…
is owed on these fees. Give no more than that.*

A concession that takes one student above ₹5,000 at the counter this session
needs somebody who can approve concessions; anybody else is told to ask the
principal or give less, and the payment is not taken either. Concessions
cannot be given in a closed session.

### Give one from the school's list

To give one of the school's concessions (the Concessions page) instead, press
**Concessions this session** under the payment details. It shows what the
student already has, or *None yet.* Press **Give one from the list** at the
end of that line.

No concession set up on the Concessions page yet? The line shows **Set up
concessions** instead. It opens the Concessions page in a new tab, so the
payment you are taking is not lost. Add the concession there, then come back
and refresh.

1. Pick the **Concession**, shown with its rule, e.g. *Sibling discount —
   ₹10,000.00 a year · Tuition*. The box below says *Saves ₹… on the unpaid
   instalments*. Add a **Note** if you like.
2. Press **Give concession**, read what it will do, and press **Give
   concession** again to confirm (**Cancel** to go back).
3. The dues and the totals update by themselves.

It keeps coming off later instalments until it is revoked on Concessions. A
concession marked as needing approval shows *Waiting for approval* and nothing
comes off until it is approved.

## Mark what the government pays (RTE)

<!-- ability: fees.rte:edit -->

A student admitted under RTE carries an **RTE** badge beside their class, and
a strip above the figures: *Government pays ₹… of ₹… this session · ₹… due so
far · claim Draft*. Which instalments the government pays is set **on the rows
of Fees assigned**, one instalment at a time — all of them, or only some
months. The parent is never asked for an instalment on RTE.

1. Open the student on **Collect fees** (the row, or **Collect**).
2. In **Fees assigned**, find the instalment the government pays. Under its
   status, press **Govt pays (RTE)**. It moves at once: the row shows **Paid by
   govt (RTE)**, a balance of 0 and no fine, and Accounts records it as owed by
   the government (RTE Receivable – Govt).
3. To move several at once, tick their boxes on the left, then press **Mark
   selected as RTE (govt pays)** at the foot of the panel. The dialog says how
   many instalments and how much will move, and how many will be skipped; press
   **Mark as RTE**.
4. An instalment the parent has paid on (fully or in part) shows **Paid by
   parent** and has no RTE button; ticked in a bulk mark, it is skipped and the
   message says so. Refund it on the student's full record first if the
   government is to pay it instead.
5. To give an instalment back to the parent, press **Undo** under it and
   confirm **Give back to the parent**. The parent owes it again and the entry
   in Accounts is reversed.
6. The balance on each line already leaves the RTE part out. Take the
   payment as usual — the receipt shows only what the parent paid.

Instalments billed to the student later are **not** on RTE by themselves: the
strip says *2 new instalments not marked* — mark them if the government pays
them. If the student is taken off RTE on their record, every instalment goes
back to the parent; if they are marked RTE again, mark the instalments again.
Without the RTE claims Edit permission you see what is on RTE but no buttons.
The government's rate per child, which caps each child's claim, is set on
**System → School details**, card **RTE**.

## Pay monthly instead of quarterly

<!-- ability: fees.split -->

For a parent who cannot pay a quarter at once. The quarter is split into one
bill per month, for this student only. The total stays the same, and nothing
already paid is touched.

Example: a quarter of ₹7,500 due on 10 July becomes July ₹2,500 (10 July),
August ₹2,500 (10 August) and September ₹2,500 (10 September).

1. Open the student on **Collect fees**. In the side panel, under the figures,
   press **Pay monthly**. (On the student's full fee record, **Pay monthly**
   is at the top of **Outstanding**.)
2. The **Pay monthly instead of quarterly** panel opens. In **Monthly from
   instalment**, pick the instalment to start from. It and every later one
   are made monthly.
3. Type the **Note** — why this parent pays monthly. It is required, and kept
   for good against your name.
4. If the child has brothers or sisters in the school, tick **Also for
   brothers and sisters: …** to make theirs monthly too. It starts unticked.
5. Check the table: each **Fee** with what is owed **Now** and its due date,
   and the **Monthly** bills it becomes, with their dates and amounts.
6. Press **Save monthly bills**. The message says *Monthly bills made for …
   students.*

The monthly bills fall on the same day of each month as the quarter's due
date. When the amount does not split evenly, the last month takes the rest
(₹1,000 becomes ₹333, ₹333 and ₹334). Late fee, dues lists and receipts follow
the new monthly dates.

What is never made monthly:

- an instalment that is fully paid — a part-paid one has only its balance split
- a fee charged once (admission fee)
- a fee that is already monthly
- an RTE student's fees — the government pays them
- an instalment with a late fee still owed — collect or waive the late fee
  first

The side panel then shows *Paid monthly from instalment … · … monthly bills ·
₹…*. The full fee record lists them under **Paid monthly**, with the note,
who did it and when.

**Undo monthly** puts the bills back to one quarter:

1. Press **Undo monthly** beside the *Paid monthly …* line.
2. The box **Undo monthly?** says how many monthly bills are cancelled. Type
   the **Reason** and press **Back to quarterly**.
3. The message says *Back to the quarterly bills.*

Undo works only until a monthly bill is paid. After that the record says *A
monthly bill is paid, so it stays monthly.*

## Cancel a wrong receipt

<!-- ability: fees.receipt.cancel -->

A receipt is never deleted. Cancelling it keeps its number in the series and
reverses every payment it made, so the student owes that money again.

1. Open the student in **Collect fees** and press **Full record** at the foot
   of the side panel. <!-- step-ability: fees.dues -->
2. Under **Receipts**, press **Cancel** on the wrong receipt.
3. Type the **Reason** (it is kept for good, against your name) and press
   **Confirm**.
4. Collect again with the right figures if needed.

A receipt whose instalment was refunded cannot be cancelled. Cancel the
refund first.

## TC taken without paying the fees

<!-- ability: fees.tc_adjust -->

If a student took a TC and did not pay what was due, either collect it, or
close those dues with **TC taken**. They are then not owed any more, and no
late fee is added to them.

1. Open the student in **Collect fees**.
2. Tick the dues to close (or tick all).
3. Press **TC taken** at the foot.
4. The box shows each due, the fees assigned this year and the fees after TC.
   Check the **Reason** and press **TC taken**.

The closed lines show **TC taken**, and a line at the top shows the date, the
amount closed, the fees assigned and the fees after TC. Nothing goes into
Accounts, because no money came in. The record is kept in **Reports → TC fee
adjustments** and, under **Adjusted on TC**, in the Fee concession report.

Pressed by mistake: press **Undo** on that line and give a reason. The dues
are owed again.

## Refund instalments

<!-- ability: fees.refund.instalment -->

Gives the fee of paid instalments back to the parent, for example when a
student leaves. Only the fee is given back, never the late fee. The school
may keep a part of it. A refunded instalment is closed, so the student does
not owe it again.

1. Open the student in **Collect fees** and press **Full record** at the foot
   of the side panel. <!-- step-ability: fees.dues -->
2. Under **Receipts**, tick each instalment to give back. Only fully paid
   instalments have a tick box.
3. Press **Refund instalments**.
4. Under **Does the school keep any part?**, pick **No**, **a percentage** or
   **an amount**, and type it. The table shows what is kept and what is given
   back.
5. Check **Given back by** and **Paid from**. They start as the mode and bank
   account the fee was paid into, so the money goes out of the same account.
6. Type the **Reason** and press **Refund**, then **Refund** again in the box
   that asks.

The refund gets its own number (REFUND/2026-27/0001) and shows under the
instalment's receipts. In Accounts it is one Payment entry: the fee paid goes
to **Fees refund** (Indirect Expenses), the money given back comes out of the
bank account or cash, and the part kept goes to **Fee refund deduction**
(Indirect Incomes).

A refund made by mistake: press **Cancel refund** on it and give a reason.
Its entry in Accounts is reversed and the instalments can be refunded again.

## Things that go wrong

- **No Collect button, only Details** — your role can look up dues but not take
  money. Ask the admin to give Add on Collect fees under **Settings →
  Permissions**.
- **No Waive fine link, no + Waive off** — waiving needs its own permission,
  given on **Settings → Permissions**.
- **No + Concession** — giving a concession needs its own permission, given on
  **Settings → Permissions**.
- **Collect stays off** / **"Tick the months being paid first."** — tick at
  least one month in **Fees assigned**.
- **An earlier month got ticked by itself** — fees are taken in order, so
  ticking a later month ticks the earlier ones that still owe (see *Fees are
  taken in order*).
- **"Late fee not paid or waived"** — the amount clears the fee but not its
  late fee. Press **Waive fine** on that month first, or collect the full
  amount with the late fee, or take a smaller part payment.
- **"No fees are assigned to this student this session."** — give the student a
  class fees on **Student fees → Fee setup → Assign fees to students** first.
- **"Nobody matches …"** — check the spelling, try the admission number or the
  parent's mobile, or clear the **Class** filter.
- **"No students in this class this session."** — the class has nobody on the
  roll for the session chosen at the top of the page.
- **"That is ₹… more than the chosen months owe."** — the **Amount to pay** is
  more than the ticked months owe. Lower it, or tick more months.
- **"Say why the fine is being waived."** / **"Say why this is being
  waived."** / **"Say why this concession is given."** — a waiver and a
  concession always need a reason.
- **"Pick an academic session before collecting fees."** — choose the session
  at the top of the page.
- **The late fee looks different from yesterday** — the fine is worked out
  again on the payment date. Late fees are also posted nightly.
- **An RTE student is asked for an instalment** — it is not on RTE. Press
  **Govt pays (RTE)** under it in Fees assigned. No
  button? It needs the RTE claims Edit permission.
- **No RTE strip or buttons** — the student is not marked RTE on their record.
- **"Paid by parent"** / *skipped: paid by the parent - refund first* — the
  parent has paid on that instalment. Refund it first; payments are never moved to the
  government by themselves.
- **"The RTE fee of … could not be put on the government claim in Accounts"**
  — that month is locked or the financial year is closed in Accounts. Nothing
  was changed. Ask the principal to unlock the month, then try again.
- **No Pay monthly button** — your role needs the *Pay monthly instead of
  quarterly* permission (**Settings → Permissions**, under Collect fees), or
  the student has nothing left to make monthly.
- **No Previous year fees button** — your role needs the *Previous year
  pending fees* permission (**Settings → Permissions**, under Collect fees).
- **No Transport fees button** — your role needs the *Transport fees button*
  permission (**Settings → Permissions**, under Collect fees), or the student
  already has a transport fee this year.
- **"Nothing can be made monthly from that instalment…"** — every instalment
  from the one picked is paid, monthly already, or charged once. There is
  nothing left to split.
- **"Say why this parent pays monthly."** — type the **Note** first.
- **"…: a late fee of ₹… is owed on it. Collect or waive it first."** — that
  quarter has a late fee on it. Collect it, or press **Waive fine** on it on
  Collect, then try again.
- **"… is on RTE: the government pays, so nothing is made monthly."** — an RTE
  student's fees are not split.
- **"Money or a waiver is already recorded on … Cancel that receipt or reverse
  it first, or keep paying monthly."** — a monthly bill has been paid, so it
  cannot go back to quarterly.
- **"Say why the quarters are being put back."** — type the **Reason** in the
  Undo box.
- **A note under the search says the figures follow proposed rules** — some fee
  rules (such as how a part payment is allocated) are still waiting for the
  school's sign-off. The screen works to them meanwhile.
