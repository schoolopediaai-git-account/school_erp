---
module: M04
title: Timetable setup — bell, rooms, periods and teachers
roles: [super_admin, admin, principal, coordinator]
abilities: [timetable.setup, timetable.teachers, settings.bell-timings, settings.rooms]
screens:
  - /settings/bell-timings
  - /settings/rooms
  - /timetable/setup
  - /timetable/teachers
keywords:
  - timetable
  - routine
  - bell timing
  - period timing
  - periods per week
  - class teacher
  - subject teacher
  - teacher load
  - free period
  - rooms
  - lab
audience: office
---

# Timetable setup

Timetable banne se pehle school system ko chaar baatein batata hai. Pehli baar inhe isi kram mein
karein; uske baad jab bhi kuch badle, inmein se koi bhi badlein.

## 1. Bell timings — System → Bell timings

School ka din, upar se neeche: assembly, periods aur breaks, har ek ka start aur end time.

- Ghadi par set karne ke liye **time par tap karein**. Save karne par lines start time se khud
  sort ho jaati hain, isliye neeche jodi line din ke kisi bhi samay ki ho sakti hai.
- **+ Period / + Break / + Assembly** ek line jodta hai jo pichli line khatam hone par shuru hoti hai.
- **The week** (daayein, ya phone par neeche): har din kitne periods chalte hain. Chhota Saturday
  wahi bell use karta hai aur jaldi rukta hai — use 5 karein. 0 din band karta hai.
- **Save timing** pehle din check karta hai: har line ka start aur end chahiye, line start se pehle
  khatam nahi ho sakti, aur do lines overlap nahi kar sakti.

**Doosri timing** — chhote din wale pre-primary wing ke liye — **+ New timing** hai. Jo classes us
par chalti hain unpar tick lagayein; baaki har class **default** follow karti hai. *Make this the
default* aur *Remove this timing* week ke neeche hain.

## 2. Rooms — System → Rooms

Classrooms, labs, library aur ground. **Kind** zaroori hai: jis subject ko science lab, computer lab
ya playground chahiye wo wahi kind maangta hai, aur timetable ek khaali dhoondta hai. Jis classroom
mein section hai wo *Home of VI / A* dikhata hai; bina section wala *No section yet*.

## 3. Periods aur teachers — Academics → Timetable setup

Class chunein (baayein list; phone par picker). Har class dikhati hai ki wo **Ready**, **missing
teachers**, **over the week** ya **not planned** hai.

- **Section** — class ke naam ke bagal mein *All sections* chunein (wo bagal-bagal dikhte hain) ya
  ek section akela, jo class mein teen-chaar section hon to padhne mein aasaan hai.
- **Teachers and rooms** pehle aate hain, class ke theek neeche: har section ke liye **class
  teacher** (pehla period leta hai), **home room**, aur **har subject ka teacher**. List dikhati hai
  subject kaun padhata hai, is hafte ke unke periods unki limit mein se (*Anita Rao · 28/32*). Har
  teacher box search hota hai — click karein aur naam ke kuch akshar likhein. Subject ke liye koi
  naya? **Show every teacher** par tick lagayein. Phone par A / B / C buttons se section chunein.
- **The week it fits** — class ki bell mein maan lijiye 45 periods hain; neeche ke subjects ka jod
  utna hona chahiye. Kam ho to free periods dikhte hain; zyada ho to laal mein dikhta hai.
- **Periods per week** — har subject ke liye **− / +**. **0** subject ko report card par rakhta hai
  par timetable se bahar. Har subject ke neeche niyam (phone par *Change* dabayein):
  - **Doubles** — uske kitne periods do lagaatar aate hain (practical).
  - **Most a day** — 6 din ke hafte mein 8 periods wale Maths ko kuch dinon 2 chahiye.
  - **Room** — apna classroom, ya lab, library, playground.
  - **Best time** — koi bhi samay, subah, ya lunch ke baad.
**Periods per week** mein har subject apne teachers ka naam bhi batata hai (*A Anita Rao · B Farah
Khan*) aur upar table par wapas jaane ka **Change** link deta hai.

Har badlav karte hi save hota hai; message batata hai. Ek teacher sirf ek section ka class teacher
ho sakta hai.

## 4. Teacher load — Staff → Teacher load

Har teacher ka diya gaya hafta, sabse zyada pehle: limit ke saamne periods, sections aur subjects,
aur wo section jiske wo class teacher hain. **Over** limit se upar wale ko dikhata hai; **No periods**
dikhata hai kaun subject lene ke liye khaali hai.

Set karne ke liye **teacher par tap karein**:

- **Limits** — din mein, hafte mein, aur lagaatar kitne periods.
- **Never free** — jin periods mein wo nahi padha sakte unpar tap karein (office ka kaam, doosra
  campus); poora din rokne ke liye din ke naam par tap karein.
- **Can teach** — Timetable setup par unke liye pehle dikhne wale subjects. Wahan kisi ko subject
  dene se yahan bhi tick lag jaata hai.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab | Kya karein |
|---|---|---|
| "…starts at 08:30, before the row above it ends" | Bell ki do lines overlap karti hain | Ek time badlein |
| "This is the school default" | Default timing nahi hat sakti | Pehle doosri timing ko default banayein |
| "Room 201 is already home to VI / A" | Ek room ek section ka home hai | Doosre section ko alag room dein |
| "… is already class teacher of VII / B" | Ek class teacher, ek section | Pehle unhe wahan se hatayein |
| "… is not on Class VI" | Subject us class mein nahi | Academics → Subjects par jodein |
| Class *Over by 3* dikhati hai | Uske subjects ko bell se zyada periods chahiye | Periods kam karein, ya din mein period jodein |
