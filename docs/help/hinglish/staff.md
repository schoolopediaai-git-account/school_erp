---
module: M15
title: Staff and roles
roles: [super_admin, admin, principal, clerk]
abilities: [staff.view, staff.create, staff.update, staff.delete, role.manage]
screens:
  - /staff
  - /staff/create
  - /staff/{id}/edit
  - /staff/{id}/login
  - /settings/roles
keywords:
  - staff
  - teacher
  - employee code
  - designation
  - department
  - TET
  - CTET
  - police verification
  - medical fitness
  - role
  - super admin
  - personal file
  - UDISE teacher code
audience: office
---

<!--
  Written with the module, not in a documentation sprint later (ADR-020). The
  teacher assistant will read this file, so every task is phrased the way
  somebody would ask for it out loud.

  Front-matter follows the draft schema; M00-25 may adjust the key names, and
  this file changes with it rather than being rewritten.
-->

# Staff aur roles

## Ye module kis liye hai

School jis bhi vyakti ko naukri deta hai uska record yahan hai — teaching aur non-teaching. Record
mein wo sab hai jo CBSE ya ICSE inspection personal file mein dekhna chahta hai: qualification aur
uske certificates, jahan post ko chahiye wahan TET ya CTET, sign kiya appointment letter, police
verification, medical fitness, aur UDISE+ teacher code. Jo file mein hai, wo record par hai.

## Kisi ko roll par jodein

1. **Staff → Add staff** kholein.
2. Chhe steps ek-ek karke bharein. Har step aage jaane se pehle khud check hota hai, isliye galti
   field ke paas dikhti hai, ant mein nahi.
3. Aakhri step par **Add staff member** dabayein.

**Employee code system deta hai**, `EMP/2026/0001` ke roop mein, aur aap use kabhi nahi likhte.
Form dikhata hai agla kaun sa aayega; ye save karne par hi tay hota hai, isliye ek saath staff
jodne wale do log ek hi code nahi paate.

**Kya zaroori hai aur kyun**

| Field | Kyun zaroori hai |
|---|---|
| Designation, employment type | Appointment letter par post, aur ki wo permanent, contract ya guest hai |
| Role | Sign in ke baad wo kya khol sakte hain — neeche dekhein |
| Date of joining | Isi se service ki lambai nikalti hai, aur ye experience certificate par aati hai |
| Date of birth | 18 ya usse zyada hona chahiye |
| Mobile, emergency contact | Mobile zaroori hai. Emergency contact zaroori nahi — koi jise school bula sake agar ye vyakti school mein beemar ho; naam ke saath uska mobile number chahiye |
| Current address | Police verification form par jaata hai |
| Highest qualification | Inspection mein maanga jaata hai |
| Subjects — sirf teaching staff | Bina subjects ki teaching post adhoora record hai. **Teaching staff** ka tick hatayein to field chali jaati hai |

## Role, aur jo wo nahi hai

**Role** tay karta hai ki sign in ke baad koi kya khol sakta hai — Teacher, Accountant, Principal,
Super admin. **Designation** wo post hai jo unke paas hai — PGT, TGT, Librarian. Ye alag sawaal
hain, aur ek vyakti ke paas dono hote hain.

Roles **Settings → Roles** mein hain. Students aur parents ke bhi wahan roles hain, kyunki wo bhi
isi application mein sign in karte hain.

- **Built-in roles delete nahi ho sakte.** Application unhi par chalti hai; Super admin hatane se
  school apni hi installation se bahar ho jaayega. Unka naam badal sakte hain.
- **Aapka joda role bina khaas powers ke shuru hota hai.** Jab tak koi policy uska naam na le, wo
  saade staff account ki tarah chalta hai.
- **Jo role abhi kisi ke paas hai wo delete nahi ho sakta.** Pehle un logon ko doosre role mein
  daalein — warna wo bina role ke reh jaayenge, jo chupchaap access khona hai, koi galti nahi jo
  koi padh sake.

Jis account ne school pehli baar set kiya wo uska **Super admin** hai. Kisi ko to baaki roles dene
layak hona chahiye, aur nayi installation mein aur koi nahi hota.

## Kisi ko login dein, ya band karein

Directory mein unki line ka **⋯** menu kholein aur **Give login** chunein — ya login hone par
**Login access**. Aapko *Manage staff logins* chahiye (admin aur principal ke paas hai).

- **Give a login**: unka email, role aur password. Password aapko suggest hota hai; ye save ke turant
  baad **ek baar** dikhta hai — padh kar sunayein ya likh lein, kyunki baad mein koi use wapas nahi
  padh sakta, office bhi nahi.
- **Reset password**: naya password set karta hai aur unhe phone app se sign out karta hai.
- **Where they can sign in from**: **School ERP** aur **phone app** alag switches hain. Ek band
  karne se wo wahan turant sign out ho jaate hain.
- **Block login**: unblock karne tak login har jagah rokta hai — suspension, notice period, khoya
  phone. Kuch delete nahi hota. Aap apna ya super admin ka login block nahi kar sakte.
- **Remove login**: jo hamesha ke liye chala gaya uske liye. Unka staff record, attendance aur unhe
  diye tasks rehte hain.
- **Pages** tab: **is ek vyakti** ke liye, role ke upar, koi page ya action tick ya untick karein.
  *Added for them* aur *Taken away* har badlav dikhate hain; **Back to role** sab wapas kar deta hai.
  Iske liye *Permissions* bhi chahiye, aur koi apna khud nahi badal sakta.
- **Signed in** tab: abhi login use karne wala har browser aur phone, har ek aakhri baar kab use hua,
  aur har ek ke liye **Sign out** — ya **Sign out everywhere**.

Bina login wale teacher ko bhi To-do par tasks diye ja sakte hain; wo unki list mein rukte hain aur
login milne ke din dikhte hain.

### Naye staff ko login apne aap milta hai

Jab aap staff jodte hain - **Add staff** par ya Excel sheet import karke - unhe turant login milta
hai: **unke record ka email**, unka **role**, aur pehla password **Password@123**. Pehli baar sign
in par unhe apna password chunna hota hai. Bina email wala bhi jodta hai, bas bina login ke; baad
mein email jodein aur **Staff → Staff logins** par **Make logins** use karein. Wo page ek saath kai
login chalu ya band bhi karta hai aur password reset karta hai - *Staff logins* dekhein.

## Personal file

Staff record kholein aur **Documents** par jaayein. Pehle photo upload karein — ye system mein har
jagah unke naam ke bagal mein dikhti hai.

Do documents date ke saath maange jaate hain: **police verification** aur **medical fitness**. Inmein
se koi chunne par form poochhta hai kab jaari hua aur kab tak valid hai, aur record phir *Valid
until* dikhata hai — ya date nikalne par laal mein *Expired*.

Jo bhi upload karein wo badla jaata hai: **har image WebP ban jaati hai, kam se kam 25 % chhoti**,
PDF waisi hi rakhi jaati hai. Files private disk par rehti hain aur sirf application se hi khulti
hain — koi aisa link nahi jo koi andaaza laga sake.

## Koi chhod kar jaata hai

Unka record kholein, **Status** ko Resigned, Retired ya Terminated karein, aur **date of leaving**
dein. Ye date join karne se pehle nahi ho sakti, aur bhavishya ki nahi ho sakti.

Kisi ko roll par wapas laana: status Active karein, leaving date khud saaf ho jaati hai. Active status
aur leaving date dono wala record hi wajah banta hai ki payroll March mein resign kar chuke teacher ko
paisa de de.

Directory par **Remove** kisi ko list se hata deta hai par record rakhta hai, kyunki payslip,
experience certificate ya sign ki hui marksheet ko saalon baad bhi uski zaroorat pad sakti hai.

## Logon ko dhoondna

Directory **department**, **teaching ya non-teaching** aur **status** se filter karti hai, aur naam,
employee code aur mobile number search karti hai. Har filter address bar mein hai, isliye colleague
ko bheja link wahi list kholta hai jo aap dekh rahe the.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab | Kya karein |
|---|---|---|
| "The subjects field is required" | Post teaching mark hai | Subjects likhein, ya **Teaching staff** ka tick hatayein |
| "A PAN looks like ABCDE1234F" | Paanch akshar, chaar ank, ek akshar | PAN card dekhein |
| "An IFSC looks like HDFC0001234" | Chaar akshar, ek zero, phir chhe characters | Passbook ya cheque dekhein |
| "Nobody leaves before the day they joined" | Leaving date joining date se pehle hai | Dono dates dekhein |
| "Somebody cannot report to themselves" | **Reports to** isi vyakti ko dikhata hai | Unka asli manager chunein, ya Nobody |
| ":name is held by N people" | Jo role aap delete kar rahe the wo abhi use mein hai | Pehle un logon ko doosre role mein daalein |
| "That file is larger than 8 MB" | Upload ki limit | Document ki photo kam resolution mein phir lein, ya PDF mein scan karein |
