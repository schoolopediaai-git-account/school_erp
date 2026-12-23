# School Library — Plan

**Date:** 2026-10-08
**Status:** Sirf plan hai — abhi koi code nahi likha gaya. Aapki "haan" ke baad hi banana shuru hoga.

---

## 1. Ek line mein

School apni **1 ya 2 library** bana sakta hai (jaise Primary aur Secondary), unka naam khud rakh sakta hai, kaun si class kis library mein jayegi ye khud tay kar sakta hai, har library ka **apna librarian** hoga, books Excel se aa jayengi, aur book dena / wapas lena sirf **2–3 click** ka kaam hoga.

---

## 2. Library setup (school khud karega)

**Kahan:** Library → **Library setup**

Yahan school ye sab khud bharega:

| Kya | Example |
|---|---|
| Library ka naam | "Primary Library", "Senior Library", "Gyan Kendra" — jo bhi naam chahe |
| Kaun si class se kaun si class tak | Primary Library = Nursery se Class 5, Secondary Library = Class 6 se Class 12 |
| Librarian kaun hai | Primary Library → Mrs. Sharma, Secondary Library → Mr. Das |
| Ek student kitni books ek saath le sakta hai | Primary: 1 book, Secondary: 2 books |
| Book kitne din ke liye milegi | 15 din (school badal sakta hai) |
| Kitne din baad "late" ka alert aaye | 30 din (aapne bola 1 mahina — ye default rahega, badal sakte hain) |
| Late fine | Chahiye ya nahi — school ki marzi (neeche section 9 dekhein) |

**Kuch zaroori baatein:**

- Agar school ki **sirf ek library** hai, to ek hi banayenge aur saari class (Nursery–12) usi mein. Screen par "Primary / Secondary" ka jhanjhat dikhega hi nahi.
- Ek class **do library mein nahi** ja sakti. Agar galti se Class 5 dono mein daal diya, to screen wahi par bata degi: *"Class 5 pehle se Primary Library mein hai."*
- Agar koi class kisi library mein nahi hai, to setup page par ek peeli line dikhegi: *"Class 11 kisi library mein nahi hai."*
- Teachers aur staff bhi member ban sakte hain — school chunega ki staff kaun si library use karega (ya dono).

---

## 3. Do library = do librarian

- Har library ke saath **ek ya zyada librarian** jod sakte hain (Library setup page par hi, staff list se naam chun ke).
- **Librarian ko sirf apni library dikhegi.** Primary ka librarian Secondary ki books, members ya entries nahi dekh payega, na badal payega.
- Agar ek hi librarian dono library sambhalta hai, to use dono library mein jod do — uski screen ke upar ek chhota dropdown aa jayega: *"Library: Primary ▾"*, jisse wo switch kar sake.
- **Admin aur Principal** ko dono library dikhengi, saath mein "Sab library" ka option bhi.
- Agar librarian chhutti par hai, to admin kisi aur staff ko kuch din ke liye us library mein jod sakta hai — baad mein hata do.

---

## 4. Books

### 4.1 Ek book ki jaankari

Har book par ye bharenge (sirf **Title** zaroori hai, baaki sab optional):

- Title, Author, Publisher, Edition / Year
- Category (Story, Science, GK, Reference…) — **dropdown**, list school khud banayega
- Language (Hindi, English, Bengali…) — **dropdown**
- ISBN (agar ho)
- Kitni copies hain
- Rack / Shelf number (jaise "R-3, Shelf 2") — book dhoondhne mein aasaan
- Kis library ki hai (Primary / Secondary)
- Price (book kho jaye to kaam aayega)

### 4.2 Copies aur Book number

Ek hi book ki 5 copies ho sakti hain. Har copy ka apna **Book number** (accession number) hoga — jaise `P-0001`, `P-0002` (Primary) aur `S-0001` (Secondary).

- Number **apne aap** banega. Agar school ke paas pehle se register wale number hain, to wahi daal sakte hain.
- Har copy ka **barcode / QR sticker** print kar sakte hain (A4 sheet par bahut saare ek saath). Sticker book par chipka do — fir book dena-lena sirf scan karke ho jayega.
- Scanner nahi hai? Koi baat nahi — book number type karo ya title se search karo.

### 4.3 Book ka haal

Har copy ka status dikhega:
**Available** (rack mein hai) · **Issued** (kisi ke paas hai) · **Lost** (kho gayi) · **Damaged** (kharab) · **Hata di** (purani, ab nahi chalegi)

---

## 5. Excel se books import

**Kahan:** Library → Books → **Excel se import**

Bilkul vaise hi jaise Students import abhi kaam karta hai:

1. **Sample Excel download karo** — usmein column pehle se bane honge: Title, Author, Publisher, Category, Language, ISBN, Copies, Rack, Price, Book number (optional).
2. Usmein books bharo (ya apni purani list copy-paste karo).
3. Library chuno (Primary / Secondary) aur file upload karo.
4. **Pehle preview dikhega** — kitni books theek hain, kitni mein galti hai. Galti wali line laal mein, saaf likha hoga kya galat hai, jaise: *"Line 14: Title khaali hai"* ya *"Line 22: Category 'Sciense' nahi mili — kya aapka matlab 'Science' tha?"*
5. Theek wali books save karo. Galti wali lines ki Excel download karke sudhar ke dobara upload kar sakte ho.

**Smart baatein:**

- Excel mein nayi Category aayi (jaise "Comics") jo list mein nahi hai, to preview mein poochega: *"Comics naya hai — jod dein?"*
- Same book dobara import ho gayi (same ISBN ya same Title + Author), to nayi book nahi banegi — **copies badh jayengi**. Preview mein ye bhi dikhega.
- 5000 books ki file bhi chalegi — background mein import hoga, screen atkegi nahi.

---

## 6. Membership (student ko member banana)

Aapne bola tha process easy ho — isliye **3 tareeke**, school jo chahe:

### Tareeka 1 — Sabko ek click mein (sabse aasaan, ye default rahega)
Library setup par ek switch: **"Is library ki saari class ke saare students apne aap member hain"**.
On kar do — bas. Naya admission aaya to wo bhi apne aap member. Kisi form ki zaroorat nahi.

### Tareeka 2 — Class-wise ek saath
Members page par **Class** aur **Section** chuno (do alag dropdown) → saare students ki list aayegi, sab pehle se tick → **"Member banao"**. Jinko nahi banana unka tick hata do.

### Tareeka 3 — Ek-ek student
Counter par book dete waqt agar student member nahi hai, to wahi par chhota sa message: *"Riya member nahi hai — abhi bana dein?"* → **Haan** → ho gaya. Alag page par jaane ki zaroorat nahi.

**Member ID / Library card (tay ho gaya):**
- **Alag member ID nahi hoga.** Student ka **admission number** hi uska library member ID hai, staff ka **employee code**.
- **ID card ka barcode hi library card hai** — alag card print karne ki zaroorat nahi.
- Andar system bas ye yaad rakhta hai ki student member hai ya nahi, kis library ka, aur block to nahi.

**Class badalne par (naye saal mein promotion):**
Student Class 5 se Class 6 mein gaya to wo **apne aap Secondary Library ka member** ban jayega. Agar uske paas Primary Library ki book abhi bhi hai, to Primary librarian ki list mein wo dikhta rahega jab tak book wapas nahi aati.

---

## 7. Book dena aur wapas lena — "Counter" screen

**Kahan:** Library → **Counter** (librarian ka sabse zyada use hone wala page — sidebar mein sabse upar)

Ek hi screen par dono kaam. Upar ek bada search box hai.

### Book dena (Issue) — 3 step
1. **Student dhoondo** — naam, admission number, card number type karo ya card scan karo. Class aur section bhi filter kar sakte ho.
   → Student ki photo, naam, class dikhegi, aur abhi uske paas kaun si books hain.
2. **Book dhoondo** — book number type karo, scan karo, ya title se search karo.
3. **"Issue karo"** dabao. Wapsi ki tareekh apne aap bhar jayegi (badal bhi sakte ho).

Ek student ko ek saath 2–3 books deni hain? Step 2 baar-baar karo, fir ek baar "Issue karo".

**Screen khud rokegi agar:**
- Book pehle se kisi aur ke paas hai → *"Ye copy Aman (Class 7-B) ke paas hai, 3 Oct se."*
- Student ki limit poori ho gayi → *"Riya ke paas pehle se 2 books hain (limit 2)."* — librarian chahe to override kar sakta hai, reason likh ke.
- Student ki koi book late hai → peeli warning, par issue rokega nahi (school chahe to rok bhi sakta hai — setting).
- Book doosri library ki hai → *"Ye book Secondary Library ki hai."*

### Book wapas lena (Return) — 1 step
1. **Sirf book number type / scan karo** → kis student ke paas thi, kab di thi, kitne din late hai — sab apne aap aa jayega → **"Wapas lo"**.

Student dhoondne ki zaroorat hi nahi. Late hai to fine apne aap dikh jayega.

Wapsi ke time book kharab mili ya student ne bola kho gayi → **"Kharab hai"** / **"Kho gayi"** button. Price wali amount fine mein aa sakti hai (school ki setting).

### Galti ho gayi?
Galat student ko book issue ho gayi → entry par **"Galti thi, hatao"** — 24 ghante ke andar librarian khud hata sakta hai, uske baad admin. Har cheez ka record rehta hai (Activity log).

### Renew
Student ko book aur kuch din chahiye → entry par **"Renew"** → nayi wapsi tareekh. School tay karega kitni baar renew ho sakta hai.

---

## 8. Late books ka alert (1 mahina se zyada)

- Har raat system check karega: kaun si book **30 din se zyada** (ya jo din school ne rakha) se wapas nahi aayi.
- **Librarian ke dashboard par laal box:** *"12 books 1 mahine se zyada late hain"* → click karo to poori list.
- **Bell icon (notifications)** mein bhi aayega — har library ka alert sirf usi ke librarian ko.
- Ek din mein ek hi summary notification — 12 alag-alag notification nahi, taaki pareshani na ho.

**Late list (Library → Late books):**
Student ka naam, class-section, book, kab di thi, kitne din late, parent ka phone number.
Yahan se:
- **"Reminder bhejo"** — parent ko notice / app notification (ek-ek ya sabko ek saath).
- **Excel download** / **Print** — class teacher ko dene ke liye.
- Class aur Section ke alag dropdown se filter.

**Parent app mein:** parent dekh payega ki bachche ke paas kaun si book hai aur kab tak wapas karni hai. Late hone par app mein yaad dilaya jayega.

---

## 9. Fine (optional — school ki marzi)

- Setup mein switch: **Late fine chahiye?** Haan / Nahi.
- Haan to: per din kitne rupaye (jaise ₹1/din), aur maximum kitna (jaise ₹50 se zyada nahi).
- Book khoyi / kharab hui → book ka price ya school jo amount tay kare.
- Fine **fees mein jud jayega** — parent fees ke saath hi bharega, Collect fees screen par dikhega. Librarian ko paise ka hisaab alag se rakhne ki zaroorat nahi.
- Librarian ya admin fine **maaf** kar sakta hai (reason likh ke).

---

## 10. Librarian ka dashboard

Librarian login karega to dashboard par uski library ka quick view:

**Upar chhote boxes (aaj ka hisaab):**

| Box | Matlab |
|---|---|
| Aaj issue hui | aaj kitni books di gayi |
| Aaj wapas aayi | aaj kitni books lauti |
| Abhi bahar hain | kul kitni books students ke paas hain |
| Late (1 mahine+) | laal rang mein — click karo to list |
| Kul books / copies | library mein kitni books hain |
| Members | kitne students / staff member hain |

**Neeche:**
- **Is mahine ka chart** — har din kitni issue hui, kitni wapas aayi (do rang ki line).
- **Aaj wapas aani chahiye** — aaj jinki due date hai, unki list.
- **Sabse zyada padhi jaane wali books** (top 5).
- **Sabse zyada padhne wali class** (top 5) — school ko accha lagega.
- **Quick buttons:** Book do · Book lo · Nayi book jodo · Excel import.

Admin / Principal ke dashboard par bhi ek chhota Library box: dono library ka total issue / late — sirf jinko Library page ki permission hai.

---

## 11. Reports

**Library → Reports**, sab Excel aur Print mein:

1. **Books ki list** — category, rack, status ke saath (stock check ke liye)
2. **Issue / Return register** — tareekh se tareekh tak, student / class wise
3. **Late books** — class-section wise
4. **Student ki history** — ek student ne saal bhar mein kaun si books padhi
5. **Book ki history** — ek book kis-kis ke paas gayi
6. **Kho gayi / kharab books** — price ke saath
7. **Fine report** — kitna laga, kitna aaya, kitna maaf hua
8. **Stock check (saal ke ant mein)** — books scan karte jao; jo scan nahi hui wo "nahi mili" list mein

---

## 12. Kaun kya kar sakta hai

| Kaun | Kya |
|---|---|
| Admin / Principal | Sab kuch — library banana, librarian jodna, dono library dekhna |
| Librarian | Sirf apni library: books, import, members, counter, late list, reports |
| Class teacher | Apni class ke students ki late books dekh sakta hai (sirf dekhna) |
| Teacher / Staff | Khud member ban ke book le sakte hain; apni books dekh sakte hain |
| Parent (app) | Apne bachche ki books aur wapsi tareekh |

Ye sab **Settings → Permissions** se school badal sakta hai, jaise baaki modules mein.

---

## 13. Non-technical user ke liye aasaan kaise rahega

- **Har screen par ek hi bada kaam** — Counter par sirf dena / lena, aur kuch nahi.
- **Scan ho ya type — dono chalega.** Scanner zaroori nahi.
- **Galti par saaf Hindi/English message**, technical shabd nahi. Jaise *"Ye book abhi kisi ke paas hai"*, na ki *"Error 422"*.
- **Har list mein search** — naam ka thoda sa hissa likho, mil jayega.
- **Kuch bhi delete karne se pehle app ka apna confirm box** (browser ka popup nahi).
- **Har form side panel (drawer) mein khulta hai** — page chhodna nahi padta.
- **Mobile / tablet par bhi poora kaam** — librarian tablet par counter chala sake.
- **Help page** — har screen ke liye chhota guide (`docs/help/library.md`), chatbot bhi library ke sawaal ka jawab dega.
- **Shuru mein khaali screen par guide:** *"Pehle library banao → books import karo → students ko member banao"* — 3 step ka checklist.

---

## 14. Sidebar mein kya dikhega

**Library**
- Counter *(book do / lo)*
- Books
- Members
- Late books
- Reports
- Library setup *(sirf admin)*

---

## 15. Kaam kis order mein hoga

| Step | Kya banega |
|---|---|
| 1 | Library setup — naam, class range, librarian, rules |
| 2 | Books + copies + Excel import + barcode sticker |
| 3 | Members — teeno tareeke + library card |
| 4 | Counter — issue, return, renew, kho gayi / kharab |
| 5 | Late alert (raat ka check) + dashboard + notification |
| 6 | Fine (fees ke saath) |
| 7 | Reports + stock check |
| 8 | Parent app API + help page + demo data |

Har step ke baad aap demo par dekh sakte hain, fir agla.

---

## 16. Aapse kuch sawaal (inke jawab se plan pakka hoga)

1. **Membership ka default** — "sab apne aap member" (Tareeka 1) theek hai, ya school chahta hai ki har student alag se member bane?
2. **Late alert** — 30 din se, ya due date nikalte hi (jaise 15 din baad) ek halka alert aur 30 din par laal alert?
3. **Late book par naya issue** — rokna hai, ya sirf warning dikhani hai?
4. **Fine** — pehli version mein chahiye, ya baad mein?
5. ~~Library card~~ — tay ho gaya: admission number hi member ID, ID card ka barcode hi library card.

> Baaki sawaalon ke default [LIBRARY_TASKS.md](LIBRARY_TASKS.md) mein likhe hain.
6. **Staff** — teachers ko bhi book dena hai is version mein?
7. **E-library** (PDF / e-books) — abhi chahiye, ya baad mein?
8. **Book number** — school ke purane register wale number chalenge, ya naye `P-0001` jaise number theek hain?

---

## 17. Developer notes (technical — school ke liye zaroori nahi)

- **Tables:** `libraries`, `library_classes` (library ↔ class, ek class ek hi library), `library_staff` (library ↔ librarian, many-to-many), `library_books`, `library_copies` (accession no, status), `library_members`, `library_issues` (issued_at, due_at, returned_at, renew_count), `library_issue_events` (har action ka record). Har table par `school_id`; issues par `academic_session_id`.
- **Dropdowns lookup tables se** — Category, Language `lookups` mein, koi hard-coded list nahi.
- **Access:** naya `LibraryScope` — librarian ko sirf `library_staff` wali libraries. Abilities: `library.counter`, `library.books`, `library.members`, `library.overdue`, `library.reports`, `library.setup`, dashboard section `dashboard.library`. Seeder mein `librarian` role ko default abilities.
- **Import:** `openspout` (pehle se installed), StudentImportService jaisa queue + preview pattern.
- **Late check:** `routes/console.php` mein daily scheduled job → `LibraryOverdue` notification (per library, per librarian, din mein ek).
- **Fine:** ADR-009 — fine fee ledger mein entry (FeeDemand), library table mein mutable fine column nahi.
- **Promotion:** Rollover ke baad membership class range se re-derive; open issues purani library mein hi rehte hain.
- **Search:** books par InnoDB `FULLTEXT` (title, author).
- **API:** `/api/v1/library/my-issues`, catalogue search — `docs/api.md` update + mobile app repo mein copy.
- **UI rules:** `<x-drawer>` forms, app ka modal (koi native confirm nahi), Class aur Section alag dropdown, 360/768/1280 responsive.
- **Ye TASKS.md ke M18 (M18-01 … M18-09) ko replace / expand karega** — approval ke baad TASKS.md update hoga.
