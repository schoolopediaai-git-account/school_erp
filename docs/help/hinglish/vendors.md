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

**Vendor** **Sundry Creditors** ke neeche ek party ledger hai, jo
bill-wise rakha jaata hai — stationery wala, uniform darzi, diesel pump.
**Accounts → Vendors** kholein.

## Vendor jodein

**Add vendor** dabayein. Sirf naam zaroori hai; phone, GSTIN aur PAN
jab mil jaayein tab jodein. **TDS rate** (jaise 2%) vendor ko har
Payment par TDS bhar deta hai — wahan ise ab bhi badla ja sakta hai.

## Purchase bill

**Purchase bill** dabayein (ya vendor ki row par **Purchase**).

1. Vendor chunein, **Supplier Invoice No.** aur **bill date** type karein.
2. Har debit hone wale ledger ki ek line jodein — expense jaise *Stationery*, ya Fixed
   Asset jaise *Computers* — uski amount aur line narration ke saath. Aur lines ke liye
   **Add line**.
3. **Save voucher** dabayein. Vendor ko bill ke liye New Ref ke saath credit kiya jaata hai.

Bill apni date par post hota hai. Pichhle financial year ki date wala bill
usi saal mein jaata hai, jab tak wo saal abhi khula hai.

- **Mahina lock hai?** Principal se unlock karne ko kahein, phir bill post karein.
- **Pichhla saal band hai?** *"The bill's year is closed: book it
  today as a prior period expense"* par tick karein aur line ke liye **Prior period expense**
  chunein. Bill apni date rakhta hai, isliye uski ageing sahi rehti hai.

Ek vendor ke liye ek hi bill number do baar nahi daala ja sakta.

## Vendor ko Payment

**Payment** dabayein (page par ya vendor ki row par) aur vendor chunein.
Har pending bill **Bill-wise
details** ke neeche dikhta hai — **kisi bhi saal ka**. Pichhle financial year ke bill par
**Previous year** tag hota hai.

1. Bill poora chukane ke liye us par **tick** karein (Agst Ref), ya hissa chukane ke liye amount
   badlein.
2. Amount apne aap bhar jaati hai. Badi amount kuch extra chukati hai — extra
   **Advance** ki tarah rakha jaata hai.
3. **TDS deducted** — *Use the vendor's TDS rate* dabayein, ya figure type karein.
   Ye *TDS payable* (Duties & Taxes) mein credit hota hai; baaki
   Cash / Bank ledger mein credit hota hai.
4. **Account** (Cash / Bank), date, aur cheque ya UTR number chunein.
5. **Pay** dabayein.

Pichhle saal ka bill is saal chukane se is saal ke kharche **nahi** badhte
— kharcha Purchase bill ke saath book ho chuka tha. Sirf vendor ka
balance aur bank badalte hain.

## Vendor ka page

Vendor ke naam par click karein. **Closing Balance** Dr / Cr dikhata hai — *Cr* ka matlab
vendor ko dena hai.

- **Bill-wise** — har pending bill, uski umar ke saath. Umar bill par likhi date se
  gini jaati hai, isliye February ka bill 1 April ko bhi 45 din purana hai. Jab
  vendor ka Advance aur pending bill dono hon, to **Adjust advance against oldest
  bills** use set off karta hai.
- **Ledger Vouchers** — is financial year mein vendor ke ledger par har Purchase aur Payment,
  Opening Balance se Closing Balance tak running balance ke saath.
- **Ageing** — pending amount 0–30, 31–60, 61–90 aur 90 din se zyada ke groups mein.

## Galtiyan

- **Galti se daala gaya bill** — *Bill-wise* par **Cancel bill** dabayein aur
  kaaran dein. Ek reversal voucher post hota hai; kuch delete nahi hota. Jis bill par
  payment ho chuki hai wo cancel nahi ho sakta.
- **Vendor ne aakhri kuch rupaye chhod diye** — **Settle rest as discount**
  (*Approve vouchers* chahiye). Balance *Discount received* mein jaata hai.

## Vendor hatayein

**Remove** (vendor ke page par laal button) vendor ko list se
hata deta hai. Jab tak vendor ka koi pending bill ya advance hai, mana ho jaata hai. Purane
vouchers books mein rehte hain.
