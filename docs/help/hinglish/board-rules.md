---
module: M01
title: Board rules — what the board means for results
roles: [super_admin, admin, principal]
abilities: [settings.board]
screens:
  - /settings/board
keywords:
  - board rules
  - board profile
  - best of five
  - best five subjects
  - CBSE rules
  - ICSE rules
  - compartment
  - attendance eligibility
  - circular
audience: office, principal, exam controller
---

# Board rules

**System → Board rules** kholein. Result banate samay school ke board ke niyam yahan hote hain:

| Niyam | Ye kya karta hai |
|---|---|
| **Count the best … subjects** | Total aur percentage sirf sabse achhe N subjects ko ginte hain. Khaali chhodein to har marks wala subject ginta hai |
| **Always counted** | Woh subjects jo marks kuch bhi hon, total mein aate hain — jaise English, jahan board kehta hai |
| **Compartment up to** | Naya result *Compartment up to* mein kis value se shuru hota hai |
| **Attendance needed** | Naya result *Attendance needed* mein kis value se shuru hota hai |
| **Report card design** | Is board ke results kis card par print hote hain, jab result khud koi card nahi chunta |

Board khud **School details** par chuna jaata hai. Koi class dusre board ko bhi follow kar sakti hai
— jaise primary classes ke liye school ki apni scheme — *Which
board each class follows* ke neeche.

## Circulars ki tarah, date ke saath

Niyam **versions** mein hote hain, har ek kisi din se **in force from** — jis din board ka
circular laagu hota hai — aur uske saath circular ka reference. Result woh version use karta hai
jo uske aakhri exam ke aakhri din laagu tha.

Jab kisi version par result ban jaata hai, to woh **read-only** ho jaata hai, taaki woh result
hamesha ek jaisa padha jaaye. Jab board apni scheme badle, to jis din se badlav laagu ho us din se **Start a new
version** dabayein, aur wahi badlein jo circular ne badla. Naya version us samay ke andar
shuru nahi ho sakta jo kisi bane hue result ne pehle hi tay kar diya hai.

## Shuruaat ke vikalp

Jab koi niyam nahi hain, *Start from* aam taur par chhapi schemes deta hai — CBSE
secondary aur senior secondary, ICSE, aur *every subject counted*. **Inhe is saal ke
circular se check nahi kiya gaya hai.** Har number check karein, circular ka reference bharein,
phir save karein.

## Report card par

Jo subject total se bahar hai, us par star (*) lagta hai, aur marks ke neeche ek line aati hai:
*Not counted in the total and percentage.* Pass hone ka niyam nahi badalta: student ko
phir bhi har subject ke apne pass marks chahiye.

## Jab kuch kaam na kare

| Message | Kya karein |
|---|---|
| "Results have been made on this version, so it cannot change." | Jis din se badlav laagu hai us din se naya version shuru karein |
| "Results up to … were made on the earlier rules." | Naye version ke liye baad ka din chunein |
| "This board already has rules from …" | Uski jagah woh version kholein, ya koi aur din chunein |
| "Give the day these rules start from." | *In force from* bharein |
