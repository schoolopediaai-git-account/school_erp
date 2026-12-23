---
module: M16
title: Staff advances — giving a salary advance or loan and recovering it from salary
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view, payroll.pay, payroll.prepare]
requires: [payroll]
screens:
  - /payroll/advances
keywords:
  - advance
  - salary advance
  - staff advance
  - loan
  - staff loan
  - instalment
  - emi
  - advance recovery
  - skip instalment
  - outstanding advance
  - advance report
  - repay advance
  - advance kaise de
  - kisht
  - advance wapas
  - baaki advance
audience: accounts
---

# Staff advances

**Staff → Payroll → Staff advances** kholein. Staff member ko salary advance ya loan,
aur har mahine ki kisht jo salary sheet tab tak kaat-ti hai jab tak woh wapas na ho
jaaye.

## Advance dein

<!-- ability: payroll.pay -->

1. **Give an advance** dabayein. Side panel khulta hai.
2. **Staff member**, **Date given**, **Amount** (poore
   rupaye) aur **Paid from** chunein — woh cash ya bank account jisse paisa gaya.
3. **Recovery** ke neeche **Monthly instalment** bharein, ya ise khaali chhodkar
   **Number of instalments** bharein (tab kisht rupaye tak upar round hoti hai,
   isliye aakhri kisht chhoti hoti hai).
4. Woh mahina chunein jab **Recovery starts**. Ye advance dene ke mahine se pehle
   nahi ho sakta, na hi aisa mahina jiski salary sheet pehle se approve hai.
5. **Give advance** dabayein.

Us date par accounts mein ek payment voucher jaata hai: **Staff advances** (staff
member par school ka kitna baki hai) cash ya bank ke saamne. Agar accounts ise mana kare
(mahina lock hai, saal band hai), to kuch nahi likha jaata aur message
kaaran batata hai.

## Ye kaise wapas hota hai

Har mahine ki salary sheet kisht ko **Advance recovery** ki tarah kaat-ti hai — jitna
baki hai usse zyada nahi, aur us mahine staff member ki net pay se kabhi zyada nahi.
Kam kat-ne wala mahina agle mahine ko dugna nahi karta; schedule bas lamba
chalta hai. Kati rakam advance mein tab ginti hai jab sheet **approve** hoti hai;
sheet ulatne se woh wapas ho jaati hai. Jab kuch baki nahi rehta to advance
**Recovered** dikhata hai.

Ek hi vyakti ke do advances saath kat-te hain, purana pehle.

## Schedule

Row par **Schedule** dabayein. Side panel balance, kisht,
aur mahine-dar-mahine kya kata, kya wapas diya, aur kya plan hai, dikhata hai.

<!-- ability: payroll.prepare -->

- **Skip a month** — mahina chunein aur **Skip** dabayein (tyohaar ka mahina,
  mushkil samay). **Cut it after all** skip wapas leta hai.
- **Change instalment** — nayi monthly kisht likhein.

Dono agli banne wali sheet se ginte hain. Jis mahine ki sheet pehle se approve hai,
woh nahi badal sakta. Agar mahine ki sheet draft hai, to use dobara banayein — jab tak aap
nahi banate, sheet *Advance changed* dikhati hai.

## Cash mein wapas diya

<!-- ability: payroll.pay -->

Jab staff member baaki paisa khud wapas deta hai:

1. **Schedule** kholein.
2. **Repaid in cash** ke neeche **Received into** aur **Date
   received** chunein.
3. **Close with ₹… repaid** dabayein, phir **Record repayment** dabayein.

Accounts mein ek receipt voucher jaata hai (Staff advances ke saamne cash ya bank) aur
advance band ho jaata hai.

## Galti se diya advance cancel karein

<!-- ability: payroll.pay -->

Sirf tab tak jab tak usmein se kuch wapas nahi hua: **Schedule** kholein,
**Cancel advance** dabayein, kaaran likhein aur confirm karein. Uska voucher accounts mein
ulat jaata hai. Ek kisht kat jaane ke baad, iski jagah repayment se band karein.

## Baki advances ki report

**Outstanding advances** section dikhata hai ki har vyakti par abhi kitna baki hai,
total ke saath — Staff advances account ka balance. **Download Excel** wahi
list spreadsheet ki tarah deta hai. Payslip bhi us mahine ke baad wapas hone wala baki
advance print karti hai.

## Kaun kya kar sakta hai

| Ability | Ye kya karne deti hai |
|---|---|
| `payroll.view` | Advances, schedules aur report dekhein |
| `payroll.pay` | Dein, cash mein wapas lein, cancel karein |
| `payroll.prepare` | Mahina skip karein, kisht badlein |
