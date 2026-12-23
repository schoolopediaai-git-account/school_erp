---
module: M16
title: Salary sheets — building the month's salary, approving it, paying it and reversing it
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view, payroll.prepare, payroll.approve, payroll.pay]
requires: [payslips]
screens:
  - /payroll
  - /payroll/runs/{run}
keywords:
  - payroll
  - salary
  - salary sheet
  - monthly salary
  - generate salary
  - build salary
  - approve salary
  - pay salary
  - salary payment
  - reverse salary
  - wrong salary
  - tds
  - bonus
  - arrear
  - loss of pay
  - lop
  - salary voucher
  - salary in accounts
  - payroll:post-accounts
  - salary kaise banaye
  - mahine ki salary
  - salary approve kaise kare
  - salary pay kaise kare
  - galat salary
  - salary ulti karna
  - hold salary
  - salary hold
  - part payment
  - half salary
  - pay rest
  - held salary
  - salary payable
  - hourly staff
  - guest teacher
  - part-time staff
  - hours worked
  - salary rokna
  - aadhi salary
  - ghante ke hisaab se
audience: accounts
---

# Salary sheets (vetan sheet)

**Staff → Payroll → Salary sheets.** Har mahine ki ek sheet. Ye **Draft → Approved → Paid**
chalti hai, aur galat ho to **Reversed**. Approve hone ke baad usmein kuch nahi badal sakta;
galti use reverse karke aur mahina phir se banakar theek hoti hai.

Pehli sheet se pehle har staff ka salary structure hona chahiye (**Payroll → Salary setup**),
aur kaatne wale dinon par principal ka faisla chahiye (**Payroll → Deduction approval**).

## Mahine ki sheet banayein

<!-- ability: payroll.prepare -->

1. **Staff → Payroll → Salary sheets** kholein.
2. **Prepare a month** ke neeche **Month** chunein.
3. Uske neeche ke notes padhein, agar hain:
   - **Awaiting approval** — jin dinon par principal ne abhi faisla nahi kiya. Wo kaate nahi
     jaate, aur faisla hone tak sheet approve nahi ho sakti. **Decide them** Deduction approval
     kholta hai (sirf principal).
   - **No salary set** — roll par staff jinka salary structure nahi. Wo sheet se bahar rehte hain.
     **Set their salary** Salary setup kholta hai.
4. **Generate October 2026** dabayein (jo mahina aapne chuna). Sheet khulti hai.

Sheet par kaun hai: har wo vyakti jo mahine ke aakhri din tak join kar chuka tha aur mahine ke
pehle din se pehle chhod nahi chuka tha. Jo 16 tareekh ko join hua use 16 se paisa milta hai; jo
10 ko chhod gaya use 10 tak. Jo staff pichle mahine chhod gaya wo sheet par bilkul nahi hota.

Din kaise gine jaate hain, ye payroll setting **Days in a month** tay karti hai:

| Setting | Mahine ke din | Beech mahine join karne ya chhodne wale ke din |
|---|---|---|
| Calendar days (default) | 28 se 31 | Jitne calendar din wo roll par the |
| Fixed 30 | 30 | 30 mein se wo calendar din kam jab wo roll par nahi the |
| Working days | Mahina minus Sundays aur staff holidays | Jitne working din wo roll par the |

Sirf wahi din kaate jaate hain jinhe principal ne **cut** karna chuna. Jis staff ke salary
structure mein *Attendance deduction* band hai uska kabhi nahi kat-ta.

## Sheet check karein

Har line dikhati hai **Paid days** (mahine ke dinon mein se, aur beech mahine join/chhodne par
*On the roll*), **Cut** (kaate din, aur jo abhi *awaiting* hain), **Gross**, **Deductions** aur
**Net pay**. Upar ke tiles sheet ka jod dikhate hain, school ke apne PF aur ESI hisse ke saath.

**Details** line kholta hai: har earning aur deduction, aur jahan na diye dinon ke liye rakam
kati hai wahan *of ₹…*.

## TDS, bonus ya arrear

<!-- ability: payroll.prepare -->

Sirf draft par:

1. Staff ki line par **Details & amounts** dabayein.
2. **Typed on the sheet** ke neeche **Income tax (TDS)**, bonus, arrear ki rakam likhein — koi bhi
   component jo school ne sheet par likhne wala set kiya hai.
3. **Save amounts** dabayein. Line aur totals phir se nikalte hain.

Likhi hui rakam sirf is mahine ke liye hai. Zero us component ko hata deta hai jo salary structure
mein nahi hai.

## Ghante ke hisaab se paisa paane wale staff ke ghante

<!-- ability: payroll.prepare -->

Guest ya part-time teacher jiski salary **by the hour** set hai, *Paid days* ke neeche ghante
dikhata hai. Draft par:

1. Unki line par **Details** dabayein.
2. **Paid by the hour** ke neeche is mahine ke **Hours worked** likhein (jaise 42.5).
3. **Save hours** dabayein. Basic = hourly rate × ghante; line aur totals phir se nikalte hain.

Unke din dikhte hain par kabhi kat-te nahi, aur attendance ke faisle unke liye sheet nahi rokte.
Sheet phir se banane par ghante rehte hain.

## Advance ki kisht

Jab kisi staff ka advance wasool ho raha ho (**Payroll → Staff advances**), sheet uski mahine ki
kisht **Advance recovery** ke roop mein kaatti hai — us mahine ki net pay se kabhi zyada nahi;
baaki agle mahinon mein kat jaata hai. Ise likhna nahi padta. Wasooli sheet **approve** hone par
advance mein ginti hai, aur sheet reverse hone par wapas ho jaati hai. *Advance changed* note ka
matlab hai sheet banne ke baad advance diya, chhoda ya badla gaya: approve karne se pehle phir se
banayein.

## Phir se banayein

<!-- ability: payroll.prepare -->

Jab sheet banne ke baad salary ya deduction ka faisla badle, draft ke upar **Build again** dabayein
(ya Salary sheets par *Build … again*). Har line naye sire se nikalti hai; likhi hui rakam rehti
hai. Sheet par *Out of date* note un staff ke naam batata hai jinke faisle badle.

## Approve karein

<!-- ability: payroll.approve -->

1. **Approve** dabayein. Dialog batata hai kitne staff aur net pay kitni.
2. Dialog mein **Approve** dabayein.

Har staff ko payslip number milta hai (PS/2026-27/0001 …, financial year ki ek series). Approval
mana hota hai jab koi din abhi principal ke paas pending ho, sheet out of date ho, ya kisi ke
deductions uski salary se zyada hon.

## Payment karein

<!-- ability: payroll.pay -->

1. Approved sheet par **Pay salary** dabayein. Side panel khulta hai.
2. **Paid from** chunein — wo bank account ya cash jisse salary gayi.
3. **Date paid** dekhein (badalne tak aaj; mahina shuru hone se pehle nahi aur bhavishya ki nahi).
4. **Record payment of ₹…** dabayein.

Us date par accounts mein ek payment voucher jaata hai: teaching aur non-teaching staff ki salary
aur school ka PF aur ESI expense ke roop mein; bank ya cash net pay se credit; PF (staff aur
school), ESI, PT aur TDS jama hone tak payable ke roop mein. Sheet par **Accounts voucher** use
kholta hai.

Agar accounts ne voucher mana kiya (mahina locked, saal band) to sheet phir bhi paid hoti hai aur
**Not in accounts yet** dikhati hai. Mahina khulne par administrator use post karne ke liye
`php artisan payroll:post-accounts` chalata hai.

## Salary rokein, ya uska hissa dein

<!-- ability: payroll.pay -->

Draft ya approved sheet par (payment se pehle):

1. Line par **Details** dabayein.
2. **Hold or pay in part** ke neeche **Reason** likhein (documents baaki, aadha abhi aur aadha
   agle hafte).
3. Poori rokne ke liye **Paid now** khaali chhodein. Abhi hissa dene ke liye wo hissa likhein — ye
   net pay se kam hona chahiye.
4. **Hold salary** dabayein. Line *Held* ya *Part · ₹… now* dikhati hai.

**Remove hold** payment se pehle ise phir hata deta hai. Sheet phir se banane par bhi hold rehta hai.

Sheet pay hone par bank ya cash sirf abhi jaane wala hissa deta hai; roka hua hissa accounts mein
**Salary payable** mein rehta hai.

### Roka hua paisa dein

1. Paid sheet par line ke **Pay rest** dabayein (ya uski details mein **Pay the held ₹…**).
2. **Paid from** aur **Date paid** chunein (sheet pay hone se pehle nahi, bhavishya ki nahi).
3. **Record payment of ₹…** dabayein.

Accounts mein payment voucher jaata hai: Salary payable bank ya cash ke saamne. Phir line date ke
saath *Held · paid* dikhati hai, aur payslip batati hai kya roka gaya aur kab diya gaya. Sheet
reverse karne se ye voucher bhi cancel ho jaata hai.

## Payslips

Upar **Payslips** poore mahine ki print karta hai; line par **Payslip** ek print karta hai.
*Payslips* dekhein.

## Galat sheet reverse karein

<!-- ability: payroll.approve -->

1. Approved ya paid sheet par **Reverse** dabayein.
2. **Reason** likhein aur **Reverse sheet** dabayein.

Paid sheet ka voucher accounts mein cancel hota hai (uski reversing entry post hoti hai). Reverse
karne se diya hua paisa wapas nahi aata — wo sheet ke bahar settle hota hai. Phir Salary sheets se
mahina dobara generate ho sakta hai; nayi sheet salary structures se shuru hoti hai, purani likhi
rakam ke bina.

## Kaun kya kar sakta hai

| Ability | Kya karne deta hai |
|---|---|
| `payroll.view` | Sheets aur payslips dekhna |
| `payroll.prepare` | Sheet banana, rakam aur ghante likhna, phir se banana |
| `payroll.approve` | Approve aur reverse karna |
| `payroll.pay` | Payment record karna, salary rokna, roka hua paisa dena |
