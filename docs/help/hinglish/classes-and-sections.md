---
module: M01
title: Classes and sections — what the school teaches
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department]
abilities: [classes.manage, sections.manage]
screens:
  - /settings/classes
  - /settings/sections
keywords:
  - class
  - classes
  - add class
  - new class
  - section
  - sections
  - add section
  - new section
  - assign section
  - sections of a class
  - seats
  - seat limit
  - class capacity
  - class order
  - teaching order
  - sequence
  - stream
  - inactive section
  - delete class
  - remove section
  - class kaise banaye
  - class kaise add kare
  - naya class
  - section add
  - section kaise banaye
  - class mein section jodna
  - seat kitni
audience: office, principal
---

# Classes aur sections

Do lists jo saath mein kaam karti hain:

- **Sections** (A, B, Blue, Rose…) **poore school ki ek list** hai. Ek hi
  "Section A" hota hai, har class ka alag nahin.
- **Classes** (Nursery, I, II … XII) mein se har class un sections mein se kuch **chalati**
  hai. Student ko class mein admission dete samay sirf wahi sections dikhte hain jo wo
  class chalati hai.

To kram ye hai: sections jodein, classes jodein, phir har class ke liye tick karein ki wo
kaunse sections chalati hai.

Admin aur principal jod, badal aur hata sakte hain. Vice principal, coordinator ya head of
department ko shuru mein **sirf dekhne** ki anumati hai; school **System → Permissions**
par zyada de sakta hai.

## Section jodna

<!-- ability: sections.manage:add -->

1. **Academics → Sections** par jaayein.
2. **New section** dabayein.
3. **Section name** likhein — A, B, Blue, Rose. Zyada se zyada 10 akshar, aur do
   sections ka naam same nahin ho sakta.
4. **Active** ko tick rehne dein.
5. **Save section** dabayein.

Naya section abhi koi class nahin chalati — list mein **Not assigned** likha hota hai.
Use Classes screen par tick karein (neeche).

## Class jodna

<!-- ability: classes.manage:add -->

1. **Academics → Classes** par jaayein.
2. **New class** dabayein (jis school mein abhi koi class nahin hai, wahan **Add the first
   class**).
3. Bharein:
   - **Code** — jo marksheet par chhapta hai: I, VI, XII. Zyada se zyada 10 akshar,
     aur do classes ka code same nahin ho sakta.
   - **Name** — class ka naam jaise sab padhte hain.
   - **Order** — padhai ka kram, ek number: Nursery 10, Class I 40, aur aise hi.
     Chhota number pehle aata hai.
   - **Stream** — sirf XI aur XII ke liye (Science, Commerce…). Baaki har class ke liye
     **No stream** rehne dein.
4. **Save class** dabayein.

Har class ko apna alag **Order** dein. Promotion isi se pata karta hai ki agli class
kaunsi hai; same order wali do classes mein farak nahin ho sakta.

## Class kaunse sections chalati hai, ye chunna

<!-- ability: classes.manage:edit -->

1. **Academics → Classes** par jaayein.
2. Class chunein: computer par table mein uski row par click karein — daayein panel us
   class ka **Sections run by** ban jaata hai. Phone ya tablet par class ke card par
   **Sections** dabayein.
3. Class jo bhi section chalati hai use **tick** karein. Ye turant save hota hai aur message
   confirm karta hai (*Section A added to Class VI*).
4. Tick kiye section mein ek **Seats** box dikhta hai, 40 bhara hua. Us class-section ki
   seat limit likhein aur bahar click karein — ye apne aap save hota hai. Limit hatane ke
   liye box khaali karein.
5. Class se koi section hatane ke liye uska tick hatayein.

**Inactive** section naya tick nahin ho sakta; jo class use pehle se chalati hai, uske
paas wo rehta hai.

## Class ya section badalna

<!-- ability: classes.manage:edit -->

1. **Academics → Classes** par class ki row mein **Actions → Edit** kholein (phone ya
   tablet par uske card par **Edit** dabayein).
2. Jo badalna hai badlein aur **Save changes** dabayein.

Yahan class ka naam badalne se har jagah naam badal jaata hai — usmein enrol har student
class se juda hai, uske naam ki copy se nahin.

Section ke liye **Academics → Sections** par jaayein, uski row par **Actions → Edit** kholein
(phone par uske card par **Edit**), **Section name** badlein ya **Active** ka tick hatayein,
aur **Save changes** dabayein. <!-- step-ability: sections.manage:edit -->

Inactive section apna saara itihaas rakhta hai lekin naye admission ke liye nahin dikhta.

## Class ya section hatana

<!-- ability: classes.manage:delete -->

1. **Academics → Classes** par class ki row mein **Actions → Delete** kholein (phone ya
   tablet par uske card par **Delete**).
2. Box padhein aur **Remove class** dabayein.

Section bhi **Academics → Sections** se isi tarah hatta hai: **Actions →
Delete**, phir **Remove section**. Section hatane se wo har us class se bhi hat jaata hai
jo use chalati thi. <!-- step-ability: sections.manage:delete -->

Sirf wahi class ya section hat sakta hai jismein **koi student nahin** hai. Jismein students
hain wo rehta hai — unke record usse jude hain.

## Kya galat ho sakta hai

- **"This class has students enrolled against it…"** — jis class mein students hain wo
  nahin hat sakti. Use rehne dein. (Classes screen par class ke liye inactive switch
  nahin hai.)
- **"This section has students in it. Mark it inactive instead."** — section ko **Edit**
  se kholein, **Active** ka tick hatayein aur save karein. Ye naye admission ke liye dikhna
  band ho jaata hai aur itihaas rakhta hai.
- **"Students are enrolled in this class and section. Move them first…"** — aapne aisa
  section untick karne ki koshish ki jismein us class ke students hain. Tick rehta hai.
  Pehle students ko doosre section mein bhejein, ya tick rehne dein.
- **"The code has already been taken"** / **"A section with that name already
  exists."** — classes ke code aur sections ke naam alag-alag hone chahiye. Doosra chunein.
- **Tick list mein section grey hai** — wo inactive hai. Pehle use
  **Academics → Sections** par active karein.
- **Student ka admission karte samay section nahin dikhta** — class use nahin chalati.
  **Academics → Classes** par use tick karein.
- **Tick box aur buttons nahin hain ya grey hain** — aapka role ye screen sirf dekh sakta
  hai. Admin se poochhein.
- **Promotion students ko galat agli class mein daalta hai** — do classes ka **Order** same
  hai, ya order padhai ke kram mein nahin hai. Har class ka **Order** theek karein.
