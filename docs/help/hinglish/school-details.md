---
module: M01
title: School details and licence — what prints on every document
roles: [super_admin, admin, principal]
abilities: [settings.school]
screens:
  - /settings/school
  - /settings/licence
keywords:
  - school details
  - school name
  - school address
  - school profile
  - logo
  - change logo
  - remove logo
  - letterhead
  - print header
  - affiliation number
  - udise code
  - rte quota
  - rte percentage
  - rte 25
  - rte rate
  - government rate per child
  - rte ka rate kaise set kare
  - principal name
  - board
  - boards
  - multiple boards
  - more than one board
  - main board
  - boards this school offers
  - add a board
  - ek se zyada board
  - number prefix
  - admission number prefix
  - licence
  - license
  - licence expiry
  - renew licence
  - licence file
  - installation key
  - modules
  - check now
  - school ka naam badlo
  - logo kaise lagaye
  - logo badlo
  - letterhead kaise lagaye
  - licence kab khatam
  - licence renew kaise kare
audience: office, principal
---

# School details aur licence

**System → School details** mein school ka naam, board, numbers, pata aur logo hota hai.
Ye har marksheet, transfer certificate, receipt aur ID card par chhapte hain, isliye yahan
ki galti ek kanooni kaagaz par galti ban jaati hai.

**System → Licence** dikhata hai ki install hua licence kya-kya allow karta hai. Jo School
details khol sakta hai wo ise bhi khol sakta hai.

Default mein admin aur principal ke paas dono hain.

## School ki details badalna

<!-- ability: settings.school:edit -->

1. **System → School details** par jaayein.
2. **Identity** ke neeche bharein ya theek karein:
   - **School name** — bilkul jaisa likha waisa chhapta hai, capital akshar bhi.
   - **School code** — aapka apna andar ka code, agar use karte hain.
   - **Main board** — school ki list se chunein. Ye report cards, TCs aur board ke niyam
     tay karta hai.
   - **Number prefix** — sirf akshar aur ank, zyada se zyada 10. Neeche ki madad line
     dikhati hai number kaise dikhenge, jaise admission number *SPH-00001*, staff code
     *SPH-MEM-00001*, Parent ID *SPH-PAR-00001*.
   - **Affiliation number** — CBSE affiliation ya ICSE school code.
   - **UDISE code** — 11 ank.
   - **Principal** — wo naam jo transfer certificate par sign karta hai.
   - **Established** — saal.
3. **RTE** ke neeche: **RTE quota (%)** aur **Government rate per child** — neeche
   *RTE quota aur sarkar ka rate set karna* dekhein.
4. **Contact** ke neeche: **Phone**, **Email**, **Website** (https:// ke saath).
5. **Address** ke neeche: **Street address**, **State**, **District**, **City /
   town**, **PIN code** (6 ank). Ye har kaagaz ke letterhead par chhapta hai.
6. **Save details** dabayein — page ke upar ya neeche.

**Number prefix** us samay ke baad diye gaye numbers par lagta hai. Students, staff aur
parivaaron ko pehle diye gaye numbers waise hi rehte hain jaise diye gaye the.

## RTE quota aur sarkar ka rate set karna

<!-- ability: settings.school:edit -->

Sarkar kaunse instalments deti hai, ye har RTE student ke liye **Collect fees** ki rows par
mark hota hai (Collect fees guide mein *Mark what the government pays (RTE)* dekhein). Yahan
aap RTE ke liye rakhi seats aur sarkar ek bachche ke liye saal mein kitna deti hai, set karte
hain.

1. **System → School details**, card **RTE** par jaayein.
2. **RTE quota (%)** mein percentage likhein — entry class ki seats ka wo hissa jo RTE
   admission ke liye rakha jaata hai: RTE Act ke hisaab se 25, jab tak aapka rajya koi aur ank
   na de (ek dashamlav chalega, jaise 12.5). Phir admission form ka RTE tick box padhta hai,
   jaise *Admission under RTE 20% quota*.
3. **Government rate per child (₹ / year)** ke neeche likha session dekhein — rate header
   mein khule session ke liye hai (jaise *For 2026-27*). Doosre saal ka set karne ke liye
   pehle header mein session badlein.
4. **Government rate per child** rupaye saal mein likhein. Agar tick kiye poore instalments
   claim hote hain to khaali chhodein.
5. **Save details** dabayein.
6. Pehle se mark kiye students: `fees:rte-sync` chalwayein taaki unke claim naye rate par
   dobara nikle (ya Collect fees par unki RTE fees dobara save karein).

Jab sarkar ka rate bachche ke tick kiye instalments se kam ho, to claim rate par ruk jaata
hai (instalment ke kram mein kharch hota hai) aur baaki school chhodta hai, jo
*RTE: government rate below fee* concession ki tarah dikhta hai — parent se kabhi nahin
maanga jaata. Accounts ki entries peechhe chalti hain.

## School ke boards chunna

<!-- ability: settings.school:edit -->

Jo school ek se zyada board padhata hai (jaise CBSE aur ICSE) wo yahan har ek ko tick karta
hai. Phir admission form par student ka **Board** sirf inhi mein se chunne deta hai.

1. **System → School details**, card **Identity** par jaayein.
2. **Boards this school offers** ke neeche har wo board tick karein jo school padhata hai.
   **Main board** hamesha tick hota hai aur **Main** likha hota hai — iska tick nahin hat
   sakta, kyonki ye report cards, TCs aur board ke niyam tay karta hai.
3. **Save details** dabayein.

Doosra **Main board** chunne par wo apne aap tick ho jaata hai; purana tab tak tick rehta hai
jab tak aap tick na hatayein.

Jab tak students kisi board par hain, uska tick nahin hat sakta. Page batata hai kitne, jaise
*12 students are on ICSE — move them first.* Un students ka **Board** **Students → Edit**
par badlein, phir tick hatayein.

## Logo badalna

<!-- ability: settings.school:edit -->

1. **System → School details**, card **Logo** par jaayein.
2. Image file chunein (JPG, PNG, WebP jaisi, 4 MB se kam). Square ya chaudi image sabse
   achhi lagti hai.
3. Abhi wale ke paas **After save** likha preview dikhta hai. Galat file ho to
   **Discard** dabayein.
4. **Save details** dabayein. Naya logo turant lagta hai — sidebar mein, sign-in screen par
   aur iske baad bane kaagazon par.

Logo hatane ke liye **Remove logo** dabayein aur **Remove logo** se confirm karein.
Uski jagah school ka pehla akshar dikhta hai. <!-- step-ability: settings.school:delete -->

## Print header (letterhead) jodna

<!-- ability: settings.school:edit -->

Print header ek chaudi image hai jismein aapka logo, naam, pata aur contact aapki pasand se
lage hote hain. Ye school ki har download ya print ke upar aata hai — report cards, marks
sheets, admit cards, fee receipt (ek A4 par dono copies), LWTC receipt, instalment
statement, TC, character certificate, admission form, fee aur library reports, visitor
register, stock reports, Accounts reports, vouchers, BRS, donation receipts, purchase order,
stock slips, payslips aur browser se print hone wale pages. Fee receipt par header chhota
rakha jaata hai taaki dono copies ek A4 par aa jaayein. Accounts mein jis company ka **own
letterhead** hai, uske kaagaz par uska apna naam aur pata chhapta hai. Iske bina
header upar ki details se banta hai — **Printed now** dikhata hai aaj kya use ho raha hai.
**See a sample** ek udaharan kholta hai.

1. **System → School details**, card **Print header (letterhead)** par jaayein.
2. Image chunein (PNG ya JPG, 6 MB se kam; sabse achha lagbhag 2000 × 300 pixels, safed
   par).
3. **After save** preview dekhein, ya **Discard** dabayein.
4. **Save details** dabayein.

Details se bane header par wapas jaane ke liye **Remove print header** dabayein aur confirm
karein. <!-- step-ability: settings.school:delete -->

## Licence dekhna

1. **System → Licence** par jaayein.
2. Upar ke chaar ank dikhate hain **Status** (Active, ya kaaran ke saath Not active; ant
   paas ho to *Ending soon*), **Valid until** bache dinon ke saath, **Students** — licence
   ki seema ke saamne active students — aur kitne **Modules** on hain.
3. **Modules** ERP ke har hisse ko **On** ya **Off** dikhata hai. Off module sabke liye menu,
   uske pages aur mobile app se gayab ho jaata hai.
4. **Details** dikhata hai licence kiske naam hai, kab issue hua, Schoolopedia se aakhri baar
   kab pakka hua, support contact aur Schoolopedia ka koi message.
5. Licence server se turant dobara poochhne ke liye **Check now** dabayein.

School khud licence nahin badal sakta — sirf Schoolopedia ki nayi file se badla ja sakta hai.

## Licence renew karna ya naye web address par jaana

1. **System → Licence**, card **Licence file** par jaayein.
2. **Installation key** ke paas **Copy** dabayein aur key Schoolopedia ko bhejein. Naye web
   address ki nayi key hoti hai aur nayi file chahiye.
3. Jab nayi licence file (**.lic** par khatm hone wali) aaye, to **Choose file** dabayein aur
   use chunein.
4. **Upload licence file** dabayein. Ek message confirm karta hai: *Licence activated for
   … until …*.

## Kya galat ho sakta hai

- **"The RTE quota is between 1 and 100%."** — 1 se 100 tak number likhein, zyada se zyada
  ek dashamlav ke saath.
- **"Type the government’s rate per child in rupees, or leave it blank for no
  limit."** — sirf ank likhein (comma chalega), ya box khaali karein.
- **"That rate is more than any school fee. Check the figure."** — rate ek bachche ka
  saal ka rupaye mein hai; dekhein kahin ek zero zyada to nahin.
- **"A UDISE code is 11 digits."** / PIN code ki galti — poora number likhein, sirf ank.
- **"Use letters and digits only — the hyphen is added for you."** — **Number prefix**
  se hyphen ya space hatayein.
- **"A school cannot have been established in the future."** — **Established** saal
  dekhein.
- **"The logo must be under 4 MB."** / **"The print header must be under 6
  MB."** — chhoti image use karein.
- **Fields grey hain aur Save button nahin hai** — aapka role School details sirf dekh sakta
  hai. Admin se poochhein.
- **"12 students are on ICSE — move them first."** — wo students abhi bhi us board par hain.
  Har student ka **Board** edit karein, phir dobara tick hatayein.
- **Jo board ya rajya chahiye wo list mein nahin hai** — wo **System →
  Master lists** par judta hai (master-lists.md dekhein).
- **"This licence file was made for a different installation or web address."**
  — Licence page par dikhi key Schoolopedia ko nayi file ke liye bhejein.
- **"This licence file ended on …"** — file purani hai. Schoolopedia se renew hui file
  maangein.
- **"This licence file was not issued by Schoolopedia or has been changed…"** —
  file bilkul waisi hi upload karein jaisi mili thi; use khol kar save na karein.
- **"Choose the licence file: its name ends in .lic."** — aapne koi aur file chuni.
- **"The licence server could not be reached. The last answer still stands."**
  — baad mein **Check now** try karein; tab tak kuch nahin badalta.
- **Ek menu entry sabke liye gayab ho gayi** — ho sakta hai licence mein uska module **Off**
  ho. **System → Licence → Modules** dekhein aur Schoolopedia se sampark karein.
