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

# Year-end (saal ka ant)

Financial year **1 April se 31 March** tak chalta hai. Saal khatam hone aur auditor ke books
dekhne ke baad principal use **band** karta hai. **Accounts → Year-end** kholein (ya **Accounts
settings** ke neeche saal ke bagal mein **Year-end** button).

Jo bhi accounts dekh sakta hai wo ye page khol kar checklist padh sakta hai. Sirf principal
(**Lock and unlock months** permission) saal band ya dobara khol sakta hai.

## Checklist

Upar saal chunein. Har item **Done**, **Check**, **Blocks close** ya **For information**
dikhata hai:

| Item | Matlab | Band hone se rokta hai? |
|---|---|---|
| The year is over | Saal 1 April se band ho sakta hai, chalte saal mein kabhi nahi | Haan |
| No vouchers waiting for approval | Day Book mein saal ka har pending voucher approve ya reject karein | Haan |
| Earlier years closed | Agar purane saal mein income ya expenses hain to pehle use band karein | Haan |
| Trial Balance tallies | 31 March ko Dr barabar Cr. Ye hamesha sahi hona chahiye | Haan |
| Income and expense ledgers in use | Ledgers mein band kiya ledger jismein is saal rakam hai, use phir chalu karna hoga | Haan |
| Every month locked | Har check kiya mahina lock karna achha hai | Nahi — sirf warning |
| Opening difference cleared | "Opening balance difference" (Suspense A/c) mein jo bacha hai use Journal se saaf karna chahiye | Nahi — sirf warning |
| Sundry Creditors: bills pending | 31 March tak settle na hue bills aur advances | Nahi — jaankari ke liye list |

Upar ke teen figures saal ki **income**, **expenses** aur wo **surplus** (ya deficit) dikhate hain
jo band karne par Balance Sheet mein jaata hai.

## "Close year" kya karta hai

1. Ye **31 March ki date ka ek Journal** post karta hai jo saal ke liye har income aur expense
   ledger ko zero karta hai aur antar ko **Surplus** ledger (Reserves & Surplus) mein bhejta hai.
2. Ye saal ko **closed** mark karta hai: usmein koi voucher na bhara, na approve, na cancel ho
   sakta hai.

Aur kuch copy nahi hota. Cash-in-Hand, Bank Accounts, assets, loans, Sundry Creditors aur Capital
Account bas **naya saal apne 31 March ke balance se kholte hain**, aur income aur expense ledgers
zero se khulte hain. 31 March ki Balance Sheet aur naye saal ki opening hamesha same figures hote
hain.

Agar March locked tha, to wo locked hi rehta hai — closing Journal phir bhi 31 March ki date ka
hota hai.

Band karne ke baad bhi saal ki **Income & Expenditure** report dikhati hai ki saal mein kya hua;
closing Journal usmein nahi aata.

## Sundry Creditors ke bills apne aap aage jaate hain

February ka Purchase bill jo 31 March tak poora nahi bhara gaya, apne number aur date ke saath
bill-wise **pending** rehta hai. Naye saal mein use hamesha ki tarah **Vendors** se Agst Ref
bharein — wahan wo **Previous year** tag ke saath dikhta hai. Payment sirf vendor ka baaki kam
karta hai; naye saal ke expenses mein **nahi** judta. Ageing bill ki apni date se ginti rehti hai.

## Audit ke baad dobara kholna

Agar auditor badlav maange, to principal kaaran dekar **Reopen** dabata hai. Closing Journal
**cancel** hota hai (reversal, wo bhi 31 March ki date ka), saal phir vouchers leta hai, aur naye
saal ke Opening Balances jo bhi badla uske hisaab se chalte hain. Badlav karein, phir **saal ko
dobara band karein** — naya closing Journal post hota hai.

Saal tabhi dobara khul sakta hai jab har baad wala saal abhi khula ho: 2025-26 band hai aur 2024-25
kholna hai, to pehle 2025-26 kholein.

## Aam sawaal

**Close button grey hai.** Kam se kam ek item **Blocks close** dikhata hai. Uski line batati hai
kya karna hai.

**Kya accountant saal band kar sakta hai?** Nahi — sirf principal. Accountant page khol kar
checklist ko **Done** tak la sakta hai.

**Humne galti se band kar diya.** Kaaran ke saath dobara kholein; kuch nahi khota.
