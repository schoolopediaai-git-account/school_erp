---
module: M05
title: Attendance — students and staff
roles: [super_admin, admin, principal, coordinator, teacher]
abilities: [attendance.mark, attendance.view]
screens:
  - /attendance
  - /attendance/staff
  - /reports/attendance/students
  - /reports/attendance/staff
  - /settings/holidays
keywords:
  - attendance
  - mark attendance
  - absent
  - late
  - half day
  - leave
  - staff attendance
  - monthly register
  - month report
  - attendance calendar
  - yearly attendance
  - month wise attendance
  - holiday
  - declare holiday
  - sunday
audience: office, teacher
---

# Attendance — students aur staff

## Ek section ki attendance lagayein

**Academics → Student attendance** kholein. **class** chunein, phir **section** (jis class mein
ek hi section hai, woh khud chun leta hai), phir **date** — aaj ki date, jab tak aap use
badlein nahi. Neeche section ki list khul jaati hai.

- **Sab pehle se present hote hain.** Sirf unhe chhuein jo present nahi hain.
- **Naam par tap karein** to woh present aur absent ke beech badalta hai. Computer par naam
  par click karein, ya row par **P A L H V** keys aur upar-neeche jaane ke liye **↑ ↓** use karein.
- Har naam ke neeche buttons ki ek row hoti hai — **P A L H LV** — har ek ek tap ka. Phone par
  ye poori screen ki chaudai mein hote hain; jo seedha present nahi hai, uske liye reason box
  inke neeche khulta hai.
- Jo seedha present nahi hai, uske liye reason box aata hai. Ise bharna zaroori nahi.
- **Find** naam ya number se list chhoti karta hai; **Not present** sirf absent students
  dikhata hai, taaki save se pehle unhe check kar sakein. Chhupi rows bhi save hoti hain.
- **Koi Save button nahi hai.** Aapke aakhri tap ke thodi der baad har badlav khud save ho jaata
  hai — paanch jaldi-jaldi taps ek hi save mein jaate hain. Neeche ki bar par pehle
  *Saving…*, phir **Saved · 10:42** dikhta hai, aur ek message pakka karta hai.
- **Sab present hain?** Bina chhui list kuch nahi bhejti, isliye jis din koi absent nahi,
  us din ek baar **Everyone present — save** dabayein.
- Agar internet chala jaaye, to bar par *Could not save* aata hai aur aapke marks bache rehte hain;
  ye khud dobara koshish karta hai, ya **Retry** dabayein. Bina save kiye page chhodne se pehle
  page aapko chetavni deta hai.

Usi din ko dobara save karne se woh **theek** hota hai — kisi ko do baar nahi ginta.

Class nahi chuni? Pickers ke neeche ki list us din ke sabhi sections dikhati hai,
kaun se lag gaye aur kaun se baaki hain; kholne ke liye kisi ek par click karein.

## Staff ki attendance lagayein

**Staff → Staff attendance** kholein. Date chunein; us din staff roll par sab log
dikhte hain. Wahi buttons, aur saath mein **OD — on duty** (exam duty, training).
Lambi chhutti wala vyakti *Leave* se shuru hota hai. Jo log us date se pehle chale gaye, woh
list mein nahi hote.

**In aur out time** bharna zaroori nahi. Time box par tap karein, ek ghadi
**abhi ke time** par khulti hai — jo abhi aa raha hai, uske liye bas **Set** dabayein. Warna
ghanta tap karein, phir minute (ya wahan tak kheenchein), AM/PM, aur Set; **−** aur **+**
ek minute aage-peechhe karte hain. List ke upar **Same time for everyone in** sabhi khaali boxes mein
ek saath roz ka time bhar deta hai — jo late aaya, uska apna time bana rehta hai.

## Chhuttiyan

**Har Sunday pehle se chhutti hai** — calendar mein Sundays laal dikhte hain aur
un par kisi ki attendance nahi lagti.

Kisi aur band ke liye — tyohaar, tez baarish, chunav — inmein se ek karein:

- Students ya Staff screen par date ke saamne **Declare holiday** dabayein,
  reason likhein aur confirm karein, ya
- **System → Holidays** par jaakar ek din ya poori chhutti jodein (chhutti ke andar ke
  Sundays chhod diye jaate hain).

Declare ki gayi chhuttiyan calendar mein laal dikhti hain, reason ke saath. Banner par **Not a
holiday**, ya Holidays screen par **Remove**, us din ko phir se kaam ka din bana deta
hai.

Jis din kisi ki attendance pehle lag chuki hai, use chhutti nahi banaya ja sakta.

### Chhutti kiske liye hai

**System → Holidays** par har chhutti ka ek **Holiday for** chunav hota hai:

| Chunav | Udaharan | Students | Staff |
|---|---|---|---|
| **Students and staff** (default) | Diwali, 15 August | Attendance nahi | Attendance nahi, salary kabhi nahi katti, leave ke andar nahi gina jaata |
| **Students only** | PTM ka din, result ka din | Attendance nahi | Normal kaam ka din — staff ki attendance roz ki tarah lagayein |
| **Staff only** | Sirf staff ki chhutti | Normal school ka din | Attendance nahi, salary kabhi nahi katti, leave ke andar nahi gina jaata |

Is chunav ke aane se pehle jodi gayi chhuttiyan dono ke liye ginti hain. Students ya Staff marking
screen se declare ki gayi chhutti dono ke liye hoti hai. Register par sirf woh chhuttiyan dikhti hain
jo us par laagu hain: students-only PTM ka din Staff screen par khula rehta hai. Ek group ki chhutti
tabhi mana hoti hai jab us din us group ki attendance pehle lag chuki ho; dusre group ke liye
wahi din declare karne se woh dono ke liye chhutti ban jaata hai.

## Reports

Reports sirf padhne ke liye hain, marking se alag, aur **students aur staff ke liye
alag**, taaki kisi role ko ek di ja sake bina dusri ke. Har report mein
**Export to Excel** hota hai.

**Reports → Attendance · students**

- **Month** — class aur section chunein, aur **‹ ›** se mahina badlein.
  Upar chaar numbers: average, ab tak ke kaam ke din, absences, aur kitne
  **75%** se neeche hain. Phir ise padhne ke teen tareeke:
  - **People** — har student ka ek card: percentage, ek bar, har status ke kitne din,
    aur ek patti jismein har din ka ek square. **Card par tap karein** to us
    student ka mahina calendar ki tarah khulta hai. Naam ya number se **Find** karein,
    **Below 75%** sirf line se neeche walon ko dikhata hai, aur kram roll
    number, A to Z, ya **lowest first** ho sakta hai.
  - **Calendar** — poore section ka mahina. Har din present ke hisse se rang
    hota hai: 90% aur upar hara, 75–89% peela, 75% se neeche laal; Sundays aur
    chhuttiyan grey. **Din par tap karein** to dekhein us din kaun absent, late, half day ya
    leave par tha.
  - **Sheet** (sirf computer) — har student har din ke saamne, har status ki ginti
    aur percentage ke saath, 75% se neeche wale par *Low* ka nishaan.
- **Year** — session **mahine-dar-mahine, April se March** (financial
  year). Har mahine ki ek bar trend dikhati hai; uske neeche har
  **section** ki ek row, har mahine ke percentage ke saath, wahi hara / peela /
  laal rang, saal ka percentage aur absences, aur ek *Whole school* line.
  **Section par tap karein** (ya upar se chunein) to uske **students** ko mahine-dar-mahine
  usi tarah dekhein; **‹ Every section** wapas le jaata hai. Aane wale mahine
  khaali rehte hain. Dusra saal dekhne ke liye page ke upar session badlein.
  Phone par har row ek card hoti hai jismein baarah mahinon ki patti hoti hai.
- **Below 75%** — do dates ke beech line se neeche har student (60–90% chun sakte hain),
  sabse kam pehle, chahein to ek class ke liye.
- **Classes** — do dates ke beech har section ka roll, lage hue din, absences aur average.

**Reports → Attendance · staff**

- **Month** — staff ke liye wahi People, Calendar aur Sheet views.
- **Year** — har staff member mahine-dar-mahine, April se March, ek
  *All staff* line ke saath.

Month sheet ko chhodkar sab kuch phone par bina side mein scroll kiye chalta hai,
isiliye sheet sirf badi screen par milti hai.

Percentage sirf un dino ko ginta hai jab kisi ki sach mein attendance lagi: late poora din
ginta hai, half day aadha, leave aur absent kuch nahi.

## Jab kuch kaam na kare

| Aapko kya dikhta hai | Iska matlab | Kya karein |
|---|---|---|
| "Holiday — no attendance · Sunday" | Sunday ko school band hai | Kuch lagana nahi hai |
| "Holiday — no attendance · Holiday: …" | Declare ki gayi chhutti | Kuch na lagayein, ya galti thi to *Not a holiday* dabayein |
| "…cannot be marked for a day that has not come yet" | Aane wali date hai | Aaj ya pehle ki date chunein |
| "…is outside the 2026-27 session" | Date session se pehle ya baad ki hai | Header se session badlein, ya session ke andar ki date chunein |
| "Attendance has already been taken on …" | Aapne lage hue din par chhutti declare karni chahi | Chhutti sirf un dino par ho sakti hai jab kisi ki attendance nahi lagi |
| "Check-out is before check-in" | Staff ke time mein galti | Time theek karke dobara save karein |
