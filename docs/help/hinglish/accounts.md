---
module: M10
title: Accounts — vouchers, Day Book, approval and cancellation
roles: [super_admin, admin, principal, accountant, clerk, auditor]
abilities: [accounts.view, accounts.entry, accounts.approve, accounts.journal]
screens:
  - /accounts
  - /accounts/day-book
  - /accounts/voucher
  - /accounts/entry
keywords:
  - accounts
  - voucher
  - receipt
  - payment
  - contra
  - journal
  - day book
  - cash book
  - bank deposit
  - dr cr
  - cancel voucher
  - alter voucher
  - approve
  - reject
  - pending
  - waiting for approval
  - cashier limit
  - approval limit
  - print voucher
  - income
  - expense
  - rte
  - rte claim
  - rte fee income
  - government payment
audience: accountant, principal, auditor
---

# Accounts (hisaab-kitaab)

Accounts module Tally ki tarah chalta hai. Har len-den ek **voucher** hai —
Receipt, Payment, Contra, Journal, Sales, Purchase, Debit Note, Credit Note —
jo Tally ke groups ke neeche ledgers mein Dr / Cr post hota hai. Fee receipts, payroll aur
store apne voucher khud post karte hain; baaki sab ke liye Voucher entry hai.

**Accounts** (dashboard) par aaj har Cash-in-Hand aur Bank Accounts ledger ka closing
balance dikhta hai (`12,500.00 Dr`), is mahine ki aamdani aur kharch, approval ke liye
ruke vouchers, aur aakhri das vouchers. **Receipt**, **Payment**, **Contra** aur **Journal**
buttons us type par Voucher entry kholte hain.

## Voucher entry

**Accounts → Voucher entry** (`/accounts/voucher`) Tally ki voucher screen jaisa kaam
karta hai:

| Key | Voucher |
|---|---|
| F4 | Contra — bank mein cash jama / bank se cash nikaalna, bank se bank |
| F5 | Payment |
| F6 | Receipt |
| F7 | Journal — cash ya bank nahin: depreciation, provisions, galti sudhaar |
| F8 / F9 | Sales / Purchase |
| Ctrl+F8 / Ctrl+F9 | Credit Note / Debit Note |

F2 tareekh badalta hai, Ctrl+A save karta hai, Alt+2 duplicate banata hai, Alt+C voucher ke
andar se ledger banata hai, Esc peechhe jaata hai. Har line mein ek **Narration** bharein;
Sundry Creditor wali line **Bill-wise** details maangti hai (New Ref, Agst Ref, Advance).
Voucher save hone se pehle Dr aur Cr barabar hone chahiye. Journal ke liye
*Post journal entries* permission chahiye.

## RTE ke liye sarkar se aaya paisa

Jab sarkar school ka RTE claim chukaati hai, use Receipt mein bharein:

1. **Accounts → Voucher entry**, **F6** dabayein (Receipt).
2. **Received in**: wo bank account jismein paisa aaya.
3. Ledger: **RTE fee income**, rakam ke saath.
4. **RTE claim for session**: wo academic session chunein jiske claim ka ye paisa hai.
   Ye field sirf RTE fee income wali line par dikhta hai, aur iske bina voucher save
   nahin hota.
5. Ek hi bank credit mein do session ka paisa? RTE fee income ki doosri line jodein aur
   rakam baant dein: har session ki ek line.

**Student fees → RTE claims** in receipts ko padhta hai aur har session ka Received aur
Still due dikhata hai. Receipt cancel karein to uska paisa us session se hat jaata hai.
Is field se pehle bhari gayi RTE receipt mein session nahin hai: use **Alter** se kholein,
session chunein aur save karein.

## Voucher "Waiting for approval" kyon hai?

**Accounts settings** par do limit set hoti hain:

- **Cashier limit** (₹2,000 jab tak badla na jaaye). Jo vyakti voucher bhar sakta hai
  lekin na approve kar sakta hai na Journal post kar sakta hai (cashier), wo is se zyada
  ka Payment post nahin kar sakta.
- **Approval limit** (₹10,000 jab tak badla na jaaye). Is se zyada ka Payment, jo
  *Approve vouchers* permission ke bina bhara gaya ho, apne number ke saath save hota hai lekin
  approve hone tak **kisi balance mein nahin judta**.

Jiske paas *Approve vouchers* hai (principal, accountant) wo seedha post karta hai,
rakam kitni bhi ho. Receipts aur Contras kabhi nahin rukte.

## Voucher approve ya reject karna

1. **Accounts** par **Pending approval** tile par click karein — Day Book sirf un
   vouchers ke saath khulti hai.
2. Voucher kholein aur uske Particulars (Dr / Cr) aur Narration padhein.
3. Post karne ke liye **Approve** dabayein, ya **Reject** dabayein, kaaran likhein, aur
   **Reject voucher** dabayein. Reject hua voucher apna number rakhta hai aur kabhi nahin judta.

## Day Book

**Accounts → Day Book** do tareekhon ke beech ke saare vouchers dikhati hai — default mein
aaj ke. **From** aur **To** badlein, ya **Vch Type**, **Ledger**, **Status** aur
**Entered by** se filter karein. Voucher kholne ke liye Vch No. par click karein: pehle
Particulars Dr / Cr rakam ke saath, phir Narration.

## Voucher cancel ya alter karna

Books mein kuch bhi wahin badla ya delete nahin hota.

- Voucher entry par bana voucher wahin **alter** hota hai (cancel + naya, wahi
  number, edit log mein rakha jaata hai).
- Baaki har voucher **cancel** hota hai: use Day Book mein kholein,
  **Cancel voucher** (laal) dabayein, kaaran likhein aur confirm karein. Ek reversal voucher
  apne number ke saath post hota hai; asli voucher Day Book mein rehta hai, kata hua
  aur *Cancelled* likha hua.
- Fees, Vendors, Payroll, Store ya Opening Balances se post hua voucher usi screen par
  cancel hota hai; Day Book batati hai kahan.

Agar wo mahina abhi khula hai to reversal mein asli voucher ki tareekh lagti hai, taaki
mahina zero par aaye. Agar mahina lock hai, to aaj ki tareekh lagti hai.

## Voucher print karna

Voucher kholein aur **Print** dabayein. PDF (Receipt Voucher, Payment Voucher …) mein
school ka letterhead, Debit aur Credit column ke saath Particulars, rakam shabdon mein, aur
*Prepared by*, *Approved by* aur *Receiver* ke box hote hain. Cancel, pending ya reject
hua voucher us mohar ke saath print hota hai.
