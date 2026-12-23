---
module: M19
title: Returns, damaged or lost, stock count, and pass or refuse
roles: [super_admin, admin, principal, store_keeper]
abilities: [inventory.entry, inventory.approve]
screens:
  - /inventory/returns
  - /inventory/write-offs
  - /inventory/stock-counts
  - /inventory/approvals
keywords:
  - returns
  - take back
  - still out
  - mark lost
  - lab item back
  - sports item back
  - student return
  - size exchange
  - money back
  - return to shop
  - damaged
  - lost
  - broken
  - expired
  - stock count
  - count the store
  - stock check
  - march count
  - pass or refuse
  - waiting to be passed
  - wapas aaya
  - saamaan wapas
  - size badalna
  - kharab saamaan
  - toota
  - kho gaya
  - ginti
  - ginti karo
  - stock milana
  - pass karna
audience: store, principal
---

# Saamaan wapas, kharab ya khoya, aur stock ki ginti

Ye screens stock ko sahi rakhti hain jab saamaan wapas aata hai, toot jaata hai ya kho jaata
hai, aur jab shelf ki asli ginti computer se mel nahin khaati.

Inmein se kuch entries principal ya admin ka intezaar karti hain. Ye **Store → Pass or refuse**
par dikhti hain, aur pass hone tak stock mein kuch nahin hilta.

## Staff ya department ko diya saamaan wapas lena

Stock out par **Back by** tareekh ke saath diye gaye lab ya sports ke saamaan wapas aane tak
yahan dikhte hain.

1. **Store → Returns** par jaayein. **From staff / department** khula hota hai.
2. **Still out** list mein **Who has it**, **Item**, kitne **Out** aur **Back**, aur
   **Due back** tareekh dikhti hai. Der wale par **Late** likha hota hai.
   Sirf wahi dekhne ke liye **Only what is late** tick karein.
3. Row par **Take back** dabayein (ya upar **Take something back** dabayein aur chunein kaun
   wapas de raha hai).
4. **How many came back** ke neeche har box mein shuru mein jitna bahar hai utna bhara hota
   hai. Thoda wapas aaya ho to badlein. Jo abhi wapas nahin aaya uska box khaali karein.
5. **Date** aur **Back into store** dekhein, aur **Save** dabayein. Message kehta hai
   *… saved. Stock is back in the store.*

Agar wapas nahin aayega, to **Mark lost** dabayein, kya hua likhein (jaise "lab mein toot
gaya") aur phir se **Mark lost** dabayein. Ye Still out list se hat jaata hai.

## Student se wapas lena, ya size badalna

1. **Store → Returns** par **From a student** chunein.
2. **Find the student** ke neeche **Class** aur phir **Section** chunein (do alag lists),
   ya naam ya admission number likhein. **Choose** dabayein.
3. **What this student bought** wo dikhata hai jo wapas aa sakta hai. Jo wapas aaya uske
   saamne **How many** bharein.
4. **What happens** ke neeche size badalne ke liye **Choose the new size** chunein, ya paisa
   wapas ke liye waisa hi rehne dein.
5. Paisa wapas ke liye **Handed back as** (cash, UPI …) chunein.
6. **Date** aur **Back into store** dekhein, aur **Save** dabayein. Message batata hai kitna
   wapas dena hai.

Paisa sirf counter par khareede saamaan ka wapas milta hai. Jo fees mein joda gaya, ya fees
se diya gaya, uska sirf doosra size liya ja sakta hai (**Exchange only** likha hota hai).

## Saamaan dukaan ko wapas bhejna

1. **Store → Returns** par **Back to the shop** chunein.
2. **Return to a shop** dabayein.
3. **Shop** chunein aur **Shop’s return slip or bill number** likhein.
4. **Date** aur **From store** dekhein, **Items going back** jodein, aur **Save** dabayein.
   Stock kam ho jaata hai.

## Kharab ya khoya

1. **Store → Damaged or lost** par jaayein.
2. **Damaged or lost (Kharab)** dabayein.
3. **When and where** ke neeche **Date** aur **Store** dekhein.
4. Saamaan aur kitne, jodein.
5. **Why** ke neeche har saamaan ka **Reason** chunein. Sab ek saath bharne ke liye
   **Same reason for every item** use karein.
6. Aap **Photo (optional)** aur **Note (optional)** jod sakte hain.
7. **Save** dabayein. Chhoti rakam turant stock se hat jaati hai.
8. Agar keemat store settings ki seema se zyada hai, to form **Above the limit** dikhata hai
   aur button **Send to be passed** kehta hai. Phir entry Pass or refuse par rukti hai, aur
   pass hone tak stock nahin hilta.

Neeche ki list har entry ka status dikhati hai: **Done**, **Waiting to be
passed**, **Refused** ya **Corrected**.

## Stock ginna

Har store ko saal mein kam se kam ek baar ginein — March mein, saal band hone se pehle.
**Accounts → Year-end** **Store count done** ko tab tak *Check* dikhata hai jab tak stock
wale har store ki ginti mid-February (31 March se 45 din pehle) ya uske baad pass na ho.
Ye sirf yaad dilaana hai: saal phir bhi band ho sakta hai.

1. **Store → Stock count** par jaayein aur **Start a count** dabayein.
2. **Which store** aur **Date** chunein, aur **Start counting** dabayein. Sheet mein wo sab
   hota hai jo store mein abhi hona chahiye.
3. Store band karke ginein. Ginti ke dauraan diya ya liya gaya saamaan farak ko galat kar
   deta hai.
4. Har line par **Counted** mein jo mila wo likhein. Lines dhoondhne ke liye **Find an item**,
   category list, ya **Not counted yet** use karein. Saaf ginti ke liye **Hide the
   computer’s figures while counting** tick karein.
5. Baad mein jaari rakhne ke liye **Save progress** dabayein. Ginti list par
   **Carry on counting** ke saath dikhti hai.
6. Jab line **Counted differently** ho, to dobara ginein, ya **Why it differs** likhein.
   Sirf wahi lines dekhne ke liye **Only differences** dabayein.
7. **Send to be passed** dabayein. Pass hone tak stock mein kuch nahin badalta.

## Pass ya mana karna

<!-- ability: inventory.approve -->

Seema se upar ki kharab ya khoye ki entries, aur stock ki ginti, yahan rukti hain.

1. **Store → Pass or refuse** par jaayein. **Waiting for you** unhe dikhata hai.
2. Row par **Review** dabayein. Side panel saamaan, kaaran, keemat, aur photo
   (**Open the photo**) dikhata hai. Ginti ke liye har saamaan ka **Computer**,
   **Counted** aur **Difference** dikhata hai.
3. **Moved since the count began** wali lines mein ginti ke dauraan stock aaya ya gaya.
   Unka farak galat ho sakta hai.
4. **Pass** dabayein. Kharab ya khoye ki entry stock se hat jaati hai. Ginti stock ko gini
   gayi sankhya ke barabar kar deti hai.
5. Ya **Refuse** dabayein, **Why?** likhein, aur confirm karein. Stock mein kuch nahin
   badalta. Mana ki gayi ginti record par rehti hai, aur store dobara gina ja sakta hai.

## Kya galat ho sakta hai

- **"Only … of “…” are still out with them."** — us vyakti ke paas jitna bahar hai usse
  zyada likha.
- **"This was given to a member of staff. Choose “From staff”."** / **"This was
  given to a department …"** — **Staff or department** mein sahi chunein.
- **"One return is from one person or one department."** — baaki alag se bharein.
- **"Put how many came back against at least one thing."** — kam se kam ek box bharein.
- **"This was added to the fees, so no money is handed back here."** —
  size badlein, ya **Store → All entries** par bikri theek karein.
- **"Exchange it for another size of “…” only."** — kisi aur cheez ke liye, use wapas
  lein aur nayi cheez bechein.
- **"“…” sells at … but this was sold at …"** — keemat same nahin hai.
  Use wapas lein aur naya size bechein.
- **"Choose the shop it goes back to."** — **Shop** chunein. Abhi koi dukaan nahin?
  Accounts unhe jodta hai.
- **"Choose why it is damaged or lost."** — har saamaan ka kaaran chahiye.
- **"Only … of … can be marked damaged or lost: … more are in an entry
  waiting to be passed."** — stock ka kuch hissa pehle se ruki entry mein hai.
- **"A count of … is already going on. Finish or refuse it first."** — ek store ki ek
  samay mein ek hi ginti. Use **Carry on counting** se kholein.
- **"Nothing has been counted yet. Type what was found first."** — bhejne se pehle
  **Counted** bharein.
- **"This count has been sent to be passed and cannot be changed."** — iske pass ya mana
  hone ka intezaar karein.
- **"… The stock is no longer there - something else used it after this was
  entered."** — ise mana karein, aur jo sach mein bacha hai uske liye Damaged or lost dobara
  bharein.
- **"… Something used this stock after the count was taken."** — ginti mana karein aur store
  band karke dobara ginein.
- **Pass or refuse menu nahin hai** — iske liye *Pass or refuse store entries*
  permission chahiye. Admin se poochhein.
