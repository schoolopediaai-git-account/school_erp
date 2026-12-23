---
module: M04
title: Class teachers — who looks after each section and who teaches each subject
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department]
abilities: [academics.teachers]
requires: [classes-and-sections]
screens:
  - /academics/class-teachers
keywords:
  - class teacher
  - assign class teacher
  - change class teacher
  - subject teacher
  - who teaches
  - teacher for a subject
  - assign teacher
  - same teacher every section
  - copy teachers
  - next section
  - teacher not in list
  - class teacher assign
  - class teacher kaise banaye
  - class teacher badalna
  - subject teacher kaise lagaye
  - kaun padhata hai
  - teacher assign karna
audience: office, principal
---

# Class teachers

**Academics → Class teachers** wahi ek jagah hai jahan har section ko uska **class teacher**
aur **har subject ka teacher** milta hai. Timetable, marks entry aur har teacher ki apni
classes ki list, sab yahan ki setting ke hisaab se chalte hain.

Jo aap set karte hain wo **us session ka hota hai jismein aap kaam kar rahe hain** (header
mein dikhne wala session). Naye session mein tab tak koi teacher nahi hota jab tak yahan set
na ho — jab tak usmein promotion (promotion.md dekhein) karte samay **Copy this year’s class
and subject teachers into the new year** par tick na laga ho; tab pichle saal ke teachers
pehle se lage hote hain aur aap sirf jo alag hai wo badalte hain.

Admin aur principal ise badal sakte hain. Vice principal, coordinator ya head of department
shuru mein **sirf dekh** sakte hain; school **System → Permissions** par zyada de sakta hai.

Shuru karne se pehle classes, unke sections aur subjects bane hone chahiye (**Academics →
Classes**, **Academics → Sections**, **Academics → Subjects**), aur har teacher staff roll
par ho aur unke staff record par **Teaching staff** tick laga ho.

## Section ka class teacher aur subject teachers chunein

<!-- ability: academics.teachers:edit -->

1. **Academics → Class teachers** kholein. Page us pehle section par khulta hai jismein abhi
   kisi ki zaroorat hai. Upar ki line batati hai kitne sections mein saare teachers hain
   (*12 of 30 sections have every teacher*).
2. **Class** chunein phir **Section**. Computer par aap baayein ki list mein section par click
   bhi kar sakte hain — bagal ka number batata hai kitne teacher abhi chunne baaki hain; tick ka
   matlab hai poora ho gaya.
3. **Class teacher** mein ek teacher chunein. Ye turant save hota hai aur message batata hai.
4. Har subject ki line par wo teacher chunein jo use padhata hai. Jo teacher pehle se wo
   subject padhate hain wo upar dikhte hain, *teaches it* ke saath. Har choice khud save hoti
   hai — koi Save button nahi hai.
5. Agle section par jaane ke liye jismein abhi kisi ki zaroorat hai, **Next section →**
   dabayein, aur aage badhein.

Teacher hatane ke liye dropdown kholein aur uske neeche **Clear selection** dabayein.

## Class ke har section ko same teachers dein

<!-- ability: academics.teachers:edit -->

Kai sections wali class ke liye jahan ek teacher sab sections mein ek subject padhata hai:

1. Upar bataye tareeke se ek section ke subject teachers bharein.
2. Ek subject ke liye: uske bagal mein **Same for every section** dabayein. Class ke baaki
   sections ko us subject ke liye wahi teacher mil jaata hai.
3. Saare subjects ek saath: list ke neeche **Copy to the other sections** dabayein aur
   confirm karein. Is section ka har subject teacher class ke baaki sections ko mil jaata hai.

Jis subject ka is section mein koi teacher nahi, wo baaki sections mein waisa hi rehta hai.
Class teacher kabhi copy nahi hota — har section ka apna hota hai.

## Kya galat ho sakta hai

- **"… is already class teacher of VI / A."** — ek session mein ek teacher sirf ek section ka
  class teacher ho sakta hai. Dropdown ye pehle hi dikhata hai: *already class teacher of …*.
  Pehle unhe doosre section se hatayein, ya kisi aur ko chunein.
- **List mein teacher nahi hai** — sirf roll par maujood teaching staff dikhte hain. Unka staff
  record kholein aur **Teaching staff** par tick lagayein; jo chhod chuka hai wo nahi dikhta.
- **"… is not a teacher on the roll."** — wahi kaaran: wo vyakti teaching staff mark nahi hai,
  ya ab roll par nahi hai.
- **"This class has no subjects yet."** — pehle class ko subjects dein (**Open subjects** aapko
  **Academics → Subjects** par le jaata hai).
- **"No classes yet"** — pehle classes jodein (**Add classes**).
- **Section par "No sections" likha hai** — class mein sections nahi chalte. Uske teachers poori
  class ke liye set hote hain (baayein list mein **All** dikhta hai), ya **Academics → Classes**
  par uske sections par tick lagayein.
- **Dropdowns grey hain** — ya to aapka role is screen ko sirf dekh sakta hai, ya jis session
  mein aap kaam kar rahe hain wo band hai (*This session is closed; its teachers are not
  changed.*). Header se current session par jaayein.
- **Subject par "Not in the timetable" likha hai** — uske hafte mein abhi koi period nahi hain.
  Isse uska teacher chunne mein koi rukawat nahi.
