---
module: M03
title: Parents — one Parent ID per family
roles: [super_admin, admin, principal, clerk, receptionist, teacher, class_teacher]
abilities: [parents.view, students.view]
screens:
  - /parents
  - /students/create
  - /parents/{id}/login
  - /parents/logins
keywords:
  - parent
  - parents
  - parent id
  - father
  - mother
  - guardian
  - sibling
  - brother
  - sister
  - family
  - change mobile number
  - change address
  - parent logins
  - export parent logins
audience: office, principal, teacher
---

# Parents

Har student ek parivaar ka hota hai, aur har parivaar ka ek **Parent ID** hota hai, jaise
*SPH-PAR-00001*. Bhai-behen ek hi Parent ID share karte hain, aur unke pita aur
maa **ek hi baar** rakhe jaate hain, sabke liye.

Menu mein Students ke neeche **Parents** har parivaar dikhata hai: Parent ID,
pita aur maa unke mobile numbers ke saath, aur bachche.

## Parent ki jaankari badlein

1. Parivaar dhoondhein. Parent ID, parent ke naam ya mobile number, ya
   bachche ke naam ya admission number se search karein.
2. Row par click karein, ya **Edit** dabayein.
3. Pita, maa ya ghar ka pata badlein.
4. **Save for all children** dabayein.

Parivaar ke har bachche mein badlav turant ho jaata hai — har bachche ka record
kholne ki zaroorat nahi.

- Usi panel mein pita aur maa ki **photo** chuni ja sakti hai; ye
  **Save for all children** se save hoti hai, Parents list mein
  aur har bachche ke record par dikhti hai. **Remove photograph** ise turant hata deta hai.
  Images WebP mein, 4 MB tak rakhi jaati hain.
- **Ghar ka pata** parivaar ke har bachche par save hota hai.
- Jis bachche ka emergency contact woh parent tha, woh unhe hi call karta rahega:
  emergency number naye mobile number ke saath chalta hai.
- Wahi jaankari kisi bhi ek bachche ke record se bhi badli ja sakti hai
  (Students → Edit → Parents); isse bhi poore parivaar ke liye badlav hota hai.

## Parent ko login dein

**Parents** par kisi parivaar ka **⋯** menu kholein aur **Login access** chunein (aapko
*Manage parent logins* chahiye — admin aur principal ke paas hai).

- Pita aur maa dono ko **apna alag login** milta hai: baayein ek chunein,
  phir **Give login** dabayein — unka email, aur ek password jo **ek hi baar** dikhta hai.
  Bhara gaya password school ka **first password** (*Password@123*) hai, wahi
  jisse staff logins shuru hote hain; parent ko pehli baar sign in karne par apna
  password chunna hota hai. **Suggest** iski jagah ek random password deta hai, jo woh rakhte hain.
  **Reset password** bhi first password bharta hai.
- **Parent logins** (menu mein Parents ke thik baad, ya **Parents** ke upar daayein
  button) har parent ka login ek page par dikhata hai. Parents ko tick karke
  unke logins on ya off karein, jinke login nahi unke liye banayein, ya passwords
  first password par reset karein - sab ek saath. *Parent logins* dekhein.
- Har parent ke login ka **Export to Excel** ab **Parents → Parent
  logins** par hai (upar daayein): filters ke baad bache har parent ki ek row, Parent ID,
  naam, mobile, bachche, login email, login on hai ya nahi, kya unke paas abhi bhi
  first password hai, School ERP / phone app, aur aakhri baar kab use hua ke saath.
  Kisi ka apna password kabhi ismein nahi hota.
- Sign in ke baad parent apna **naam, mobile, photo
  aur password** **My profile** (School ERP) ya phone app mein badal sakta hai, bilkul
  staff ki tarah. Parivaar ke har bachche mein badlav hota hai.
- Staff login jaise hi controls: password reset karein, kuch samay ke liye **block** karein,
  **School ERP** aur **phone app** alag switches, is ek parent ke liye pages,
  aur woh kahan sign in hain.
- **Remove login** login hata deta hai; parent ka record aur bachchon ka record
  bana rehta hai.

**Parent ko kya dikhta hai.** Parent ke login ka role **Parent / guardian** hota hai.
Ye kaun se pages kholta hai, ye **Settings → Permissions** par set hota hai (ye
students ke records se shuru hota hai). Use jo bhi pages diye jaayen, parent ko **sirf apne
bachche** dikhte hain — is Parent ID ke har bachche, kisi bhi class mein — aur kabhi poori
class nahi: na class list, na class register. Unke dashboard par unke
bachche, aaj ki attendance aur is mahine ki attendance dikhti hai. Woh kisi student ko admit ya
hata nahi sakte.

## Parent ID kahan se aata hai

- Pehle admit hue bachche ko naya Parent ID milta hai.
- Baad mein admit hua bhai ya behen admission form ke **Parents** step par isse
  joda jaata hai: parent ka mobile number search karein aur **Link** dabayein.
- Bachche ke record par **Unlink** us bachche ko uske apne Parent ID par le jaata hai,
  parents ki copy ke saath.

## Jab kuch kaam na kare

| Aapko kya dikhta hai | Kyun | Kya karein |
|---|---|---|
| Parents menu mein nahi hai | Aapke role ko ye nahi diya gaya | Admin se kahein ki System → Permissions mein **Parents** tick kare |
| Ek parivaar mein do aise bachche dikh rahe hain jo rishtedaar nahi | Galti se jod diye gaye | Ek bachche ka record kholein, Parents step, **Unlink** |
| "An Indian mobile number starts with 6, 7, 8 or 9" | Number mobile nahi hai | Das ankon ka mobile number likhein, +91 ke bina |
