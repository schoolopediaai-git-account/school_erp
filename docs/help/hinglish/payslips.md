---
module: M16
title: Payslips — printing one staff member's payslip, or the whole month's
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view]
requires: []
screens:
  - /payroll/runs/{run}
  - /payroll/payslips/{line}
  - /payroll/runs/{run}/payslips
keywords:
  - payslip
  - pay slip
  - salary slip
  - print payslip
  - payslip pdf
  - all payslips
  - payslip number
  - net pay in words
  - draft payslip
  - reversed payslip
  - salary slip kaise nikale
  - payslip print kaise kare
  - sabki payslip ek saath
  - salary slip print
  - payslip in app
  - app mein payslip
audience: accounts
---

# Payslips

**Staff → Payroll → Salary sheets.** Har mahine ki sheet us par ke har staff member ki
payslip print karti hai — ek ek karke, ya poora mahina ek PDF mein,
har page par ek payslip.

Payslips print karne ke liye **payroll.view** chahiye (default mein Admin, Principal aur Accountant).
Salary private hai: koi aur payslip nahi khol sakta, aur
doosre school ki payslip kabhi nahi dikhti.

**Staff apni payslips mobile app mein dekhte hain**, *My payslips* ke neeche,
wahi figures aur PDF ke saath. Wo sirf apni dekhte hain, jab mahine ki sheet
approve ho jaaye. Draft aur reversed sheets wahan nahi dikhti.

## Ek payslip print karein

<!-- ability: payroll.view -->

1. **Staff → Payroll → Salary sheets** par jaayein aur mahina kholein.
2. Staff member ki row par **Payslip** chunein.
3. Payslip naye tab mein PDF ki tarah khulti hai, print, save ya bhejne ke liye.

## Poora mahina print karein

<!-- ability: payroll.view -->

1. Mahine ki sheet kholein.
2. Sheet ke upar **Payslips** chunein.
3. Ek PDF khulti hai jisme har staff member ki payslip hoti hai, har page par ek, naam
   ke kram mein.

## Payslip kya dikhati hai

- School ka letterhead, mahina, aur **payslip number**
  (jaise *PS/2026-27/0001*).
- Naam, employee code, designation, department, PF UAN, ESI number aur bank.
  Bank account ke sirf **aakhri chaar ank** print hote hain
  (*XXXXXXXXXX8901*).
- **Days in month**, **Eligible days** (joining date se ya leaving date
  tak ka mahina), **Loss of pay days** (principal ne jo katauti approve ki)
  aur **Payable days**.
- **Earnings**: salary ka har hissa uski **Full month** amount aur
  loss of pay ke baad ki **Earned** amount ke saath.
- **Deductions**: PF, ESI, professional tax, TDS aur baaki.
- **Gross**, **Total deductions** aur **Net pay**, net pay **shabdon
  mein** (Indian numbering — lakh, crore).
- Employer ka PF aur ESI hissa, ek note ki tarah: school ye salary ke upar
  se deta hai; ye salary se kaate nahi jaate.

## Draft, approved aur reversed sheets

- **Approved** ya **paid** sheet numbered payslips print karti hai. Number
  sheet approve hone par milta hai aur kabhi nahi badalta.
- **Draft** sheet approval se pehle check karne ke liye print ho sakti hai, lekin
  payslip par **koi number nahi** hota aur page par **DRAFT – not final** likha hota hai.
  Draft payslip staff ko na dein.
- **Reversed** sheet apne numbers rakhti hai aur page par **REVERSED** print karti
  hai, taaki purani copy current wali ki tarah na chal sake.

## Payslip kabhi nahi badalti

Payslip us data se print hoti hai jo sheet ne banate samay rakha tha, aaj ke
salary setup se nahi. Baad mein badhi salary, salary ke hisse ka badla naam ya naya template
pichhle mahine ki payslip ko nahi badalta — saal bhar baad dobara print bhi
bilkul wahi hoti hai jo us mahine di gayi thi.

Agar kisi mahine ke figures galat the, to sheet **reverse** karke dobara banayi jaati hai;
nayi sheet ki payslips par naye number hote hain.

Staff member ka department, PF UAN, ESI number aur bank print karte samay
unke staff record se padhe jaate hain, isliye galat hon to staff
record par theek karein.
