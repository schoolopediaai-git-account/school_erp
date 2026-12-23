---
module: M10
title: Year-end — closing a financial year, and reopening it after audit
roles: [super_admin, admin, principal, accountant, auditor]
abilities: [accounts.view, accounts.lock]
screens:
  - /accounts/year-end
keywords:
  - year end
  - year-end
  - close year
  - closing
  - reopen year
  - financial year
  - surplus
  - deficit
  - carry forward
  - opening balance next year
  - audit
  - saal ka ant
audience: accounts, principal
---

# Year-end

A financial year runs from **1 April to 31 March**. Once the year is over and the
auditor has seen the books, the principal **closes** it. Open **Accounts → Year-end**
(or the **Year-end** button beside a year under **Accounts settings**).

Anybody who can see the accounts can open this page and read the checklist. Only the
principal (the **Lock and unlock months** permission) can close or reopen a year.

## The checklist

Pick the year at the top. Each item says **Done**, **Check**, **Blocks close** or
**For information**:

| Item | What it means | Stops the close? |
|---|---|---|
| The year is over | A year can be closed from 1 April onwards, never while it is still running | Yes |
| No vouchers waiting for approval | Approve or reject every pending voucher of the year in the Day Book | Yes |
| Earlier years closed | Close the older year first if it has income or expenses | Yes |
| Trial Balance tallies | Dr equals Cr on 31 March. This should always hold | Yes |
| Income and expense ledgers in use | A ledger switched off under Ledgers that has amounts this year must be switched on again | Yes |
| Every month locked | Locking each reviewed month is recommended | No — a warning |
| Opening difference cleared | Anything left in "Opening balance difference" (Suspense A/c) should be cleared with a Journal | No — a warning |
| Sundry Creditors: bills pending | Bills and advances not yet settled on 31 March | No — listed for information |

The three figures at the top show the year's **income**, **expenses** and the
**surplus** (or deficit) that the close transfers to the Balance Sheet.

## What "Close year" does

1. It posts **one Journal dated 31 March** that brings every income and expense
   ledger to nil for the year and transfers the difference to the **Surplus**
   ledger (Reserves & Surplus).
2. It marks the year **closed**: no voucher can be entered, approved or cancelled in it.

Nothing else is copied. Cash-in-Hand, Bank Accounts, assets, loans, Sundry Creditors and
Capital Account simply **open the new year at their 31 March balance**, and income and expense ledgers open at
zero. The Balance Sheet on 31 March and the opening of the new year are always the
same figures.

If March was locked, it stays locked — the closing Journal is still dated 31 March.

The year's **Income & Expenditure** report still shows what happened in the year
after the close; the closing Journal is left out of it.

## Sundry Creditors' bills carry over by themselves

A Purchase bill of February not fully paid by 31 March stays **pending** bill-wise with
its own number and date. In the new year, pay it Agst Ref from **Vendors** as usual — it shows
there with a **Previous year** tag. The payment only reduces what is owed to the
vendor; it does **not** add to the new year's expenses. Ageing keeps counting from
the bill's own date.

## Reopening after audit

If the auditor asks for a change, the principal presses **Reopen**, giving a reason.
The closing Journal is **cancelled** (a reversal, also dated 31 March), the year
takes vouchers again, and the new year's Opening Balances follow whatever is
altered. Make the change, then **close the year again** — a fresh closing Journal
is posted.

A year can only be reopened while every later year is still open: to reopen
2024-25 when 2025-26 is closed, reopen 2025-26 first.

## Common questions

**The Close button is greyed out.** At least one item says **Blocks close**. Its line
says what to do.

**Can the accountant close the year?** No — only the principal. The accountant can
open the page and get the checklist to **Done**.

**We closed by mistake.** Reopen it with a reason; nothing is lost.
