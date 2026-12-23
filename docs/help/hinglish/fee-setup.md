---
module: M08
title: Fee setup — the class fee chart, fee heads, instalments, classes, late fee and giving fees to students
roles: [super_admin, admin, principal, accountant]
abilities: [fees.setup]
requires: []
screens:
  - /fees/setup
  - /fees/setup?tab=fine
  - /fees/setup?tab=overview
  - /fees/setup/import
  - /fees/setup/give
keywords:
  - fee setup
  - fees setup
  - set up fees
  - fee head
  - fee heads
  - fee group
  - fee groups
  - fee structure
  - price list
  - instalment
  - instalment plan
  - due date
  - monthly fee
  - quarterly fee
  - late fee
  - fine
  - fine rule
  - bus fee
  - transport fee
  - assign fees
  - assign fee group
  - who pays what
  - no fees assigned
  - unassign fee
  - fees setup kaise kare
  - fees setup kaise hoga
  - fee head kaise banaye
  - fee group kaise banaye
  - fees assign kaise kare
  - late fee kaise lagaye
  - fine setup
  - late fee kab se lagegi
  - bus fees kaise lagaye
  - kis bachche ki kitni fees hai
  - mid-year admission
  - mid year admission fees
  - admitted in between
  - bill from session start
  - bill whole session
  - joining instalment
  - apply to existing mid-year admissions
  - beech saal mein admission ki fees
  - mid session admission fees kaise lagaye
  - beech session admission fees
  - ek bachche ko fees do
  - kis bachche ko fees lagi
  - give fees to one student
  - joined mid-session
  - class wise fees
  - class-wise fee
  - link fee group to class
  - give class fees to all students
  - class ki fees sab par
  - class ki fees sab bachchon par
  - new admission fees automatic
  - naye admission par fees apne aap
  - who pays
  - new admissions only
  - admission fee only for new students
  - admission fee sirf naye bachche
  - rename fee head
  - fee head ka naam badle
  - excel import fees
  - fees excel se
  - fees from excel
  - fill from excel
  - fee template download
  - excel se fees kaise bhare
  - monthly installment
  - quarter ko monthly
  - pay monthly
  - sibling monthly
  - assign to students
  - pick students
  - transport fees kuch bachchon ko
  - bus fees chune hue bachche
  - hostel fees kuch bachchon ko
  - fee for some students only
  - class fee chart
  - fees chart
  - fee chart
  - class wise fees table
  - fees ka chart
  - fees chart kaise bhare
  - quarterly fees table
  - start like most schools
  - add class to fee chart
  - class on two fee charts
  - move student to another fee chart
  - student ka fee chart badalna
  - ek class do chart
  - fee chart mein class jodna
  - class kaise jode fees chart
  - add fee head
  - add instalment
  - installment add karna
  - kisht jodna
  - due date change
  - fee settings
  - groups given by ticks
  - remove class from chart
audience: accounts, principal
---

# Fee setup

**Student fees → Fee setup.** Yahan school tay karta hai ki kis cheez ki fees leni hai,
kab due hogi aur har class kitna dega — aur phir wo fees
students ko di jaati hain. Jab tak fees di nahi jaati, kisi se kuch charge nahi hota.

Page **Class fee chart** par khulta hai, bilkul school ke kaagaz wale fee
chart ki tarah: har class ki ek row, har fee head ke har instalment ka ek column,
phir ek **Existing student** aur ek **New student** **a year** mein kitna deta hai.
Baaki sab kuch isi screen par shortcut hai:

- **+ Fee head** — ek fee head jodein (tuition, computer, exam…).
- **+ Instalment** — instalment aur uski due date jodein, badlein ya hatayein.
- **Add class** — chart par classes daalein, ek saath kai.
- **Settings** (upar daayein) — mid-year admissions, aur RTE settings kahan hain.
- **Print** aur **Excel** (upar daayein) — chart print karein, **Download template**
  ya **Fill from Excel**.
- **Assign fees to students** — chart par classes tick karein, phir **Save fees** ke paas
  ka ye button ek page kholta hai jo un classes ke students ko bill karta hai,
  aur har class ke students ki list deta hai taaki ek ek karke fees di ja sake.

Doosra tab:

- **Who pays what** — is session ka har student, uske fee groups aur heads,
  usse kitna bill hua, kitna paid hai aur kitna due hai.

**Assign to students** tab abhi chhupa hua hai (14/10/2026 se). Fees
class ke hisaab se **Assign fees to students** se di jaati hain, aur jo fee sirf kuch students
dete hain (bus, hostel) wo **Pick students** se — neeche dekhein. Us tab ka purana link
chart kholta hai, ya us class ke liye **Assign fees to students** kholta hai.

Kaam is kram mein karein, saal mein ek baar collection shuru hone se pehle:
fee heads → classes → amounts type karein aur **Save fees** → classes tick karein
→ **Assign fees to students**. Bus aur hostel fees ek ek student chun kar di jaati hain.

**Show me how** (upar daayein) chart ka ek chhota walk-through shuru karta hai.

Jo parent ek quarter ek saath nahi de sakta wo use mahine mahine de sakta hai. Ye
ek student ke liye **Collect fees** par hota hai — Collect fees guide mein *Pay monthly instead of
quarterly* dekhein.

## Zyada tar schools ki tarah shuru karein

<!-- ability: fees.setup:add -->

Jis school mein koi fee head aur koi instalment plan nahi hai use **Start like most
schools** dikhta hai.

1. **Start like most schools** dabayein, phir **Set them up**. ERP banata hai:
   - plan **Quarterly**, *April-June*, *July-Sept*, *Oct-Dec* aur
     *Jan-Mar* ke saath, April, July, October aur January ki 10 tareekh ko due;
   - plan **One time**, session shuru hone par due;
   - fee head **Tuition Fee**, har student ke liye, quarterly diya jaata hai;
   - fee head **Admission Fee**, sirf naye admissions ke liye, ek baar diya jaata hai.
2. Kisi student se charge nahi hota. Ab chart poochhta hai **Which classes go on the
   chart?** — apni classes jodein (agla section).

Iske badle apne heads khud banane ke liye **Or add a fee head yourself** dabayein.

## Chart mein apni classes jodein

<!-- ability: fees.setup:add -->

Chart sirf wahi classes dikhata hai jo aap usme jodte hain.

1. **Add class** ke neeche **Choose classes** kholein (khaali chart par ye
   page ke beech mein, **Add your classes** ke neeche hota hai).
2. Har class par tick karein — *P.Group*, *Nursery*, *Class I* aadi. **Tick every
   class** sab par tick kar deta hai. Box batata hai kitni tick hain.
3. **Add** dabayein. Har class ko apni row milti hai, school ke class kram mein.

Har row ke peeche class ka apna fee group hota hai, uske naam par (jaise
*Class I Fee*). Ye khaali banta hai; iski amounts wahi hain jo aap chart par type karte hain.

Class hatane ke liye uske naam ke paas **×** dabayein aur **Take it
off** se confirm karein. Uski row aur uske liye type ki gayi amounts chali jaati hain. Agar us class ke kisi student ko
is session mein uske group se pehle hi fees di ja chuki hai, to mana ho jaata hai aur
message batata hai kitne — pehle un students se fees **Assign to
students** par hatayein, ya class rehne dein. <!-- step-ability: fees.setup:delete -->

### Ek class do fee charts par

Kabhi ek class ke kuch students ek tarah ki fees dete hain aur baaki doosri tarah
ki (jaise *Class I* mein day scholar aur boarder). Class ko doosre fee chart par
bhi rakhein:

1. Chart ke upar uske button se doosra chart kholein.
2. **Add class** ke neeche **Choose classes** kholein. Jo class pehle se doosre
   chart par hai wo *Class I (also on Junior classes)* jaisi dikhti hai.
3. Us par tick karein aur **Add** dabayein. Use is chart par apni row aur apna
   khaali fee group milta hai (jaise *Class I Fee - Boarders*). Uski fees type
   karein aur **Save fees** dabayein.

Uski row par class ke pehle chart ke saath *Also on …* likha hota hai. Class ka
har student pehle chart par hi rehta hai jab tak aap use **Give fees to
students** par move nahi karte (neeche *Students ko doosre fee chart par bhejein*
dekhein). Class mein naya admission pehla chart paata hai; baad mein badal sakte hain.

Us row ka **×** class ko sirf is chart se hatata hai; is chart wale uske students
pehle chart par wapas chale jaate hain. Class ko uske pehle chart se hatane ke liye
pehle use doosre chart se hatayein. **Change** (chart ka panel) mein tick har class
ka pehla chart hai; jo class yahan doosre chart ke roop mein hai wo bina tick ke dikhti hai.

## Chart par fees type karein

<!-- ability: fees.setup:edit -->

1. Har fee head ka naam uske instalments ke upar hota hai (jaise **Tuition
   Fee** *April-June*, *July-Sept*, *Oct-Dec*, *Jan-Mar* ke upar). Jo head sirf
   naye students dete hain uske naam ke neeche *New students only* likha hota hai.
2. Box mein fee type karein. Pehle instalment mein ek baar type karein aur us head ke
   baaki instalments apne aap bhar jaate hain. Agar ek row ke instalments alag hain, to
   **Same for all** pehle wale ko baaki sab mein copy kar deta hai.
3. **Tab** daayein jaata hai, **Enter** neeche agli class par jaata hai. Jahan class wo fee nahi deti
   wahan box khaali chhodein ya 0 type karein.
4. **Existing student** aur **New student** type karte hi jud jaate hain. Naya student
   wo heads bhi deta hai jo sirf naye admissions ke liye hain, jaise admission fee.
5. Neeche ki bar batati hai kitni classes badli hain (*1 class changed*).
   **Undo changes** wapas wahi laata hai jo save tha.
6. **Save fees** dabayein. Agar kuch galat hai, to boxes laal ho jaate hain, class par
   *Fix the red boxes* likha aata hai, aur neeche ki list batati hai kya galat hai aur kya
   karna hai — *nothing was saved*. Theek karein aur **Save fees** dobara dabayein.
7. Agar sab sahi hai, to **Save these fees?** dikhata hai kitni classes badlengi,
   kitne fee groups bane ya badle, aur har class ka saal existing aur naye student
   ke liye. **Save fees** dabayein.

Chart save karne se kisi se charge nahi hota. Phir classes tick karein aur
**Give fees to … classes** dabayein (neeche).

Bina save kiye badlav ke saath tab ya page chhodne par pehle *Leave without
saving?* poochha jaata hai. Type karte samay **+ Fee head** ya **+ Instalment** kholne par
aapka type kiya hua bacha rehta hai.

**Print** sirf chart print karta hai, A4 kaagaz par aada, upar school ke naam
aur *Fees for session …* ke saath.

## Fee head jodein

<!-- ability: fees.setup:add -->

Fee head bill ki ek cheez hai — tuition, admission fee, computer fee,
bus fee.

1. **+ Fee head** dabayein. **Add a fee head** panel khulta hai.
2. **Name** type karein — yahi naam receipts aur Excel sheet par aata hai.
3. **Kind** chunein (Tuition, Admission, Examination, Transport, Hostel,
   Activity, Other). Admission fee chunne par **Who pays** apne aap *New admissions
   only* ho jaata hai.
4. **Who pays** chunein: *Every student*, *New admissions only*, *Continuing
   students only* ya *Assign to students* (bus, hostel — *Kuch hi students
   jo fee dete hain* dekhein).
5. **When it falls due** chunein — school ke instalment plans mein se ek. Agar
   school ke paas sahi plan abhi nahi hai, to **Or a new plan:** mein se ek dabayein:
   **Once**, **Four quarters**, **Every month** ya **Two terms**. Plan
   save karne par banta hai, har period ki 10 tareekh ki due dates ke saath; unhe
   baad mein **+ Instalment** se badlein.
6. Ek se zyada date wale plan par, saal mein ek baar di jaane wali fee ke liye **Charged once a year, on the first
   date - not spread across the instalments** par tick karein.
7. **Add fee head** dabayein. Iske columns chart par aa jaate hain; har class ki
   amount type karein.

Do heads ka ek hi naam nahi ho sakta. Capital letters aur extra spaces nahi
gine jaate, isliye *tuition  fee* aur *Tuition Fee* ek hi hain. Pehle hataya gaya head
uska naam dobara jodne par wapas aa jaata hai.

### Fee head badlein ya hatayein

<!-- ability: fees.setup:edit -->

Chart par (ya uske neeche ki patti par) fee head ke naam par click karein. Wahi
panel uske jawabon ke saath khulta hai. Koi bhi badlein aur **Save** dabayein. Badlav
ab se di jaane wali fees par lagta hai; jin students ka bill ban chuka hai unka bill wahi rehta hai.

Jab students ka kisi head ke liye bill ban jaata hai, to uska plan lock ho jaata hai. Panel kehta hai
*Already billed, so the plan stays. The name can change.* Doosri dates par
charge karne ke liye naya fee head jodein.

**Remove** (laal, neeche daayein) pehle poochhta hai, phir head ko
chart se aur har fee group se hata deta hai. Jis head ka kabhi bill nahi bana wo delete hota hai; jis head ka
bill bana tha wo receipts aur bills ke liye rakha jaata hai, jo jaise hain waise rehte hain.
<!-- step-ability: fees.setup:delete -->

## Instalment jodein, badlein ya hatayein

<!-- ability: fees.setup:edit -->

1. **+ Instalment** dabayein, ya chart par fee head ke naam ke paas chhota **+**
   dabayein. **Instalments and due dates** panel khulta hai.
2. **Fee head** chunein. Is session mein uske plan ke instalments dikhte hain:
   **Name**, **Due on** aur **Grace days** (due date ke baad kitne din tak
   late fee shuru nahi hoti).
3. Koi bhi naam, date ya grace days badlein.
4. **Add instalment** aakhri wale ke ek period baad ek instalment jodta hai. <!-- step-ability: fees.setup:add -->
5. Row par **×** wo instalment hata deta hai — aam taur par June, jab
   school kuch charge nahi karta. <!-- step-ability: fees.setup:delete -->
6. **Save dates** dabayein. Chart naye columns dikhata hai.

Plan us par lage har fee head ka hota hai. Agar koi aur head usi
plan par due hota hai, to panel kehta hai *This also changes … - they fall due on the same plan.*

Class ki saal ki fee instalments mein barabar baanti jaati hai, isliye ek hatane se
baaki har ek badi ho jaati hai; saal ki fee wahi rehti hai.

Jab kisi plan par students ka bill ban jaata hai, to date ab bhi badli ja sakti hai, lekin
instalment joda ya hataya nahi ja sakta. Jab kisi plan par fees **collected** ho jaati hai,
to wo poori tarah lock ho jaata hai (*Kya galat ho sakta hai* dekhein).

## Late fee

<!-- ability: fees.setup:edit -->

Late fee us instalment par judti hai jo uski due date plus aapke rakhe din tak
nahi chukaya gaya. Ek hi rule har class aur har plan par lagta hai.

1. Class fee chart par **Settings** dabayein aur **Late fee setting** tak neeche
   jaayein (`/fees/setup?tab=fine` bhi Settings kholta hai). 24/11/2026 tak late
   fee ka apna tab tha.
2. **Late fee** chunein: *No late fee*, *Fixed, once*, *Per day*, *% per month*
   (unpaid fee ka percent), ya *Grows each month* (1st month late mein amount,
   2nd mein double, aise hi - jitne months aap type karein).
3. **Starts after (days)** bharein — due date ke baad ke din; 0 ka matlab
   agle din se.
4. **Amount** (fixed), **For each day late** (per day), ya **% of
   unpaid fee, each month** (percent) bharein.
5. Chahein to **Cap (% of instalment)** set karein — koi limit nahi chahiye to khaali chhodein.
6. Boxes ke neeche example line padhein (*For example, an instalment of
   ₹6,000 paid … days after its due date: … late fee*) taaki pata chale rule
   wahi karta hai jo aap chahte hain.
7. Neeche **When the late fee starts** check karein: is session ki har due date
   aur wo pehla din jab instalment abhi bhi baaki ho to late fee judti hai. Ye
   save karne se pehle hi aapke type kiye dinon ke hisaab se chalta hai. Due dates khud
   class fee chart par badli jaati hain (**+ Instalment**).
8. **Save late fee** dabayein.

Late fee abhi tak bina chukayi fee par nikalti hai, kabhi late fee par nahi.
Badlav ab se nikalne wali late fees par lagta hai; jo late fee pehle se
receipt par hai wo waisi hi rehti hai. Rule school ka hai, session ka nahi, isliye
band session chuna hone par bhi badla ja sakta hai.

## Settings: mid-year admission ka bill kahan se shuru hota hai

<!-- ability: fees.setup:edit -->

Mid-year admission wo bachcha hai jiska admission session shuru hone ke baad hua. Ek setting
har student par lagti hai.

1. **Settings** dabayein aur **Mid-year admissions** tak scroll karein.
2. **Bill a mid-year admission** ke neeche chunein:
   - *From the instalment they join in* — default. 3 October ko admission lene wala
     bachcha October ke instalment se deta hai; pehle beet chuke instalments
     charge nahi hote, aur saal mein ek baar wali fee (admission fee) us instalment mein
     chali jaati hai jisme wo judta hai.
   - *From the start of the session* — April se har instalment charge hota hai.
     Beet chuke instalments admission date par due hote hain, isliye bachche ke judne se pehle
     ki koi late fee nahi gini jaati. Saal mein ek baar wali fee ab bhi
     ek hi baar charge hoti hai.
3. **Save setting** dabayein. *Not saved yet* gaayab ho jaata hai.

Naye bills setting save hote hi uske hisaab se bante hain. Pehle se bane bills
tab tak nahi badalte jab tak aap use apply nahi karte (agla section).

### Setting ko pehle se bane bills par lagayein

1. Pehle setting save karein (upar). Apply hamesha saved setting use karta hai.
2. Setting ke neeche **Apply to existing mid-year admissions** dabayein.
3. Panel har us student ki ek row dikhata hai jiska bill badlega: **To add**
   (amount aur lines), **To take off** (amount aur lines; agar sarkar wali line
   usme hai to *on RTE*), **Due dates moved**, aur **Paid, kept as
   is**. Totals upar aur table ke neeche hain. Abhi kuch nahi
   badla hai.
4. Figures check karein. **Back to settings** bina kuch badle wapas
   le jaata hai.
5. **Apply to … students** dabayein, confirmation padhein (usme judne aur hatne wali
   amounts likhi hain) aur confirm karein.
6. Message totals batata hai. Har student ka badlav activity log mein bhi
   record hota hai.

Apply kya karta hai:

- Jo instalments ab dene hain unka bill banta hai, ya agar pehle hataye gaye the to wapas
  aate hain.
- Jo bina chukaye instalments ab nahi dene, wo cancel hote hain. Unki entries ulti ki jaati hain,
  kabhi delete nahi hoti. Jo instalment sarkar ne diya (RTE) wo RTE
  claim se bhi hatta hai, aur Accounts mein uska voucher ulta kiya jaata hai.
- Bina chukaye instalments ko sahi due date milti hai.
- Jis instalment par koi bhi paisa aa chuka hai wo **never changed** hota hai. Wo
  *Paid, kept as is* ke neeche dikhta hai — agar use jaana chahiye to pehle refund karein.

Apply dobara dabane se kuch nahi badalta.

## RTE settings

RTE quota aur sarkar ka per child rate **System →
School details**, card **RTE** par set hota hai (School details guide dekhein). Fee setup ke **Settings** mein
uska link hai. Sarkar kaun se instalments deti hai ye har RTE student ke liye
**Collect fees** par mark hota hai.

## Class fees Excel se bharein

<!-- ability: fees.setup:edit -->

Har class ki fees ek sheet mein type karein aur upload karein. Jab tak aap **Save fees** nahi dabate,
kuch save nahi hota.

Shuru karne se pehle ERP mein har class, har fee head (uski
due dates ke saath) aur har instalment naam pehle se hona chahiye. Import aapke liye koi class,
head ya instalment nahi banata.

1. **Excel** (upar daayein) → **Download template** dabayein. Sheet mein har class ki
   ek row aur har fee head aur instalment ka ek column hota hai, jaise
   *Tuition Fee - April-June*. Ek baar charge hone wale head ka ek column hota hai
   (*Admission Fee*). Aaj ki amounts bhari hoti hain.
2. Har class ki amounts type karein. Jahan class koi fee nahi deti wahan **0** type karein. Class
   ke naam ya column ke naam na badlein.
3. **Excel** → **Fill from Excel** dabayein. **Fees from Excel** par
   **Excel file (.xlsx or .csv, up to 10 MB)** ke neeche file chunein aur **Check
   the sheet** dabayein.
4. Agar kuch galat hai, to *… things to fix* dikhta hai, **Row**,
   **Column**, **What is wrong** aur **What to do** ke saath. *Nothing was imported.*
   Sheet theek karein aur **Upload the corrected sheet** dabayein.
5. Agar sab milta hai, to **Check before saving** dikhta hai: kitni
   **Classes**, **New fee groups**, **Fee groups changed** aur **Students
   already billed**, aur har class ki amounts aur saal.
6. **Save fees** dabayein, box padhein aur **Save fees** dobara dabayein.
7. **Fees saved** batata hai kitne groups bane ya update hue. **Back to
   Fee setup** dabayein.

Sheet ko ye niyam maanne honge:

- **Naam ERP se milne chahiye.** Sirf capital letters aur extra spaces
  maaf hain. Kahin bhi ek galat naam aur kuch import nahi hota.
- **Koi extra column nahi.** Jo column ERP nahi jaanta (jaise purane saal ki
  fee) import rok deta hai. Use delete karein.
- **Ek head ke saare instalments barabar.** ERP head ki saal ki fee uske instalments mein
  barabar baanta hai. Message batata hai har ek kitna hona chahiye.
- **0 ka matlab "ye class ise nahi deti".** Agar class ke group se students ka iske liye
  bill pehle hi ban chuka hai, to import ruk jaata hai; amount wapas type karein.
- **Jo classes ek group share karti hain unki amounts same honi chahiye.**
- **Jo class abhi chart par nahi hai** aur sheet mein uski amounts hain, wo chart
  mein jud jaati hai, apne group ke saath (jaise *Class I Fee*).
- **Jin students ka bill ban chuka hai unka bill wahi rehta hai.** Nayi amounts un
  students par lagti hain jinhe ab se fees di jaati hain.

## Students ko fees dein

<!-- ability: fees.setup:add -->

Ye class ke students ko unki fees deta hai, aur wapas hatata bhi hai. Ek baar mein ek class,
ek list aur ek **Save** - school ke purane ERP ki tarah.

1. Pehle chart save karein. Jab tak badlav save nahi hote button grey rehta hai aur
   *Save the fees first* kehta hai. Fees saved amounts par di jaati hain.
2. Class ke aage ke box par tick karein aur **Save fees** ke paas **Assign fees to
   students** dabayein. Page us class par khulta hai. Kai classes tick hon to pehli par
   khulta hai; baaki upar **Class** mein chunein.
3. **Section**, **Category**, **House** aur **Search** (naam ya admission number) list
   chhoti karte hain.

List ke upar **Fees of …** batata hai class kya deti hai - har fee head ki saalana
amount, class ke har fee chart ki ek line - aur session ke beech aaye student ki fees
kaise lagti hai (school ki setting, **Settings** mein badalti hai).

### List

- Class ke saare students list mein hote hain. **Jis par tick hai uske paas abhi fees hai.**
- **Fees** har student ke liye batata hai: *Billed … · Paid …* ke saath **Has fees**;
  sirf kuch fees lagi hon to **Partly**; *Will be billed …* ke saath **Not given yet**;
  ya kaaran ke saath **Nothing to give**.
- Session shuru hone ke baad aaya student **Joined mid-session** dikhata hai.

Kiske paas fees ho, ye badalne ke liye:

1. Fees dene ke liye student par **tick** karein; hatane ke liye tick **hatayein**.
   Heading ka box sab par tick karta hai; dobara dabane par jinki fees hat sakti hai
   un sab se tick hat jaata hai.
2. Row batati hai kya hoga - *Gets the fees when you save*, *Fees come off when you
   save* - aur neeche ki bar ginti hai: *… students get the fees (₹…) · … students lose them*.
3. **Save** dabayein, phir box mein **Save**.

- Fees hatane par student ke in fees ke **bina bhare** bills cancel hote hain; kuch delete nahi hota.
- **Jis student ne in fees mein se kuch bhi jama kiya hai wo yahan nahi badalta**: box grey
  hota hai aur row par *Paid some, so it cannot change here* aata hai. Unki fees **Collect
  fees** par badlein.
- Fees dene ke liye Fee setup par **Add** permission chahiye; hatane ke liye **Delete**.

### Do fee charts wali class

<!-- ability: fees.setup:add -->

Ek class do ya zyada fee charts par ho sakti hai, jaise *All classes* aur *Akashwani*. Tab
uske kuch students ek chart se aur baaki doosre se fees dete hain. Page **ek baar mein ek
chart** par kaam karta hai - jis chart se aapne khola, uska naam title ke upar hota hai
(*Fee chart: AKASHWANI*):

- **Fees of …** sirf us chart ki fees dikhata hai.
- Tick wale student ke paas **us chart ki** fees hai. Dene ke liye tick karein, hatane ke
  liye tick hatayein.
- Class ka jo student doosre chart par hai wo **On All classes** dikhata hai:
  - wahan koi fees nahi hai to tick ho sakta hai - **Save** use is chart par laata hai aur
    iski fees deta hai;
  - us chart ki fees lagi hai to box nahi hota. Pehle us chart ke page par tick hatayein,
    phir yahan tick karein.
- Naya admission class ke pehle chart par aata hai.

Matlab Class I ke kuch students ko All classes aur kuch ko Akashwani fees dene ke liye:
Fee setup par **All classes** kholein, Class I tick karein, **Assign fees to students**,
All classes wale students tick karke **Save**. Phir **Akashwani** kholein, Class I tick
karein, **Assign fees to students**, Akashwani wale students tick karke **Save**.

Har student ka chart **Collect fees** par bhi class ke paas dikhta hai.

## Jo fee sirf kuch students dete hain (bus, hostel)

<!-- ability: fees.setup:add -->

### Students chunein (Who pays: Assign to students)

Sabse jaldi wala tareeka. Aisa head **never on the chart** hota hai aur kabhi class ke
hisaab se nahi diya jaata — na **Assign fees to students** se, na naye admission ko,
na Excel sheet se. Sirf aapke chune students ise dete hain.

1. **+ Fee head** dabayein, **Who pays** ko *Assign to students* par rakhein, uski
   **Amount** type karein (har chuna student kitna deta hai) aur **Add fee head** dabayein.
   **Pick students** turant khulta hai. (Kisi maujooda head ko *Assign to
   students* par badalne se bhi ye khulta hai.)
2. **1 · Pick the class and section** — **Class** chunein, aur chahein to
   **Section**. Aap **Search** mein naam bhi type kar sakte hain.
3. **2 · Tick the students who pay it** — jinke paas ye pehle se hai unpar
   tick hota hai. **All** dikh rahe sabhi par tick karta hai. Neeche ki bar batati hai kya
   hoga, jaise *3 to add · 1 to remove*.
4. **Save** dabayein. Ek box ginti aur students ke naam batata hai; **Save and
   bill** dabayein.
5. Panel band karein. Chart ke neeche **For picked students** head ko
   uski amount aur **Pick students (12)** ke saath dikhata hai — jitne students ke paas
   ye hai. Kabhi bhi wapas aane ke liye ise dabayein. Amount wahan badli ja sakti hai; wo
   *✓ Saved* dikhata hai.

Naye students par tick karne ke liye **Add** permission chahiye; tick hatane ke liye **Delete**.
Jo box badla nahi ja sakta wo kaaran batata hai (paisa diya ja chuka, fee group ke saath aaya, purani
price list).

Chart par wala head tab tak *Assign to students* nahi ban sakta jab tak classes use rakhti hain:
pehle chart par har class mein uske liye 0 type karein aur save karein.

### Ticks se diye fee groups (abhi chhupe hue)

**Assign to students** tab — jo tick kiye students ko fee group deta tha aur
**Groups given by ticks** rakhta tha — abhi chhupa hua hai (14/10/2026 se). Sirf kuch students
wali fee ke liye **Pick students** (upar) use karein, aur class ki fees ke liye **Give fees to
students**. Pehle is tarah diye gaye groups students ke bills par rehte hain
aur **Who pays what** par dikhte hain.

Ek student ek hi head do baar nahi rakh sakta: agar do groups mein ek head common hai, to
us student ke liye doosra mana ho jaata hai (*Already has … from …*).

## Check karein kaun kya deta hai

1. **Who pays what** tab kholein.
2. Upar ke figures **Students**, **With fees**, **No fees yet**,
   **Billed this year**, **Paid** aur **Due now** dikhate hain.
3. **Class**, **Section**, **Fee group**, **Show** ya
   **Search** se list chhoti karein. **Clear** unhe reset karta hai.
4. Har row student ke **Fee groups**, **Heads**, **Billed**,
   **Paid** aur **Due** dikhati hai. Row par **Collect fees** student ko
   counter par kholta hai. <!-- step-ability: fees.collect --> **Assign fees** student ki class ke liye **Give
   fees to students** kholta hai, jahan bina class fees wale student par
   tick karke use fees di ja sakti hain.
5. Filter ki hui list download karne ke liye **Export to Excel** dabayein.

Galti se di gayi fee hatane ke liye group (ya head) par **×** dabayein aur
**Unassign** confirm karein. Ye tabhi chalta hai jab is session mein student se
kuch collect nahi hua ho. <!-- step-ability: fees.setup:delete -->

## Kaun kya kar sakta hai

- Fee setup wala koi bhi chart dekh sakta hai, panels khol sakta hai aur print kar sakta hai.
- **+ Fee head**, **Add class**, **Add instalment**, **Start like most
  schools**, class tick boxes aur **Assign fees to students** ke liye
  **Add** permission chahiye.
- **Save fees**, fee head badalna, due date badalna, **Save late fee** aur
  **Settings** ke liye **Edit** chahiye.
- Fee head par **Remove**, class ya instalment par **×**, aur
  **Delete group** ke liye **Delete** chahiye.
- Band session mein sab kuch sirf padhne ke liye hai, late fee ko chhod kar, jo
  session ki nahi school ki hai.

## Kya galat ho sakta hai

- **"You can look at the chart, but changing fees needs the Edit permission on
  Fee setup."** — aapka role ye page sirf dekh sakta hai. Admin se **Settings → Permissions**
  mein Fee setup par Add ya Edit dene ko kahein.
- **Chart par koi fee head nahi dikhta** — wo chart ke neeche
  **Not on the chart yet** mein hai: uske plan ki is session mein koi due date nahi hai.
  **Give it dates** dabayein. Sirf chune students wala head kabhi chart par nahi hota; wo
  **For picked students** ke neeche hota hai.
- **"… cannot come off the chart: … given fees through "…" this session."** —
  pehle **Who pays what** par (**Unassign**) un students se wo fees hatayein,
  ya class rehne dein.
- **"Fees have been collected on this plan, so it is locked"** — in dates par receipts
  ban chuki hain. Receipts ki list dikhti hai; pehle har student ke fee record par
  kaaran ke saath unhe cancel karein.
- **"Students have already been billed on these instalments…"** — aap date badal sakte hain,
  lekin instalment jod ya hata nahi sakte. Agar saal ko sach mein alag tarah baantna hai to
  naye plan par naya fee head jodein.
- **"… falls due before the instalment above it"** — dates ko kram mein rakhein.
- **"This session is closed…"** — band session ki fees sirf dekhi ja sakti
  hain. Page ke upar current session par jaayein.
- **"Students have already been billed for …, so its instalment plan cannot
  change."** — bill hue head ka plan wahi rehta hai. Uska naam badal sakta hai.
- **"“…” is already on the list, with the short code …"** — do heads ka
  ek hi naam nahi ho sakta. Naye head ko alag naam dein.
- **"… is in the fee group "…", which is given by class…"** — chart par har class mein us
  head ke liye 0 type karein aur save karein, phir *Assign to students* chunein.
- **Koi group assign nahi hota / grey hai** — kaaran us par likha hai
  (*No heads in this group yet*, *… has no amount in this group*, *… has no due
  dates*). Use chart par ya **Groups given by ticks** ke neeche theek karein.
- **Save ke baad ek student mana kiya gaya dikhta hai** — kaaran naam ke paas likha hai:
  *Already has … from …*, *Not on the roll this session*, ya *Money has already
  been taken on …*.
- **Badli hui amount se student ka bill nahi badla** — amounts aur dates
  ab se di jaane wali fees par lagti hain. Pehle di gayi fees ka bill wahi rehta
  hai.
- **"Save the mid-year setting first. Apply uses the saved setting."** — pehle
  **Save setting** dabayein, phir **Apply to existing mid-year admissions**.
- **Setting save karne ke baad mid-year admission ka purana bill nahi
  badla** — **Apply to existing mid-year admissions** dabayein.
- **"Nothing to give: every student already has their class fees."** — kuch
  nahi badla.
- **"Not given, the group is not ready: …"** — class ki row mein amount nahi hai, ya
  kisi head ki due dates nahi hain. Chart par amounts type karein aur **Save fees**, phir
  button dobara dabayein.
- **"There is no class called "…" in the ERP."** / **"There is no fee head
  called "…" in the ERP."** / **"… has no instalment called "…"."** (Excel) —
  sheet ka koi naam match nahi karta. Spelling theek karein, ya pehle ERP mein jodein,
  phir template dobara download karein.
- **"… for …: every instalment must be the same amount (the ERP splits the
  year evenly)."** — us head ke har instalment mein same amount type karein.
- **"… and … share the fee group "…", so their … must be the same."** —
  amounts same karein.
- **"… for … is 0, but … students were already billed for it through "…"."** —
  amount wapas type karein. Charge band karne ke liye pehle un students se
  **Who pays what** par (**Unassign**) hatayein.
- **Ek RTE student par abhi bhi ek instalment baaki hai** — **Collect fees** par uski
  row par **Govt pays (RTE)** dabayein.
