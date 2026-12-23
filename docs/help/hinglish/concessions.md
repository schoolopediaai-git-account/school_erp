---
module: M08
title: Concessions — rules, granting them to students, approving and revoking
roles: [super_admin, admin, principal, accountant]
abilities: [fees.concession]
requires: [fee-setup]
screens:
  - /fees/concessions
  - /fees/concessions?tab=rules
keywords:
  - concession
  - fee concession
  - discount
  - fee discount
  - sibling concession
  - staff ward
  - ews
  - rte
  - merit
  - sports quota
  - single girl child
  - financial hardship
  - principal discretion
  - grant concession
  - approve concession
  - revoke concession
  - concession register
  - concession report
  - given up
  - fees mein chhoot
  - concession kaise de
  - discount kaise de
  - fees maaf
  - bhai behen concession
  - concession approve kaise kare
  - kitna concession diya
audience: accounts, principal
---

# Concessions (fees mein chhoot)

**Student fees → Concessions.** School kya chhodta hai, kisko, aur kiski approval par.
Concession hamesha saal ke liye ek tay rupaye ki rakam hoti hai — kabhi percentage nahin —
aur ye instalments mein usi tarah baant di jaati hai jaise fee.

Page ke upar daayein do tabs hain:

- **Rules** — school kaun-kaun se concession deta hai (saal mein ek baar set karein).
- **Register** — kiske paas kaunsa concession hai, kya approval ke liye ruka hai, aur
  is session mein school kul kitna chhod raha hai.

Concession sirf wahi fee kam karta hai jo student ko **Student fees → Fee setup** par di
gayi hai. Yahan bill par kuch nahin likha jaata: grant karna faisla record karta hai, aur
fee ke ank uske peechhe chalte hain.

## Concession rule banana

<!-- ability: fees.concession:add -->

1. **Student fees → Concessions** par jaayein aur upar daayein **Rules** dabayein.
2. **New concession** dabayein.
3. **Name** (jaise *Sibling concession*) aur **Short code** (20 akshar tak) bharein.
4. **Amount for the year** rupaye mein bharein. Chahein to **Cap** set karein — har
   student ki saal ki upari seema.
5. **Reason** chunein: Sibling, Staff ward, EWS / RTE, Merit, Sports, Single
   girl child, Financial hardship, ya Principal's discretion.
6. Agar har grant ko kisi ko approve karna zaroori hai, to **Needs approval before it
   reduces anybody's bill** tick rehne dein; turant lagne wale concession ke liye tick hatayein.
7. **Comes off which heads** ke neeche wo fee heads tick karein jinhe ye kam karta hai.
   Kuch tick na karein to ye sab par lagta hai, zyadatar school yahi chahte hain.
8. **Save** dabayein. **Never mind** bina save kiye form band karta hai.

Rules list mein har rule ka **Reason**, **Heads** (kuch tick na ho to *Everything*),
**A year** aur **Approval** (*Required* ya *Not needed*) dikhta hai.

Rule badalne ke liye uski row par **Edit** dabayein, badlein aur **Save** dabayein. <!-- step-ability: fees.concession:edit -->

Rule band karne ke liye **Retire** dabayein. Jin students ke paas ye pehle se hai, unke
paas revoke hone tak rehta hai; naye grant ke liye ye nahin dikhta. <!-- step-ability: fees.concession:delete -->

## Student ko concession dena

<!-- ability: fees.concession:add -->

1. **Student fees → Concessions** par jaayein (ye **Register** par khulta hai).
2. **Grant a concession** dabayein.
3. **Student** mein naam ya admission number likhein aur list mein student par click
   karein. **Change** kisi aur ko chunta hai.
4. **Concession** chunein (har ek apna naam aur saal ki rakam dikhata hai).
5. **In force from** dekhein — jab tak aap na badlein, session ka pehla din.
6. Ek line ka **Note** likhein ki is student ko kyon.
7. **Grant** dabayein.

Agar rule ko approval chahiye, to message *Granted — waiting for approval* kehta hai aur
approve hone tak student poori fee deta hai. Nahin to *Concession granted and applied.*
dikhta hai.

## Concession approve karna

<!-- ability: fees.concession.approve -->

1. **Student fees → Concessions**, **Register** par jaayein.
2. Upar **Waiting for approval** ank par click karein, ya **Status** mein *Waiting for
   approval* chunein.
3. Row par **Approve** dabayein. Ye turant lagta hai, jo pehle bill ho chuka hai us par
   bhi. <!-- step-ability: fees.concession:edit -->

Approve karne wale ka naam row par *In force* ke neeche dikhta hai.

## Concession wapas lena

<!-- ability: fees.concession:delete -->

1. **Register** par student dhoondhein (**Search** use karein, ya **Status** *In
   force*).
2. Row par **Revoke** dabayein.
3. **Why is this being taken away?** bharein (zaroori) aur **Revoke** dabayein.
   **Never mind** band karta hai.

Concession ne jo pehle diya tha wo student ke fee statement par ulta ho jaata hai, isliye
student par wo rakam phir se baaki ho jaati hai. Kaaran row par rehta hai.

## Concession register dekhna

1. **Student fees → Concessions**, **Register** par jaayein.
2. Upar ke ank: **Given up this session** (laagu concessions kitna chhodte hain),
   **Waiting for approval** (*inhe abhi kisi ko nahin mil raha*) aur
   **Concessions in force**. Kisi ank par click karke uske peechhe ke grants dekhein.
3. **By reason** dikhata hai ki har tarah ka concession is session mein school ko kitne ka
   padta hai, aur kitne students ke liye.
4. List ko **Search** (student ka naam ya number) aur **Status**
   (*Waiting for approval*, *In force*, *Revoked*, ya *Any status*) se filter karein.
5. Sort karne ke liye **Student**, **Concession**, **Reason**, **From**, **A year** ya
   **Status** heading par click karein; ulta karne ke liye dobara click karein. List 25
   ke page mein aati hai.

## Kya galat ho sakta hai

- **"… already has the … concession this session."** — student ke paas ye concession
  pehle se hai (laagu ya ruka hua). Dobara dena ho to pehle revoke karein.
- **"That concession was revoked. Grant it again rather than approving it."** —
  us student ke liye phir se **Grant a concession** dabayein.
- **"Pick a student." / "Pick a concession."** — **Grant** se pehle dono zaroori hain.
- **"A concession of nothing is not a concession."** — rakam ₹1 ya usse zyada honi chahiye.
- **Approve button nahin hai** — approve karne ki apni permission hai (*Approve a
  concession*), aam taur par principal ya admin ke paas. Unse kahein, ya
  **Settings → Permissions** par dilwayein.
- **Concession student ke bill par nahin dikhta** — ho sakta hai wo approval ke liye
  *Waiting* ho, ya student ko un heads par fee nahin di gayi jin par rule lagta hai.
  **Collect fees** mein **Concession** column dekhein.
- **"Pick an academic session before granting a concession."** — page ke upar session
  chunein.
