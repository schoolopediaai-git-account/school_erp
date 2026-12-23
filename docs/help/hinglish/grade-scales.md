---
module: M11
title: Grade scales — the grades a subject can get, versioned by date
roles: [super_admin, admin, principal]
abilities: [exams.grades]
screens:
  - /exams/grades
keywords:
  - grade scale
  - grading
  - A1 A2 B1
  - grade point
  - co-scholastic grades
  - marks to grade
  - needs improvement
  - new version
  - circular
audience: office, principal
---

# Grade scales (grade ki taalika)

## Ye screen kis liye hai

**Examination → Grade scales** mein wo grades hote hain jo kisi subject ko mil sakte hain.
School mein aam taur par kuch scales hote hain:

- ek **scholastic** scale, jismein marks grade mein badalte hain — 91% se A1,
  81% se A2, aur aise hi;
- ek **co-scholastic** scale, jismein teacher seedha grade deta hai — A, B, C;
- shayad sabse chhoti classes ke liye ek shabdon wala scale.

Subjects par **Grade** set kiye gaye subjects ko seedha scale par grade milta hai.
**Marks → grade** set kiye subjects mein marks lagte hain, aur total grade ki tarah dikhta hai.

## Scale jodna

**Add scale** dabayein, phir ya to:

- **template se shuru karein** — aapke board ke template pehle dikhte hain. Templates har
  scheme ka aam matlab hain, **pakka niyam nahin**: scale use karne se pehle har grade ko
  apne board ke abhi ke circular se milayein; ya
- **khaali se shuru karein** — naam dein aur chunein ki marks grade mein badlenge ya grade
  seedha diya jaayega.

## Grades

Har row ek grade hai:

| Box | Matlab kya hai |
|---|---|
| Grade | Report card par kya chhapta hai — A1, B, Good |
| From % | Sirf marks scale: grade yahan se agle grade tak chalta hai |
| Grade point | Jahan scheme mein ho — 10, 9 |
| Remark | Uske paas ke shabd — Outstanding |
| Not passed | Is grade wala result paas nahin hai — *needs improvement* |

- Marks scale ka sabse neeche ka grade **0** se shuru hota hai, taaki har total ka grade ho.
- Percentage pehle round nahin hota: **90.5% us grade se neeche hai jo 91 se shuru hota hai**.
- **Reference** wo circular ya faisla hai jiske hisaab se grades bane hain. Ise bharein.

## Scale kahan lagta hai

Jin **subject categories** aur **classes** ko ye grade karta hai unhe tick karein. Kuch
tick na ho to har jagah lagta hai. Jab do scales kisi subject ko grade kar sakte hain, to
zyada khaas wala jeetta hai: category aur class, phir class, phir category, phir har jagah.
Marks se grade dikhane wala subject sirf marks scale use karta hai.

## Versions

Scale apna har version rakhta hai. Exam ke **pehle din** jo version laagu hai wahi us exam
ko grade karta hai.

- Jaise hi kisi ko kisi version par grade milta hai, wo **read-only** (*in use*) ho jaata hai.
- Jab board apne grades badle, to jis din se badlaav laagu hai us din se **Start new version**
  dabayein. Ye ek copy ki tarah shuru hota hai; iske grades badlein aur save karein. Us din se
  exams ise use karte hain; pehle ke exams — aur unki marksheets — apna purana rakhte hain.
- Jis version par kisi ko grade nahin mila wo hataya ja sakta hai.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab kya hai | Kya karein |
|---|---|---|
| "The lowest grade has to start at 0%…" | Kuch totals ka koi grade nahin hoga | Sabse neeche wale grade ka *From %* 0 karein |
| "Two grades start at the same percentage." | Do rows takra rahi hain | Har ek ko apna alag shuru ka percentage dein |
| "Grades have been given on this version…" | Ye use mein hai | Kisi tareekh se naya version shuru karein |
| "Exams from that day have already been graded…" | Naya version purane se grades le lega | Un exams ke baad shuru karein |
| Marks entry kehta hai koi grade scale laagu nahin | Us subject aur class ke liye koi scale nahin | Kisi scale par uski subject category ya class tick karein |
