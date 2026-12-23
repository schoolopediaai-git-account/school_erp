# Accounts + Inventory module — plan aur task list

**Status:** plan (proposal). Abhi kuch bana nahi hai.
**Kis cheez par based:** client ko bheja gaya spec — [`Accounts-Inventory-Module-Spec.docx`](../Accounts-Inventory-Module-Spec.docx)
**Date:** 2026-10-02

Ye file teen sawaalon ka jawab deti hai:

1. **Kya banana hai** — spec ki har cheez, aasaan shabdon mein
2. **Kaise banana hai** — tables, posting ke rules, screens, aur pehle se bane Fees / Staff module se jodna
3. **Kis order mein banana hai** — phases, aur har phase ki task list (ID ke saath, jo [`TASKS.md`](../../TASKS.md) mein bhi hai)

---

## 1. Ek line mein

School ka **har rupaya jo aata hai ya jaata hai, ek hi jagah (Accounts ledger) mein likha jayega** — double entry ke saath. Lekin office staff ko debit/credit nahi dikhega: wo bas "Expense add karo", "Salary do", "Income add karo" jaise simple form bharega. Debit aur credit ki lines **system khud** banayega.

Inventory (stationery, uniform, books, lab ka saamaan) ka stock alag module mein hoga, aur jab bhi paisa juda ho (kharida, becha, kharab hua) to wo bhi apne aap Accounts mein post hoga.

---

## 2. Teen basic baatein (pehle samajh lo, baaki sab inhi par tika hai)

### 2.1 Double entry kya hai — ek example se

Har len-den do khaaton (accounts) ko chhoota hai. Ek mein **Debit (Dr)**, doosre mein **Credit (Cr)**, aur dono ka total hamesha barabar.

| Kya hua | User kya bharega | System kya likhega |
|---|---|---|
| ₹5,000 tuition fee cash mein mili | Kuch nahi — fee receipt pehle se ban rahi hai | Dr Cash ₹5,000 / Cr Tuition Fee Income ₹5,000 |
| Bijli ka bill ₹8,400 SBI se diya | Expense: Electricity, ₹8,400, kahan se: SBI | Dr Electricity ₹8,400 / Cr SBI Bank ₹8,400 |
| Teacher ki salary ₹30,000, PF kata ₹1,800 | Salary sheet approve + "SBI se pay karo" | Dr Salary ₹30,000 / Cr SBI ₹28,200, Cr PF Payable ₹1,800 |
| ₹50,000 cash bank mein jama | Transfer: Cash se SBI | Dr SBI ₹50,000 / Cr Cash ₹50,000 |

**Fayda:** Balance Sheet hamesha tally hogi, kyunki koi bhi entry bina barabar hue save hi nahi hogi.

### 2.2 Koi entry delete nahi hogi (ADR-009 jaisa hi)

Fees module mein jo rule hai, wahi yahan: **galti ho to entry cancel hoti hai (ulti entry lagti hai), delete nahi.** Purani entry dikhti rahegi, "Cancelled" likha hoga, reason aur kisne kiya — sab record mein.

### 2.3 Accounts ka saal = Financial Year (April–March), Academic Session nahi

Baaki ERP academic session se chalta hai (jaise 2026-27, jo school ke hisaab se shuru hota hai). Lekin accounts ka saal **1 April se 31 March** hota hai, kyunki audit, income tax, PF sab isi saal se chalte hain.

Isliye accounts ki har entry **`financial_year_id`** se judegi, `academic_session_id` se nahi. Ye ek naya architecture decision hai — **ADR-022** ke naam se `PROJECT_PLAN.md` mein jodna hai (task M10-12).

**Session bhi April–March hai, to alag kyun?** Aaj demo school ka session 1 April – 31 March hi hai, lekin:

- Session ki dates school badal sakta hai (`starts_on` / `ends_on`) — kai school June–May ya Jan–Dec chalate hain. Financial year kanoon se hamesha April–March
- Session rollover April mein hota hai, accounts ka saal audit ke baad (Aug–Sep) band hota hai aur reopen bhi ho sakta hai — ek id hone par ek doosre ko rokenge
- Har user apna session header se badal sakta hai (`users.academic_session_id`). Accounts us par chale to pichhla session dekh raha accountant galat saal mein entry daal dega
- Advance fee (agle session ki, pichhle financial year mein aayi) aur RTE (claim ek session ka, paisa kisi aur saal mein) — dono mein session aur financial year alag hote hain

**User ke liye ye ek hi cheez lagegi:**

- Voucher ka financial year **uski date se apne aap** set hota hai — user kabhi chunta nahi
- Kisi naye saal ki pehli entry aate hi wo financial year **apne aap ban jata hai** — koi setup screen nahi
- Session April–March ho to dono ka naam ek hi (`2026-27`) dikhega

---

## 3. Kaun kya kar sakta hai (roles)

| Role | Kya kar sakta hai | Kya nahi kar sakta |
|---|---|---|
| Principal / Owner | Sab report, sab balance; bada expense aur salary sheet approve; mahina lock | — |
| Accountant | Saari entry: expense, income, salary, bank, journal; bank reconcile; reports | Locked mahine ki entry badalna; approved salary badalna |
| Cashier / Clerk | Fee collect (pehle se hai), chhota cash expense (limit tak), receipt print | Balance Sheet, salary, bank balance dekhna |
| Store keeper | Sirf inventory: maal aaya, maal diya, stock count | Koi bhi accounts screen |
| Auditor | Sab report aur voucher sirf dekhna + export | Koi bhi entry |

**Code mein ye kaise hoga:** abhi `Abilities.php` mein sirf `accounts.view` aur `payroll.manage` hain. Inhe chhote-chhote abilities mein todna hai (neeche §8), aur do naye role — **store keeper** aur **auditor** — jodne hain. Cashier ke liye existing `clerk` role mein accounts ki chhoti ability jodenge.

**Licence:** `accounts.*` pehle se **fees** licence ke andar hai, `payroll.*` **staff** licence ke andar. **Inventory ke liye License Admin mein naya module code `inventory` chahiye** (task M19-15).

---

## 4. Chart of accounts (khaaton ki list)

Module ek **ready list** ke saath aayega, taaki school pehle din se kaam shuru kar de. Accountant naye khaate jod sakta hai, naam badal sakta hai, chhupa sakta hai. Lekin upar ke **5 group fix** hain, kyunki reports unhi par chalti hain.

| Bada group | Chhota group | Example khaate |
|---|---|---|
| Income | Fee income | Har Fee Head ka ek khaata (Tuition, Admission, Annual, Exam, Transport…) — **apne aap banega** |
| Income | Other income | Late fine, form sale, uniform/book sale, bank interest, donation, rent, scrap sale |
| Expenses | Staff | Teaching salary, non-teaching salary, employer PF, ESI, bonus |
| Expenses | Running | Bijli, paani, phone/internet, rent, repair, safai, security, stationery |
| Expenses | Academic | Exam, sports, annual function, lab consumables |
| Expenses | Transport | Diesel, gaadi repair, insurance |
| Expenses | Admin | Audit fee, bank charges, software/AMC, advertisement, depreciation |
| Assets | Fixed | Building, furniture, computer, lab equipment, gaadi |
| Assets | Current | Cash, petty cash, har bank account, UPI account, staff advance, stock |
| Liabilities | Current | Salary payable, PF/ESI/TDS/PT payable, vendors, advance fee, caution money |
| Liabilities | Loans | Gaadi loan, building loan |
| Capital / Fund | Funds | Capital / corpus fund, building fund, surplus |

**RTE ke teen khaate bhi ready aayenge (§5.10):** RTE Receivable – Govt (Current assets), RTE Fee Income (Fee income), RTE Claim Short Received (Expenses). Saath mein **Prior period expense** (§5.9) aur **Discount received** (Other income).

**Dropdown rule (memory: "Dropdowns come from tables"):** "Expense type", "Income type" — ye sab **ledgers table se** aayenge, kahin bhi code mein hard-coded list nahi.

---

## 5. Kya-kya kaam karega (features)

### 5.1 Income

**Student fees — apne aap.** Collect Fees screen jaisa abhi chal raha hai, waisa hi chalega. Receipt kaatte hi Accounts mein entry ban jayegi.

| Fees mein kya hua | Accounts mein kya hoga |
|---|---|
| Receipt bani | Dr Cash/Bank (payment mode ke hisaab se) / Cr har Fee Head ka khaata; late fine → Cr Late Fine Income |
| Receipt cancel | Cancel ki date par ulti entry |
| Refund | Dr Fee khaata / Cr Cash ya Bank |
| Cheque bounce | Receipt cancel + (chahein to) bounce charge student ki dues mein |
| Concession, waiver, write-off | **Cash basis (default) mein kuch nahi** — paisa aaya hi nahi. Accrual basis on ho to inke liye alag khaate mein entry |

**Payment mode → bank:** "UPI" ek baar HDFC se jod do, phir har UPI receipt apne aap HDFC mein jayegi. Accountant ko har baar bank nahi chunna padega.

**Baaki income — "Income add karo" form:** date, income type, kisse mila, amount, kahan aaya (cash/bank), reference, note, attachment. Iski apni receipt series (OR/2026-27/0001). Donation par donor ka PAN aur 80G receipt ka option.

### 5.2 Expenses

**Salary (Payroll):**

1. Har staff ka salary structure — basic, allowances, kaatne wali cheezein (PF, ESI, PT, TDS, advance ki kisht). Shuruaat staff record ke `gross_salary` se.
2. Mahine ki salary sheet — ek click mein sab staff. Staff Attendance se bina-pay chhutti kate (setting se on/off).
3. Accountant badlav kare (arrear, bonus), Principal approve kare. Approve ke baad sheet lock.
4. Pay karo — kahan se (bank/cash). Bank ki NEFT file export.
5. Payslip print + staff ke mobile app mein.
6. PF/ESI/TDS/PT sarkaar ko jama karne par payable khaata clear.

Saath mein: **salary advance / loan** (kisht mein katega), **salary hold** (baad mein dena), **guest staff** (salary sheet ke bahar, expense form se).

**Baaki expense — "Expense add karo" form:** date, expense type, kisko diya, amount, kahan se (cash/petty cash/bank), mode, bill no., note, bill ki photo/PDF. Payment voucher print hoga sign ke liye.

- **Petty cash** — cashier ke paas fix amount (jaise ₹5,000), khatam hone par top-up
- **Vendor bill (udhaar)** — bill abhi daalo, payment baad mein, poora ya thoda-thoda. Vendor ka statement
- **Vendor par TDS** — vendor ke hisaab se % kaat ke TDS payable mein
- **Har mahine wale kharche** (rent, internet, AMC) — template, due date par yaad dilayega
- **Asset kharida** (furniture, computer) — expense nahi, Fixed Assets mein jayega

### 5.3 Cash aur bank

- Kai bank account — naam, number, IFSC, opening balance
- **Din ke ant mein cash count** — kitna hona chahiye vs kitna mila, kami/zyada reason ke saath
- **Cheque register** — haath mein → bank mein jama → clear / bounce
- **Bank reconciliation** — bank statement (Excel/CSV) upload, system milayega, bachi entry haath se tick. Report: books ka balance, clear na hue cheque, bank ka balance — teeno match
- Bank charges / interest wahi screen se ek click mein post

### 5.4 Vouchers (har entry ka number)

| Type | Kab | Kahan se |
|---|---|---|
| Receipt (RV) | Fee, baaki income | Collect Fees (auto), Income form |
| Payment (PV) | Expense, salary, vendor, advance, refund | Expense form, Salary, Vendor pay |
| Contra (CV) | Cash ↔ bank, bank ↔ bank | Transfer |
| Purchase (PU) | Vendor ka bill | Inventory purchase, Vendor bill |
| Sales (SV) | Uniform/book bikri | Inventory sale counter |
| Journal (JV) | Depreciation, galti sudhaar, opening balance | Journal (sirf Accountant) |

Number har financial year mein naye sire se: `PV/2026-27/0042`. Number **`DocumentNumberService`** se (ADR-010), transaction ke andar.

### 5.5 Inventory

**Masters:** category, item (unit, size, kharid rate, bikri rate, reorder level, consumable ya wapas aane wala), unit (pcs, box = 10 pcs), store (main store, lab, sports room), vendor (Accounts ke saath share).

**Kaam:**

1. Purchase order (optional, limit ke upar Principal approve)
2. Maal aaya / purchase bill → stock badha, vendor ka udhaar Accounts mein
3. Department ya staff ko diya → stock ghata, us department ka kharcha
4. Student ko becha (uniform, book) → turant paisa, **ya student ki fee dues mein jod do**
5. Wapsi — lab/sports ka saamaan wapas; vendor ko wapas
6. Ek store se doosre store
7. Kharab / khoya / expire → reason + approval ke saath write-off
8. Physical stock count → farak dikhega, phir adjustment

**Rules:** stock ki value **weighted average cost** se; stock zero se neeche nahi ja sakta; reorder level par aate hi dashboard par alert.

**Fixed asset register** (furniture, computer, projector) alag — tag, jagah, kharid date, cost, har saal depreciation.

### 5.6 Reports

Har report: date range (aaj, ye mahina, koi bhi mahina, ye saal, custom) → total par click karke andar ki entries → PDF aur Excel.

**Accounts:** cash book, bank book, day book, roz ka collection, khaata statement, mahine ka income vs expense, 12 mahine side-by-side, fee income head aur class wise, expense category wise, salary register, PF/ESI/TDS report, vendor ka baaki (0–30 / 31–60 / 60+ din), staff advance baaki, bank reconciliation, **trial balance, Receipts & Payments, Income & Expenditure, Balance Sheet**, budget vs actual, asset register + depreciation.

**Inventory:** current stock, low stock, item ka aana-jaana (stock ledger), purchase register, issue register, sales register, department ka kharcha, write-off, closing stock ki value, 90/180 din se na hile items.

**Principal ka dashboard:** aaj cash + bank, is mahine income vs expense, fee collection vs target, is mahine ki salary, 7 din mein due vendor bill, low stock — har tile click karke poori report.

Iske upar ek poora **Analysis (charts) page** bhi hoga — §5.11.

### 5.7 Saal ka ant (year-end)

1. Saal bhar har mahina review ke baad **lock** — locked mahine mein entry nahi (unlock ka bhi record)
2. **Checklist** — bank reconcile baaki? salary approve baaki? stock count baaki? cash close baaki?
3. Adjustment — depreciation (system calculate karega), March ka bill jo April mein diya, advance kharche
4. Physical stock count → closing stock
5. Final reports auditor ke liye
6. **"Close year" button** — income/expense ka total surplus mein, baaki sab balance naye saal ki opening mein **apne aap**
7. Audit ke baad badlav chahiye to Principal saal dobara khol sakta hai, naye saal ki opening apne aap update

### 5.8 Safety

- Delete nahi, sirf cancel (§2.2)
- Edit ki history — purani aur nayi value dono
- Limit ke upar approval, salary sheet hamesha approval
- Bill/quotation/bank slip attachment — private disk, signed URL (plan §8.7)
- Salary sirf Principal aur Accountant dekh sakein

### 5.9 Pichhle saal ka vendor bill, payment is saal mein

**Seedha jawab:** bill jis saal aaya, kharcha **usi saal** ka. Baaki udhaar saal close hone par vendor ke naam **bill-wise** naye saal mein chala jata hai. Is saal sirf udhaar chukta hai, is saal ka kharcha nahi badhta.

**Example — Sharma Stationers:**

| Kab | Kya hua | Entry | Kis saal par asar |
|---|---|---|---|
| 15 Feb 2026 (FY 2025-26) | ₹40,000 ka bill aaya | PU: Dr Stationery ₹40,000 / Cr Sharma ₹40,000 | 2025-26 ka kharcha ₹40,000 |
| 20 Mar 2026 | ₹15,000 diye | PV: Dr Sharma ₹15,000 / Cr SBI ₹15,000 | — |
| 31 Mar 2026 | Saal close | Sharma ka ₹25,000 baaki → Balance Sheet mein "Vendors" | 2025-26 ki Balance Sheet |
| 1 Apr 2026 | Naya saal | Sharma ki opening ₹25,000 (Cr) **apne aap**, bill no. aur 15 Feb date ke saath | — |
| 10 May 2026 (FY 2026-27) | ₹25,000 diye | PV: Dr Sharma ₹25,000 / Cr SBI ₹25,000 | 2026-27 ke kharche par **koi asar nahi** |

**Screen par kaise dikhega:**

- "Vendor ko pay karo" mein Sharma chuno → baaki bills ki list aayegi, usme 2025-26 wala bill bhi **"Pichhla saal"** tag ke saath dikhega. Bill tick karo, amount daalo, ho gaya.
- Bill thoda-thoda kai saal tak bhi chukaya ja sakta hai. Bill tab tak "open" rahega jab tak poora na chuke.
- Ageing (kitne din purana) **bill ki asli date** se ginega, saal badalne se zero nahi hoga.
- Year-end checklist mein "open vendor bills" ki list dikhegi. Ye saal close karne se rokti nahi, sirf dikhati hai.

**Kuch khaas haalaat:**

| Haalat | Kya karein |
|---|---|
| March ka bill May mein haath aaya (pichhle saal ka bill der se mila) | Pichhla saal abhi close nahi hua → bill **asli date (March)** se pichhle saal mein daalo. Mahina lock hai to Principal unlock karega. Pichhla saal close aur audit ho chuka → is saal **"Prior period expense"** khaate mein, note ke saath |
| Pichhle saal vendor ko advance diya, maal is saal aaya | Vendor ka advance (Dr balance) bhi bill-wise aage jata hai; is saal bill aate hi advance se adjust |
| Vendor ne baaki amount chhod diya / discount diya | Settle karte waqt "Discount received" (income) — Principal approval ke saath |
| Pichhle (closed) saal ke bill mein galti | Purana bill nahi badlega. Is saal **debit note / credit note** se sudhaar |
| ERP lagne se pehle ke purane udhaar (go-live) | Opening balance **bill-wise**: har vendor ke har baaki bill ka no., date, amount. Vendor ka total = un bills ka total |

**Yahi tareeka in par bhi lagega:** March ki salary April mein di (Salary payable aage jata hai), staff ka baaki advance, aur RTE ka sarkaar se baaki paisa (§5.10). Sab ek hi mechanism: **open item bill-wise aage jata hai, saal ke saath khatam nahi hota.**

### 5.10 RTE students ki fees

**Problem:** RTE (25% quota) wale bachchon ki fees parent nahi deta, **sarkaar** deti hai — wo bhi 1, 2 ya 3 saal baad, kabhi kam, kabhi 2-3 saal ka paisa ek saath. Fixed kuch nahi.

**Abhi ERP mein kya hai:** student par `is_rte` flag pehle se hai. `fees:check` command RTE ko **concession** maan kar chalta hai. Ye do jagah galat padta hai:

- Concession matlab "school ne paisa chhod diya". Lekin RTE ka paisa chhoda nahi, **sarkaar se aana baaki hai**. Concession maanne se ye baaki paisa kahin record nahi hota, aur 3 saal baad paisa aaye to pata nahi chalta kis saal, kis bachche ka hai.
- Agar concession na do aur dues mein chhod do, to RTE bachche **defaulter list** mein aayenge, late fine lagega, parent ko galat reminder jayega.

**Hamara tareeka: fees ka "dene wala" (payer) alag.** RTE bachche ki fee ka covered hissa parent se nahi, **"Sarkaar — RTE claim"** se lena hai.

**1. Setup (ek baar)**

- Student par `is_rte` — pehle se hai
- Har Fee Head par **"RTE mein covered?"** — jaise Tuition: haan; Transport, Uniform: state ke rule ke hisaab se
- Har saal state ka **per-child rate** (sarkaar ek bachche ka kitna deti hai). Claim = covered fee aur sarkaari rate mein **jo kam ho** (RTE Act 12(2))

**2. Fees mein kya hoga**

- RTE bachche ki covered heads ki demand banegi (jaise baaki bachchon ki), phir uske barabar ek nayi entry **`rte_transfer`** — ye amount parent ki dues se hat kar **RTE claim** mein chala jayega
- Parent ko sirf non-covered hissa dikhega (jaise transport, agar covered nahi)
- RTE hisse par **kabhi** late fine nahi, defaulter list mein nahi, reminder nahi
- Sarkaari rate covered fee se kam ho, to farak **school ka nuksan** hai (parent se le nahi sakte) → "RTE shortfall" concession, reason ke saath
- Collect Fees screen par upar badge: **"RTE — sarkaari claim ₹X (status: Submitted)"**. Receipt par RTE hissa nahi aayega

**3. RTE claim register (Fees → RTE claims)**

Har academic year ka ek claim — kaun-kaun se bachche, har bachche ka amount, total.

```
Draft  →  Submitted  →  Sanctioned  →  Received (thoda / poora)  →  Closed
          (date, portal ref)  (sarkaar ne kitna maana)                 (baaki short-received)
```

Bachcha beech saal mein TC le le → uska claim amount state ke rule ke hisaab se kam (setting).

**4. Accounts mein kaise (taaki hisaab gadbad na ho)**

| Kab | Entry | Matlab |
|---|---|---|
| RTE demand bani | Dr **RTE Receivable – Govt** / Cr RTE Fee Income | Paisa kamaya, sarkaar par baaki hai |
| Sarkaar se paisa aaya (lump sum) | Dr Bank / Cr RTE Receivable — **claim-wise baant kar** | Baaki ghata |
| Sarkaar ne kam diya / claim reject | Dr RTE Claim Short Received (expense) / Cr RTE Receivable — Principal approval | Nuksan maana |
| Baad mein woh bhi mil gaya | Dr Bank / Cr RTE Recovery (other income) | — |
| Saal close | RTE Receivable Balance Sheet mein, **claim-wise** aage (§5.9 jaisa) | 2024-25: ₹3.2 lakh, 2025-26: ₹4.1 lakh — alag-alag dikhega |

**Paisa aane par ("RTE receipt" screen):** amount, date, bank, sarkaari letter ka ref → system baaki claims dikhayega (saal-wise) → letter ke hisaab se baanto. Letter mein saal na likha ho to default **sabse purana claim pehle**. 2-3 saal ka paisa ek saath aaye to bhi ek hi receipt, kai claims mein bant jayega.

**Cash basis wale school mein bhi:** fees cash basis par ho tab bhi RTE ki receivable entry **default on** rahegi. Wajah: ye 2-3 saal ka paisa hai, cash basis par books mein dikhta hi nahi aur Balance Sheet galat ho jaati hai. (Client chahe to band kar sakta hai — tab sirf claim register chalega, paisa aane par income. Ye §10 ka khula sawaal hai.)

**Reports:** RTE claim register (saal-wise), RTE baaki ki ageing (1 / 2 / 3+ saal), bachche-wise RTE, claim vs mila vs short.

**Go-live:** pichhle saalon ke baaki RTE claims opening mein **claim-wise** (saal, amount, status).

**Purana data:** jin RTE bachchon par abhi concession laga hai, unhe ek command se `rte_transfer` mein badla jayega — pehle dry-run, phir asli (task M08-38).

### 5.11 Analysis — charts, Power BI jaisa

**Maqsad:** Principal bina report padhe, **ek nazar mein** samajh le ki paisa kahan se aa raha hai, kahan ja raha hai, aur kya theek nahi chal raha. Accountant bhi wahi page dekh sake, apne kaam ke filter ke saath.

**Kaun dekhega:** Principal, Accountant, Auditor (sirf dekhna). Cashier aur Store keeper nahi. Nayi ability **`accounts.analysis`**.

**Power BI jaisa kya-kya milega:**

- **Upar filter, jo saare charts par lagein:** financial year, mahine (se–tak), "pichhle saal se compare" on/off, class aur section (**do alag dropdown**), fee head, expense category, cash/bank
- **Chart par click = baaki charts filter** — jaise "Transport" bar par click kiya to saare charts sirf transport ke ho jayein (cross-filter)
- **Drill-down:** saal → mahina → head → vouchers ki list → ek voucher. Har number ke peeche ki entry tak pahunch sakte hain
- **Upar KPI tiles:** kul income, kul kharcha, bachat (surplus), cash + bank, fee collection %, RTE ka baaki, vendors ka baaki — har tile ke neeche pichhle saal se kitna upar/neeche
- **Saved views:** apna filter set save karo ("Mahine ka review", "Transport ka hisaab") aur ek click mein kholo
- **Export:** chart ki image (PNG), uska data Excel mein, aur poora page PDF — **management meeting ke liye mahine ka PDF pack** ek click mein
- **Mobile:** Principal ke app mein main charts (sirf dekhna)

**Charts ki list:**

| # | Chart | Kis sawaal ka jawab | Chart kaisa |
|---|---|---|---|
| 1 | Income vs kharcha, mahine-wise | Kis mahine kamaya zyada, kharcha zyada | 12 mahine, do line; pichhla saal dotted |
| 2 | Bachat / ghata har mahine | Kaunse mahine ghate mein gaye | Zero ke upar-neeche bars |
| 3 | Kharcha kahan gaya | Sabse bada kharcha kaunsa | Category-wise bars, bade se chhota |
| 4 | Fee collection vs demand, class-wise | Kaunsi class ki fees sabse kam aayi | Class-wise bars + collection % |
| 5 | Fee kis mode se aayi | Cash kam ho raha hai ya UPI badh raha | Mahine-wise, cash / UPI / cheque / bank |
| 6 | Fee ka baaki — kitna purana | Kitna paisa 30 / 60 / 90+ din se atka | Ageing bars |
| 7 | Cash + bank balance | Paisa kab kam pada | Roz ki line |
| 8 | Salary ka kharcha + fee income ka kitna % | School ka sabse zaroori ratio — salary fee ka kitna kha rahi | Mahine-wise bars + % line |
| 9 | Budget vs asli kharcha | Kaunsa head budget se bahar | Head-wise bar + budget ka nishaan |
| 10 | Top 10 vendors + vendor ka baaki | Paisa sabse zyada kisko gaya, kisko dena baaki | Bars + ageing |
| 11 | RTE ka baaki, saal-wise | Sarkaar par kitne saal ka kitna baaki | 1 / 2 / 3+ saal ke bars |
| 12 | Inventory — stock ki value, department ka kharcha | Paisa store mein kitna pada hai, kaun zyada use karta | Category bars, department bars |
| 13 | Aage 3 mahine ka andaza | Agle mahino mein paisa kam to nahi padega | Aane wali fee kishtein vs salary + fixed kharche |

Pie chart nahi — bars mein chhota-bada farak saaf dikhta hai.

**Kaise banega:**

- Library: **Apache ECharts** — free (Apache 2.0), npm se Vite bundle mein, internet ke bina bhi chalega, click / drill / export sab built-in. Ek Blade component **`<x-chart>`** — sab charts isi se, design tokens ke rang, light aur dark dono
- Data **kabhi seedha `voucher_lines` se nahi** — sirf report cache tables (`rpt_ledger_balances_monthly` aur naye `rpt_` tables, plan §8.5) se, taaki page 1.5 second mein khule
- Har chart ka number wahi jo report mein — dono ek hi service (`AccountsAnalyticsService`) se, taaki chart aur report mein kabhi farak na ho
- 360px phone par charts ek ke neeche ek, page side mein scroll nahi hoga

---

## 6. Ye kaise banega (technical, simple shabdon mein)

### 6.1 Ek hi darwaza: `PostingService`

Accounts mein koi bhi entry **sirf ek service** se jayegi — `PostingService`. Fees, salary, inventory, expense form — sab isi ko call karenge. Ye service:

- check karegi ki **debit ka total = credit ka total** (nahi to entry reject)
- check karegi ki mahina **lock** to nahi
- voucher number lega (`DocumentNumberService`)
- sab kuch ek **DB transaction** mein karegi
- har entry par ek **source key** rakhegi (jaise `fee_receipt:1234:paid`), unique — taaki ek hi receipt do baar post na ho jaye (idempotent, ADR-008)

### 6.2 Naye tables (proposal — final M10-12 mein)

| Table | Kya rakhegi |
|---|---|
| `financial_years` | 2026-27, start/end date, open ya closed |
| `account_periods` | har mahina, lock hua ya nahi, kisne kiya |
| `account_settings` | cash/accrual basis, approval limit, cashier limit, petty cash float |
| `account_groups` | 5 bade group + chhote group (tree) |
| `ledgers` | har khaata — group, type (cash/bank/party/normal), bank details, `system_key` (jaise `fee_head:12`) |
| `payment_mode_ledgers` | payment mode (lookup) → kaunsa ledger |
| `vouchers` | type, number, date, party, note, status (posted/cancelled/approval pending), source key, `reversal_of_id` |
| `voucher_lines` | voucher ki har line — ledger, debit, credit, department. **Kabhi update/delete nahi** |
| `bank_clearances` | kaunsi line bank mein kab clear hui (alag table, taaki lines na badlein) |
| `bank_statement_lines` | upload kiye statement ki lines + match |
| `cheques` | cheque no., bank, amount, status |
| `cash_closings` | din ka cash count, notes ki ginti, farak |
| `vendor_profiles` | vendor ka GSTIN, PAN, TDS %, address (ledger se juda) |
| `bill_settlements` | kis payment ne kis bill ka kitna chukaya |
| `recurring_expenses` | har mahine wale kharche ka template |
| `budgets` | saal ka budget har khaate par |
| `fixed_assets` | asset tag, jagah, cost, depreciation rate, method |
| `voucher_attachments` | file (private disk) |
| `open_items` | bill-wise baaki — vendor bill, vendor advance, RTE claim, staff advance. Original voucher, date, amount, kitna chuka. **Saal se nahi bandha**, isliye saal close par apne aap aage (§5.9) |
| `rte_rates` | har academic session ka sarkaari per-child rate (class band optional) |
| `rte_claims` | har session ka claim — status, submit date, portal ref, sanctioned amount |
| `rte_claim_lines` | claim mein har bachcha — covered fee, sarkaari rate, claim amount, TC adjust |
| `rte_receipts` + `rte_receipt_allocations` | sarkaar se aaya paisa aur kis claim mein kitna baanta |

**Payroll (M16):** `salary_components`, `staff_salary_structures` (date se lagu, ADR-011), `payroll_runs` (mahina, draft/approved/paid), `payroll_lines`, `payroll_line_components`, `staff_advances`, `staff_advance_recoveries`.

**Inventory (M19):** `item_categories`, `units`, `items`, `stores`, `stock_movements` (**kabhi update/delete nahi**, stock inhi ka total), `purchase_orders` + lines, `stock_counts` + lines, `rpt_stock_balances` (tez report ke liye cache).

Sab tables par `school_id` (`BelongsToSchool`) — aur har naya model **scoping test registry** mein (plan §6.5). Paisa `decimal(12,2)`, kabhi float nahi.

### 6.3 Fees se jodna — abhi kya missing hai

Abhi `FeeCollectionService` receipt banata hai, lekin **koi event nahi fenkta** (sirf `FeeDemandsRaised` hai). Isliye pehle ye events jodne hain (task M10-17):

| Event | Kab |
|---|---|
| `FeePaymentRecorded` | `collect()` ke baad |
| `FeeReceiptCancelled` | `cancel()` ke baad |
| `FeeRefunded` | refund ke baad |
| `FeeWaived`, `FeeWrittenOff`, `FeeConcessionGranted` | sirf accrual basis ke liye |
| `FeeRteTransferred` | RTE hissa parent se hat kar claim mein gaya (§5.10) — RTE Receivable ki entry |

**Fees module mein RTE ke liye badlav (M08-37):** `FeeLedgerEntry` mein naya type `rte_transfer` (parent ka baaki ghatata hai, jaise concession, lekin concession nahi). `FeeCalculationService`, dues, defaulter list, fine accrual (`fees:accrue`) aur reminders RTE hisse ko chhodenge. `fees:check` ab RTE bachche par concession nahi, **RTE setup** (covered heads + rate) dhoondhega.

Accounts ka listener in events ko sunega aur `PostingService` se entry banayega. **Accounts kabhi fee tables ko seedha nahi chhoyega** (ADR-008).

Payroll aur Inventory bhi isi tarah events fenkenge: `PayrollPaid`, `StockPurchased`, `StockSold`, `StockWrittenOff` waghera.

### 6.4 Screens

Menu mein **Accounts** group (abhi `ready => false` hai) aur **Staff → Payroll**, aur naya **Inventory** group.

| Screen | Kya hai |
|---|---|
| Accounts dashboard | Balance, mahine ka income/expense, pending approval, due bills |
| Income / Expense / Transfer | Teen roz ke form — **`<x-drawer>` mein (aadhi screen)** |
| Day book | Saari entry, filter, cancel yahin se |
| Ledgers | Khaaton ki list, opening balance |
| Vendors | Vendor, bill, payment, statement |
| Bank | Account, statement upload, reconcile |
| Cash closing | Din ka cash count |
| Reports | §5.6 ki saari reports |
| Analysis | Charts, filters, drill-down, saved views (§5.11) |
| Year end | Checklist + close year |
| Accounts settings | Saal, numbering, limits, payment mode mapping, basis |
| Payroll | Structure, mahine ki sheet, payslip, advance |
| Inventory | Items, stores, purchase, issue, sale, count, reports |

Har screen 360 / 768 / 1280 par chalegi (ADR-018). Master (ledger, item, vendor) ka "Remove" = soft delete, laal alag button — jaise baaki ERP mein. Student ko becha (§5.5) wali screen par class aur section **do alag dropdown**.

---

## 7. Phases — kis order mein banega

```
Phase A  Neev            saal, khaate, PostingService, voucher        ← sab isi par tika hai
   │
Phase B  Roz ka kaam     income/expense/transfer form, fees se jodna, day book, cash
   │
   ├── Phase C  Udhaar + Salary   vendor, bill, payroll, advance, PF/ESI
   │
   ├── Phase D  Bank + Control    reconciliation, cheque, approval, month lock
   │
   ├── Phase F  Inventory         items, stock, purchase, issue, sale    (A+B ke baad parallel)
   │
   └── Phase G  RTE               payer alag, claim register, sarkaari paisa, receivable
   │
Phase E  Reports + Saal ka ant   books, trial balance, final accounts, budget, assets, close year
   │
Phase H  Analysis (charts)       Power BI jaisa page — E ke report cache par chalta hai
```

Phase C, D, F aur G ek saath chal sakte hain (alag-alag files, alag agents — memory "Split work across agents"). Phase E sabse aakhir mein, kyunki usko sabka data chahiye.

**Coding se pehle:** client ka sign-off on spec §15 (11 decisions) — task M10-01. Bina sign-off ke Phase A ka code nahi.

---

## 8. Task list

Status: ☐ shuru nahi · ◐ chal raha · ☑ ho gaya. Points ≈ ek developer ka ek din. Ye wahi IDs hain jo [`TASKS.md`](../../TASKS.md) mein hain — M10-01 se M10-11, M16-01 se M16-10, M19-01 se M19-07 **pehle se the**; baaki naye jode hain.

### Phase A — Neev

| ID | | Type | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|---|
| M10-01 | ☐ | Spec | Client / accountant ka sign-off — spec docx ka §15 (11 decisions) | 5 | — |
| M10-12 | ☐ | Design | Tables final karo (§6.2) + **ADR-022** (accounts financial year se chalega) `PROJECT_PLAN.md` mein | 5 | M10-01 |
| M10-13 | ☐ | Build | Financial year, mahina lock, account settings (basis, limits, petty float) | 5 | M10-12 |
| M10-02 | ☐ | Build | Account groups, ledgers, bank accounts | 8 | M10-12 |
| M10-14 | ☐ | Build | Ready chart of accounts (§4) seeder + har Fee Head ka khaata apne aap | 3 | M10-02 |
| M10-15 | ☐ | Build | Payment mode → ledger mapping | 2 | M10-02 |
| M10-03 | ☐ | Build | **`PostingService` + vouchers** — Dr = Cr check, lock check, number, source key, cancel = ulti entry, lines kabhi update/delete nahi | 8 | M10-13 |
| M10-16 | ☐ | Build | Opening balance (go-live date par journal) | 3 | M10-03 |
| M10-41 | ☐ | Build | Go-live opening **bill-wise** — vendor ke baaki bill, vendor advance, pichhle saalon ke RTE claims | 3 | M10-16, M10-40 |
| M10-36 | ☐ | Build | Abilities todna (`accounts.entry`, `.approve`, `.journal`, `.bank`, `.lock`, `.reports`, `.settings`), naye role store keeper + auditor, cashier limit | 3 | M10-03 |
| M10-37 | ☐ | Test | Scoping registry, append-only guard, har posting par Dr = Cr ka test | 3 | M10-03 |

### Phase B — Roz ka kaam

| ID | | Type | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|---|
| M10-17 | ☐ | Build | Fees mein events jodo — `FeePaymentRecorded`, `FeeReceiptCancelled`, `FeeRefunded` (+ accrual wale) | 5 | M10-03 |
| M10-04 | ☐ | Build | **Fees → Accounts listener**, idempotent | 8 | M10-17 |
| M10-18 | ☐ | Build | Accrual basis ki entries (setting on ho tab) | 5 | M10-04 |
| M10-05 | ☐ | UI | Income / Expense / Transfer form (drawer) + day book + ledger list | 8 | M10-03 |
| M10-25 | ☐ | Build | Voucher par attachment (private disk, signed URL) | 2 | M10-05 |
| M10-26 | ☐ | Build | Voucher PDF (RV/PV) + other income receipt (OR series) | 3 | M10-05 |
| M10-27 | ☐ | Build | Donation — donor PAN, 80G receipt | 3 | M10-26 |
| M10-21 | ☐ | Build | Petty cash + din ka cash closing (notes ki ginti, kami/zyada) | 5 | M10-05 |
| M10-28 | ☐ | Build | Har mahine wale kharche ka template + yaad dilana (bell) | 3 | M10-05 |
| M10-09 | ☐ | Test | Ek date range ka fee collection = Accounts ki fee income (automatic test) | 5 | M10-04 |

### Phase C — Udhaar (vendor) + Salary

| ID | | Type | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|---|
| M10-19 | ☐ | Build | Vendor (party ledger + profile), bill (PU), thoda-thoda payment, vendor par TDS | 8 | M10-05 |
| M10-20 | ☐ | UI | Vendor screen, bill, pay, vendor statement | 8 | M10-19 |
| M10-40 | ☐ | Build | **Open items bill-wise, saal ke paar** — vendor bill/advance, staff advance, RTE claim; pay screen par "Pichhla saal" tag; ageing bill ki asli date se; year-end checklist mein list (§5.9) | 5 | M10-19 |
| M10-42 | ☐ | Build | Der se mila pichhle saal ka bill — saal open ho to asli date se (unlock), close ho to "Prior period expense"; closed saal ke bill par debit/credit note; "Discount received" settlement | 3 | M10-40 |
| M10-48 | ☐ | Test | Feb mein bill → March mein thoda → saal close → May mein baaki: 2026-27 ka kharcha nahi badha, vendor opening sahi, ageing 15 Feb se | 2 | M10-40, M10-34 |
| M16-01 | ☐ | Spec | Salary structure, PF/ESI/PT/TDS rules — accountant sign-off | 8 | — |
| M16-02 | ☐ | Build | Salary structure, date se lagu (ADR-011) | 8 | M16-01 |
| M16-03 | ☐ | Build | Earnings, deductions, attendance/leave se bina-pay chhutti | 8 | M16-02 |
| M16-04 | ☐ | Build | **Mahine ki salary sheet banana** — transaction, append-only, galti par ulti entry | 13 | M16-03 |
| M16-05 | ☐ | Build | Payslip PDF, numbered | 5 | M16-04 |
| M16-06 | ☐ | UI | Salary screen — preview → approve → pay | 8 | M16-04 |
| M16-07 | ☐ | Build | Salary → Accounts listener, idempotent | 5 | M10-04 |
| M16-11 | ☐ | Build | Salary advance / loan + kisht mein katna | 5 | M16-04 |
| M16-12 | ☐ | Build | PF/ESI/PT/TDS sarkaar ko jama — payable clear + statutory report | 3 | M16-07 |
| M16-13 | ☐ | Build | Salary hold / aadhi payment | 3 | M16-07 |
| M16-14 | ☐ | Build | Bank NEFT file export | 2 | M16-06 |
| M16-15 | ☐ | API | Staff ki apni payslip mobile app mein (`docs/api.md` + mobile repo mein copy) | 3 | M16-05 |
| M16-08 | ☐ | Test | **Ek poora mahina accountant ke saath — zero farak** | 8 | M16-06 |

### Phase D — Bank + Control

| ID | | Type | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|---|
| M10-22 | ☐ | Build | Cheque register — haath mein / jama / clear / bounce; bounce par fees service se receipt cancel | 5 | M10-04 |
| M10-23 | ☐ | Build | **Bank reconciliation** — statement upload, auto-match, haath se tick, BRS, bank charge ek click | 8 | M10-05 |
| M10-24 | ☐ | Build | Approval — limit ke upar expense, cashier limit; pending voucher post nahi hota | 5 | M10-05 |

### Phase E — Reports + Saal ka ant

| ID | | Type | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|---|
| M10-29 | ☐ | Build | Report ke liye cache table `rpt_ledger_balances_monthly` (plan §8.5) | 5 | M10-03 |
| M10-06 | ☐ | UI | Cash book, bank book, day book, khaata statement, mahine ka income vs expense | 8 | M10-29 |
| M10-30 | ☐ | UI | **Trial balance, Receipts & Payments, Income & Expenditure, Balance Sheet** | 8 | M10-29 |
| M10-31 | ☐ | UI | 12 mahine side-by-side, fee income head/class wise, expense category wise, vendor ageing, staff advance baaki | 5 | M10-29 |
| M10-32 | ☐ | Build | Budget + budget vs actual | 3 | M10-29 |
| M10-33 | ☐ | Build | Fixed asset register + depreciation (system calculate kare) | 5 | M10-03 |
| M10-34 | ☐ | Build | **Year-end checklist + Close year + audit ke baad reopen** | 8 | M10-30 |
| M10-35 | ☐ | UI | Principal ka accounts dashboard | 3 | M10-30 |
| M10-07 | ☐ | Build | Saari reports ka PDF + Excel export (server par) | 3 | M10-06 |
| M10-08 | ☐ | API | `/api/v1` — accounts summary | 3 | M10-06 |
| M10-38 | ☐ | Test | Har mahine trial balance tally; close ke baad Balance Sheet = naye saal ki opening | 3 | M10-34 |
| M10-10 | ☐ | UI | Responsive pass 360 / 768 / 1280 | 3 | M10-35 |
| M10-11 | ☐ | Doc | Help content `docs/help/` mein | 2 | M10-10 |
| M10-39 | ☐ | Test | **Ek school ka ek poora mahina accountant ke saath (UAT)** | 8 | M10-34 |

### Phase F — Inventory

| ID | | Type | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|---|
| M19-15 | ☐ | Infra | License Admin mein naya module code `inventory` + `LicenseModules::MAP` | 2 | — |
| M19-01 | ☐ | Build | Item, category, unit, store, supplier | 8 | — |
| M19-02 | ☐ | Build | Purchase, issue, sale, wapsi — **stock movement append-only**, stock unhi ka total | 13 | M19-01 |
| M19-08 | ☐ | Build | Weighted average cost, stock zero se neeche nahi, reorder level | 5 | M19-02 |
| M19-09 | ☐ | Build | Purchase order + approval + maal aaya (PU voucher) | 8 | M19-02 |
| M19-10 | ☐ | Build | Store se store, department/staff ko issue (us department ka kharcha) | 3 | M19-02 |
| M19-11 | ☐ | Build | Student ko bikri — turant paisa (SV) ya fee dues mein jodna | 8 | M19-02 |
| M19-12 | ☐ | Build | Physical stock count + write-off approval ke saath | 5 | M19-02 |
| M19-03 | ☐ | Build | Inventory → Accounts listener | 5 | M10-04 |
| M19-04 | ☐ | UI | Stock screens — entry, stock register, low stock | 8 | M19-02 |
| M19-13 | ☐ | UI | Inventory reports (§5.6 ki list) | 8 | M19-04 |
| M19-14 | ☐ | API | `/api/v1` — stock, low stock | 2 | M19-04 |
| M19-05 | ☐ | Test | Movements ka total = dikhaya gaya stock | 3 | M19-02 |
| M19-06 | ☐ | UI | Responsive pass | 3 | M19-04 |
| M19-07 | ☐ | Doc | Help content | 2 | M19-06 |

### Phase G — RTE

| ID | | Type | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|---|
| M08-36 | ☐ | Spec | RTE rules ka sign-off — kaunse heads covered, sarkaari rate, shortfall kaun uthayega, beech saal TC, receivable on/off — `docs/rules/fees.md` mein naya section | 3 | — |
| M08-37 | ☐ | Build | Fee Head par "RTE covered", `rte_rates`, naya ledger type `rte_transfer`; dues / defaulter / fine / reminder se RTE hissa bahar; `fees:check` update; `FeeRteTransferred` event | 8 | M08-36 |
| M08-38 | ☐ | Build | Purane RTE concession grants ko `rte_transfer` mein badalne ka command — dry-run pehle | 3 | M08-37 |
| M08-39 | ☐ | UI | Collect Fees + student fee record par RTE badge, sarkaari hissa alag | 3 | M08-37 |
| M10-43 | ☐ | Build | RTE claim register — har session ka claim, bachche-wise lines, status (Draft → Submitted → Sanctioned → Received → Closed), TC adjust | 8 | M08-37 |
| M10-44 | ☐ | UI | RTE claims screen + "RTE receipt" (lump sum ko claims mein baantna, default sabse purana pehle) | 8 | M10-43 |
| M10-45 | ☐ | Build | RTE ki accounts entries — receivable, paisa aaya, short received (approval), baad mein recovery; claim-wise open items | 5 | M10-43, M10-40 |
| M10-46 | ☐ | UI | RTE reports — claim register, ageing 1 / 2 / 3+ saal, bachche-wise, claim vs mila vs short | 3 | M10-45 |
| M10-47 | ☐ | Test | 3 saal ke claims, ek lump sum 2 saal ka, ek short, beech mein saal close → har saal ka receivable aur income sahi | 3 | M10-45, M10-34 |

### Phase H — Analysis (charts)

| ID | | Type | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|---|
| M10-49 | ☐ | Design | Charts ki list, filters, drill-down ka raasta — Principal ke saath mockup par approve (designer agent) | 3 | M10-01 |
| M10-50 | ☐ | Build | Apache ECharts setup — `<x-chart>` component, design tokens, light/dark, responsive, PNG export | 5 | M10-49 |
| M10-51 | ☐ | Build | `AccountsAnalyticsService` — har chart ka data report cache se, filters, pichhle saal se compare; zaroori naye `rpt_` tables; ability `accounts.analysis` | 8 | M10-29, M10-50 |
| M10-52 | ☐ | UI | Analysis page — KPI tiles, filters, cross-filter, drill-down vouchers tak | 8 | M10-51 |
| M10-53 | ☐ | UI | Accounts charts 1–9 (§5.11) | 8 | M10-52 |
| M10-54 | ☐ | UI | Vendor, RTE, inventory charts (10–12) + aage 3 mahine ka andaza (13) | 5 | M10-52, M10-45, M19-13 |
| M10-55 | ☐ | Build | Saved views + mahine ka management PDF pack | 3 | M10-53 |
| M10-56 | ☐ | API | `/api/v1` analysis — Principal ke app ke liye main charts (`docs/api.md` + mobile repo mein copy) | 3 | M10-51 |
| M10-57 | ☐ | Test | Har chart ka total = report ka total; ek saal ke data par page 1.5 second ke andar | 3 | M10-53 |

### Kitna kaam hai (andaza)

| Phase | Points |
|---|---|
| A — Neev | 48 |
| B — Roz ka kaam | 47 |
| C — Vendor + Salary | 105 |
| D — Bank + Control | 18 |
| E — Reports + Saal ka ant | 67 |
| F — Inventory | 83 |
| G — RTE | 44 |
| H — Analysis (charts) | 46 |
| **Total** | **458** |

Points andaza hain, waada nahi (TASKS.md ka rule).

---

## 9. Kab maanenge ki ho gaya (exit gate)

- Ek mahine ka fee collection aur Accounts ki fee income **bilkul barabar** — automatic test se, haath se tally nahi
- Har mahine trial balance tally; ek bhi voucher jisme Dr ≠ Cr ho, ban hi na sake
- Ek receipt ka event 5 baar aaye to bhi **entry ek hi** bane
- Ek poora mahina salary accountant ke saath — zero farak
- Saal close karo → Balance Sheet = naye saal ki opening
- Stock movements ka total = report ka stock
- Pichhle saal ka bill is saal chukaya → is saal ka kharcha nahi badha, vendor ka baaki sahi
- Har chart ka number = report ka number (automatic test), aur Analysis page 1.5 second mein khule
- RTE: har claim ka baaki = claim − mila − short; ek bhi RTE bachcha defaulter list mein nahi; 3 saal baad paisa aaye to sahi saal ke claim mein jaye
- Accountant ke saath ek poora mahina real data par UAT

---

## 10. Abhi khule sawaal

Ye client ke sign-off (M10-01) mein band honge:

1. Financial year April–March hi? (default: haan)
2. Fees cash basis ya accrual? (default: cash) — doc par comment bhi khula hai
3. Approval limit ₹10,000, cashier limit ₹2,000, petty cash ₹5,000?
4. Bina-pay chhutti salary se apne aap kate?
5. Uniform/book ki bikri fee dues mein jud sake?
6. Go-live kis date se — opening balance usi date ke?
7. RTE: kaunse Fee Heads sarkaar cover karti hai? (default: sirf Tuition)
8. RTE: sarkaari rate fee se kam ho to farak school uthayega? (default: haan, "RTE shortfall" concession)
9. RTE receivable cash basis school mein bhi on rahe? (default: haan)
10. RTE bachcha beech saal TC le to claim kaise kam ho? (state ka rule — client batayega)
11. Pichhle saal ka bill der se mile aur saal close ho chuka ho — saal reopen karein ya "Prior period expense"? (default: audit se pehle reopen, baad mein prior period)
12. Analysis page mein §5.11 ke 13 charts theek hain, ya Principal kuch aur dekhna chahte hain? (M10-49 mein mockup par final)
