---
module: M10
title: Vendors — Sundry Creditors, Purchase bills and Payments
roles: [super_admin, admin, principal, accountant]
abilities: [accounts.vendors]
screens:
  - /accounts/vendors
keywords:
  - vendor
  - vendors
  - supplier
  - bill
  - purchase
  - credit
  - udhaar
  - pay vendor
  - tds
  - advance
  - ageing
  - previous year bill
  - prior period expense
  - vendor statement
  - sundry creditors
  - bill-wise
  - agst ref
audience: accounts, principal
---

# Vendors (Sundry Creditors)

A **vendor** is a party ledger under **Sundry Creditors**, maintained
bill-wise — the stationer, the uniform tailor, the diesel pump. Open
**Accounts → Vendors**.

## Add a vendor

Press **Add vendor**. Only the name is needed; add the phone, GSTIN and PAN
when you have them. A **TDS rate** (for example 2%) fills TDS on every
Payment to the vendor — it can still be changed there.

## Purchase bill

Press **Purchase bill** (or **Purchase** on the vendor's row).

1. Choose the vendor, type the **Supplier Invoice No.** and the **bill date**.
2. Add a line per ledger debited — an expense such as *Stationery*, or a Fixed
   Asset such as *Computers* — with its amount and line narration. **Add line**
   for more.
3. Press **Save voucher**. The vendor is credited with a New Ref for the bill.

The bill posts on its own date. A bill dated in the previous financial year
goes into that year, as long as that year is still open.

- **The month is locked?** Ask the principal to unlock it, then post the bill.
- **The previous year is closed?** Tick *"The bill's year is closed: book it
  today as a prior period expense"* and choose **Prior period expense** as the
  line. The bill keeps its own date, so its ageing is right.

The same bill number cannot be entered twice for one vendor.

## Payment to a vendor

Press **Payment** (on the page or the vendor's row) and choose the vendor.
Every pending bill is listed — **from any year** — under **Bill-wise
details**. A bill from an earlier financial year carries a **Previous year**
tag.

1. **Tick** a bill to pay it in full (Agst Ref), or change the amount to pay
   part.
2. The amount fills itself. A bigger amount pays something extra — the extra
   is held as an **Advance**.
3. **TDS deducted** — press *Use the vendor's TDS rate*, or type the figure.
   It is credited to *TDS payable* (Duties & Taxes); the rest is credited to
   the Cash / Bank ledger.
4. Choose the **Account** (Cash / Bank), the date, and the cheque or UTR number.
5. Press **Pay**.

Paying the previous year's bill this year does **not** add to this year's
expenses — the expense was booked with the Purchase bill. Only the vendor's
balance and the bank change.

## A vendor's page

Click a vendor's name. The **Closing Balance** shows Dr / Cr — *Cr* is payable
to the vendor.

- **Bill-wise** — every pending bill, with its age. Age counts from the date
  on the bill, so a February bill is still 45 days old on 1 April. When the
  vendor has an Advance and a pending bill, **Adjust advance against oldest
  bills** sets it off.
- **Ledger Vouchers** — every Purchase and Payment on the vendor's ledger this
  financial year, Opening Balance to Closing Balance with the running balance.
- **Ageing** — pending amount in 0–30, 31–60, 61–90 and over-90-day groups.

## Mistakes

- **A bill entered by mistake** — on *Bill-wise*, **Cancel bill** and give a
  reason. A reversal voucher is posted; nothing is deleted. A bill with a
  payment against it cannot be cancelled.
- **The vendor let the last few rupees go** — **Settle rest as discount**
  (needs *Approve vouchers*). The balance goes to *Discount received*.

## Remove a vendor

**Remove** (the red button on the vendor's page) takes the vendor off the
list. It is refused while the vendor has any pending bill or advance. Past
vouchers stay in the books.
