---
module: M04
title: Subjects — what the school teaches, marks or grade, and what it takes to pass
roles: [super_admin, admin, principal, coordinator]
abilities: [subjects.manage, subjects.result]
screens:
  - /settings/subjects
keywords:
  - subject
  - theory
  - practical
  - pass marks
  - pass percentage
  - grade
  - marks to grade
  - grading
  - co-scholastic
  - subject category
  - report card section
  - elective
  - class subject
  - school's own subject
  - moral science
  - no pass mark
  - show in timetable
  - subject modules
  - maximum marks
audience: office, principal
---

# Subjects

## Ye screen kis kaam ki hai

Ismein woh sab hai jo school padhata hai: har subject ka exam
**theory**, **practical** ya **both** mein hota hai, uska result **marks**,
**grade**, ya **marks se grade** mein hai, **pass hone ke liye kitna
percentage** chahiye, app mein ye kahan dikhta hai, aur kaun si classes ise padhati hain.

**Har paper kitne marks ka hai, ye yahan set nahi hota.** Theory, practical aur
internal ke maximum marks admin ya principal **exam set up karte samay** tay karte hain,
kyunki unit test aur annual exam ek hi subject ke marks alag tarah
dete hain. Neeche *Marks kahan gaye?* dekhein.

## Marks, grade, ya marks → grade

**Result** column mein har row par teeno vikalp hain, taaki poore board ke subjects
ek saath set ho sakein:

| Vikalp | Teachers kya bharte hain | Report card kya dikhata hai |
|---|---|---|
| **Marks** | Marks | Marks |
| **Grade** | Seedha grade — marks nahi | Grade |
| **Marks → grade** | Marks | Woh grade jismein marks aate hain |

- **Sirf admin, principal aur super admin** ise badal sakte hain. Subjects kholne wale
  baaki sab dekhte hain ki kya chuna gaya, par badal nahi sakte. Kisi aur role ko
  ye tay karne dene ke liye **System → Permissions** par us role ke liye
  **Decide marks or grade** tick karein.
- Marks ko grade mein badalne wala scale (91–100 ke liye A1 aadi) exams ke saath
  set hota hai. Ye screen tay karti hai kaun se subjects use use karte hain.
- Naya **co-scholastic** subject *Grade* se shuru hota hai, naya scholastic
  *Marks* se — aapka alag ho to badlein.
- **Grade** wale subject ka pass mark nahi hota. Agar pehle tha, to number rakha jaata hai, isliye
  wapas *Marks* karne par wahi percentage laut aata hai.

## Subject jodein

**Subjects → Add subject** kholein. Naam aur code zaroori hain; code chhota aur
sthir hota hai (`SCI`, `SOC_SCI`) kyunki reports aur imports ise use karte hain, aur
naam badalne par bhi ye bana rehna chahiye. Short name woh hai jo marksheet ke column mein aa jaaye.

Neeche ka har vikalp ek **list hai jise aapka school** **Settings → Lists → Subjects**
mein sambhalta hai. Aap koi bhi value ka naam badal sakte hain, pehle se bani values ka bhi,
apni values jod sakte hain, aur jo use nahi karte unhe band kar sakte hain. Har value
batati hai **ye kaise kaam karti hai**, taaki marks, grades aur transfer certificate
ek hi tarah chalte rahein. Jaise, *Oral and written* *theory and
practical* ki tarah, aur *Descriptive indicators* *grade* ki tarah kaam kar sakte hain. Pehle se bani
value apna code rakhti hai. Aapki jodi value, kisi subject ke use karne ke baad, apna code rakhti hai.

**Whose subject** — shuru mein *Prescribed by the board* (CBSE, ICSE) ya
**school's own**: woh subject jo school apni marzi se padhata hai, jaise Moral
Science, GK, Abacus, Robotics, ya teesri bhasha jo board nahi maangta.
*school's own* ki tarah kaam karne wali value transfer certificate par tab tak nahi aati jab tak
aap use tick na karein.

**Examined as** — *theory only*, *practical only*, ya *theory and practical*,
aur jo aap jodein. Exam setup ise padh kar jaanta hai kin papers ke marks maangne hain.

**Subject category** — report card ke kis hisse mein subject print hota hai.
Har category apne alag hisse mein print hoti hai, uska naam heading hota hai,
aur usmein woh subjects hote hain jo *Show
this subject in* ke neeche **Report card** ke liye tick hain.

- CBSE schools *Scholastic* aur *Co-scholastic* se shuru karte hain. ICSE schools ko
  *Group I*, *Group II*, *Group III* aur *SUPW and Community Service* bhi milte hain.
  Aapka report card jo kuch aur print karta hai woh jodein, jaise *Life skills* ya *Additional
  subjects*.
- Har category batati hai ki usmein naya subject **marks** se shuru hoga ya
  **grade** se. Subject baad mein bhi badla ja sakta hai.
- Field ke neeche **Add a category** form chhode bina nayi category jodta hai:
  uska naam likhein, marks ya grade chunein, aur woh is subject ke liye
  chun li jaati hai.
- **Manage categories** list kholta hai (Settings → Lists → Subject
  categories).
- Ye shortcuts, aur baaki vikalpon ke neeche **Manage this list** links,
  sirf unhe dikhte hain jo lists sambhal sakte hain.

**Result as** — *Marks*, *Grade* ya *Marks → grade*, aur jo result types aap
jodein (sirf admin aur principal). Naya subject waise shuru hota hai jaisa uska report card
hissa kehta hai.

## Pass marks

Har marks wale subject ka ek box: **Pass marks (%)**.

- Ye exam jitne marks ka hai uska **percentage** hai. 20 ka unit test
  aur 80 ka annual exam dono 33% par hi pass hote hain — isiliye
  ye marks ki ginti nahi hai. CBSE mein **33** hai.
- Jis subject ka exam hota hai par jo bachche ko kabhi rokta nahi, uske liye **khaali chhodein**
  — school ke apne subject mein aam baat. Khaali ka matlab *no pass mark*; ye 0 nahi hai.
- 100 se upar mana hai: ek galti se poori class fail ho jaayegi.
- *Grade* wale subject ka box nahi hota.

Vikalp ke neeche list *33% to pass* ya *No pass mark* dikhati hai.

## Subject kahan dikhta hai

**Show this subject in** mein app ke har us hisse ka tick hai jo
subjects dikhata hai:

| Tick | Ye kya karta hai |
|---|---|
| Timetable | Subject ko weekly timetable mein periods milte hain |
| Subject-wise attendance | Iske liye period-dar-period attendance lagti hai |
| Homework and assignments | Teachers iske neeche kaam de sakte hain |
| Syllabus and lesson plans | Chapters, topics aur progress track hote hain |
| Study material and library | Notes aur books iske neeche rakhe jaate hain |
| Exams and marks entry | Ye exam schedule aur marks register par hota hai |
| Report card | Ye report card aur marksheet par print hota hai |
| Transfer certificate | TC par "subjects studied" ke neeche aata hai |

Naya subject har jagah tick hokar shuru hota hai; school ka apna subject **transfer certificate se
bahar** shuru hota hai. **All** aur **None** sab tick ya saaf karte hain.

## Kaun si classes ise padhati hain

Subject ki row par **Classes** dabayein aur woh classes tick karein jo ise padhati hain.
Tick ki gayi class *Taught here* dikhati hai.

## Marks kahan gaye?

13 September 2026 tak ye screen har subject ke theory, practical
aur internal ke **maximum aur pass marks** bhi rakhti thi, aur class ko apne numbers rakhne deti thi.
Ab ye **exam setup** ka kaam hai, jahan admin ya principal set karte hain ki
us exam mein har paper kitne ka hai.

Kuch phenka nahi gaya. Har subject ka pass mark us
percentage mein badla gaya jo uske purane numbers se banta tha — *80 + 20, pass 26 + 7* ban gaya **33%** — aur
purane numbers rakhe gaye taaki exam setup unhe de sake, aur school ko har paper
dobara type na karna pade.

## Subject hatana

Jo subject kisi class mein padhaya jaata hai woh **delete nahi ho sakta** — pehle use un classes se
hatayein. Jo subject aap ab nahi padhate, uska **Active** untick karein.

## Jab kuch kaam na kare

| Aapko kya dikhta hai | Iska matlab | Kya karein |
|---|---|---|
| List par Marks / Grade vikalp nahi | Aapka role subjects sambhal sakta hai par unka result tay nahi kar sakta | Admin ya principal se kahein, ya apne role ke liye *Decide marks or grade* tick karwayein |
| "Pass marks are a percentage — no more than 100." | Koi pass nahi ho paata | Percentage likhein, jaise 33 |
| "Pass marks start at 1%…" | 0 type kiya | Bina pass mark ke liye box khaali chhodein |
| Pass marks box nahi | Subject *Grade* par set hai | Ise *Marks* ya *Marks → grade* karein |
| "Another subject already uses that code" | Codes alag-alag hone chahiye | Koi aur code chunein, ya maujood subject edit karein |
| ":name runs in N classes" | Aapne use ho rahe subject ko delete karna chaha | Pehle use un classes se hatayein, ya bas Active untick karein |
| Maximum marks dhoondh rahe hain | Woh kahin aur chale gaye | Unhe exam setup mein, har exam ke liye set karein |
