---
module: M08
title: Collect fees — taking a payment at the counter, the receipt, and waiving off
roles: [super_admin, admin, principal, accountant]
abilities: [fees.collect]
requires: [fee-setup]
screens:
  - /fees/collect
  - /fees/receipts/{receipt}
  - /fees/students/{student}
keywords:
  - collect fees
  - fee collection
  - take payment
  - fee payment
  - receipt
  - print receipt
  - fee receipt
  - part payment
  - advance
  - credit
  - cheque
  - upi
  - cash
  - waive off
  - waive fine
  - late fee waive
  - lower late fee
  - pay now
  - cancel receipt
  - wrong receipt
  - fees kaise jama kare
  - fees jama karna
  - fees lena
  - fees kaise le
  - receipt kaise nikale
  - receipt print
  - fine maaf karna
  - late fee maaf
  - receipt cancel kaise kare
  - rte
  - rte student
  - rte covers
  - paid by govt
  - government pays
  - rte bachche ki fees
  - rte fees kaise mark kare
  - sarkar kaunsi fees degi
  - pay monthly
  - monthly installment
  - monthly instalment
  - quarter to monthly
  - quarterly to monthly
  - quarter ko monthly
  - quarter ko mahine mein todna
  - sibling monthly
  - brothers and sisters monthly
  - undo monthly
  - back to quarterly
  - monthly kaise kare
  - wapas quarterly
  - concession at counter
  - give concession
  - collect karte waqt concession
  - fees mein chhoot
  - discount at counter
  - fees discount
  - chhoot kaise de
audience: accounts
---

# Fees jama karein

**Student fees → Collect fees** kholein. Ye counter hai: student dhoondhein, dekhein kitna baki hai,
payment lein aur receipt print karein. Fees aur late fees fee setup se
nikalti hain. Jo aap bharte hain woh fee line par hi jaata hai: abhi di gayi rakam,
concession, ya kam ki gayi late fee.

Pehle fees set up karke student ko di jaani chahiye (**Student fees → Fee
setup**). Jis student ko kuch nahi diya gaya, uske liye *No fees are assigned to this
student this session.* dikhta hai.

## Student dhoondhein

1. **Student fees → Collect fees** kholein.
2. **Student** mein type karein — naam, admission number, ya mobile number (student
   ka ya parent ka). List shuru hone ke liye do akshar kaafi hain.
3. Ya ek **Class**, phir ek **Section** chunein, taaki bina type kiye woh class dikhe
   — jab ek class ki fees baari-baari le rahe hon tab kaam ka hai. **Section** tabhi khulta hai
   jab class chuni ho.
4. **Clear** search aur dono filters khaali karta hai.
5. Student ki row par click karein to side panel **Assigned fees & dues** par khulta hai (sirf padhne ki
   report: kitna laga, kitna diya, kitna baki), ya row par **Collect** dabayein
   taaki payment lene ke liye taiyaar khule.

List side panel ke peeche rehti hai; panel band karein to aap wahin wapas hote hain
jahan the.

Kisi bhi side panel mein student ke naam (ya photo) par click karein to unka record
nayi tab mein khulta hai — jis panel mein aap hain woh khula rehta hai.

## Payment lein aur receipt print karein

<!-- ability: fees.collect:add -->

Sab kuch fee line par hi bhara jaata hai, **Fees assigned** list mein.
Jis fee line ka paisa diya gaya, uski apni receipt banti hai.

1. Student dhoondhein aur unki row par **Collect** dabayein (ya side panel mein **Collect** tab).
2. Upar ke cards jod ki tarah padhe jaate hain: **Assigned**, **Concession**, **Waived
   off**, **Paid** aur **Outstanding** (aur usmein se kitna overdue hai).
3. List ke neeche **Payment date** mein **Date** check karein. Ye aaj ki hoti hai,
   jab tak aap na badlein. List ki late fees aur kitne din late, isi date tak
   nikale jaate hain, isliye pehle ke kisi din liye gaye payment ke liye sabse pehle
   ise badlein.
4. **Fees assigned** mein jis line ka payment ho raha hai use tick karein. Line par boxes
   tabhi aate hain jab woh tick ho, aur jis line ka balance 0 hai us par kabhi nahi.
   Heading ka tick box (**Tick all**) sirf woh lines tick karta hai jo abhi di ja
   sakti hain; **Untick all** sab hata deta hai.
5. Tick ki gayi line par **Pay now** (**Balance** column mein) mein rakam bharein.
   Ye 0 se shuru hota hai aur apne aap nahi bharta. Rakam bharte hi uske neeche
   *left after this* dikhata hai ki us line par kitna baki rahega.
6. **Pay now** box se bahar niklein, ya usmein Enter dabayein. Ek box khulta hai jismein
   **Fee**, **Amount to pay** aur **Concession** dikhte hain, taaki save se pehle aap
   check kar saken.
7. Usi box mein bharein ki paisa kaise aaya:
   - **Mode** (Cash, Cheque, Demand draft, Bank transfer, UPI, Card, Online).
   - **Date**, aur zaroorat ho to **Remark**.
   - Cash ke alawa kisi bhi mode mein: **Paid into** (school ka bank account) aur
     **Reference no.** (cheque, DD, UPI ya transaction number).
   - Cheque ya DD ho to **Cheque / DD bank** bhi.
8. **Next** dabayein. Ab box mein aapne jo bhi bhara woh ek baar aur, sirf padhne ke
   liye dikhta hai: fee, rakam, concession ka kaaran, mode, date, bank account,
   reference number, cheque bank aur remark. Kuch galat hai? **Back** dabayein, theek
   karein, aur phir **Next** dabayein.
9. Sab sahi hai to **Collect & issue receipt** dabayein. Us fee line ki ek receipt
   banti hai. Line ke boxes wapas 0 ho jaate hain, line par **Saved ·** ke saath
   receipt number dikhta hai, aur ek **Receipt issued** box receipt number aur rakam
   dikhata hai. **Cancel** box band karta hai aur kuch save nahi hota.
10. **Print receipt** dabayein. Receipt nayi tab mein PDF ki tarah khulti hai, print
   ya save karne ke liye.

Marks entry ki tarah, ↓ aur ↑ agli ya pichhli line ke usi box par le jaate hain.
Tab ek line ke boxes mein aage badhta hai.

Student ki har receipt (aakhri aath) side panel mein **Receipts** ke neeche dikhti hai,
har ek ke saath **Print**. Cancel hui receipts par *Cancelled* likha hota hai.

### Kuch payment (part payment)

Balance se kam rakam kuch payment hai. Ye fee mein jaati hai, late fee mein kabhi
nahi. Har kuch payment apni line ke neeche ek row mein dikhta hai: *↳ Part payment ·
date*, receipt number aur rakam. Print hui receipt par **Still due (part paid)** uski
due date ke saath, aur **Next instalment** uski due date aur rakam ke saath dikhta hai.

## Fees kram se li jaati hain

<!-- ability: fees.collect:add -->

Zyadatar school fees **kram se** lete hain. Jab **Collect fees in order** on ho
(ye on rehta hai jab tak school ne **Fee setup → Settings** mein band na kiya ho), to
list kehti hai *Fees are taken in order: previous year first, then instalment by
instalment.*

- **Pichhle saal ki baki fees** sabse pehle, sabse purana saal pehle.
- Phir is saal ki instalments, ek-ek karke: Instalment 1, phir 2, phir 3. Mahine-mahine
  diya jaane wala quarter mahine-mahine chalta hai.
- Jab tak pehle ki instalment par kuch baki hai, baad ki instalment tick nahi hoti. Tick
  wapas le liya jaata hai aur ek box **Settle the earlier instalment first** kehta hai,
  aur batata hai ki kaun si instalment par kitna baki hai. Pehle use dein.
- Ek hi instalment ki lines — jaise Tuition 1 aur Transport 1 — kisi bhi kram mein
  tick ho sakti hain.
- Jin lines par kuch baki nahi, woh kuch nahi rokti: di ja chuki, concession ya RTE se
  poori, maaf ki gayi, ya write off.
- **Library fines** aur **fees mein jodi gayi store sales** kabhi nahi rukti.
  Woh kabhi bhi di ja sakti hain.
- **Tick all** sirf woh lines tick karta hai jo abhi di ja sakti hain.

Jab school ye setting band kar de, to koi bhi line tick karke pehle di ja sakti hai.

## Late fee

<!-- ability: fees.collect:add -->

Due date ke baad di gayi fee par late fee lagti hai, jo **Fine** column mein dikhti hai.

- Kuch payment fee mein jaata hai, late fee mein kabhi nahi.
- Late fee tabhi poori hoti hai jab use fee ke saath poora diya jaaye, ya maaf kiya
  jaaye (agla section dekhein).
- Agar rakam fee to poori karti hai par late fee nahi, to beech mein ek box
  **Late fee not paid or waived** use rok deta hai aur kuch save nahi hota. Ya to pehle
  fine maaf karein, ya late fee ke saath poori rakam lein. Isse chhota kuch payment (fee
  se kam) jaisa hai waisa le liya jaata hai.
- **Fine** column mein rakam ke neeche *waived ₹…* ya *fine paid ₹…* dikhata hai ki
  uska kya hua.

## Late fee maaf karein ya kam karein

<!-- ability: fees.waive -->

Is screen par sirf late fee maaf hoti hai. Fees khud yahan kabhi maaf nahi hoti — fee
ka kuch hissa kam karna ho to concession dein (agla section).

1. **Collect** se student kholein aur line tick karein.
2. Line ka **Fine** box baki late fee dikhata hai. Ise kam karein, ya poori maaf karne
   ke liye 0 kar dein.
3. Box se bahar niklein, ya Enter dabayein. Beech mein ek box poochhta hai **Lower the
   late fee?** (ya **Waive the whole late fee?**) aur batata hai ki late fee kitni
   ho jaayegi aur kitni maaf hogi.
4. **Why is the late fee lowered?** likhein. Ye zaroori hai: kaaran likhne tak
   **Waive** button band rehta hai.
5. **Waive ₹…** dabayein. Late fee ka jo bacha, woh baki rehta hai. **Cancel** se
   kuch nahi badalta.

Yahan late fee sirf kam ho sakti hai, kabhi badhai nahi ja sakti.

## Counter par concession dein

<!-- ability: fees.concession -->

Concession fee ka kuch hissa hamesha ke liye kam karta hai - maafi ke ulat, ye ek
discount hai, aur receipt par iska naam aata hai. Di hui rakam kabhi nahi chhuti jaati, koi
fee zero se neeche nahi jaati, aur concession late fee kabhi kam nahi karta (uske liye
**Fine** box hai). Jo lines sarkar deti hai (RTE), monthly banaya gaya quarter (uske
mahine ise lete hain) aur ek baar ke charges isse bahar rehte hain.

1. **Collect** se student kholein aur line tick karein.
2. **Concession** column mein **Give** mein rupaye bharein. Type karte hi **Balance**
   badalta hai.
3. Abhi jo diya ja raha hai woh **Pay now** mein bharein, ya abhi kuch nahi diya ja
   raha to 0 rehne dein.
4. **Give** mein Enter dabayein (ya rakam ke saath **Pay now** se bahar niklein). Box
   fee, **Amount to pay** aur **Concession** dikhata hai.
5. **Why is this concession given?** likhein. Ye zaroori hai: likhne tak haan wala
   button band rehta hai. Ye concession ke saath student ke fee record par rakha jaata hai.
6. Paisa bhi diya ja raha ho to payment ki details bharein (*Payment lein* ki tarah)
   aur **Collect & issue receipt** dabayein (abhi kuch nahi diya ja raha ho to button
   **Save** kehta hai). Concession aur payment ek saath save hote hain — agar inmein se
   koi mana ho jaaye, to kuch save nahi hota aur paisa nahi liya jaata. Message aata hai
   *Receipt … — ₹… collected, ₹… concession*.

Agar concession mein sab aa jaata hai, to dene ko kuch nahi bachta. Koi receipt nahi
banti; message aata hai *₹… concession. Nothing was left to pay.*
<!-- step-ability: fees.collect:add -->

Concession line ke baki se zyada nahi ho sakta; screen kehti hai *The
concession comes to ₹…, but only ₹… is owed on these fees. Give no more than
that.*

Agar counter par concession se is session mein ek student ka total ₹5,000 se upar jaata hai,
to ise woh vyakti de sakta hai jo concessions approve kar sakta hai; baaki logon ko kaha jaata hai ki
principal se poochhein ya kam dein, aur payment bhi nahi liya jaata. Band session mein
concession nahi diya ja sakta.

### School ki list se ek dein

Iski jagah school ka koi concession (Concessions page) dene ke liye, **Payment date**
ke neeche **+ Concessions this session** dabayein. Ye dikhata hai ki student ke paas
pehle se kya hai, ya *None yet.* Us line ke aakhir mein **Give one from the list**
dabayein.

1. **Concession** chunein, jo apne niyam ke saath dikhta hai, jaise *Sibling discount —
   ₹10,000.00 a year · Tuition*. Neeche ka box kehta hai *Saves ₹… on the unpaid
   instalments*. Chahein to **Note** bharein.
2. **Give concession** dabayein, padhein ki ye kya karega, aur confirm karne ke liye dobara **Give
   concession** dabayein (wapas jaane ke liye **Cancel**).
3. Dues aur totals apne aap update hote hain.

Ye aage ki instalments se tab tak kat-ta rahega jab tak Concessions par ise revoke na kiya jaaye.
Jis concession ko approval chahiye, woh *Waiting for approval* dikhata hai aur approve hone tak
kuch nahi kat-ta.

## Sarkar jo deti hai use mark karein (RTE)

<!-- ability: fees.rte:edit -->

RTE ke tehat admit hue student ki class ke saath **RTE** badge hota hai, aur
figures ke upar ek patti: *Government pays ₹… of ₹… this session · ₹… due so
far · claim Draft*. Sarkar kaun si instalments deti hai, ye **Fees assigned ki rows par**
set hota hai, ek baar mein ek instalment — sabhi, ya sirf kuch
mahine. RTE wali instalment ke liye parent se kabhi nahi maanga jaata.

1. **Collect fees** par student kholein (row, ya **Collect**).
2. **Fees assigned** mein woh instalment dhoondhein jo sarkar deti hai. Uske status
   ke neeche **Govt pays (RTE)** dabayein. Ye turant badal jaata hai: row par **Paid by
   govt (RTE)**, balance 0 aur koi fine nahi dikhta, aur Accounts ise sarkar ke
   baki ki tarah likhta hai (RTE Receivable – Govt).
3. Kai ek saath badalne ke liye baayein unke box tick karein, phir panel ke neeche **Mark
   selected as RTE (govt pays)** dabayein. Dialog batata hai kitni
   instalments aur kitni rakam badlegi, aur kitni chhodi jaayengi;
   **Mark as RTE** dabayein.
4. Jis instalment par parent ne paisa diya hai (poora ya kuch), woh **Paid by
   parent** dikhati hai aur uska RTE button nahi hota; ek saath mark karne mein tick ho to woh chhod di jaati hai aur
   message yahi batata hai. Agar sarkar ko dena hai to pehle student ke poore record par
   refund karein.
5. Kisi instalment ko parent ko wapas dene ke liye uske neeche **Undo** dabayein aur
   **Give back to the parent** confirm karein. Parent par woh phir baki ho jaati hai aur
   Accounts ki entry ulat jaati hai.
6. Har line ka balance pehle se RTE wala hissa chhod deta hai. Payment
   roz ki tarah lein — receipt sirf wahi dikhati hai jo parent ne diya.

Baad mein student par lagi instalments apne aap RTE par **nahi** hoti: patti
kehti hai *2 new instalments not marked* — agar sarkar deti hai to unhe mark karein.
Agar student ke record se RTE hata diya jaaye, to har instalment wapas parent par
chali jaati hai; agar dobara RTE mark ho, to instalments dobara mark karein.
RTE claims Edit permission ke bina aapko dikhta hai kya RTE par hai, par buttons nahi.
Har bachche ke liye sarkar ka rate, jo har bachche ke claim ki seema hai,
**System → School details** par, card **RTE** mein set hota hai.

## Quarterly ki jagah monthly dein

<!-- ability: fees.split -->

Us parent ke liye jo ek saath quarter nahi de sakta. Quarter ko har mahine ke ek
bill mein toda jaata hai, sirf is student ke liye. Total wahi rehta hai, aur
pehle diya gaya kuch nahi chhua jaata.

Udaharan: 10 July ko due ₹7,500 ka quarter ban jaata hai July ₹2,500 (10 July),
August ₹2,500 (10 August) aur September ₹2,500 (10 September).

1. **Collect fees** par student kholein. Side panel mein figures ke neeche
   **Pay monthly** dabayein. (Student ke poore fee record par **Pay monthly**
   **Outstanding** ke upar hota hai.)
2. **Pay monthly instead of quarterly** panel khulta hai. **Monthly from
   instalment** mein woh instalment chunein jahan se shuru karna hai. Ye aur iske baad ki har
   instalment monthly ban jaati hai.
3. **Note** likhein — ye parent monthly kyun deta hai. Ye zaroori hai, aur aapke naam ke
   saath hamesha ke liye rakha jaata hai.
4. Agar bachche ke bhai ya behen school mein hain, to unki bhi monthly karne ke liye **Also for
   brothers and sisters: …** tick karein. Ye shuru mein untick hota hai.
5. Table check karein: har **Fee** ke saath **Now** kitna baki hai aur uski due date,
   aur woh kin **Monthly** bills mein badlega, unki dates aur rakam ke saath.
6. **Save monthly bills** dabayein. Message aata hai *Monthly bills made for …
   students.*

Monthly bills har mahine usi tareekh ko padte hain jo quarter ki due date thi.
Jab rakam barabar nahi bantti, to aakhri mahina baaki le leta hai
(₹1,000 ban jaata hai ₹333, ₹333 aur ₹334). Late fee, dues lists aur receipts
nayi monthly dates ke hisaab se chalti hain.

Kya kabhi monthly nahi banta:

- jo instalment poori di ja chuki hai — kuch di gayi ho to sirf uska baki toda jaata hai
- ek baar lagne wali fee (admission fee)
- jo fee pehle se monthly hai
- RTE student ki fees — unhe sarkar deti hai
- jis instalment par late fee abhi baki hai — pehle late fee lein ya maaf
  karein

Phir side panel dikhata hai *Paid monthly from instalment … · … monthly bills ·
₹…*. Poora fee record unhe **Paid monthly** ke neeche dikhata hai, note ke saath,
kisne kiya aur kab.

**Undo monthly** bills ko wapas ek quarter bana deta hai:

1. *Paid monthly …* line ke saath **Undo monthly** dabayein.
2. **Undo monthly?** box batata hai kitne monthly bills cancel honge.
   **Reason** likhein aur **Back to quarterly** dabayein.
3. Message aata hai *Back to the quarterly bills.*

Undo tabhi tak chalta hai jab tak koi monthly bill diya nahi gaya. Uske baad record kehta hai *A
monthly bill is paid, so it stays monthly.*

## Galat receipt cancel karein

<!-- ability: fees.receipt.cancel -->

Receipt kabhi delete nahi hoti. Cancel karne par uska number series mein rehta hai aur
usne jo bhi payment kiye the woh ulat jaate hain, to student par woh paisa phir baki ho jaata hai.

1. **Collect fees** mein student kholein aur side panel ke neeche **Full record**
   dabayein. <!-- step-ability: fees.dues -->
2. **Receipts** ke neeche galat receipt par **Cancel** dabayein.
3. **Reason** likhein (ye aapke naam ke saath hamesha ke liye rakha jaata hai) aur
   **Confirm** dabayein.
4. Zaroorat ho to sahi rakam ke saath dobara fees lein.

## Kya galat ho sakta hai

- **Collect button nahi, sirf Details** — aapka role dues dekh sakta hai par paisa nahi
  le sakta. Admin se kahein ki **Settings →
  Permissions** mein Collect fees par Add de.
- **Late fee wali line par Fine box nahi** — late fee maaf karne ki apni permission
  chahiye (*Waive a late fee*), jo **Settings → Permissions** par di jaati hai.
- **Give box nahi** — concession dene ki apni permission chahiye, jo **Settings →
  Permissions** par di jaati hai.
- **Line par koi box nahi** — pehle line tick karein. Jis line ka balance 0 hai us par
  box nahi hote.
- **"Tick this fee first."** — bina tick ki line ke box mein kuch bhara gaya. Use tick
  karein.
- **"Settle the earlier instalment first"** — fees kram se li jaati hain aur pehle ki
  instalment par abhi baki hai. Pehle use dein (*Fees kram se li jaati hain* dekhein).
- **"Late fee not paid or waived"** — rakam fee poori karti hai par uski late fee nahi.
  Pehle **Fine** box kam karke use maaf karein, ya late fee ke saath poori rakam lein, ya
  chhota kuch payment lein.
- **"The late fee can only be lowered here, not raised."** — **Fine** box baki late fee
  se upar nahi ja sakta.
- **"No fees are assigned to this student this session."** — pehle student ko
  **Student fees → Fee setup → Assign fees to students** par class ki fees dein.
- **"Nobody matches …"** — spelling check karein, admission number ya parent ka
  mobile try karein, ya **Class** filter hatayein.
- **"No students in this class this session."** — page ke upar chune session mein
  is class ke roll par koi nahi hai.
- **"That is ₹… more than the chosen months owe."** — **Pay now** ki rakam line ke
  baki se zyada hai. Use kam karein.
- **"Say why the late fee is lowered."** / **"Say why this concession is
  given."** — maaf ki gayi late fee aur concession ke liye hamesha kaaran chahiye.
- **"Pick an academic session before collecting fees."** — page ke upar
  session chunein.
- **Late fee kal se alag dikh rahi hai** — fine payment ki date par dobara
  nikala jaata hai. Late fees har raat bhi post hoti hain.
- **RTE student se instalment maangi ja rahi hai** — woh RTE par nahi hai. Fees assigned mein
  uske neeche **Govt pays (RTE)** dabayein. Button
  nahi? Iske liye RTE claims Edit permission chahiye.
- **RTE patti ya buttons nahi** — student ke record par RTE mark nahi hai.
- **"Paid by parent"** / *skipped: paid by the parent - refund first* — parent ne
  us instalment par paisa diya hai. Pehle refund karein; payments kabhi apne aap
  sarkar par nahi jaate.
- **"The RTE fee of … could not be put on the government claim in Accounts"**
  — Accounts mein woh mahina lock hai ya financial year band hai. Kuch
  nahi badla. Principal se mahina unlock karwayein, phir dobara try karein.
- **Pay monthly button nahi** — aapke role ko *Pay monthly instead of
  quarterly* permission chahiye (**Settings → Permissions**), ya student ke paas
  monthly banane ko kuch nahi bacha.
- **"Nothing can be made monthly from that instalment…"** — chuni gayi instalment se
  aage ki har instalment di ja chuki hai, pehle se monthly hai, ya ek baar ki hai. Todne ko
  kuch nahi bacha.
- **"Say why this parent pays monthly."** — pehle **Note** likhein.
- **"…: a late fee of ₹… is owed on it. Collect or waive it first."** — us
  quarter par late fee hai. Use lein, ya Collect par uska **Fine** box 0 karein, phir
  dobara try karein.
- **"… is on RTE: the government pays, so nothing is made monthly."** — RTE
  student ki fees nahi todi jaati.
- **"Money or a waiver is already recorded on … Cancel that receipt or reverse
  it first, or keep paying monthly."** — ek monthly bill diya ja chuka hai, isliye ye
  wapas quarterly nahi ho sakta.
- **"Say why the quarters are being put back."** — Undo box mein **Reason**
  likhein.
- **Search ke neeche note kehta hai ki figures proposed rules par chalte hain** — kuch fee
  niyam (jaise kuch payment kaise baanta jaaye) abhi school ki manzoori ka intezaar
  kar rahe hain. Tab tak screen unhi par chalti hai.
