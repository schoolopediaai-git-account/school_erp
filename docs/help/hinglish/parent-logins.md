---
module: M03
title: Parent logins
roles: [super_admin, admin, principal]
abilities: [parents.logins]
screens:
  - /parents/logins
  - /parents/{id}/login
  - /password/first
keywords:
  - parent login
  - parent logins
  - login
  - turn login off
  - turn login on
  - block login
  - make logins
  - reset password
  - default password
  - Password@123
  - first password
  - choose a new password
  - export parent logins
  - sign in
audience: office
---

# Parent logins (parents ke login)

## Ye page kis liye hai

Menu mein **Parent logins** (**Parents** ke theek baad) har pita, mata aur guardian ka login
ek hi page par dikhata hai. Aap kai parents tick karke unke sab login ek saath badal sakte
hain: on karna, off karna, jinke paas login nahin unke liye login banana, ya password reset
karna.

Iske liye *Manage parent logins* chahiye. Admin aur principal ke paas ye hai.

Jis teacher ko ye diya jaata hai use sirf un classes ke parents dikhte hain jo wo padhata hai.

## Har column ka matlab

| Column | Kya dikhata hai |
|---|---|
| Parent ID | Parivaar ka Parent ID, bhai-behen ke liye ek hi |
| Name | Parent; naam ke neeche, wo pita, mata ya koi aur guardian hain, unka mobile number, aur unke bachche har bachche ki class ke saath (do bachche, phir "and 2 more children"). Us parent ka apna login page kholne ke liye naam par click karein |
| Signs in with | Wo email jo wo sign-in page par likhte hain. Grey ka matlab hai unka abhi login nahin hai, aur login bane to yahi email lagega. *No email* ka matlab hai unke record par email nahin hai |
| Login | **On**, **Off** ya **No login**. Bina login wale parent ke saath kaaran bhi dikhta hai - jaise unhe email chahiye. *Phone app only* ya *School ERP only* ka matlab hai dono mein se ek band hai |
| Last seen | Login aakhri baar kab School ERP ya phone app par use hua, agar record mein abhi hai |

Status ke neeche "Has not chosen own password yet" ka matlab hai parent ke paas abhi bhi
school ka pehla password hai.

## Parents dhoondhna

**Search** (parent ka naam, mobile, Parent ID ya bachche ka naam), **Class**, **Section**,
**Relationship** (pita, mata aur school ke baaki rishte) aur **Login** (No login, On, Off,
Has not chosen own password yet) use karein.

Pehle **Class** chunein - phir **Section** us class ke sections ke saath khulta hai.
Class badalne se section saaf ho jaata hai.

Filters address bar mein rehte hain, isliye aapka bheja link wahi list kholta hai.

**Export to Excel** (upar daayein) filters ke baad bache har parent ko deta hai, tick ho ya
na ho: Parent ID, naam, mobile, bachche, login email, login on hai ya nahin, kya abhi bhi
pehla password hai, School ERP / phone app, aur aakhri baar kab use hua. Kisi ka apna password
ismein kabhi nahin hota.

## Kai login ek saath badalna

1. Parents tick karein. Heading ka box is page ke har parent ko tick karta hai.
   Uske baad **Tick all … parents** filters mein dikhe har parent ko, har page par, tick
   karta hai.
2. Bar mein ek button dabayein:
   - **Turn login on** - wo apne purane password se phir sign in kar sakte hain.
   - **Turn login off** - wo turant School ERP aur phone app se sign out ho jaate hain aur
     jab tak aap on na karein sign in nahin kar sakte. Kuch delete nahin hota.
   - **Make logins** - har tick kiye parent jiska login nahin hai, use ek mil jaata hai
     (neeche dekhein).
   - **Reset password to Password@123** - unka password school ka pehla password ban jaata
     hai, aur wo phone app se sign out ho jaate hain.
3. Ek box theek-theek batata hai kya hoga, aur kitne parents ke saath. Aage badhne ke liye
   box ka button dabayein, ya **Cancel**.
4. Ek message batata hai kitne badle aur kaun chhoote aur kyon. Poori list table ke upar
   tab tak rehti hai jab tak aap **Close** na dabayein.

Kuch parents hamesha chhoot jaate hain, kaaran ke saath:

- **Turn on** aur **Turn off** un parents ko chhodte hain jinka login nahin hai, ya jinka
  login pehle se on (ya off) hai.
- **Make logins** un parents ko chhodta hai jinka login pehle se hai, jinke record par
  **email nahin** hai, ya jinka email **kisi aur login mein pehle se use** ho raha hai.

## Login banana

**Make logins** har tick kiye bina login wale parent ko apna login deta hai:

- Wo **apne record wale email** se sign in karte hain.
- Unka pehla password **Password@123** hai.
- Bhai-behen ek Parent ID share karte hain, isliye ek login parent ko unke sabhi bachche
  dikhata hai.

Bina email wala parent yahan *No login* dikhta hai, kaaran ke saath. **Parents** par email
jodein (parivaar kholein, pita ya mata ka email badlein, **Save for all children**), phir
yahan unhe tick karein aur **Make logins** dabayein.

## Pehla sign-in

Jis bhi parent ko **Password@123** milta hai - **Make logins** ya **Reset password** se -
use pehli baar sign in karne par apna password chunna padta hai:

- **School ERP**: sign in ke baad unhe **Choose a new password** dikhta hai. Naya save
  kiye bina wo koi aur page nahin khol sakte. Ismein kam se kam 8 akshar chahiye, ek letter
  aur ek number ke saath, aur ye Password@123 nahin ho sakta.
- **Phone app**: app naya password maangta hai, aur badalne tak kuch aur kaam nahin karta.

## Ek parent ka login

Us parent ka apna login page kholne ke liye naam (ya **Login access**) par click karein.
Wahan aap unka email badal sakte hain, kuch samay ke liye login block kar sakte hain, School ERP
ya phone app band kar sakte hain, kaunse page wo khol sakte hain chun sakte hain, dekh sakte
hain wo kahan sign in hain, ya login hata sakte hain.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab kya hai | Kya karein |
|---|---|---|
| *No login* ke saath "Needs an email on the parent's record." | Sign in karne ke liye email nahin hai | **Parents** par email jodein, phir **Make logins** |
| "Another login already uses this email." | Do logon ka email same hai | Is parent ko **Parents** par apna alag email dein |
| Koi parent list mein nahin hai | Unka koi bachcha aapko dikhne wali class mein nahin, ya koi filter unhe chhupa raha hai | **Clear filters** dabayein; teacher ko sirf apni classes dikhti hain |
| Parent logins menu mein nahin hai | Aapke role ko *Manage parent logins* nahin diya gaya | Admin se **Settings → Permissions** par tick karne ko kahein |
