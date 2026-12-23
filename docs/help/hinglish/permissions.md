---
module: M01
title: Permissions — which pages each role may open
roles: [super_admin, admin, principal]
abilities: [settings.permissions]
screens:
  - /settings/permissions
keywords:
  - permission
  - access
  - role permission
  - page access
  - who can see
  - 403
  - not allowed
  - hide menu
audience: office, principal
---

# Permissions

**System → Permissions** tay karta hai ki har role ke log kaun se pages khol sakte hain.
Yahan sirf **admin**, **principal** aur **super admin** pahunch sakte hain.

## 1. Role chunein

Upar role chunein — *Teacher*, *Office clerk*, *Accountant*. List
batati hai har role se kitne log sign in karte hain, taaki aapko pata ho badlav kis tak pahunchega.

Uske paas:

- **12/34 pages and actions** — ye role kitna use kar sakta hai.
- **Shipped defaults** — is role ko kisi ne nahi badla; iske paas wahi hai jisse
  application har school ko shuru karti hai.
- **Changed by the school** — kisi ne badla hai. **Reset to defaults** is role ka har
  badlav wapas karta hai.

## 2. Pages par tick karein

Pages **sidebar wali headings ke neeche** list hote hain, usi
kram mein, isliye *Leave* yahan wahin milta hai jahan wahan milta hai.

- Page par **tick** karein aur us role ke log use khol sakte hain.
- **Tick hatayein** aur wo nahi khol sakte — **unke agle hi click par**. Page khud
  unhe mana karta hai, uski sidebar entry gaayab ho jaati hai, aur us par ka har button bhi.
- Heading ke paas **All** / **None** poora group ek saath karta hai.

Har badlav apne aap save hota hai aur batata hai.

### View, Add, Edit, Delete

Page ke naam ke paas ka box **View** hai — page kholna aur padhna.
Jo page cheezein badalne deta hai uske neeche uske apne boxes hote hain, sirf wahi jo
us page mein hain:

- **Add** — kuch naya jodna: student, room, exam.
- **Edit** — jo hai use badalna: record save karna, attendance lagana,
  marks daalna, publish karna.
- **Delete** — kuch hatana.

Jo page sirf dikhata hai (reports, timetable) usme sirf View hota hai. Add,
Edit aur Delete ke liye pehle View chahiye; View se tick hatane par wo bhi chale jaate hain. Jiske paas
sirf View hai wo page khol sakta hai, aur jo button kuch badalta wo
batata hai ki permission nahi hai — kuch save nahi hota.

**Har role kis cheez se shuru hota hai.** Admin aur principal: apne pages par sab kuch.
Baaki har role — teachers, office, parents: **View**, plus roz ka wo
kaam jiske bina teacher kaam nahi kar sakta — attendance lagana, marks aur
exam attendance daalna, apni to-do list. Isse zyada kuch bhi yahan tick hota hai.

**Actions inside pages** aakhri group hai: wo kaam jo role ko karne diye ja sakte hain
par jinka apna page nahi hai, jaise *approve or refuse leave*.

## Kya badla nahi ja sakta

| Kya | Kyun |
|---|---|
| **Super admin** | Iske paas hamesha har page hota hai. Baaki roles kaise bhi set hon, koi na koi hamesha wapas andar aa sakta hai. |
| **Dashboard** | Sign in karne wala har vyakti yahin pahunchta hai, isliye ye hamesha on rehta hai. |
| **Permissions, aapke apne role ke liye** | Iska (ya iske Edit ka) tick hatane se ye page click ke beech aapse chala jaata, wapas aane ka koi raasta nahi. Doosra admin ya super admin ye kar sakta hai. |

## Jaanne laayak

- **Soon** us page par lagta hai jo sidebar mein hai par abhi bana nahi. Aap
  uski access abhi tay kar sakte hain; page aane par ye lagu hoti hai.
- **Kuch hatane se us role ke log mobile app se sign out ho jaate hain.** Phone
  wahi access rakhta hai jo sign in karte samay maalik ke paas thi; sign out karne se
  unhe dobara sign in karna padta hai aur naya jawab milta hai. Kuch dene se koi
  sign out nahi hota — agli baar phone par sign in karne par unhe mil jaata hai.
- **Roles** ke neeche joda gaya naya role sirf dashboard se shuru hota hai jab tak aap
  yahan uske pages par tick nahi karte.
- Kisi bhi row par **Roles → Permissions** ye page us role par kholta hai.
- **See every class** **Teacher** aur **Class teacher** roles ke liye hai. Baaki har staff
  role — jaise office clerk — jo pages use diye gaye hain un par har class dekhta hai, tick ho
  ya na ho. Tick ke bina teacher sirf us section ke students dekhta hai jiska wo is
  session mein **class teacher** hai (Academics → Class teachers). Ye Students, Parents,
  attendance, optional subjects, ID cards, admit cards, attendance reports, results,
  dashboard ki ginti aur mobile app par lagta hai. Jo teacher kisi section ka class teacher
  nahi, wo yahan kisi ko nahi dekhta.
- **Subject teacher** ko sirf apna subject milta hai, un sections mein jahan wo use padhate hain:
  us subject ka homework aur marks (Marks entry aur Marks register). Class ke students ka
  record unhe nahi milta. Class teacher apne section ke har subject ka homework de sakta hai
  aur marks bhar sakta hai.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab kya hai | Kya karein |
|---|---|---|
| "Super admin always has everything…" | Super admin edit nahi ho sakta | Kuch nahi — ye suraksha ke liye hai |
| "You cannot take Permissions away from your own role…" | Aapne khud ko bahar band karne ki koshish ki | Doosre admin ya super admin se kahein |
| Staff member ko **403 — This action is unauthorized** milta hai | Unke role ko wo page nahi diya gaya | Yahan unke role ke liye tick karein |
| Tick hatane ke baad bhi koi page dekhta hai | Unka page pehle se khula tha | Agle click par mana hoga; refresh karne par naya sidebar dikhta hai |
| Kisi ka phone dobara sign in karne ko kehta hai | Unke role se ek permission hati | Aisa hi hona chahiye — wo sign in karte hain aur nayi access paate hain |
