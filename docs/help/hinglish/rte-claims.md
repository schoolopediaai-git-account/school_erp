---
module: M10
title: RTE claims — what the government owes for RTE students
roles: [super_admin, admin, principal, accountant]
abilities: [fees.rte]
requires: [fee-setup]
screens:
  - /fees/rte-claims
keywords:
  - rte
  - rte claim
  - rte claims
  - rte reimbursement
  - government claim
  - rte receivable
  - rte students
  - 25 percent quota
  - rte fees
  - rte shortfall
  - government rate per child
  - export rte claim
  - rte ka paisa
  - sarkar se kitna lena hai
  - rte claim kaise banaye
  - rte bachchon ki list
  - rte received
  - rte still due
  - rte money received
  - adjust to students
  - rte adjusted part pending
  - mark rte claim submitted
  - rte portal reference
  - rte receipt not linked
  - sarkar ne kitna diya
  - rte paisa bachchon mein baantna
audience: accounts, principal
---

# RTE claims (sarkar se lena)

RTE mein admission paaye student ke liye sarkar wo instalments deti hai jo us student ke liye
Collect fees par tick kiye gaye hain, aksar ek saal ya usse bhi baad. **Student fees → RTE
claims** ek academic session ke liye dikhata hai: har RTE student, kitne instalments RTE par
hain, unki covered fees, sarkar par claim aur sarkar ke rate se upar school kya chhodta hai.
Claim ticks se apne aap banta hai — yahan kuch likha nahin jaata.

Instalment ko RTE par mark karne se Accounts mein **kuch nahin** jaata — claim abhi income
nahin hai. Jab sarkar sach mein paisa deti hai, tab accountant woh paisa **Accounts →
Vouchers → Receipt** mein daalta hai: ek line par Bank (ya Cash), doosri par **RTE fee
income**, aur RTE fee income wali line par **RTE claim for session** mein woh session chunta
hai jiska paisa hai. Tabhi woh income mein dikhta hai, aur tabhi ye page use **Received**
mein ginta hai. Kuch do baar nahin likhna padta: ye page receipts Accounts se padhta hai.

## Claim dekhna

1. **Student fees → RTE claims** par jaayein. Ye abhi ke session par khulta hai.
2. Upar ke ank padhein: **RTE students** (claim status ke saath), **Claim on the
   government**, **Shortfall (school)** aur **Government rate per child**. Unke neeche:
   **Received** (is session ke liye sarkar ne kitna diya), **Still due** (claim mein se
   received ghata kar, zero se neeche kabhi nahin), **Students adjusted: X of Y** aur
   **Pending** (jinke liye abhi kuch nahin mila). Ye chaar hamesha poore session ke hain,
   filters kuch bhi hon.
3. List mein har **Student** (naam ke neeche admission number), **Class**,
   **Section**, **Instalments** (kitne RTE par hain), **Covered fee**,
   **Claim**, **Shortfall** aur **Received** (us student par adjust hua paisa) ek tag ke
   saath dikhte hain: **Adjusted** (poora claim mil gaya), **Part** ya **Pending**.
   Aakhri line **Total (all pages)** hai.
4. Student ke naam, ya unke **Instalments** count par click karke unka claim side panel mein
   kholein: RTE par har instalment, uski due tareekh, fee ki rakam, claim, shortfall, kab
   aur kisne mark kiya. Neeche **With the parent** wo instalments dikhata hai jo parent abhi bhi deta
   hai, kya diya aur kya baaki hai. Totals neeche hain. Sabse upar **Received from the
   government** batata hai ki student par kitna adjust hua. **Open in Collect fees** aapko
   counter par us student tak le jaata hai.
   <!-- step-ability: fees.collect -->
5. Claim ke saath bhejne ke liye **Export to Excel** (upar daayein) dabayein — filters se
   mile har row, sab pages. Har row mein RTE flag, instalments ki ginti, sarkar ka rate,
   **Received**, **Adjusted / Part / Pending** tag aur status bhi hota hai.
6. Ankon ke neeche **All sessions** mein har us session ki ek line hai jiska claim hai ya
   paisa aaya: Claim, Received, Still due aur Status. Isse pata chalta hai sarkar par kul
   kitna baaki hai, aur kis saal se.

## Mila hua paisa dekhna

1. Ankon ke neeche **Claim status** card status dikhata hai, aur kitna mila paisa abhi
   students par adjust nahin hua.
2. **Receipts** dabayein. Side panel mein **Received** ke peeche ki receipts hain: voucher
   number, tareekh, rakam aur narration. Agar aap Accounts dekh sakte hain to voucher
   number dabane par voucher print ke liye khulta hai.
3. Agar kuch RTE receipts bina session ke daali gayi hain, to page batata hai
   "₹X of RTE receipts are not linked to a session". Ye panel mein **Not linked to a
   session** ke neeche hain. Har ek ko **Accounts → Day Book** mein kholein, **Alter**
   dabayein aur **RTE claim for session** mein session chunein.

## Claim ko submitted mark karna

1. **Claim status** card par **Mark submitted** dabayein.
   <!-- step-ability: fees.rte:edit -->
2. **Date sent** bharein (jis din claim sarkar ko gaya; aage ki tareekh nahin ho sakti) aur
   agar portal ne diya ho to **Portal reference** (60 akshar tak).
   <!-- step-ability: fees.rte:edit -->
3. **Save** dabayein. Status "Submitted on 12 Nov 2026 · ref …" dikhata hai. Tareekh ya
   reference badalne ke liye phir se **Mark submitted** dabayein.
   <!-- step-ability: fees.rte:edit -->
4. Jab poora claim mil jaata hai (**Still due** zero), status apne aap **Received** dikhata hai.

## Students par adjust karna

Sarkar ek session ka paisa ek saath deti hai. Kis student ka paisa aaya, ye dekhne ke liye
woh paisa students mein baantein.

1. **Adjust to students** dabayein. Panel mein mila hua aur abhi adjust na hua paisa hai,
   aur har woh student jiska claim abhi baaki hai, class → section → roll number ke kram mein.
   <!-- step-ability: fees.rte:edit -->
2. Upar se students apne aap tick hote hain jab tak paisa khatam na ho. Sarkar ki chitthi ya
   sanction list ke hisaab se tick hatayein ya lagayein. "₹A of ₹B will be adjusted" line
   tick ke saath badalti hai. **Tick as suggested** system ke tick wapas lagata hai;
   **Untick all** sab hata deta hai.
   <!-- step-ability: fees.rte:edit -->
3. **Save** dabayein. Paisa tick kiye students ko list ke kram mein milta hai, har ek ko uske
   baaki claim tak, jab tak khatam na ho — aakhri student ko thoda (Part) mil sakta hai.
   Accounts mein kuch nahin badalta.
   <!-- step-ability: fees.rte:edit -->
4. Ek student ka adjustment wapas lene ke liye student kholein (naam par click) aur **Undo**
   dabayein, phir poochne wale box mein dobara **Undo**. Paisa wapas "not yet adjusted" mein
   chala jaata hai.
   <!-- step-ability: fees.rte:edit -->

## List chhoti karna

- **Session** — kis academic session ka claim dikhana hai.
- **Class** — ek class (sab ke liye *All classes*).
- **Section** — us class ka ek section. Ye class chunne ke baad hi khulta hai
  (*Pick a class first*).
- **Received** — sirf **Adjusted**, **Part** ya **Pending** students.
- **Clear filters** — class ya Received ka option chunne par dikhta hai; unhe hata deta hai.
- **Rows a page** — har page par 25, 50 ya 100 students.

Filters page ke address mein rehte hain, isliye filter kiya claim bookmark ho sakta hai.

## Kya galat ho sakta hai

- **"No RTE students here"** — session ke roll par koi RTE mark nahin hai.
  Student ko unke admission record par RTE mark karein (Students → Edit).
- **RTE student ka claim 0 dikhta hai** — unka koi instalment RTE par nahin hai.
  Unhe Collect fees par kholein aur jo instalments sarkar deti hai un par
  **Govt pays (RTE)** dabayein.
- **Student ka claim umeed se kam hai** — kuch instalments RTE par nahin hain (naye bill
  apne aap mark nahin hote), ya parent unpar pehle hi pay kar chuka tha.
- **Student par "No longer RTE" likha hai** — unhe RTE se hataya gaya lekin claim par abhi
  bhi kuch hai. Unhe Collect fees par kholein aur **Move back to the parent** dabayein.
- **RTE fee income mein nahin dikh rahi** — yeh sahi hai. Yeh books mein tabhi aati hai jab
  accountant sarkar ka payment Accounts mein daalta hai.
- **Sarkar ne paisa diya phir bhi Received 0 hai** — receipt abhi Accounts mein nahin hai, ya
  kisi aur ledger par daali gayi, ya bina **RTE claim for session** ke. **Receipts** mein "not
  linked to a session" wala note dekhein.
- **"₹X more is adjusted than received. Undo some adjustments."** — paisa adjust hone ke
  baad Accounts mein koi receipt cancel ya badli gayi. Students kholkar **Undo** dabayein jab
  tak note na hate; tab tak aur paisa adjust nahin hoga.
- **Mark submitted, Adjust to students ya Undo button nahin hai** — inhe **Settings →
  Permissions** par *RTE claims* ka *Edit* chahiye.
- **Shortfall umeed se zyada hai** — har bachche ka sarkari rate (**System → School details**,
  card **RTE** par set) har bachche ke claim ki seema hai; baaki school ka hai.
- **Status Draft hi rehta hai** — kisi ne abhi **Mark submitted** nahin dabaya. Jo claim
  sarkar poora nahin degi use band karna baad mein aayega.
- **Menu item nahin hai** — page ko *RTE claims* permission chahiye, jo
  **Settings → Permissions** par di jaati hai.
