---
module: M04
title: Optional subjects — each student's normal and optional subjects
roles: [super_admin, admin, principal, coordinator, class_teacher]
abilities: [academics.optionals]
screens:
  - /academics/optional-subjects
keywords:
  - optional subject
  - normal subject
  - change subject of one student
  - does not take
  - elective
  - third language
  - skill subject
  - subject choice
  - student wise subject
audience: office, teacher
---

# Optional subjects

Ye page har student ke subjects dikhata hai:

- **Normal subjects** — section ke saare students lete hain.
- **Optional subjects** — sirf wo students jo chunte hain (XI aur XII). Jis class
  mein optional subject nahi hai, wahan ye column nahi dikhta.

## 1. Class aur section chunein

Pehle **Class**, phir **Section** chunein. Neeche students dikhenge, roll number,
admission number aur stream ke saath.

## 2. Ek student ke normal subjects badlein

Shuru mein har student ke paas section ke saare normal subjects hote hain.

1. Student ke saamne **Normal subjects** ka dropdown kholein.
2. Jo subject ye student nahi leta, uska **tick hatayein**. Turant save hota hai, aur
   subjects ke neeche *Does not take: …* dikhta hai.
3. Wapas dene ke liye phir se **tick** karein.

Agar us subject mein student ke marks pehle se hain, to page pehle poochta hai. Marks
delete nahi hote: bas dikhna band hote hain, aur dobara tick karne par wapas aa jaate hain.

Jo subject us section mein padhaya hi nahi jaata, wo list mein nahi aata. Pehle use
**Subjects** par section mein jodein.

## 3. Optional subjects dein

**Optional subjects** ka dropdown kholein aur ek ya zyada par tick karein. Jahan subjects
ek hi choice hain (*Only one from Third language*), naya wala purane ki jagah le leta hai.

Kisi subject ko optional banane ke liye **Subjects** dabayein, use edit karein aur
*Optional subject* chunein.

## 4. Assigned list

Kis student ke paas kaun sa optional subject hai. Poori class dekhne ke liye **Section**
khaali chhodein. Yahan kuch badla nahi ja sakta.

## Iska asar kahan hota hai

Jo subject student nahi leta, wo us student ke liye in jagah nahi aata:

- **Marks register** aur **Marks entry** — uska box nahi hota, aur wo pending bhi nahi
  ginta; app mein bhi yahi
- **Results, report cards aur exam sheets** — na list mein, na total mein
- **Admit cards**
- **Transfer certificates**, aur student ka apna page

Jo result pehle ban chuka hai wo apne aap nahi badalta: use dobara banayein.

Ye upar chune hue session ke liye hota hai. Naye session mein phir se sabke paas saare
normal subjects hote hain.

## Kaun badal sakta hai

**Settings → Permissions → Optional subjects**: sirf page chuna ho to dekh sakte hain;
**Edit** bhi chuna ho to normal aur optional dono subjects badal sakte hain.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab kya hai | Kya karein |
|---|---|---|
| "… is not a normal subject in …" | Wahan wo optional hai, ya section mein nahi padhaya jaata | Page refresh karein, ya Subjects par dekhein |
| "… is not optional in …" | Wahan wo normal subject hai | Subjects par edit karein |
| "… is not enrolled in a class this session" | Is session mein student kisi class mein nahi hai | Pehle use class mein daalein |
| Dropdown nahi, sirf naam | Aapke paas **Edit** nahi hai | Permissions par dilwayein |
