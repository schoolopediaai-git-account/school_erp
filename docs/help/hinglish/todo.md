---
module: M01
title: To-do — your own list, and tasks the principal gives staff
roles: [super_admin, admin, principal, teacher, class_teacher, clerk, accountant, librarian]
abilities: [todo.use, todo.assign]
screens:
  - /todos
  - /dashboard
keywords:
  - to-do
  - todo
  - task
  - assign task
  - give a task
  - task status
  - in progress
  - mark done
  - dashboard
  - bell
  - notification
audience: principal, office, teacher
---

# To-do

Sign in karne wale har vyakti ki ek **To-do** list hoti hai, menu mein **To-do** ke neeche.
Ismein do tarah ke kaam hote hain:

- **Aapke apne.** Jo cheezein aap apne liye likhte hain. Koi aur unhe nahi dekhta.
- **Aapko diye gaye.** Woh kaam jo principal ya admin ne aapko diye, har ek ke saath kisne
  diya.

Teachers aur staff inhe do tabs mein dekhte hain: **My list** aur **Given to you**.
**Given to you** ke saath ka number abhi khule kaam ginta hai, aur bell ka link
seedha woh tab kholta hai.

Principal aur admin teachers aur dusre staff ko **kaam de bhi sakte hain**,
aur har kaam poora hone tak uspar nazar rakh sakte hain.

## 1. Apne liye kaam jodna

Daayein taraf **Task** likhein. Baaki sab zaroori nahi:

- **Date** aaj se shuru hoti hai. Bina deadline wale kaam ke liye ise khaali karein.
- **Time** ke saath date honi chahiye.
- **Where, or a note** kaam ke neeche dikhta hai, jaise timetable par room.

Aaj ya pehle ki date wala har kaam aapke **dashboard** par bhi tab tak dikhta hai jab tak aap
use tick na karein.

## 2. Staff member ko kaam dena — principal aur admin

1. **To-do** kholein. Daayein form ke upar **Give to** box hai.
2. Vyakti chunein. List teachers aur dusre staff ko unke
   pad ke saath dikhati hai. Ye kabhi admin ya principal accounts, ya aapko khud, nahi dikhati.
3. **Task** likhein, aur madad ho to **Date**, **Time** aur **Details for them**
   bharein.
4. **Give task** dabayein.

Vyakti ise turant teen jagah dekhta hai:

- unki **bell** mein, "*your name* gave you a task" ki tarah;
- unke **dashboard** par, *On your list today* ke neeche, date kuch bhi ho;
- unke **To-do** page par, **Given to you** tab mein.

Apni list mein roz ki tarah kaam jodne ke liye **Give to** ko **Myself** par rehne dein.

## 3. Diye gaye kaam par nazar — "Given by you"

Principal aur admin ko To-do par do tabs dikhte hain: **My list** aur **Given by
you**. Given by you aapke diye har kaam ko dikhata hai, adhoore kaam
pehle:

- kiske paas hai, aur uska status: **Not started**, **In progress** ya **Done**;
- kab tak karna hai, aur date nikal gayi ho to **Late**;
- vyakti ka aakhri note, aur unhone kitni der pehle likha.

Upar ke teen numbers ginte hain kya intezaar mein hai, kya shuru hua aur kya
ho gaya.

Jab bhi vyakti status badalta hai ya note likhta hai, **aapki bell bajti hai**:
"*name* started …", "*name* finished …", ya "*name* reopened …", neeche unke
note ke saath.

**Take back** vyakti ki list aur dashboard se kaam hata deta hai, unhone
iske baare mein jo likha woh bhi. Poore hue kaam par wahi button
**Remove** kehta hai.

## 4. Mile hue kaam par kaam karna — teachers aur staff

**Given to you** tab kholein. Wahan har kaam par **Update** button hai, aur
kaam aapke apne kaamon ki tarah group hote hain: overdue, aaj, aane wale, bina
date, aur ho gaye.

1. **Update** dabayein.
2. **Not started**, **In progress** ya **Done** chunein.
3. Madad ho to **Note** likhein — "Half the shelves counted", "Report is on
   your desk". Ye 255 akshar tak ho sakta hai.
4. **Save status** dabayein.

Jisne aapko kaam diya unhe turant bataya jaata hai. Kaam ke baayein ka box
ek shortcut hai: tick karne se kaam **Done** ho jaata hai, aur untick karne se
wapas **Not started** ho jaata hai. Dono ki khabar bhi jaati hai.

Aapko diya gaya kaam aap **hata nahi sakte**. Iski jagah use done mark
karein. Sirf dene wala hi use wapas le sakta hai.

## Jaanne laayak

- **Kaam kaun de sakta hai**, ye **Settings → Permissions** par **Assign tasks to staff**
  action hai. Admin aur principal ke paas ye shuru se hai.
  Agar kisi aur role, jaise vice principal, ko bhi kaam dena chahiye, to uske liye tick karein.
  Role ko **To-do** bhi chahiye.
- Kaam **login wale logon** ko jaate hain. Jis staff member ka account nahi, woh
  **Give to** mein nahi dikhta.
- Agar kaam dene wala account hata diya jaaye, to kaam vyakti ki list mein rehta hai.
  Bas ab ye nahi batata ki kisne diya.
- Aapke khud likhe kaam ka koi status update nahi hota. Ho jaane par use tick
  karein.

## Jab kuch kaam na kare

| Aapko kya dikhta hai | Kyun, aur kya karein |
|---|---|
| **Give to** box nahi, **Given by you** tab nahi | Aapke role ke paas *Assign tasks to staff* nahi. Admin se Settings → Permissions par tick karwayein. |
| "Tasks can be given to teachers and other staff, not to admin accounts." | Chuna gaya vyakti admin ya principal account hai, ya ab uska staff role nahi. Kisi aur ko chunein. |
| "This task was given to you, so only the person who gave it can remove it." | Iski jagah **Update** use karein aur **Done** mark karein. |
| Vyakti kehta hai unhone kaam kabhi nahi dekha | Bell dekhne ke liye unhe sign in hona chahiye. Check karein ki kaam abhi bhi **Given by you** mein hai, aur wapas nahi liya gaya. |
