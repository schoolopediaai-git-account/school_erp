---
module: M04
title: Timetable — generate, publish and read the routine
roles: [super_admin, admin, principal, coordinator, teacher]
abilities: [timetable.view, timetable.generate]
screens:
  - /timetable
  - /timetable/generate
keywords:
  - timetable
  - routine
  - auto generate timetable
  - generate
  - publish
  - class timetable
  - teacher timetable
  - free period
  - clash
audience: office, teacher
---

# Timetable

Routine setup se banta hai (**Timetable setup** dekhein): bell,
rooms, har subject ke hafte ke periods, aur kaun padhata hai. Jab ye sahi ho,
to generator periods rakhne ka kaam karta hai.

## Generate — Academics → Timetable → Generate

1. **Pehle jaanch hoti hai.** Screen ya to kehti hai *Ready — 40 sections,
   1,704 periods a week to place*, ya jo rukawat hai uski list deti hai, jaise:
   - "Class VIII — needs 47 periods a week but its bell holds 45"
   - "IX / B — nobody teaches Hindi"
   - "Anita Rao — has 34 periods but a limit of 32 a week"
   - "Computer lab — 160 periods a week need a computer lab; 3 of them hold 135"

   Jo baatein sirf jaanne ki hain ("2 periods a week will be left free",
   "playground nearly full") woh notes ki tarah aati hain aur run ko nahi rokti.
2. **Generate dabayein.** Screen par thoda-thoda karke bharta hai. Chaalis sections
   wale school mein lagbhag das second lagte hain.
3. **Ye ek draft likhta hai.** Jab tak aap publish na karein, teachers ke liye kuch nahi badalta.

**Ye kabhi nahi karta:** teacher, room ya class ko ek saath do jagah
rakhna; aisa period use karna jismein teacher free nahi; kisi ki din, hafte ya
lagataar periods ki seema paar karna; double period ko lunch break ke paar todna; ya
subject ko galat prakaar ke room mein rakhna. Jaanch ghadi ke time par hoti hai, isliye
pre-primary wing ke saath share hua teacher — jiski apni bell chalti hai — bhi surakshit
hai.

**Ye kya karne ki koshish karta hai:** subject ko ek jagah jama karne ki jagah hafte bhar mein
failana, jahan aapne kaha wahan Maths subah aur Art lunch ke baad rakhna,
class teacher ko unke section ka pehla period dena, har teacher ka din barabar rakhna, aur
unke beech ke khaali gaps jitne kam ho sakein utne rakhna.

## Kya bana, padhein

- **Left over** — agar kuch periods rakhe nahi ja sake, to woh kaaran ke saath
  list mein aate hain ("its teacher is teaching somewhere else in every free period").
  Un sections mein uski jagah free period rehta hai. Subject ko dusra teacher dein,
  us teacher ki seema badhayein, ya room jodein, phir dobara generate karein.
- **Har section** *VI / A 45/45* ki tarah dikhta hai: uske hafte ke periods mein se
  kitne rakhe gaye.
- **See the routine** publish se pehle draft ko timetable screen mein
  kholta hai.
- **Generate again** draft ko badal deta hai. Sirf ek draft rakha jaata hai.

## Publish

**Runs from** set karein aur **Publish this routine** dabayein. Us date se yahi
routine hai; pehle jo chal raha tha woh archive ho jaata hai, bilkul waisa jaisa chala tha.
Chal raha routine phenka nahi ja sakta — uske upar doosra publish karein.

Neeche **Versions** is session ka har routine dikhata hai: draft, chal raha
routine, aur badle gaye routines. Inmein se koi bhi khol kar padha ja sakta hai.

## Routine padhein — Academics → Timetable

- **Class** ek section ka hafta dikhata hai: har period mein subject, teacher aur room,
  side mein bell ke time ke saath. Breaks apni jagah dikhte hain.
- **Teacher** ek teacher ka hafta usi tarah dikhata hai, teacher ke naam ki jagah
  section ke saath.
- Phone par ye aaj ke din par khulta hai, ek baar mein ek din; hafte ka grid badi
  screens par hota hai.
- Peeli kinare wala period double period ka aadha hissa hai.
- **Version** (upar daayein) chal rahe routine, draft, aur pehle chale routine
  ke beech badalta hai.

## Jab kuch kaam na kare

| Aapko kya dikhta hai | Iska matlab | Kya karein |
|---|---|---|
| "Fix what is in the way first" | Jaanch ko rukawatein mili | Laal list padhein aur Timetable setup kholein |
| "Its teacher is teaching somewhere else in every free period" | Jab ye section free hai, us samay us teacher ka hafta bhara hai | Subject ko dusra teacher dein, ya unki weekly seema badhayein |
| "No free room of the kind it needs" | Us prakaar ki har lab ya ground un periods mein bhari hai | Room jodein, ya kuch periods dusre subject slot mein le jaayein |
| "Nobody teaches it in this section" | Subject teacher set nahi | Timetable setup par set karein |
| "This draft has no periods in it yet" | Generate se pehle publish | Pehle Generate dabayein |
| Section 43/45 dikhata hai | Do periods rakhe nahi ja sake | Woh free periods ki tarah dikhte hain; left-over list dekhein |
