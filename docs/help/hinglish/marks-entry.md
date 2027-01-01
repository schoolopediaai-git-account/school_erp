---
module: M11
title: Marks entry — typing an exam's marks, quickly, and handing them in
roles: [teacher, class_teacher, head_of_department, vice_principal, principal, admin]
abilities: [exam.marks.enter, exam.marks.all, exam.marks.reopen]
screens:
  - /exams/entry
keywords:
  - marks entry
  - enter marks
  - type marks
  - absent in exam
  - half marks
  - paste marks from excel
  - submit marks
  - reopen marks
  - marks locked
  - periodic test marks
  - notebook marks
  - enter grades
  - co-scholastic grades
audience: teachers, office
---

# Marks entry

**Examination → Marks entry.** Aap ek baar mein ek subject ke liye har student ke marks
type karte hain. Har row apne aap save hoti hai.

## 1. Apni list dhoondein

Upar **exam** chunein. Sirf wahi exams dikhte hain jinki **date sheet nikal chuki hai**,
kyunki tab tak har hissa kitne marks ka hai wo tay ho jaata hai.

Har card ek **subject list** hai: subject, section, kitne students ke
saare marks hain (*28/40*), aur wo kis haal mein hai:

| Card par likha hai | Matlab |
|---|---|
| **Not started** | Abhi koi marks type nahi hue |
| **In progress** | Kuch marks type hue |
| **Ready to submit** | Har student ke har marks hain |
| **Submitted** | Jama ho gaya aur lock hai |

**To do** submitted lists chhupata hai; **All lists** sab dikhata hai. Zyada
classes hon to **Class** se chhota karein.

**Teachers sirf wahi subjects aur sections dekhte hain jo wo padhate hain**, jaise office ne
unhe *Timetable setup → Subject teachers* par set kiya hai, aur class teacher apne section ke
saare subjects. School ke heads har list dekhte hain.

## 2. Marks type karein

Card par click karein. Har student ki ek row hoti hai, roll number ke kram mein, aur result ke har
type hone wale hisse ka ek column — *Notebook out of 10*, *Term exam out of 80*.

| Ye karne ke liye | Ye karein |
|---|---|
| Agle student par jaayein | **Enter** (ya ↓). Aakhri student par Enter agle column ke upar jaata hai |
| Wapas upar jaayein | ↑ |
| Absent mark karein | **A** type karein — ye *AB* dikhata hai |
| Aadhe marks dein | **32.5** |
| Marks mitayein | Box khaali karein |
| Excel se marks copy karein | Excel mein column (ya kai columns) copy karein, pehle student ke box par click karein, paste karein |
| Sabko same notebook marks dein | Column ke upar **Fill empty boxes with** mein number type karein, **Fill** dabayein. Sirf khaali boxes badalte hain |
| Ek student dhoondein | **Find a student** mein naam ya roll number ka hissa type karein |
| Dekhein kaun bacha hai | **Only students with marks missing** par tick karein |

- **auto** mark wala hissa — *Periodic test out of 10 · worked out from Periodic
  Test 1, Periodic Test 2* — **kabhi type nahi hota**. Ye un tests ke
  marks se nikalta hai: har test ka hissa, agar school ne "best
  N" chuna to best wale ka average, 10 mein scale karke. Jab tak kisi test mein us student ke marks na hon, ye **—** dikhata hai.
- **Total** aapke type karte hi sab jodta hai. Pass mark se kam total
  **laal** dikhta hai.
- Galat box — 10 ke box mein *11*, ya *7x* — **laal** ho jaata hai, kaaran batata hai,
  aur jab tak aap theek nahi karte **save nahi hota**. Baaki class phir bhi save hoti hai.
- Neeche ki bar **Waiting… / Saving… / Saved 10:42** batati hai. Agar internet
  chala jaaye, to aapke marks screen par rehte hain aur **Retry** unhe bhejta hai.

## 3. Submit karein

Jab har student ka har box bhar jaaye, **Submit marks** dabayein. List lock ho jaati hai. **Next:
Science · VIII A ›** aapko seedha agli adhoori list par le jaata hai.

Agar koi mark badalna zaroori ho to submitted list principal ya head (*Reopen*) dwara **reopen**
ki ja sakti hai. **Why reopen?** bharna zaroori hai; phir teacher use dobara submit karta hai.

## Poora exam band karna

Jab exam ki **har** subject list submit ho jaaye, to principal ya head lists ke upar
**Close marks entry** kar sakta hai. Uske baad exam mein kuch nahi
badalta — na mark, na grade, aur koi list reopen nahi ho sakti — jab tak koi
**Why open it again?** bhar kar use dobara nahi kholta. Dono har list ke
change log mein likhe jaate hain.

## Band saal

Band ho chuka session (Academics → Promotion) sirf padhne ke liye hai: usme na koi mark
daala ja sakta hai, na submit, reopen ya close, aur poore exam ke marks
dobara nahi khul sakte. *Reopen a closed session* wale vyakti ko pehle saal
kholna hoga. [Promotion](promotion.md) dekhein.

## Badlav

List ke neeche, **Changes** har wo mark ya grade dikhata hai jo value hone ke baad badla ya mitaya gaya
— purani value, nayi value, kisne aur kab — aur har
submit aur reopen uske kaaran ke saath. Pehli entry badlav nahi hai. Is log ko koi
edit ya delete nahi kar sakta.

## Jaanne laayak

- **Optional subjects** sirf un students ki list dikhate hain jinhone unhe chuna (Academics →
  Optional subjects). Wahan kisi ek student se hataya gaya **normal subject** bhi us
  student ko uski list se hata deta hai.
- **Seedha grade wale subject** (jaise Art) mein har student ka ek **Grade** box hota hai. Uske scale ka
  grade type karein — bade ya chhote akshar — aur absent ke liye **AB** (A ek
  grade ho sakta hai, isliye yahan sirf A absent nahi hai). Grades aur unka matlab list ke
  upar dikhta hai. Ye tab khulta hai jab subject par koi grade scale lagta hai
  (Examination → Grade scales).
- **Marks se grade dikhane wala subject** aam tarah marks leta hai; total ke paas ka **Grade**
  column row poori hone par wo grade dikhata hai jo total tak pahunchta hai.
- Jo subject apni class se alag tarah mark hota hai — Physics 70 + 30 — wo columns mein apna
  "out of" dikhata hai.
- Permissions (System → Permissions): *Marks entry* page kholta hai; *Enter marks
  for every class* aapki apni list ke badle har list dikhata hai; *Reopen submitted
  marks* ek list unlock karta hai.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab kya hai | Kya karein |
|---|---|---|
| "No subject list of yours is in …" | Us exam mein aap kisi subject ke teacher nahi hain | Office se kahein ki aapko Timetable setup → Subject teachers par jodein |
| List mein koi exam nahi | Abhi kisi exam ki date sheet nahi nikli | Office use Exams par nikalta hai |
| "Notebook is out of 10." | Number box ki limit se zyada hai | Use theek karein |
| "Type marks like 32 or 32.5, or A for absent." | Box mein akshar ya nishaan | Number type karein, ya A |
| "1 student still has marks missing." | Khaali box ke saath submit kiya | Use bharein, ya absent ke liye A type karein |
| "… were submitted by … Ask for them to be reopened" | List lock hai | Principal se Reopen karne ko kahein |
| "Say why the list is being reopened" | *Why reopen?* khaali hai | Kaaran likhein, phir Reopen karein |
| "Marks entry for … was closed on …" | Poora exam band hai | Principal se dobara kholne ko kahein |
| "… subject lists are not submitted yet" (Close par) | Kuch lists abhi khuli hain | Pehle unhe submit karein |
| "… is graded, but no grade scale applies…" | Is subject aur class ke liye koi scale nahi | Admin se Grade scales par ek set karne ko kahein |
| Periodic test — dikhata hai | Jis test se ye banta hai usme abhi us student ke marks nahi | Pehle us test ke marks daalein |
