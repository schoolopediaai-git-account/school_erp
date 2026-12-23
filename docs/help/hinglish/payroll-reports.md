---
module: M16
title: Payroll reports — salary register, each person's year, the bank transfer list and the NEFT file
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view, payroll.pay]
requires: [payroll]
screens:
  - /payroll/reports
  - /payroll/reports/{report}/export
  - /payroll/runs/{run}/bank-file
keywords:
  - payroll reports
  - salary register
  - salary report
  - monthly salary report
  - annual salary
  - yearly salary
  - staff salary statement
  - form 16
  - salary certificate
  - bank transfer list
  - bank file
  - neft
  - neft file
  - bulk upload
  - bulk salary transfer
  - salary to bank
  - ifsc missing
  - account number missing
  - salary excel
  - this month's salary
  - dashboard salary
  - salary register kaise nikale
  - bank file kaise banaye
  - neft file kaise banaye
  - saal bhar ki salary
audience: accounts
---

# Payroll reports

**Staff → Payroll → Payroll reports.** Teen reports, har ek apne tab par, har ek
ke saath **Download Excel**:

| Tab | Ye kya dikhata hai | Kisse chuna jaata hai |
|---|---|---|
| **Salary register** | Ek mahine ki sheet: har staff member ki ek row, har salary component ka ek column, gross, deductions aur net pay, totals ke saath | Month |
| **Staff-wise annual** | Har vyakti ki salary ek financial year (April se March) mein mahine dar mahine: gross kamaai, har deduction, net pay, aur saal ke totals | Financial year, aur Staff (ya Everyone) |
| **Bank transfer list** | Ek mahine mein kise bank se paisa milta hai: naam, bank, account number, IFSC aur amount | Month |

Reports sirf **approved aur paid** salary sheets padhti hain. Draft abhi bhi
badal sakta hai aur reversed sheet kabhi hui hi nahi, isliye dono nahi dikhte. Figures
wahi hain jo sheet approve hote samay us par the — baad mein badla naam, salary ya bank
account purani report ko nahi badalta.

Agar abhi koi sheet approve nahi hui hai to page yahi batata hai: pehle
**Salary sheets** par ek mahina banayein aur use approve karwayein.

## Salary register

1. **Salary register** tab kholein aur **Month** chunein.
2. Page mahine ka status (Approved ya Paid), staff ki ginti,
   gross, deductions aur net pay dikhata hai, phir register har page par 25 rows.
   **Total** row aakhri page ke ant mein hai.
3. **Download Excel** poora register ek sheet mein deta hai, din,
   har component, aur employer ka PF aur ESI ke saath. Amounts numbers hain, isliye
   Excel mein column ka total kiya ja sakta hai.

Phone par har staff member ek card hota hai.

## Staff-wise annual (Form 16 ke liye)

1. **Staff-wise annual** kholein aur **Financial year** chunein (2026-27 ka matlab
   April 2026 se March 2027).
2. **Everyone** ke saath har vyakti saal ke totals ke saath ek row hai. Unke mahine
   dekhne ke liye row par **Month by month** dabayein, ya unhe **Staff** ke neeche chunein.
3. **Download Excel** har vyakti ke mahine deta hai, har ek ke neeche total row
   ke saath — yahi figures Form 16 ya salary certificate mein bhare jaate hain.

Jo staff chhod chuke hain wo bhi **Staff** list mein rehte hain, isliye unke jaane ke baad bhi unka saal
print kiya ja sakta hai.

## Bank transfer list aur NEFT file

<!-- ability: payroll.pay -->

1. **Bank transfer list** kholein aur **Month** chunein.
2. List check karein. Hold par rakhi salary bahar rehti hai; agar uska hissa abhi diya ja raha hai,
   to sirf wo hissa list mein hota hai, **Part, rest on hold** mark ke saath. Jise
   kuch nahi dena hai wo bahar rehta hai.
3. Agar kisi ka account number nahi hai, IFSC nahi hai ya IFSC sahi nahi hai,
   to laal **Bank details missing** note unke naam batata hai. Unke
   staff record par details jodein aur tab dobara kholein. (Jo galat detail sheet approve
   hote samay record par pehle se thi wo sheet par rehti hai — sheet reverse
   karein aur mahina dobara banayein.)
4. Jab har row poori ho jaaye, to **NEFT file (Excel)** aur **NEFT file (CSV)**
   dikhte hain. Har row mein beneficiary naam, account number, IFSC, amount aur
   narration **Salary Oct 2026** hota hai.
5. File bank ki corporate net banking mein upload karein (bulk / salary upload).

NEFT file ek **general layout** hai. Zyada tar banks ye columns maan lete hain, lekin
har bank ka apna bulk template hota hai — agar aapka bank alag kram ya
extra columns (jaise school ka debit account) maangta hai, to ye columns
bank ki sheet mein copy karein.

**Kaun kya dekhta hai:** **Payroll** wala koi bhi reports dekhta hai. Account numbers
sirf aadhe dikhte hain (XXXX7890) jab tak vyakti **Pay salaries** na kar sakta ho,
aur NEFT file sirf unhe milti hai.

## Dashboard par is mahine ki salary

Dashboard card **This month's salary** wo aakhri mahina dikhata hai jiski
sheet hai — Draft, Approved ya Paid, shabdon mein — uski net pay aur usme kitne staff
hain, sheet ke link ke saath. Ye Payroll wale har vyakti ko dikhta hai, aur
**Settings → Permissions** par **Dashboard ·
salaries** ke neeche har role ke liye band kiya ja sakta hai.

## Jab kuch galat dikhe

- **Mahina list mein nahi hai.** Uski sheet abhi draft hai, ya
  reverse ho gayi. **Salary sheets** kholein aur use approve karein.
- **NEFT buttons nahi dikhte.** Ya to aap salaries nahi de sakte, ya
  laal note kisi aise vyakti ka naam batata hai jiski bank details nahi hain.
- **Kisi vyakti ke saal mein ek mahina nahi hai.** Us mahine ki sheet approve nahi
  hui, ya wo us par nahi the (baad mein jude, pehle chhod gaye, ya unki koi
  salary set nahi thi).
