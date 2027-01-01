---
module: M18
title: Library — setting it up, books, members, giving and taking back books, late books, fines and counting the books
roles: [super_admin, admin, principal, librarian, teacher, class_teacher]
abilities: [library.counter, library.books, library.members, library.overdue, library.reports, library.setup, library.class-late, library.own]
screens:
  - /library/counter
  - /library/books
  - /library/books/import
  - /library/members
  - /library/overdue
  - /library/overdue/my-class
  - /library/mine
  - /library/reports
  - /library/setup
keywords:
  - library
  - librarian
  - book
  - books
  - give book
  - issue book
  - lend book
  - return book
  - take back book
  - give more days
  - renew book
  - book number
  - accession number
  - barcode sticker
  - book sticker
  - import books
  - books from excel
  - library member
  - library card
  - stop from taking books
  - block member
  - late books
  - overdue books
  - remind the parent
  - library reminder
  - library fine
  - late fine
  - remove fine
  - waive library fine
  - lost book
  - damaged book
  - count the books
  - stock check
  - library report
  - who took which book
  - issue register
  - book dena
  - book wapas lena
  - kitab issue kaise kare
  - kitab wapas kaise le
  - library kaise banaye
  - book kaise jode
  - late book list
  - library fine maaf
audience: library
---

# Library (pustakalay)

Side menu mein library ka apna group hai:

- **Library → Give / take back books** — student ya staff ko kitab dena, aur wapas lena. Ye
  page aap din bhar use karte hain.
- **Library → Books** — har kitab, uski copies, book numbers aur stickers.
- **Library → Members** — kaun kitab le sakta hai, aur kisi ko kitab lene se rokna.
- **Library → Late books** — jo kitabein samay par wapas nahi aayin, aur parents ko yaad dilana.
- **Library → Reports** — kitabon ki list, kisne kaun si kitab li, khoyi aur kharab kitabein,
  fine, aur kitabein ginna.
- **Library → Library setup** — library khud (admin aur principal ke liye).

School mein ek ya do library ho sakti hain (jaise *Primary Library* aur *Senior Library*).
Librarian sirf wahi library dekhta hai jismein use joda gaya hai. Agar aap do mein kaam karte
hain, to har library page ke upar **Library: …** button se aap unke beech badal sakte hain. Ek
library ho to button nahi dikhta.

Alag library card nahi hota. Student ka **admission number** hi uska library number hai, aur
staff ka **employee code** unka. School **ID card** par barcode library card ka kaam karta hai —
use Give / take back books page par scan karein.

Kaam is kram mein karein: **library jodein → kitabein jodein → students ko member banayein**
(aksar ye apne aap hota hai) → **kitabein dein**.

## Library set up karein

<!-- ability: library.setup -->

1. **Library → Library setup** kholein aur **Add library** dabayein.
2. **Library name** likhein — school jo bhi naam use karta hai, jaise *Main Library*.
3. **Short code** likhein — ek ya do akshar. *P* se book numbers P-0001, P-0002 aise bante hain.
   Do library ke do alag code chahiye.
4. Jin **Classes** ke liye ye library hai unpar tick lagayein. Ek class sirf ek library mein ho
   sakti hai. Jo class doosri library mein hai wo *In …* dikhati hai. **Tick all classes not in
   a library** har khaali class par tick laga deta hai.
5. **Librarians** par tick lagayein. Wo sirf yahi library dekhte hain. Agar ek vyakti dono
   library sambhalta hai, to dono mein tick lagayein.
6. **Rules for taking books** bharein: kitab kitne din rakh sakte hain, student aur staff kitni
   kitabein le sakte hain, kitne din baad late kitab laal ho (**Mark a book very late after
   (days)**), aur kitab ko kitni baar aur din mil sakte hain (kabhi nahi ke liye 0 likhein).
7. **Who can take books** chunein:
   - **Every student of these classes can take books** — tick ho to kisi ko sign up nahi karna,
     naye admission bhi. Tick na ho to aap Members page par students aur staff jodte hain.
   - **Staff can take books too** — upar wala tick ho to saara staff, nahi to sirf wo staff jise
     aap Members page par jodte hain.
   - **Don't give a new book while one is late** — tick na ho to page sirf warning dikhata hai.
8. **Charge a fine when a book is late** par tabhi tick lagayein jab school fine leta hai (neeche
   *Late fines* dekhein).
9. **Save library** dabayein.

Jo class kisi library mein nahi hai wo setup page par **Not in any library** ke neeche dikhti
hai. **In use** ka tick hatane se library ka use band ho jaata hai, par uski kitabein aur records
rehte hain. Jis library mein abhi kitabein hain wo hat nahi sakti — uski jagah **In use** ka tick
hatayein.

## Kitab jodein

<!-- ability: library.books:add -->

1. **Library → Books** kholein aur **Add book** dabayein.
2. Sirf **Title** zaroori hai. Ho to author, publisher, category, language, ISBN, **Shelf**
   (*Shelf 2* ya *R-3*) aur **Price** (kitab khone par kaam aata hai) bhi jod sakte hain.
3. **How many copies** likhein. Har copy ko sticker ke liye apna book number milta hai. Purane
   register ke number rakhne ke liye unhe **Your own book numbers** mein comma laga kar likhein.
   Khaali chhodein to copies ko agle khaali number se number mil jaata hai.
4. Neeche **Add book** dabayein. Kitab apni copies ki list ke saath khulti hai.

Baad mein aur copies jodne ke liye kitab kholein aur **Add copies** dabayein. Book number kabhi do
baar use nahi hota — copy hatne ke baad bhi nahi.

## Excel se kitabein jodein

<!-- ability: library.books:add -->

1. **Library → Books** kholein aur **Add books from Excel** dabayein.
2. **Download the sample file** dabayein. Uske columns hain Title, Author, Publisher, Edition,
   Year, Category, Language, ISBN, Copies, Shelf, Price aur Book number. Sirf Title zaroori hai.
   Copies khaali ho to matlab 1. Book number khaali ho to number khud mil jaate hain.
3. Apni kitabein likhein (ya purani list usmein paste karein) aur file save karein.
4. **Which library the books go into** chunein (sirf agar aap do mein kaam karte hain), file
   chunein aur **Check the file** dabayein.
5. Pehle har line check hoti hai — abhi kuch save nahi hota. Aapko dikhta hai kitni lines theek
   hain, kitni kitabein nayi hain, kul kitni copies hain, aur **Lines with mistakes**. Har galti
   saaf shabdon mein, line number ke saath batayi jaati hai.
6. Jo category ya language aapki list mein nahi, wo **Add “…” to the list** dikhati hai (aur
   spelling ki galti lage to *Did you mean …?*).
7. **Save** dabayein, aur haan kahein. Kitabein background mein save hoti hain, ek baar mein sau
   lines — aap page chhod sakte hain. Pehle jodi files ki list batati hai kitna ho gaya.
8. **Download rows not imported (Excel)** galti wali lines Excel file mein deta hai — aapki sheet
   ke wahi columns, aur aakhir mein ek column **Why not imported**. Lines usi file mein theek karein
   aur wahi file yahin phir upload karein — aakhri column padha nahi jaata.

Agar kitab library mein pehle se hai — same ISBN, ya same title aur author — to nayi copies usi
mein jud jaati hain. Ek kitab do baar nahi banti.

## Book-number stickers print karein

<!-- ability: library.books -->

1. **Library → Books** kholein aur **Print stickers** dabayein.
2. Chunein kaun si copies: **Copies added today**, **A range of book numbers** (jaise P-0010 se
   P-0050), ya list mein tick ki hui kitabein.
3. **Start at sticker number** — nayi sheet ke liye 1. Agar sheet ke 5 sticker pehle se use ho
   chuke hain, to 6 se shuru karein.
4. Sheet kholne ke liye button dabayein, aur 24 labels (3 aade, 8 khade, 70 × 37 mm) wali A4
   sheet par actual size mein print karein. Saada kaagaz bhi chalta hai: dotted lines par kaatein.

Har sticker par book number barcode ke roop mein, title aur library ka naam hota hai. Barcode
scanner aapke liye number likh deta hai. Scanner na ho to number khud likhein.

## Copy ko lost, damaged ya library se hataya mark karein

<!-- ability: library.books:edit -->

1. **Library → Books** kholein aur kitab kholein (**Edit**).
2. Copies ke neeche copy par **Mark** dabayein aur **Mark as lost**, **Mark as damaged**,
   **Remove from library (keep record)** (purani, ab use nahi hoti) ya **Put back on the shelf**
   (mil gayi ya theek ho gayi) chunein.

Agar copy kisi ko di hui hai, to pehle **Give / take back books** par use wapas lein. **Remove**
copy ko hamesha ke liye mita deta hai. Record mein rakhni hai par use nahi karni, to uski jagah
**Remove from library (keep record)** chunein.

## Students aur staff ko member banayein

<!-- ability: library.members:add -->

Agar Library setup mein **Every student of these classes can take books** par tick hai (aam
choice), to kuch nahi karna. Library ki classes ka har student kitab le sakta hai, naye admission
bhi. **Staff can take books too** par bhi tick ho to har kaam karne wala staff kitab le sakta hai.

Jab tick nahi hai, to **Library → Members** par sirf members dikhte hain. Aur jodne ke liye:

1. **Library → Members** kholein, **Students** ya **Staff** chunein aur **Add member** dabayein. Jo
   abhi member nahi hain wo dikhte hain: students class, roll number aur pita ke naam ke saath,
   staff apne code aur post ke saath.
2. Naam ya number se dhoondein. Students ke liye **Class** aur **Section** bhi chun sakte hain.
3. Ek vyakti par **Add** dabayein. Ya kai log chunein (**Select all** poori filter ki hui list
   chun leta hai) aur neeche wala button dabayein, jo batata hai kitne.

Aap Give / take back books page par bhi ek vyakti ko member bana sakte hain. Unhe dhoondne par
page poochhta hai *… is not a member yet. Make them a member now?* **Yes, make a member** dabayein.

Jab student doosri library wali class mein jaata hai, to wo apne aap us library ka member ban
jaata hai. Purani library ki jo kitab uske paas hai wo wapas aane tak purani library ki list
mein rehti hai.

## Kisi ko kitab lene se rokein

<!-- ability: library.members:edit -->

1. **Library → Members** kholein aur student ya staff ko dhoondein.
2. **Stop from taking books** dabayein, kaaran likhein (ye Give / take back books page par dikhta
   hai, jaise *Tore two books*) aur **Yes, stop** dabayein.
3. Unhe phir kitab lene dene ke liye allow karne wala button dabayein.

Jo **Stopped from taking books** hai use koi kitab nahi di ja sakti. Uske paas jo kitabein hain
wo phir bhi wapas li ja sakti hain.

## Kitab dein

<!-- ability: library.counter:add -->

Student aur staff alag-alag hain, page ke upar apne tab par: **Students** aur **Staff**. Kitab dene
wale hisse ke neeche dono ki apni list hai — abhi kaun si kitabein di hui hain.

1. **Library → Give / take back books** kholein aur **Students** ya **Staff** chunein.
2. **Step 1.** ID card scan karein, ya naam ka hissa likhein. Student ke liye admission number aur
   staff ke liye employee code bhi chalta hai. Do akshar likhte hi milte naam box ke neeche aate
   hain; ek chunein. Ya student ko **Class** aur **Section** se, aur staff
   ko **Department**, **Designation** ya **Role** se chunein. **Clear** se chunaav hat jaata hai. Unki photo aur abhi unke paas ki kitabein dikhti hain.
3. **Step 2 — add the books.** Kitab ka sticker scan karein, ya book number ya kitab ke naam ka
   hissa likhein, aur **Add** dabayein. Kai kitabein dene ke liye ek ke baad ek jodein.
4. **Return by** dekhein — ye library ke niyam se bharta hai. Aap ise badal sakte hain.
5. Dene ka button dabayein. Ye kitabein gin deta hai (*Give 1 book*, *Give 3 books*).

Page aapko saaf shabdon mein rokta hai jab copy pehle se kisi ko di hui ho, doosri library ki ho,
ya vyakti ko kitab lene se roka gaya ho. Agar vyakti ke paas pehle se jitni kitabein allowed hain
utni hain, to ye poochhta hai **Why give more books than allowed?** — kaaran likhein aur kitab dein.
Late kitab par warning dikhti hai. Page tabhi mana karta hai jab library late kitab rehte nayi kitab
na dene ke liye set ho.

## Kitab wapas lein

<!-- ability: library.counter:edit -->

1. **Library → Give / take back books** kholein aur **Students** ya **Staff** chunein. **Books given
   to students** (ya **Books given to staff**) list mein har di hui kitab dikhti hai, sabse nayi upar.
2. Kitab dhoondein. **Find a book to take back** mein book number, kitab ka naam, ya vyakti ka naam ya
   number likhein; list chhoti hoti jaati hai. Book number scan karte hi kitab khul jaati hai.
3. Us row par **Take back** dabayein. Pop-up mein dikhta hai kitab kiske paas hai, kab se, aur kitne
   din late hai.
4. **Returned on** mein aaj ki date hoti hai. Kitab pehle kisi din aayi thi to wo din chunein; late
   din aur fine usi din tak gine jaate hain.
5. Chahein to **Note** likhein, jaise *Page 12 is torn*. Ye zaroori nahi hai, aur **Library →
   Reports** mein kitab ke saath dikhta hai. Kitab late ho to uski wajah yahin likhein.
6. Pop-up mein **Take back** dabayein (ya Enter), phir agli kitab scan karein. **Cancel** se pop-up
   band hota hai aur kuch nahi badalta.

Agar kitab late hai aur library fine leti hai, to wapas lene se pehle pop-up mein fine dikhta hai, aur
wapas lene par jud jaata hai.

## Aur din dein

<!-- ability: library.counter:renew -->

1. **Library → Give / take back books** par di hui kitabon ki list mein kitab dhoondein.
2. Us row par **More** dabayein aur **Give more days** chunein. Student ya staff chunne par yahi button
   **Books they have now** ke neeche bhi hai.

Nayi wapsi date aaj plus library ke din hoti hai. Kitab ko utni hi baar aur din mil sakte hain
jitni Library setup allow karta hai.

## Kitab kharab wapas aayi, ya kho gayi

<!-- ability: library.counter:edit -->

1. **Library → Give / take back books** par kitab ki row par **Take back** dabayein.
2. **How is the book?** ke neeche **Damaged** ya **Lost** chunein.
3. Agar library fine leti hai, to charge kitab ke price se bhar jaata hai. Use badlein, ya kuch na
   lene ke liye 0 likhein.
4. **Mark damaged** ya **Mark lost** dabayein.

Kharab kitab shelf se bahar rehti hai jab tak theek hokar **Library → Books** se shelf par wapas na
rakhi jaaye. Khoyi kitab kisi ko nahi di ja sakti jab tak mil kar shelf par wapas na rakhi jaaye.

## Galat entry delete karein

<!-- ability: library.counter:delete -->

Galat student ko kitab de di, ya galat kitab scan kar di?

1. **Library → Give / take back books** par di hui kitabon ki list mein kitab dhoondein.
2. Us row par **More** dabayein aur **Wrong entry — delete** chunein. **What was wrong?** likhein
   (*Wrong student*) aur haan kahein.

Entry galti ke roop mein mark hokar rakhi jaati hai, aur kitab shelf par wapas chali jaati hai.
Librarian ye 24 ghante ke andar kar sakta hai. Uske baad sirf admin kar sakta hai.

## Late kitabein aur parent ko yaad dilana

<!-- ability: library.overdue -->

1. **Library → Late books** kholein. Har wo kitab dikhti hai jo wapsi date tak nahi aayi: student
   ya staff, call karne ka phone number, class, kitab aur kitne din late. **Peela** matlab late.
   **Laal** matlab bahut late — 30 din ya zyada (library ye number badal sakti hai). Rang ke saath
   hamesha shabd hote hain, isliye rang se andaaza nahi lagana padta.
2. **Class**, phir **Section**, **Search** aur **Show** (saari late kitabein, ya sirf bahut late)
   se list chhoti karein.
3. **Excel** list download karta hai. **Print** PDF deta hai jo aap class teacher ko de sakte hain.

Parents ko yaad dilane ke liye: <!-- step-ability: library.overdue:edit -->

1. Ek kitab par **Remind the parent** dabayein. Ya kai kitabon par tick lagakar **Remind parents of
   ticked books** dabayein. Ya **Remind parents of all** dabayein.
2. **Yes, remind** dabayein. Parent ko app mein aur bell mein message milta hai. Agar kitab staff ke
   paas hai, to message unhe khud milta hai.

Ek hi kitab ke liye ek din mein kisi ko do baar yaad nahi dilaya jaata. Jis parent ka app login
nahi hai use message nahi milta — page batata hai, taaki aap unhe phone kar sakein.

Har subah librarian ko bhi ek message (bell mein) milta hai ki library ki kitni kitabein bahut late
hain.

## Meri class ki late kitabein (class teachers)

<!-- ability: library.class-late -->

Class teacher apni class ki late library kitabein dekh sakta hai. Wo sirf dekh sakte hain; kuch
badal nahi sakte.

1. **Library → Late books of my class** kholein.
2. List mein sirf un sections ke students dikhte hain jinke aap is saal class teacher hain. Agar
   aapki classes do library mein hain, to upar **Library** chunein.
3. **Excel** aur **Print** aapko list dete hain. Parents ko librarian yaad dilata hai, ye page nahi.

Class teachers **Academics → Class teachers** par set hote hain. Jo teacher kisi section ka class
teacher nahi, use *No class of your own* dikhta hai.

## My library books (staff)

<!-- ability: library.own -->

Jo staff library ka member hai, wo apni li hui kitabein dekh sakta hai.

1. **Library → My library books** kholein. Mobile app par **Library Books** dabayein.
2. Har kitab ke saath di gayi tareekh aur wapas karne ki tareekh dikhti hai. Late kitab par
   likha hota hai ki kitne din late hai.
3. Ye page sirf dekhne ke liye hai. Kitab wapas karne ya aur din lene ke liye library jayein.

Ye page aur app ka button sirf library members ko dikhta hai. Members librarian **Library →
Members** par jodta hai. Parents ko app par button sirf us bachche ke liye dikhta hai jo library
ka member hai.

Kisi role ke liye band karna ho to **Settings → Permissions** par **My library books** (staff) ya
**Library books** (parents, **Mobile app** tab) ka tick hata dein.

## Dashboard par library

<!-- ability: dashboard.library -->

Librarian ke dashboard par unki library ka **Library** box hota hai:

- Aaj di gayi kitabein, aaj wapas aayi kitabein, aur abhi di hui kitabein.
- **Late** (laal matlab bahut late) — late kitabon ki list kholne ke liye **Remind the parents**
  dabayein.
- **Books** aur **Members** — library mein copies, aur kitne students aur staff kitab le sakte hain.
- Is mahine din-ba-din di aur wapas aayi kitabon ka chart (numbers ke liye **Show as table**).
- Aaj wapas aane wali kitabein, sabse zyada padhi kitabein, aur is saal sabse zyada padhne wali
  classes.

## Library reports

<!-- ability: library.reports -->

1. **Library → Reports** kholein aur report chunein:
   - **Book list** — har kitab uski category, shelf, copies aur wo kahan hain (shelf par, di hui,
     khoyi, kharab)
   - **Who took which book** — do dates ke beech di aur wapas aayi kitabein, class ya student ke
     hisaab se
   - **One student's books** — ek student (ya staff) ne li har kitab
   - **Who had this book** — jis-jis ke paas ek kitab rahi
   - **Lost and damaged books** — har kitab ke price ke saath
   - **Fines** — fine ki rakam, paid, maaf kiya fine aur abhi baaki
   - **Count the books (stock check)** — neeche dekhein
2. Filters aur dates chunein, phir **Excel** ya **Print** dabayein.

## Late fines

<!-- ability: library.setup -->

Fine **band** rehte hain jab tak school unhe chalu na kare.

1. **Library → Library setup** par library kholein (**Edit**).
2. **Charge a fine when a book is late** par tick lagayein, aur **Late fine per day (₹)** aur
   **Most late fine for one book (₹)** bharein (koi limit nahi ke liye khaali chhodein).
3. **Save changes** dabayein.

Fine kaise kaam karta hai:

- Late fine kitab wapas lene par nikalta hai: late din × har din ka fine, ek kitab ke sabse zyada
  fine se kabhi zyada nahi.
- Khoyi ya kharab kitab par bhi fine ho sakta hai — kitab ka price, ya jo aap Give / take back books
  page par likhein.
- **Student** ka fine uske **fee bill** mein *Library fine* line ke roop mein judta hai. Parent ise
  fees ke saath **Student fees → Collect fees** par bharte hain. Librarian koi cash nahi rakhta. <!-- step-ability: fees.collect -->
- **Staff** ka fee bill nahi hota, isliye wo library mein cash mein fine bharte hain. Give / take
  back books page par ise **Paid in cash** mark karein.

Fine hatane ke liye: <!-- step-ability: library.counter:fine -->

1. **Library → Give / take back books** par student ya staff dhoondein. Unke bina bhare fine
   **Fines to pay** ke neeche dikhte hain.
2. **Remove fine** dabayein, kaaran likhein, aur haan kahein.

Hataya hua student fine fee bill se hat jaata hai, aur kaaran uske saath rakha jaata hai. **Fines**
report har fine dikhati hai, kya bhara gaya, kya hataya gaya aur kya abhi baaki hai.

## Kitabein ginein (stock check, saal ke ant mein)

<!-- ability: library.books:edit -->

Kitabein ginne se wo kitabein milti hain jo shelf par honi chahiye par nahi hain.

1. **Library → Reports** kholein aur **Count the books (stock check)** chunein.
2. **Start counting the books** dabayein.
3. Shelf ki har kitab ek ke baad ek scan karein (ya book number likh kar **Add** dabayein). Har scan
   ke baad box khud saaf ho jaata hai.
4. Aap kabhi bhi ruk sakte hain aur kal wahin se shuru kar sakte hain. Har scan save hota hai.
5. **Not found on the shelf** un kitabon ko dikhata hai jo shelf par honi chahiye par abhi scan nahi
   hui. Di hui kitabein nahi gini jaatin.
6. Ho jaane par **Finish the count** dabayein. Na mili kitabon ko lost mark kar sakte hain (**Mark
   lost and finish**), ya **Finish, do not mark them lost** chunein.

## Kya galat ho sakta hai

- **"There is no library for you yet."** — aap kisi library mein jode nahi gaye. Admin se kahein
  ki **Library → Library setup** par aapko librarian tick karein.
- **Menu mein Library group nahi** — aapke role ke paas library page nahi, ya school ke licence
  mein library nahi hai. Admin se poochhein (**Settings → Permissions**).
- Library save karte samay **"… is already in … A class can be in one library only."** — pehle
  doosri library mein us class ka tick hatayein.
- **"Another library already uses this code."** — har library ko book numbers ke liye apna short
  code chahiye (jaise *P* aur *S*).
- **"Nobody found for …"** — naam ka hissa, ya admission number ya employee code try karein.
- **"… is not a member yet."** — **Yes, make a member** dabayein, ya **Library → Members** par
  poori class ko member banayein.
- **"… is stopped from taking books: …"** — kisi ne Members page par is vyakti ko dikhaye kaaran se
  roka hai. Agar wo kitab le sakte hain to wahan phir allow karein.
- **"Book … is with … since …"** — wo copy pehle se di hui hai. Pehle wapas lein, ya doosri copy
  dein.
- **"Book … belongs to … Library."** — kitab doosri library ki hai. Page ke upar library badlein
  (agar aap dono sambhalte hain), ya kitab wahan bhejein.
- **"Book … is marked lost / damaged / removed from library."** — agar wapas aa gayi hai, to pehle
  **Library → Books** se shelf par wapas rakhein.
- **"… can take … books at a time."** — vyakti ke paas pehle se jitni allowed hain utni kitabein
  hain. Ek aur dene ke liye kaaran likhein.
- **"No new book is given while one is late."** — vyakti ke paas late kitab hai, aur library kitab
  dena rokne ke liye set hai. Pehle late kitab wapas lein.
- **"Already given more days … times."** — kitab library mein wapas aani chahiye. Use phir aur din
  nahi mil sakte.
- **"This entry is more than a day old. Ask the admin to delete it."** — 24 ghante ke baad galat
  entry sirf admin delete kar sakta hai.
- **"No book with number … is given out."** — kitab di hui nahi hai (shayad wapas aa chuki), ya
  number galat likha hai.
- **"Book number … is already used for …"** — har copy ka apna number chahiye. Doosra number
  chunein, ya khaali chhodein taaki number mil jaaye.
- **Excel line kehti hai category list mein nahi** — **Add “…” to the list** dabayein, ya file mein
  spelling theek karke phir upload karein.
- **"Only the librarian can count the books."** — admin se Books par Edit maangein (**Settings →
  Permissions**).
- **Scanner ID card ya sticker nahi padhta** — achhe printer par actual size (100 %) mein print
  karein. Barcode ke neeche chhapa number aap hamesha likh sakte hain.
