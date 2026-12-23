---
module: M08
title: Previous year pending fees — fees not paid in an earlier year, added to this year
roles: [super_admin, admin, principal, accountant]
abilities: [fees.previous_dues, fees.collect, fees.collect:add]
requires: [fees]
screens:
  - /fees/collect
keywords:
  - previous year fees
  - previous year pending fees
  - previous year dues
  - last year fees
  - last year dues
  - old fees
  - old dues
  - pending fees from last year
  - unpaid fees last session
  - carry forward fees
  - bring forward fees
  - fees brought forward
  - arrears
  - remove previous year fees
  - previous year fees receipt
  - previous year fees first
audience: office, accounts, principal
---

# Previous year pending fees

Sometimes a student did not pay all the fees of an earlier year. On
**Collect fees** you can add that money to **this year's** fees as one line,
called **Previous year pending fees (2025-26)**. Then:

- the parent can pay it **now**, at the same counter, with the normal
  **Collect & issue receipt**; or
- it stays **owed**, like any other fee, until the parent pays it later.

When it is paid, it shows on the student's fee receipt like any other fee.
It also goes to **Accounts** by itself: the receipt voucher puts it under the
income ledger **Previous year fees** (in the fee income group). Adding the
line puts **nothing** in Accounts; only the money received does.

## How to add previous year fees

<!-- ability: fees.previous_dues -->

1. Go to **Student fees → Collect fees** and press **Collect** on the student.
2. Press **Previous year fees** (above the list of fees).
3. A panel opens.
   - **If the last year is in this ERP and fees are still owed there**, it
     says so, for example *"2025-26: ₹4,500 still owed"*. The amount and the
     year are filled in for you. **Bring this forward** is ticked: the
     2025-26 fees are marked as brought forward, so they are not counted
     twice. You can change the amount.
   - **If there is no earlier year in this ERP** (the school started using it
     this year), type the **Amount** still owed and the **Year it is for**,
     like *2025-26*.
4. Add a **Note** if you like.
5. Press **Add to fees**. Press **Cancel** to close without adding.

The line now shows in the list of fees as **Previous year pending fees
(2025-26)**.

## How to take the money

1. Tick the **Previous year pending fees** line, and any other lines being
   paid, and type the **Amount to pay**.
2. Pick the mode, check the date and press **Collect & issue receipt**. Check
   the figures in the box that opens, and say yes.
3. Print the receipt as usual.

If the parent does not pay now, do nothing more. The line stays owed and
shows on **Fee dues** too.

## Previous year fees come first

When **Collect fees in order** is on (**Fee setup → Settings**, on unless the
school turned it off), the previous year line must be paid **before any
instalment of this year**. It is listed first, and a payment with nothing
ticked fills it first. Ticking an instalment ticks the previous year line too.

A payment for an instalment while the previous year line is still unpaid is
refused: *Take Previous year pending fees (2025-26) (₹4,500.00) first. Fees
are collected in order — previous year first, then instalment by
instalment.*

With two previous year lines, the older year comes first. Library fines and
store sales are not held back by it.

## How to remove it

<!-- ability: fees.previous_dues -->

Added by mistake? While **nothing is paid** on it:

1. Press the red **Remove** on the line.
2. Type the **Reason** and press **Remove**.

The line comes off the fees. If the fees were brought forward from last year,
they are owed in last year again.

Once any money is paid on it, **Remove** does not show. Cancel that fee
receipt first, then remove the line.

## Good to know

- Only one previous year line can be open for the same year. Pay or remove
  it before adding another one for that year.
- No late fee and no concession comes on this line.
- Who can add or remove it is set in **Settings → Permissions**:
  **Previous year pending fees**. Anybody who can collect fees can take the
  money for it.
