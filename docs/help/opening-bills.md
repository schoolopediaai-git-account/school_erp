---
module: M10
title: Opening bills — bill-wise Opening Balance of Sundry Creditors
roles: [super_admin, admin, principal, accountant]
abilities: [accounts.journal]
requires: [accounts-setup]
screens:
  - /accounts/opening-bills
keywords:
  - opening bills
  - opening bill
  - vendor opening balance
  - unpaid bills
  - old bills
  - go-live
  - bill wise opening
  - bill-wise balance
  - supplier opening balance
  - purane bill
  - purana udhaar
  - vendor ka purana baaki
  - opening bill kaise daalein
audience: accountant, principal
---

# Opening bills

On the Books Beginning date the school usually owes some vendors for bills
not yet paid. The **Opening Balances** carry each Sundry Creditor's total as
one Cr figure. **Opening bills** is its bill-wise break-up (New Ref per bill)
— Bill No., date and amount — so that each bill is later paid Agst Ref under
**Payment**, and its age counts from the date on the bill.

Nothing new is posted here: the amount is already in the books through the
Opening Balances. Only its bill-wise break-up is added.

## Before you start

1. The vendor must be on **Accounts → Vendors** (see the vendors guide).
2. The **Opening Balances** must be posted, with a **Cr** balance on that
   vendor for what the school owed on the Books Beginning date (see *Opening
   Balances* in the accounts setup guide).

Only vendors with a Cr balance in the posted Opening Balances appear here.

## Enter a vendor's opening bills

1. Go to **Accounts → Opening bills**. The card **Sundry Creditors with an
   Opening Balance** lists each vendor with its **Opening Balance** (Cr), the
   **Bills entered** so far, and a **Status**: *Not entered*, *₹… short*, or
   *Matched*.
2. Press **Enter bills** on the vendor's row. A side panel opens with the
   vendor's name and Opening Balance.
3. For each pending bill, fill in **Bill No.**, **Bill date** (the date
   printed on the bill — it must be before the Books Beginning date) and
   **Amount**.
4. Press **Add bill** for the next one. **Remove bill** takes a row out.
5. Watch the totals at the bottom: **Total of bills**, **Opening Balance** and
   **Difference**. The difference must read **Matches**; otherwise it says how
   much is *short* or *over*.
6. Press **Save bills**. The message says how many opening bills were saved,
   and the vendor's status turns to *Matched*.

The bills now appear under **Payment** (Bill-wise details) and in the
vendor's **Bill-wise** and **Ageing** tabs, each with its own date and year.

## Change a vendor's opening bills

1. Go to **Accounts → Opening bills** and press **Change bills** on the vendor's
   row.
2. Correct, add or remove bills until the difference reads **Matches**.
3. Press **Save bills**. The whole list is replaced by the new one — the old
   rows are cancelled, never deleted.

This is possible only while **nothing has been paid or adjusted** against any
of that vendor's opening bills. After the first payment the button reads
**View bills**: the list is shown read-only, and the rest is settled on
**Accounts → Vendors**.

## Things that go wrong

- **"Nothing here yet — Post the Opening Balances first."** — opening bills
  break up a vendor's Opening Balance, so post the Opening Balances first
  (**Opening Balances**).
- **"No vendor balances"** — the posted Opening Balances give no Sundry
  Creditor a Cr balance. A vendor owed money on the Books Beginning date needs
  one there.
- **"The bills add up to … but … opened at … They must match exactly."** — the
  list is saved only when its total equals the vendor's opening balance to the
  paisa. Find the missing or extra bill. If the opening balance itself is
  wrong, correct it on **Opening Balances** (**Cancel and re-enter**) first.
- **"An opening bill is dated before the go-live day"** — a bill dated on or
  after the Books Beginning date is not an opening bill. Enter it on
  **Accounts → Vendors** with **Purchase bill**.
- **"Bill … is in the list twice."** / **"Bill … of … is already booked."** —
  the same bill number cannot be used twice for one vendor, here or among the
  bills already recorded on the Vendors page.
- **"Type an amount in rupees, like 12000 or 12000.50."** — or *A bill's amount
  is more than zero.* Correct the amount.
- **"Some of …'s opening bills are already paid or adjusted"** — the list is
  locked. Settle the rest on the Vendors page.
- **The Opening Balances were cancelled and re-entered** — the vendors show
  *Not entered* again. Enter their bills again against the new figures.
- At most 200 bills can be saved for one vendor at a time.
