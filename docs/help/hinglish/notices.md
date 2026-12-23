---
module: M23
title: Notice board — telling the staff, and the school diary
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department]
abilities: [notices.manage, notices.view]
screens:
  - /communication/notices
  - /notifications?show=notices
keywords:
  - notice
  - notice board
  - circular
  - announcement
  - event
  - upcoming event
  - school diary
  - staff notice
audience: office, principal, teacher
---

# Notice board

School apne staff ko jo kuch batata hai uske liye ek board,
**Communication → Notice board** ke neeche. Jo aap yahan lagate hain wo har
sambandhit vyakti ke **dashboard** par dikhta hai aur lagte hi unki **bell** bajata hai.

**Yahan notices aur events ek hi cheez hain**, jaan boojh kar. Notice ko
wo date dein jis din wo hota hai aur wo event ban jaata hai: wo dashboard par *Coming up* ke neeche
dikhta hai, is hisaab se ki kab hoga, na ki aapne kab likha.

## 1. Likhein

**Write a notice** (upar daayein).

- **Title** wo line hai jo sab apne dashboard par padhte hain. Seedhi baat
  likhein — *"School closes at 12:30 on Saturday"*, *"Important notice"* nahi.
- **The notice** uske peechhe ki detail hai, aur zaroori nahi hai.
- **Kind** — *a notice*, ya *an event* jo phir date, samay
  aur jagah poochhta hai.
- **Who it is for** — neeche dekhein.
- **Show from** se aap aaj likh kar Monday ko dikha sakte hain. **Take down on**
  ise apne aap hata deta hai; khaali chhodein to ye tab tak rehta hai jab tak koi ise hataye nahi.
- **Pin it to the top** us ek cheez ke liye jo sabko dekhni hi chahiye. Sab kuch pin karein
  to kuch bhi alag nahi dikhta.

**Save and publish** ise save karta hai, publish karta hai aur jinke liye hai sabko batata hai. **Save as a draft**
ise sirf aapke paas rakhta hai — draft kisi ke dashboard par nahi hota.

## 2. Ye kiske liye hai

| Choice | Kaun dekhta hai |
|---|---|
| **Everybody with a login** | Saara staff, aur office logins jo kisi ek vyakti ke nahi hain |
| **Teaching staff** | Jiske staff record mein likha hai ki wo padhata hai |
| **Office staff** | Non-teaching staff |
| **Heads only** | Super admin, admin, principal, vice principal, coordinator, head of department |

Teaching aur office **staff record** se aate hain, login role se nahi — jo
teacher exam coordinator bhi hai wo phir bhi padhata hai, aur ye staff
row hi batati hai.

## Notices padhna — sab ke liye

**Communication → Notifications**, uske **Notices** tab par, wo jagah hai jahan staff ka har
member board padhta hai. Bell aur dashboard unhe yahin bhejte hain:
wahan notice par tap karne se wo usi tab par, pehle se khula hua, khulta hai. Board par *unke* liye
sab kuch list hota hai, pinned pehle, saath mein *Coming up*. Purana
address, `/notices`, ab bhi chalta hai aur usi tab par le jaata hai.

Sidebar mein **Notice board** — likhne ka page — sirf admin aur principal dekhte hain.
Baaki sab **Notifications** dekhte hain aur kuch nahi. Notices kaun
padh sakta hai ye action **Read notices** hai, aur kaun likh sakta hai ye **Notice
board**; dono **System → Permissions** par badle ja sakte hain.

## 3. Aage kya hota hai

- Ye har sambandhit dashboard ke **Notice board panel** par dikhta hai, pinned
  wale pehle.
- Event **Coming up** ke neeche dikhta hai, apni date, samay aur jagah ke saath.
- Top bar ki **bell** har us vyakti ke liye bajti hai jiske liye ye hai — aapke liye kabhi nahi,
  jisne abhi likha.
- **Take down on** ke agle din ye apne aap hat jaata hai.

## 4. Badalna aur hatana

- **Change** ise edit karta hai. Published notice published hi rehta hai.
- **Pin to the top** / **Unpin** kabhi bhi.
- **Take it down** ise har dashboard se hatata hai par list mein rakhta hai —
  school ne jo announce kiya wo uske record ka hissa hai.
- **Remove** draft ko poori tarah delete karta hai. Jo notice board par reh chuka hai wo
  delete nahi ho sakta; iske badle use take down karein.

## Phone par

Staff board apne dashboard par padhte hain. App ise
`/api/v1/notices` aur `/api/v1/notices/upcoming` se bhi padhta hai — **sirf padhne ke liye**: notice
likhna soch samajh kar desk par kiya jaane wala kaam hai, aur jo phone poore staff ko
publish kar sakta hai wo kabhi na kabhi kar dega.

## Jaanne laayak

- Notices **staff ke liye** hain. Parents aur students ko batana is module ka
  messaging wala hissa hai aur abhi bana nahi hai.
- **Show from** aur **It happens on** alag dates hain aur ek doosre ki jagah
  nahi le sakti: 20 tareekh ki meeting ka notice aam taur par
  5 tareekh ko lagta hai.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab kya hai | Kya karein |
|---|---|---|
| "A notice needs a title" | Title khaali hai | Wo line likhein jo staff padhega |
| "An event needs the date it happens on" | Kind *event* hai par date nahi | Date dein, ya ise saadha notice banayein |
| "A notice cannot come down before it goes up" | Take-down date show-from date se pehle hai | Koi ek date theek karein |
| "This notice is on the board…" | Aapne published notice delete karne ki koshish ki | **Take it down** — ye list mein rehta hai |
| Staff kehte hain unhone nahi dekha | Galat audience, ya abhi dikhna shuru nahi hua | *Who it is for* aur *Show from* check karein |
