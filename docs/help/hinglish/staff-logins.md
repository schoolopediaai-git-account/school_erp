---
module: M15
title: Staff logins
roles: [admin, principal]
abilities: [staff.logins]
screens:
  - /staff/logins
  - /staff/{id}/login
  - /password/first
keywords:
  - staff logins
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
  - sign in
audience: office
---

# Staff logins

## Ye page kis kaam ka hai

**Staff → Staff logins** har staff member ka login ek page par dikhata hai.
Aap kai logon ko tick karke unke sab logins ek saath badal sakte hain: on karein,
off karein, jinke login nahi unke liye banayein, ya passwords reset karein.

Aapko *Manage staff logins* chahiye. Admin aur principal ke paas ye hai.

Super admin ka login yahan kabhi nahi dikhta aur kabhi nahi badalta, taaki koi
hamesha wapas andar aa sake.

## Har column ka matlab

| Column | Kya dikhata hai |
|---|---|
| Code | Employee code |
| Name | Vyakti, aur naam ke neeche unka department. Unka apna login page kholne ke liye naam par click karein |
| Role | Sign in ke baad woh kya khol sakte hain |
| Signs in with | Sign-in page par woh jo email type karte hain. Grey ka matlab abhi login nahi hai, aur login banne par yahi email use hoga |
| Login | **On**, **Off** ya **No login**. Bina login wala vyakti kaaran bhi dikhata hai - jaise *Needs an email* |
| Last seen | School ERP ya phone app par login aakhri baar kab use hua, agar record mein hai |

Status ke neeche "Has not chosen own password yet" ka matlab hai ki vyakti ke paas abhi bhi
school ka first password hai.

## Log dhoondhein

**Search** (naam, employee code ya mobile), **Department**, **Role** aur
**Login** (No login, On, Off, Has not chosen own password yet) use karein. Filters
address bar mein rehte hain, isliye aapka bheja link wahi list kholta hai.

**Export to Excel** (upar daayein) filters ke baad bache sabko deta hai, tick ho ya
nahi: employee code, naam, designation, department, mobile, role, login email,
login on hai ya nahi, kya unke paas abhi bhi first password hai,
School ERP / phone app, aakhri baar kab use hua, aur kisi ka login kyun nahi hai.
Kisi ka apna password kabhi ismein nahi hota.

## Kai logins ek saath badlein

1. Logon ko tick karein. Heading ka box is page par sabko tick karta hai. Uske
   baad **Tick all … people** filters mein dikh rahe sabko, har page par, tick karta hai.
2. Bar mein se ek button dabayein:
   - **Turn login on** - woh apne purane password se dobara sign in kar sakte hain.
   - **Turn login off** - woh School ERP aur phone app se turant sign out ho jaate hain
     aur jab tak aap dobara on na karein, sign in nahi kar sakte. Kuch
     delete nahi hota.
   - **Make logins** - tick kiye har us vyakti ko login milta hai jiske paas nahi hai (neeche dekhein).
   - **Reset password to Password@123** - unka password school ka
     first password ban jaata hai, aur woh phone app se sign out ho jaate hain.
3. Ek box saaf batata hai kya hoga, aur kitne logon ke saath. Aage badhne ke liye box ka
   button dabayein, ya **Cancel** dabayein.
4. Ek message batata hai kitne badle aur kaun chhoota aur kyun. Poori
   list table ke upar tab tak rehti hai jab tak aap **Close** na dabayein.

Kuch log hamesha chhoot jaate hain, kaaran ke saath:

- **Aapka apna login** yahan kabhi off nahi hota aur uska password kabhi reset nahi hota.
  Apna password **My profile** se badlein.
- **Turn on** aur **Turn off** un logon ko chhodte hain jinke login nahi, ya jinka login
  pehle se on (ya off) hai.
- **Make logins** unhe chhodta hai jinke paas pehle se login hai, jo school chhod
  chuke hain, jinke staff record par email ya role nahi, ya jinka email
  pehle se kisi aur login mein use ho raha hai.

## Logins apne aap bante hain

Jab aap **staff member jodte hain** ya **Excel se staff import karte hain**, har naye vyakti ko
turant login milta hai:

- Woh apne **staff record ke email** se sign in karte hain.
- Unka first password **Password@123** hai.
- Unka role wahi hai jo staff record par hai.

Agar naye vyakti ka **email nahi** (ya role nahi) hai, to bhi woh jud jaate hain - bas
login nahi banta. Is page par woh *No login - Needs an email* dikhte hain. Unke staff record par
email jodein, phir yahan unhe tick karke **Make logins** dabayein.

Import har file ke liye **Logins made** aur **No login yet** dikhata hai.

Jo staff is page ke aane se pehle system mein the, unhe apne aap login **nahi** milta.
Jab aap taiyaar hon, unhe yahan tick karke **Make logins** dabayein.

## Pehla sign-in

Jisko bhi **Password@123** milta hai - naya login, **Make logins** ya **Reset
password** - use pehli baar sign in karne par apna password chunna hota hai:

- **School ERP**: sign in ke baad unhe **Choose a new password** dikhta hai. Naya password save kiye
  bina woh koi aur page nahi khol sakte. Ismein kam se kam 8
  akshar chahiye, ek letter aur ek number ke saath, aur ye Password@123 nahi ho sakta.
- **Phone app**: app ko naya password maangne ko kaha jaata hai, aur badalne tak
  kuch aur nahi chalta.

## Ek vyakti ka login

Us vyakti ke apne login page par jaane ke liye naam (ya **Open**) par click karein. Wahan aap
unka email ya role badal sakte hain, chun sakte hain ki woh kaun se pages kholein, dekh sakte hain ki woh kahan
sign in hain, ya login hata sakte hain.

## Jab kuch kaam na kare

| Aapko kya dikhta hai | Iska matlab | Kya karein |
|---|---|---|
| "Needs an email. Add one on their staff record." | Sign in ke liye email nahi hai | Staff record edit karein, email jodein, phir **Make logins** |
| "Needs a role. Choose one on their staff record." | Record par role nahi hai | Staff record edit karke role chunein |
| "Another login already uses this email." | Do logon ka ek hi email hai | Is vyakti ko unke staff record par apna email dein |
| "This is your own login." | Aapne khud ko tick kiya | Kuch nahi - aapka apna login surakshit hai |
| "Has left the school." | Staff record ka status Resigned, Retired ya Terminated hai | Logins sirf roll par maujood staff ke liye bante hain |
