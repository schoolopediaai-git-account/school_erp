---
module: M14
title: Student and staff ID cards — one card, a class, or everyone
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher, librarian, accountant, clerk, receptionist]
abilities: [students.id-cards, staff.id-cards]
screens:
  - /students/id-cards
  - /staff/id-cards
keywords:
  - id card
  - barcode on id card
  - library card
  - identity card
  - student id card
  - staff id card
  - print id cards
  - bulk id cards
  - card printer
  - PVC card
audience: office
---

# ID cards

Do screens, har tarah ke card ke liye ek:

- **Academics → Student ID cards**
- **Staff → Staff ID cards**

Card **ek taraf, khada (portrait)** hota hai, standard card size (54 × 86 mm): upar
school ka logo, naam aur pata, photo, naam, kuch
details, validity line aur neeche signature.

## Print karna

| Kiske liye | Kaise |
|---|---|
| Poori class | *A class or section* → class chunein |
| Ek section | Class chunein, phir section |
| Ek student | *One student* → naam ka hissa ya admission number type karein, aur use chunein |
| Saara staff | *All staff* — staff roll par har vyakti |
| Ek department | *All staff* → department chunein |
| Staff ka ek member | *One person* → naam, employee code ya mobile se dhoondein |

**Print on** kaagaz tay karta hai:

- **A4 sheet — 9 cards to cut**: aam printer. Har card ke chaaron taraf dashed line
  batati hai kahan kaatna hai; baad mein laminate karein.
- **Card printer — one card a page**: har page card ke apne size ka hota hai,
  PVC card printer ke liye.

**Print** PDF naye tab mein kholta hai; wahan se print karein. Controls ke paas ka
preview pehla card hai, bilkul waisa jaisa print hoga.

## Photo nahi, to card nahi

Bina chehre ka card pehchaan patra nahi hota, isliye **jiski
photo nahi hai wo print se bahar rehta hai**. Screen unki list **Add
photo** ke saath dikhati hai, jo unka record kholta hai. Wahan photo jodein, wapas aayein, aur
sirf unhe *One student* ya *One person* se print karein.

## Card design

Preview ke neeche, **Card design → Change** (badlte hi save hota hai):

- **Details under the name** — jo print karna hai us par tick karein aur upar ya neeche karein. Standard
  size par card mein chhe lines ki jagah hoti hai (bade size par kam). Tick karne par class
  (students) aur designation (staff) naam ke neeche print hote hain, aur
  line mein nahi gine jaate.
- **Barcode (library card)** — student ke admission number (ya
  staff member ke employee code) ka barcode, neeche number print hota hai. Yahi
  library card hai: librarian ise **Library → Counter** par scan karta hai. Ye do
  detail lines ki jagah leta hai, aur detail ki tarah upar ya neeche hota hai. Naye
  design mein ye on hota hai; barcode aane se pehle save hue design mein off hota hai — jodne ke liye
  tick karein.
- **Details text size** aur **Name text size** — bada padhne mein achha hai, aur
  kam detail lines aati hain: 6.5 ya 7 pt mein chhe, 7.5 ya 8 pt mein paanch, 8.5 ya 9 pt mein chaar.
  List har size par kitni batati hai. Bada size chunne par aakhri details jo
  ab fit nahi hoti hat jaati hain, aur batata hai kaun si. Jo value apni line ke liye
  bahut lambi hai (lamba pata) wo “…” ke saath chhoti kar di jaati hai.
- Upar ki patti aur headings ka **Colour**.
- **Signed by** — signature line ke neeche ke shabd: *Principal*.
- **Validity line** — *Valid till March 2027*. Khaali chhodne par student card
  par session print hota hai; staff card par kuch nahi.
- **Scanned signature** — safed kaagaz par signature ki PNG ya JPG. Ye
  line ke upar print hoti hai.

Student card aur staff card dono ka apna alag design hota hai.

## Jab kuch kaam na kare

| Kya dikhta hai | Kya karein |
|---|---|
| *Print* button nahi hai | Chune gaye kisi ki bhi photo abhi nahi hai — pehle photos jodein |
| "has no class this session" | Student is session mein enrol nahi hai; pehle enrol karein |
| "At this text size a card has room for … details" | Ek detail se tick hatayein, ya chhota text size chunein |
| "The barcode needs the room of 2 lines …" | Ek (ya do) detail se tick hatayein, ya chhota text size chunein, phir barcode par tick karein |
| Library scanner card ka barcode nahi padhta | Asli size par print karein (100 %, "fit to page" nahi), laser ya achhe inkjet printer par; feeka ya chhota kiya print scan nahi ho sakta. Barcode ke neeche ka number hamesha type kiya ja sakta hai |
| PDF khulta hai par details ki ek line nahi hai | Card bhar gaya hai; kam details, ya chhoti details rakhein (pata sabse lamba hota hai) |
