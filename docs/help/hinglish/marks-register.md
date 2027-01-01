---
module: M11
title: Marks register — a whole class's marks in every subject, one part at a time
roles: [teacher, class_teacher, head_of_department, vice_principal, principal, admin]
abilities: [exam.marks.register, exam.marks.all, exam.marks.reopen]
screens:
  - /exams/register
  - /exams/register/summary
  - /exams/register/log
keywords:
  - marks register
  - enter marks for the whole class
  - all subjects at once
  - periodic test marks
  - notebook marks
  - subject enrichment
  - co-scholastic grades
  - marks not entered
  - who entered the marks
  - marks log
audience: class teachers, office, exam in-charge
---

# Marks register

**Examination → Marks register.** Isme wahi marks hote hain jo
[Marks entry](marks-entry.md) mein, bas ulti tarah se rakhe hue. Marks entry
ek subject aur uske hisse aade dikhata hai. Register result ka ek hissa dikhata hai,
jaise *Periodic Test 1* ya *Term 1*, **har subject aada** aur
section ke students khade. Class teacher subject teachers ki award lists se poori class
ek hi page par type kar sakta hai.

Ek screen par jo type karte hain wo doosri par dikhta hai.

Register ke teen tabs hain: **Register**, **Summary** aur **Log**.

## 1. Register — marks type karna

**Exam**, **Class**, **Section** aur **Marks of** (result ka
hissa) chunein. Chaaron chunne par grid khulta hai. Naya choice khulne tak
*Loading the marks…* dikhta hai. Exam badalne par wahi *Marks of* rehta hai, agar naye
exam mein us naam ka hissa hai.

| Column | Ye kya hai |
|---|---|
| Roll no · Name · Adm no | Section ke students, roll number ke kram mein. Aage scroll karte samay Roll no aur naam dikhte rehte hain |
| Attendance | Is session mein present din / mark hue din, daily attendance register se. Ise yahan type nahi karte |
| Har subject ka ek column | Is hisse mein subject kitne ka hai — *English out of 10* — ya grade wale subject ke liye **Grade** |

- **Grade wale subjects** (Art, Value Education, life skills…) mein exam ka ek grade
  hota hai, isliye wo class ke **sabse bade** hisse ke saath dikhte hain, jaise *Term 1* ya
  *Annual exam*. *Marks of* list us hisse ke aage **with grades** likhti hai.
- **worked out** mark wala hissa pehle ke tests se laaya jaata hai. Ye dikhata hai
  kitna banta hai aur type nahi ho sakta.
- Jo student koi optional subject nahi leta uske us column mein **—** dikhta hai.
- **Views**: **All** har column dikhata hai. Har subject category ka ek tab (jaise
  *Scholastic*, *Co-scholastic*, *Life skills*) sirf wahi
  subjects dikhata hai, aur **Subject** grid ko ek subject tak chhota karta hai. Views badalne se
  aapka type kiya kabhi nahi khota.
- Classes XI–XII: **Stream** list ko ek stream tak chhota karta hai.
- **Students**: tab dikhta hai jab section ka koi student chala gaya ho. *LWTC* ya
  *Transferred* chunkar unke marks dekhein. Wo badle nahi ja sakte.
- **Attendance**, **Number marks** aur **Grade marks** sirf wahi columns dikhate hain.
- **Copy**, **Excel**, **CSV** aur **Print / PDF** wahi dete hain jo screen par hai.
  PDF ke liye print box mein *Save as PDF* chunein.

### Periodic test ke marks, class ke hisab se

Kis class ka PT kaise khulega, ye uske Exam setup se tay hota hai:

| Exam setup mein | Register mein |
|---|---|
| PT apne marks wala hissa (aksar I–VIII) | Har subject ka ek box |
| PT **From earlier tests**, 3 mein se best 2 (aksar IX–X) | Har subject mein PT-1, PT-2, PT-3 ke box, har ek ka scaled mark, phir Best of 2 aur PT |
| Sirf Theory aur Practical (aksar XI–XII) | PT nahi hota |

### Type karna

| Ye karne ke liye | Ye karein |
|---|---|
| Agle student par jaayein | **Enter** (ya ↓). Aakhri student par Enter agle subject ke upar jaata hai |
| Wapas upar jaayein | ↑ |
| Absent mark karein | **A** type karein. Ye *AB* dikhata hai |
| Aadhe marks dein | **32.5** |
| Grade dein | Bade ya chhote akshar mein type karein, jaisa scale par hai |
| Marks mitayein | Box khaali karein |
| Excel se copy karein | Ek block copy karein, pehle box par click karein, paste karein. Ye neeche aur aage bharta hai |
| Student dhoondein | **Find a student**: naam, roll number ya admission number |
| Dekhein kaun bacha hai | **Only students with a box empty** par tick karein |

Har badli hui row type rokne ke thodi der baad **apne aap save hoti hai**. Neeche ki
bar *Waiting… / Saving… / Saved 10:42* batati hai. Agar internet chala jaaye,
to aapke marks screen par rehte hain aur **Retry** unhe bhejta hai.

Galat box **laal** ho jaata hai, kaaran batata hai, aur jab tak aap theek nahi karte **save nahi hota**.
Udaharan: 10 ke box mein *11*, *7x*, ya aisa grade jo
scale par nahi hai. Baaki class phir bhi save hoti hai.

### Lock wale subjects

Marks entry par **submitted** subject ki heading mein lock dikhta hai, aur uske
boxes mein type nahi ho sakta. Mark badalne ke liye principal ya head se kahein ki
Marks entry par wo list **Reopen** karein.

Jab poore exam ki marks entry **closed** ho, ya saal band ho, to
register sirf padhne ke liye hota hai.

### Kaun kya dekhta hai

Teachers sirf wahi subjects aur sections dekhte hain jo wo padhate hain, jaise office ne
unhe *Timetable setup → Subject teachers* par set kiya hai — aur class teacher apne section ke
saare subjects dekhta hai. Jise *Enter marks
for every class* ki ijaazat hai wo har subject dekhta hai.

## 2. Summary — kaun peechhe hai

Har class aur exam ke har hisse ki ek line, har section ka ek chip:
*A · 3 left* ka matlab teen students ka us hisse mein abhi kam se kam ek box khaali hai,
aur *B · done* ka matlab har box bhara hai. Students aur unke chhoote subjects dekhne ke liye
chip par click karein. **Open in register** wo
section aur hissa kholta hai.

## 3. Log — kisne kya type kiya

- **Entries**: exam ka har mark aur grade, pehli baar kab daala gaya, aakhri baar kisne
  type kiya, aur aakhri baar kab badla. Naya pehle. Usse pehle har value kisne type ki
  ye dekhne ke liye **Changes** dekhein.
- **Changes**: har mark ya grade jo value hone ke baad badla ya mitaya gaya
  (purana → naya), aur har submit, reopen aur close uske kaaran ke saath.

Log ko Class, Section, Part aur Subject se chhota karein. Log ko koi edit ya
delete nahi kar sakta.

## Jaanne laayak

- **Marks register** ki apni permission hai (System → Permissions). **Edit**
  se vyakti type kar sakta hai, aur iske bina register sirf padhne ke liye hai. Jis role ke paas
  pehle se Marks entry thi use register bhi waise hi diya gaya.
- Box kya leta hai, subject ko kya lock karta hai, aur change log bilkul
  Marks entry jaise hi hain.
- Purana ERP box mein kuch bhi le leta tha, jaise *ML* ya *20/ML*. Ye wala
  marks, absent ke liye **A**, ya grade leta hai.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab kya hai | Kya karein |
|---|---|---|
| List mein koi class nahi | Is exam mein aap kisi subject ke teacher nahi hain | Office se kahein ki aapko Timetable setup → Subject teachers par jodein |
| *Marks of* khaali hai | Is exam ke liye class ka marks distribution set nahi hai | Office ise Exams → Marks distribution par set karta hai |
| "This box is out of 10." | Number hisse ki limit se zyada hai | Use theek karein |
| "Type marks like 32 or 32.5, or A for absent." | Marks box mein akshar ya nishaan | Number type karein, ya A |
| "Type one of A1, A2, …, or AB for absent." | Aisa grade jo scale par nahi hai | Scale ka grade type karein |
| Koi subject nahi dikhta, grade scales ke baare mein note ke saath | Is class mein us grade wale subject ke liye koi grade scale nahi | Admin Examination → Grade scales par ek set karta hai |
| Subject ki heading mein lock | Wo list Marks entry par submit ho chuki hai | Principal se wahan Reopen karne ko kahein |
| "Marks entry for … was closed on …" | Poora exam band hai | Principal se Marks entry par dobara kholne ko kahein |
