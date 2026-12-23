---
module: M05
title: Attendance reports — students and staff, by month, by year, below the line
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher, clerk, receptionist, librarian, accountant]
abilities: [reports.attendance.students, reports.attendance.staff]
requires: [attendance]
screens:
  - /reports/attendance/students
  - /reports/attendance/students?report=year
  - /reports/attendance/students?report=defaulters
  - /reports/attendance/students?report=summary
  - /reports/attendance/staff
  - /reports/attendance/staff?report=year
keywords:
  - attendance report
  - student attendance report
  - staff attendance report
  - monthly attendance
  - month report
  - year summary
  - yearly attendance
  - attendance percentage
  - below 75
  - low attendance
  - defaulters
  - class summary
  - attendance register
  - export attendance
  - attendance csv
  - attendance excel
  - hajiri report
  - haziri report
  - attendance report dikhao
  - mahine ki attendance
  - saal bhar ki attendance
  - kam attendance wale bachche
  - staff ki hajiri
audience: office, principal, teacher
---

# Attendance reports (hajiri ki reports)

Ye reports sirf padhne ke liye hain — hajiri **Academics → Student attendance** aur
**Staff → Staff attendance** par lagti hai. Students aur staff ki reports alag hain,
taaki kisi role ko ek di ja sake bina doosri ke:

- **Reports → Attendance · students** — chaar tabs: **Month report**, **Year
  summary**, **Below 75%** aur **Class summary** (phone par: *Month*, *Year*,
  *Below 75%*, *Classes*).
- **Reports → Attendance · staff** — do tabs: **Month report** aur **Year
  summary**.

Jo padhata hai lekin jiske paas *See every class* nahin hai, use sirf wahi classes aur
sections dikhte hain jo wo padhata hai.

**Percentage kaise nikalta hai:** sirf wahi din gine jaate hain jab sach mein hajiri lagi.
Late poora din ginta hai, half day aadha, leave aur absent kuch nahin. Ravivaar aur
ghoshit chhuttiyan nahin gini jaatin. 75% se kam wale ko **Low** likha jaata hai.

## Ek section ka mahina dekhna
<!-- ability: reports.attendance.students -->

1. **Reports → Attendance · students** par jaayein. **Month report** khula hota hai.
2. **Class** chunein, phir **Section**. (Jis class mein section nahin hain, usmein
   Section box nahin hota.)
3. Mahine ke naam ke paas **‹** aur **›** se mahina badlein. Ye abhi ke mahine par khulta hai;
   **›** wahin ruk jaata hai.
4. Upar ke chaar ank padhein: **Average** (hajiri wale dinon par), **Working
   days** (ab tak, Ravivaar aur chhuttiyan chhodkar), **Absences** (absent wale din,
   sab milakar) aur **Below 75%** (kitne students). Har ank ek link hai:
   Average aur Working days Calendar kholte hain, Absences absent students kholta hai,
   Below 75% line se neeche wale kholta hai.
5. Kaise dekhna hai chunein — **People**, **Calendar** ya **Sheet**:
   - **People** — har student ka ek card: percentage, ek bar, har status ki ginti,
     aur har din ka ek chhota square. Card par **See the month** us student ka mahina
     calendar ki tarah kholta hai. **Find by name or number** cards ko kam karta hai;
     **Below 75%** aur **Absent** sirf wahi students dikhate hain (button par number
     batata hai kitne); **Order** mein *By roll number*, *A to Z* ya *Lowest first* hai.
   - **Calendar** — section ka mahina, har din present ke hisse se rang mein:
     90% aur upar hara, 75–89% peela, 75% se neeche laal; Ravivaar aur chhuttiyan grey.
     **Din par tap karein** aur dekhein kitne present the aur kaun absent, late, half day
     ya leave par tha.
   - **Sheet** — har student har din ke saamne, har status ki ginti aur percentage ke saath;
     75% se kam wale par *Low*. Phone par nahin milta — wahan People aur Calendar
     zyada achhe se padhe jaate hain.
6. Mahina download karne ke liye **Export to Excel** dabayein (neeche *Spreadsheet ki tarah
   download karna* dekhein).

## Saal ko mahine-wise dekhna
<!-- ability: reports.attendance.students -->

1. **Reports → Attendance · students** par jaayein aur **Year summary** chunein.
2. Session **April se March** chalta hai. **Every section** chunne par har section ki
   ek row hoti hai, aur ek *Whole school* line.
3. Chaar ank padhein (**Year average**, **Working days**, **Absences**,
   **Below 75%**), phir **Month by month** bars — 75% se neeche wali bar laal hoti hai.
4. Table mein har mahine ka percentage hara / peela / laal hota hai, phir
   **Year** percentage aur **Absent**. Aane wale mahine khaali rehte hain. Chhota aur
   sort karne ke liye **Find**, **Below 75%**, **Absent** aur **Order** (*Class order*,
   *A to Z*, *Lowest first*) use karein.
5. Kisi section par click karein (ya upar uski **Class** aur **Section** chunein) aur
   uske **students** isi tarah mahine-wise dekhein, *Whole section* line ke saath.
   **‹ Every section** peechhe le jaata hai.
6. Doosra saal dekhne ke liye page ke upar session badlein.
7. **Export to Excel** screen par jo hai wo download karta hai: har section, ya chune gaye
   section ke students.

## Line se neeche wale students dhoondhna
<!-- ability: reports.attendance.students -->

1. **Reports → Attendance · students** par jaayein aur **Below 75%** tab chunein.
2. **From** aur **To** bharein — kin tareekhon ke beech ginna hai. Ye session ki shuruaat
   aur aaj se shuru hote hain.
3. Chahein to ek **Class** chunein (default mein *All classes*), phir uska **Section**
   (*All sections*).
4. **Below** mein line chunein: 60%, 65%, 70%, 75%, 80%, 85% ya 90%. Tab ka naam
   bhi badal jaata hai (*Below 80%*).
5. List mein line se neeche har student dikhta hai, sabse kam pehle, **Class**,
   **Days marked**, **Absent** aur **Attendance** ke saath. Kisi heading par click karke
   usse sort karein; dobara click karein to order ulta ho jaata hai.
6. **Export to Excel** list download karta hai.

*"Nobody below 75%"* ka matlab hai un tareekhon mein har student line par ya usse upar hai.

## Sections ki tulna karna
<!-- ability: reports.attendance.students -->

1. **Reports → Attendance · students** par jaayein aur **Class summary** chunein.
2. **From** aur **To** bharein.
3. Har section mein **On roll**, **Days marked**, **Absences** aur uska
   **Attendance** percentage dikhta hai, 75% se kam ho to laal. *Not marked* ka matlab
   hai un tareekhon mein uski hajiri nahin li gayi.
4. **Export to Excel** table download karta hai.

## Staff ki hajiri dekhna
<!-- ability: reports.attendance.staff -->

1. **Reports → Attendance · staff** par jaayein.
2. **Month report** — **‹ ›** se mahina badlein aur wahi chaar ank aur
   **People**, **Calendar** aur **Sheet** views dekhein jaise students ke liye (yahan Order
   *By name*, *A to Z* ya *Lowest first* hai). Staff ke status mein **OD — on duty**
   bhi hai.
3. **Year summary** — har staff mahine-wise, April se March, ek *All staff* line ke
   saath. **Find**, **Below 75%**, **Absent** aur **Order** upar jaise hi kaam karte hain.
4. **Export to Excel** jo tab khula hai use download karta hai.

## Spreadsheet ki tarah download karna

**Export to Excel** (upar daayein) khula hua tab Excel file mein download karta hai. Settings → School details
par print header (letterhead) upload hai to wo sabse upar aata hai:

- **Month report** — har student (ya staff) ki ek row: roll, code, naam, har din ka
  ek column status ke saath (Ravivaar ya chhutti ke liye *-*, hajiri na lagi ho to khaali),
  har status ki ginti, hajiri wale din aur attendance %.
- **Year summary** — har section ya vyakti ki ek row: har mahine ka percentage, phir
  saal %, hajiri wale din aur absent.
- **Below 75%** — admission no, naam, class, hajiri wale din, absent, attendance %.
- **Class summary** — class, on roll, hajiri wale din, absences, attendance %.

File mein hamesha chuni gayi class, section aur tareekhon ka poora mahina, saal ya list
hoti hai. Screen par **Find**, **Below 75%** aur **Absent** sirf jo aap dekhte hain use
kam karte hain, file ko nahin.

## Kya galat ho sakta hai

- **"Nobody on this register"** — chuni gayi class aur section mein us mahine koi student
  roll par nahin hai, ya koi class nahin chuni. Students wali class aur section chunein.
  Staff ke liye: us mahine staff roll par koi nahin tha.
- **Jo class chahiye wo list mein nahin hai** — aapko sirf wahi classes dikhti hain jo aap
  padhate hain. Admin se System → Permissions par *See every class* maangein.
- **Sheet button nahin hai** — phone par nahin milta. Phone ko tircha karein ya computer
  use karein, ya People aur Calendar padhein.
- **› aage nahin jaata** — report un mahinon ko nahin kholti jo abhi shuru nahin hue.
- **Kisi mahine ya section mein *Not marked* dikhta hai** — uski hajiri save nahin hui.
  Attendance screen par hajiri lagayein.
- **Pichhle saal ke ank** — page ke upar session badlein.
- **Report menu nahin hai** — reports ki apni permission chahiye
  (*Attendance · students* ya *Attendance · staff*), jo hajiri lagane se alag hai.
