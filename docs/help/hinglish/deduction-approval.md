---
module: M16
title: Deduction approval — which absent and leave days are cut from a salary
roles: [super_admin, admin, principal]
abilities: [payroll.approve_deductions]
requires: [attendance, leave]
screens:
  - /payroll/deductions
keywords:
  - deduction
  - salary deduction
  - salary cut
  - loss of pay
  - lop
  - absent salary
  - half day salary
  - leave without pay
  - lwp
  - late marks
  - waive
  - forgive
  - convert to leave
  - approve deductions
audience: principal
---

# Deduction approval (salary katauti ki manzoori)

**Staff → Payroll → Deduction approval.** Attendance ya leave ki wajah se salary se kuch bhi
tab tak nahin katta jab tak principal yahan approve na kare. Salary sheet sirf **Cut** wale
din kaatti hai; jo din abhi **Waiting** hai wo sheet par ruka hua dikhta hai, aur jab tak
ek bhi bacha hai sheet approve nahin ho sakti.

## Kya prastaavit hai

Us mahine roll par har staff ke liye (joining ki tareekh se, relieving ki tareekh tak):

| Register ya leave book mein | Prastaavit katauti |
|---|---|
| **Absent**, bina approve hui leave ke | 1 din |
| Register par **Leave**, jiske peechhe koi approve hui leave nahin | 1 din |
| **Half day**, bina approve hui leave ke | ½ din |
| **Unpaid** tarah ki approve hui leave (leave without pay) | 1 din, ya half day ke liye ½ |
| Saal ke balance se zyada **paid** leave | Balance se zyada wala hissa |
| Har 3 **lates** (sirf jab payroll setting *Lates per half day* bhari ho) | ½ din, teesre late par |

Present, Late (jab tak upar wali setting on na ho), On duty aur balance ke andar paid leave
kabhi nahin katti. **Ravivaar aur staff ki chhuttiyan kabhi nahin katti.** Sirf students ki
chhutti (PTM ka din) staff ke liye kaam ka din hai.

Jab payroll setting *Attendance deduction* off ho, ya jis staff ke salary structure mein ye
off ho, to kuch prastaavit nahin hota. Jis din kisi ne hajiri nahin lagayi wo prastaavit nahin
hota — wo register ka chhoota page hai, gairhaaziri nahin.

## Mahine ka faisla karna

<!-- ability: payroll.approve_deductions -->

1. Teer se mahina chunein (‹ September 2026 ›).
2. **Refresh proposals** dabayein. Register aur leave book dobara padhe jaate hain;
   naye din **Waiting** ki tarah aate hain.
3. Har din ke liye ek chunein:
   - **✔ Cut** — din salary se katta hai.
   - **✘ Forgive** — kyon, likhein (jaise *tabiyat kharab thi, application baad mein di*).
     Kaaran zaroori hai aur record par rehta hai.
   - **⇄ Make it leave** — ek paid leave chunein (har ek dikhata hai kitni bachi hai).
     Us din ke liye approve hui leave likhi jaati hai, balance kam hota hai aur register
     leave dikhata hai. Sirf absent din ya half day ke liye.
4. Ya sabhi ruke din ek saath kaatne ke liye **Approve all** dabayein. Dialog batata hai
   kitne din aur lagbhag kitni rakam. Agar **Person** mein ek vyakti chuna hai, to sirf
   usi ke din approve hote hain.

**Est. amount** sirf andaaza hai: payroll setting *Days in a month* ke hisaab se kamaye
gross ka ek din ka hissa. Asli rakam salary sheet nikaalti hai. *No salary set* ka matlab
hai us vyakti ka abhi salary structure nahin hai.

Har faisla record karta hai ki kisne, kab aur kyon kiya, aur activity log mein jaata hai.

## Jab register baad mein badle

Attendance ya leave badalne ke baad phir se **Refresh proposals** dabayein. Jis din ka
register nahin badla uska faisla rehta hai. Jo din badla (absent ko present kiya, leave
cancel hui) uski purani row alag rakh di jaati hai — record par rehti hai — aur agar ab bhi
katauti hai, to **Waiting** ki tarah wapas aati hai. Uske baad salary sheet dobara banayein.

Leave banaya gaya din tab tak wahi faisla rakhta hai jab tak leave rehti hai. Ise wapas
karne ke liye **Staff Leave** screen par leave cancel karein aur refresh karein: din faisle ke liye
wapas aa jaata hai.

## Salary approve hone ke baad

Jab mahine ki salary sheet approve ya pay ho jaati hai, uske faisle jam jaate hain —
inhi par salary di gayi. Screen ye batati hai aur buttons hat jaate hain. Kuch badalna ho
to pehle sheet ko reverse karna padta hai.

## Jab kuch mana ho jaaye

| Message | Kyon | Kya karein |
|---|---|---|
| "Say why the day is forgiven" | Forgive ke liye kaaran chahiye | Kaaran likhein |
| "… has no Casual leave left" | Din ko leave banane ke liye balance kam hai | Doosri tarah ki leave chunein, ya cut ya forgive karein |
| "… is unpaid" | Leave without pay se bhi salary kategi | Paid leave chunein |
| "Only an absent day or a half day can be made leave" | Din pehle se leave hai (LWP, balance se zyada) | Leave screen par wo leave badlein |
| "The register for this day changed after it was proposed" | Attendance badal gayi | Refresh proposals dabayein aur nayi row ka faisla karein |
| "The salary for … is already approved" | Mahina jam gaya hai | Pehle salary sheet reverse karein |
