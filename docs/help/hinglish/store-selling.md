---
module: M19
title: Selling to students — Sell to a student, Still to give and What to order
roles: [super_admin, admin, principal, store_keeper, accountant]
abilities: [inventory.entry, inventory.view]
screens:
  - /inventory/sale
  - /inventory/still-to-give
  - /inventory/what-to-order
keywords:
  - sell to a student
  - sell uniform
  - sell books
  - sell stationery
  - uniform set
  - book set
  - add to fees
  - paid now
  - store receipt
  - still to give
  - hand over
  - set paid with fees
  - kit
  - what to order
  - how much to order
  - size
  - uniform becha
  - kitaab becha
  - becha
  - fees mein jodo
  - dena baaki
  - saamaan baaki hai
  - uniform dena hai
  - kitna mangwana hai
  - kaunsa size mangwana hai
audience: store, office, principal
---

# Students ko bechna

Store students ko uniform, kitabein aur stationery bech sakta hai. Parent counter par paisa dete
hain, ya rakam student ki fees mein jud jaati hai. Kuch school admission par set ka paisa fees ke
saath le lete hain aur saamaan baad mein dete hain. Wo bachche **Still to give** par tab tak dikhte
hain jab tak unhe sab na mil jaaye.

Bechna store settings mein chalu hona chahiye (**The school sells items to students**).

## Student ko bechein

1. **Store → Sell to a student** kholein.
2. **Sell (Becha)** dabayein. Side panel **Who is buying?** par khulta hai.
3. **Class** chunein, phir **Section**. Ye do alag lists hain — class chunne ke baad Section khulta
   hai. Student par **Choose** dabayein. Ya **Or find by name or admission number** mein naam ke do
   akshar, ya admission number likhein.
4. Poora set bechne ke liye **Add a set** ke neeche uske bagal mein **Add** dabayein. Uske saare items
   ek saath aa jaate hain.
5. Ya items ek-ek karke jodein: naam ke do akshar likhein aur chunein.
6. Size wali har line par **Choose the size** karein, aur **How many** dekhein. **Price** item ki
   bechne ki keemat hai. Is bikri ke liye aap ise badal sakte hain.
7. **How is it paid?** ke neeche chunein:
   - **Paid now** — **Paid by** chunein (cash, UPI …) aur UPI ya cheque ke liye **Reference
     (optional)** jodein.
   - **Add to fee dues** — rakam student ki fees mein jaati hai aur baad mein **Student fees →
     Collect fees** par bhari jaati hai.
8. **Date** aur **From store** dekhein, **Note (optional)** jodein, aur **Save** dabayein.
9. Abhi bhari bikri ke liye **Print receipt** dabayein aur parent ko dein.

Aaj ki bikri **Sold today** ke neeche dikhti hai, phir se print karne ke liye **Receipt** aur **Slip**
ke saath. Galat bikri wapas karne ke liye **Store → All entries** par **Correct a mistake** use karein.

## Fees ke saath bhara set dein

Jab set kisi fee head se juda ho (Store setup → Sets par), to jo student Collect fees par wo fee
bharta hai wo yahan dikhta hai. Dobara paisa nahi maanga jaata.

1. **Store → Still to give** kholein.
2. Tiles **Students waiting**, **Items waiting** aur **Check first** dikhate hain.
3. **Search**, **Class**, **Section**, **Set** aur **Item** se list chhoti karein. Class aur Section
   do alag lists hain.
4. Student ki line par **Give** dabayein.
5. **Date** aur **From store** dekhein.
6. **What is given** ke neeche har item ke liye **Choose the size** karein. Jo aaj nahi de rahe uska
   tick hatayein, ya kam dein. Baaki dena baaki rehta hai.
7. Size aaj stock mein nahi? Bachche ka size note karne ke liye **Keep this size for later** par tick
   lagayein. Phir ye **What to order** par gina jaata hai.
8. **Save** dabayein, phir parent ya bachche ke sign ke liye **Print slip** dabayein.

Jis bachche ko set ka sirf hissa mila wo sab milne tak list par rehta hai.

## "Check first" wali lines

Jab fee receipt cancel hui ho, ya refund diya gaya ho, tab line par **Check first** lagta hai. Kuch
dene se pehle dekhein.

1. **Store → Still to give** par **Only the ones to check** par tick lagayein (ya **Check first** tile
   par click karein).
2. Line ka note padhein: **Receipt cancelled** ya **Refund made**.
3. Agar bachche ko abhi bhi milna chahiye, to **Mark as checked** dabayein.
4. Agar nahi milna chahiye, to **Cancel** dabayein. **Why is it no longer owed?** ke neeche kuch shabd
   likhein, jaise "left the school", aur confirm karein. Line **Not owed any more** dikhati hai.

## Kya mangwana hai

Ye page dikhata hai ki aur kitna khareedna hai taaki set ka intezaar kar raha har bachcha use paa sake,
size ke hisaab se.

1. **Store → What to order** kholein.
2. Upar ki line batati hai kitne students intezaar mein hain aur kitna mangwana hai.
3. Table har **Item** aur **Size**, kitne **Still to give**, kitne **In stock**, aur kitne **To order**
   dikhati hai.
4. Jo sizes poore stock mein hain unhe bhi dekhne ke liye **Show every size** par tick lagayein.
5. **Size not noted** un bachchon ko ginta hai jinka size abhi pata nahi. Still to give par size note
   karein, to wo us size mein chala jaata hai.
6. List dukaan ko bhejne ke liye **Export to Excel** dabayein.

## Kya galat ho sakta hai

- **"Selling to students is switched off in store settings."** — admin se Store setup → Settings par
  **The school sells items to students** chalu karne ko kahein.
- **"Adding a sale to the fees is switched off in store settings. Take the money now."** — **Paid now**
  chunein.
- **"Choose a student enrolled this session."** / **"No students in this class this session."** —
  student is session ke roll par nahi hai. Class aur section dekhein, ya page ke upar session.
- **"Choose how it is paid: now, or added to the fees."** — **Paid now** ya **Add to fee dues** chunein.
- **"Choose how the money was paid - cash, UPI..."** — **Paid by** bharein.
- **"“…” has no sale price. Enter the price."** — line par price likhein, ya Store setup mein item par
  **Selling rate** set karein.
- **"Nothing to add to the fees: the total is ₹0."** — prices dekhein.
- **"Only … in stock."** — size kam hai. Doosra size bechein, ya pehle stock in karein.
- **"“…” has no items."** — set khaali hai. Store setup → Sets par usmein items jodein.
- **"Nothing is still to be given to this student."** — sab pehle hi de diya gaya hai.
- **"Tick at least one thing to give."** / **"Choose the size given."** — jo de rahe hain uspar tick
  lagayein aur uska size chunein.
- **"Only … of “…” is still to be given."** — aap bachche ke baaki se zyada de rahe hain.
- **"This is no longer owed: …"** — line cancel ho gayi thi. Kaaran padhein.
- Still to give par **"Nothing is owed yet"** — abhi koi set fee head se juda nahi, ya kisi ne wo fee
  nahi bhari. Store setup → Sets par set jodein.
- **Bachche ne paisa bhara par Still to give par nahi hai** — agar **Hand items over only when fully
  paid** chalu hai, to bachcha tabhi dikhta hai jab wo fee poori bhari ho.
- **Galat size de diya** — **Store → Returns** (From a student) par use wapas lein aur sahi size dein.
  Koi paisa len-den nahi hota.
