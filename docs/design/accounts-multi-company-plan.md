# Accounts — Multi-company (do school, ek ERP) plan

**Status:** ban gaya (2026-11-18, owner: "build karo") — baaki kaam §11 changelog ki aakhri entry mein.
**Date:** 2026-11-18 · Ye file update hoti rahegi; har faisla §11 changelog mein.
**Kis par based:** aaj ka Accounts code (`app/Models/Accounts` 22 models, `app/Services/Accounts` 28 services, `app/Livewire/Accounts` 20 screens, `app/Listeners/Accounts` 5 posters), [`accounts-contract.md`](accounts-contract.md), [`accounts-tally-plan.md`](accounts-tally-plan.md), ADR-012 (`PROJECT_PLAN.md`), `students.board_id` (2026-10-05), fee charts per student (2026-11-01).

---

## 1. Concept (owner, 2026-11-18)

Do school ek ERP mein **mile hue** hain — students ek saath, lekin kuch **CBSE** ke, kuch **RBSE** ke. Dono ka **fee structure alag**, aur dono ke **accounts bhi alag** chahiye.

Tareeka: har school = Accounts mein ek **Company** (Tally jaisa). Har company ki apni books (ledger, cash, bank, voucher number, Day Book, Balance Sheet, I&E, financial year). Student ki fees **apne aap** uski company ki books mein jaati hai.

**Niyam (owner):** receipt number, letterhead, bank, board badalna, staff salary, access — **sab school khud tay kare**. ERP mein har cheez ka option ho, koi ek tareeka thopa na jaye (§5).

---

## 2. Aaj ERP mein kya hai

| Cheez | Aaj | Is plan mein |
|---|---|---|
| Board har student par | `students.board_id` (lookup), school ke boards `school_boards` mein | Company tay karne ka default raasta (§4.1) |
| Alag fee structure | Fee charts, har student par `fee_chart_id` | Waise hi — CBSE ka chart, RBSE ka chart. Fees mein naya kuch nahi |
| Receipt | Har receipt ek student ki | Isliye receipt kabhi do company mein nahi bantegi |
| Accounts | Ek hi books — sab `school_id` se scoped (`BelongsToSchool`) | Har accounts table par `company_id` |
| `schools` table | ERP pehli row ko hi school maanta hai (`School::first()`) | Company ke liye school ki row **nahi** — alag `account_companies` table |
| Numbering | `document_sequences (school_id, series, session_key)` | Voucher: FY company ka, to counter apne aap alag. Receipt: §5.1 |
| Posters | Fees, LWTC, RTE, Payroll, Store → events → `PostingService` | Student / staff / entry ki company mein post |
| Ledger id rakhne wale bahar ke tables | `fee_receipts` / `lwtc_receipts.deposit_ledger_id`, payroll, salary components, item categories, purchase orders, stock entries | Dropdown sirf us company ke ledger |
| Board kahin dikhta nahi | memory "Board entered, never shown" | Lists / reports mein **company ka naam** dikhega, board nahi |

---

## 3. Data

### 3.1 `account_companies`
`school_id` · `name`, `short_name` · address, phone, email, logo · `pan`, `registration_no`, `reg_12a`, `reg_80g` · `books_from` · `is_default` (ek hi — jahan purana data aur bina-company wali entry jaati hai) · `is_active`, `alive`, `deleted_at` (voucher wali company delete nahi, sirf band) · `sort_order`.

### 3.2 Har accounts table par `company_id`
22 tables (`ACCOUNTS_MODELS`) par `company_id` FK, NOT NULL. Unique keys `(school_id, …)` → `(company_id, …)`: voucher number, source_key, ledger / group `system_key` aur naam, FY, month lock, settings, budgets, asset tag, donation receipt, cash closing, cheque.

### 3.3 Company access
`account_company_user (company_id, user_id)` — §5.6.

### 3.4 Purana data
Ab tak ka sab **default company** (school ka naam) mein. Migration resumable; live par `accounts-multi-company-update.sql` (memory "Live DB + licence: update only"). Amount koi nahi badlega. Test: pehle / baad har ledger balance, Trial Balance, Balance Sheet same.

---

## 4. Student → Company

### 4.1 Company kaise tay ho — setting (school chune)

| Option | Kya |
|---|---|
| **Board se** (default) | Setting: CBSE → Company 1, RBSE → Company 2. Student ka board hi company |
| Fee chart se | Setting: har fee chart → company |
| Har student par haath se | Student form par "School / Company" dropdown |

Setting Accounts › Setup › Companies par. Jo student kisi company se na jude (board ka mapping nahi) → default company, aur Fees setup par warning "12 students ki company tay nahi".

### 4.2 Posting
`FeePoster`, `LwtcPoster`, `RtePoster` student ki company nikaal kar `AccountsContext::forCompany($id, fn)` ke andar post karte hain. Late fee, transport, previous year dues, concession, refund, receipt cancel — sab us company mein. Cancel / reversal hamesha **wahi company** jahan original voucher hai (voucher par likhi company se, student ki aaj ki company se nahi).

### 4.3 Collect fees
Deposit (cash / bank) dropdown sirf student ki company ke ledger. Screen par upar chhota chip: company ka short name.

### 4.4 Fees reports
Collection, dues, day-wise, head-wise reports par **"School" filter** (company ka naam: Company 1 / Company 2 / Sab). Board ka naam nahi.

---

## 5. School ke apne faisle (sab options)

### 5.1 Receipt number
Setting per company:
- **Ek hi series** (dono school ek counter) — ya
- **Apni series** — company ka prefix (jaise `CB/`, `RB/`), counter alag (`document_sequences` ki series mein company)

Badalna sirf naye session se (beech saal mein number na takrayein); purani receipts ke number nahi badlenge.

### 5.2 Receipt / print ka letterhead
Per company:
- **School ka letterhead** (aaj wala) — ya
- **Apna letterhead** — company ka naam, address, logo, phone, reg. no.

Fee receipt, LWTC receipt, donation receipt, voucher print, accounts PDF / Excel — student / voucher ki company ka letterhead.

### 5.3 Bank
- Har company apne bank / cash ledger banaye
- Dono school ek hi bank account use karte hain to dono company mein us account ka ledger ban sakta hai (same account no. par sirf soochna, roka nahi). Books phir bhi alag
- Payment mode → ledger mapping (`payment_mode_ledgers`) per company — UPI ka paisa Company 1 mein HDFC, Company 2 mein SBI, jo school chune

### 5.4 Student ka board / company badla
Setting per school, badalte waqt drawer mein confirm:
- **Aage se nayi company** (default) — purani receipts purani company mein; nayi receipts nayi mein; "Kis date se?" (default aaj)
- **Is session ki receipts bhi nayi company mein le jao** — purani company mein reversal, nayi mein wahi receipt (dono taraf transfer voucher, narration mein reason). Locked mahina ho to mana
- Har badlav ka log: kisne, kab, kaunsi company se kaunsi

### 5.5 Staff salary
Staff form par:
- **Ek company** (default: default company) — ya
- **Baant kar** — % mein (60% CBSE / 40% RBSE); total 100% zaroori

Payroll posting usi hisaab se har company mein alag voucher; PF / ESI / TDS payable bhi usi anupaat mein. Salary paid-through ledger har company ka apna. Store ki kharid / issue par company chuni jaye (default: default company).

### 5.6 Kaun kya dekhe
- User form par "Accounts companies" ticks — accountant, auditor, principal ko jitni company school de
- Super admin / admin: **hamesha sab companies, koi limit nahi** (owner, 2026-11-18)
- Companies setup aur §4.1 / §5 ki saari settings **sirf admin aur principal** badal sakte hain — naya ability `accounts.companies` (admin + principal ko; accountant ko nahi)
- Fees screens par setting: "Cashier sab students ki fees le" (default) ya "sirf apni company ke students" (do alag counter wale school ke liye)

---

## 6. Accounts screens

| Kahan | Kya |
|---|---|
| Accounts › Setup › **Companies** | Banao / badlo / band; default ka badge; §4.1 aur §5 ki settings yahin (drawer — memory "Drawers fill up to the sidebar") |
| **Company badlo** | Gateway aur har Accounts page ke upar company ka naam (bada chip); click ya Alt+F3 → list. User ki pichhli chuni company yaad |
| Nayi company | Chart: "School wala chart" (default) ya "Sirf Tally 28 groups"; opening balance Opening Balances screen se |
| **Dono milakar** (Tally "Group Company") | Kai company chuno → Balance Sheet / I&E / Trial Balance, har company ka column + total. Sirf padhna |
| Dashboard / mobile app / chatbot | Dashboard par **Company filter** — company chuno, uske hisaab se accounts aur fees figures badlein (owner, 2026-11-18). Filter mein sirf user ki access wali companies. Mobile app / chatbot: wahi niyam |
| **Licence** | **Koi badlav nahi** — ek ERP, ek licence, jaisa aaj hai (owner, 2026-11-18). Multi-company Accounts ka hissa hai; koi naya module switch nahi, company ki ginti ki koi limit nahi. Accounts jis licence module ke neeche hai (fees), wahi |

---

## 7. Code kaise badlega

- **`AccountsContext`** (`SchoolContext` jaisa): `companyId()` = Accounts screen par user ki chuni company (access check), warna default. `forCompany($id, fn)` posters / commands ke liye. Accounts ke bahar ke screens kabhi user ki chuni company par nahi chalte — har posting company **khud batati** hai
- **Trait `BelongsToCompany`** — `BelongsToSchool` ke saath; global scope `company_id`; `withoutGlobalScopes()` par `// scope-exempt:`
- **`PostingService`, `FinancialYearService`, `ChartOfAccountsService`** — company par; chart cache key company ke saath; `fee_head:<id>` ledger har company mein apna
- **Reports / balances** — 42 raw `school_id` aur 24 `DB::table / join / selectRaw` jagah par `company_id`
- **`StudentCompanyResolver`** — §4.1 ki setting se student → company; ek hi jagah, posters, Collect fees aur reports sab isi se
- **Receipt numbering, letterhead** — company setting se (§5.1, §5.2)
- **Payroll** — staff ka company split (§5.5) poster mein

---

## 8. Jo nahi badlega

- Sab entry `PostingService` se, Dr = Cr, append-only, Alter = cancel + naya, FY April–March
- Fee charts, fee groups, Collect fees ka flow (memory "Collect: typed and confirmed", "Collect fees in order") waise hi
- Board lists / prints mein nahi dikhega — sirf company ka naam
- Licence domain se bandha, company se nahi

---

## 9. Phases aur tasks

```
MC1  Data + context          companies, company_id 22 tables, backfill, keys, AccountsContext, trait, update SQL
MC2  Student → company       resolver + setting (board / chart / haath se), posters, Collect fees dropdown, board badalna
MC3  School ke options       receipt series, letterhead, bank mapping, staff split, fees "School" filter, cashier limit
MC4  Accounts screens        Companies setup, switcher, access, prints, reports company se
MC5  Dono milakar            consolidated BS / I&E / TB
```

Status: ☐ shuru nahi · ◐ chal raha · ☑ ho gaya. IDs M10-86 se aage — TASKS.md mein plan approve hone par.

| ID | | Kaam | Pts | Pehle |
|---|---|---|---|---|
| M10-86 | ☑ | `account_companies`, `account_company_user`, default company backfill | 3 | — |
| M10-87 | ☑ | 22 tables par `company_id`, unique keys swap (resumable) + live update SQL | 5 | M10-86 |
| M10-88 | ☑ | `AccountsContext`, `BelongsToCompany`, `forCompany()` | 3 | M10-86 |
| M10-89 | ☑ | `PostingService`, FY, chart company par | 5 | M10-88 |
| M10-90 | ☑ | Reports / balances / day book / BRS / outstandings — har raw query mein company | 8 | M10-88 |
| M10-91 | ☑ | `StudentCompanyResolver` + setting (board / chart / haath se), student form field | 3 | M10-88 |
| M10-92 | ☑ | Fee / LWTC / RTE posters student ki company se; reversal original ki company mein | 3 | M10-89, M10-91 |
| M10-93 | ☑ | Board / company badalna — dono option, transfer voucher, log | 5 | M10-92 |
| M10-94 | ☑ | Collect fees deposit dropdown + company chip; payment mode mapping per company | 2 | M10-92 |
| M10-95 | ☑ | Receipt series per company (ek / apni, prefix, naye session se) | 3 | M10-91 |
| M10-96 | ☑ | Letterhead per company — saari receipts, voucher, accounts PDF / Excel | 3 | M10-86 |
| M10-97 | ☑ | Fees reports par "School" filter; cashier "sirf apni company" setting | 3 | M10-91 |
| M10-98 | ☑ | Staff company / % split, payroll aur statutory posting split; store entry par company | 5 | M10-89 |
| M10-99 | ☑ | Companies setup screen, switcher, header chip, Alt+F3, user access ticks | 5 | M10-89 |
| M10-100 | ☑ | Tests: scoping registry company; CBSE receipt Company 1, RBSE Company 2; cancel original company mein; series alag / ek; staff split; migration se pehle / baad balance same | 5 | M10-92..99 |
| M10-101 | ☑ | Consolidated BS / I&E / TB | 5 | M10-100 |
| M10-102 | ◐ | docs: accounts-contract.md, help pages, chatbot topic, user guide | 2 | M10-100 |
| M10-103 | ☑ | Dashboard Company filter (web + API + chatbot) | 3 | M10-90 |
| M10-104 | ☑ | `accounts.companies` ability — admin + principal (Settings › Permissions par bhi) | 1 | M10-99 |

**Andaza:** ≈ 72 pts. Andaza hai, waada nahi.

---

## 10. Khule sawaal

**Koi sawaal baaki nahi.** Owner ke jawab (2026-11-18):

- Receipt number, letterhead, bank, board badalna, staff, access — **sab school tay kare** → §5 mein har ek ka option, default ke saath
- Settings kaun badle → **admin aur principal** (§5.6)
- Admin par company limit → **nahi**, admin hamesha sab dekhe (§5.6)
- Dashboard → **Company filter**, figures us company ke hisaab se (§6)
- Licence → **single hi rahega, jaisa aaj hai** — koi naya module switch nahi (§6)

---

## 11. Changelog

| Date | Kya badla |
|---|---|
| 2026-11-18 | Pehla draft — sirf alag books (manual) wali soch |
| 2026-11-18 | Owner: do school mile hue, CBSE + RBSE students, fees alag, accounts alag → student ki company board se (option: chart / haath se). Q1–Q6 ke jawab "school tay kare" → §5 mein har cheez ka option |
| 2026-11-18 | Owner: settings admin + principal; admin par koi limit nahi; Dashboard par Company filter; licence switch haan. M10-103, M10-104 jode. Sab sawaal band — build owner ke "build karo" par |
| 2026-11-18 | Owner: "ERP licence single hi rahega jaisa abhi hai" — licence module switch hataya; M10-104 sirf ability |
| 2026-11-18 | **Build — M10-86..101, 103, 104 ☑.** Wave 1 (neev) ek agent, phir wave 2 chaar agent saath (Reports, Fees, Payroll + Store, Screens). 19 migrations (`2026_11_18_*`), dev `sbm_db` par chal gayi — 82 ledger balance, TB 25,118 = 25,118, BS pehle = baad. Live: `database/accounts-multi-company-update.sql` (koi DROP TABLE / TRUNCATE / DELETE FROM nahi; naye DB par asli import abhi nahi kiya — staging copy par ek baar chalana). Tests: MultiCompany 14, MultiCompanyReports 13, Consolidated 8, MultiCompanyFees 23, MultiCompanyPayroll 14, MultiCompanyStore 6, Companies/Switcher/Ticks/Letterhead/DashboardFilter 26, MultiCompanyLedgers 4, ReportMemo 3 + jude hue purane tests sab pass. Raste mein mile bug theek: Ledgers screen ka naam-unique check company se, report service ki ledger/group memory company badalne par dobara, Company B ka voucher print 404 (route binding se pehle company), LWTC receipt ka voucher link. Contract §9–§10 mein deviations |
| 2026-11-18 | **Baaki (◐ / ☐):** (1) 360 / 768 / 1280 par aankh se dekhna — company chip, picker, refusal panel, Collect fees chip, School filter, board-change box, staff "Salary booked in", pay drawer, store dropdown (dev mein ek hi company hai; ek demo DB par do company bana kar Dusk); (2) live SQL ka naye DB par asli import; (3) fee chart mode mein class ka chart badalne par purani receipts nahi khiskti (nayi sahi company mein); (4) Orders / Vendors list filter sirf default company; (5) advance ke baad % badla to advance aur vasooli alag school mein ja sakti hai (documented); (6) help pages + user guide (M10-102) |
| 2026-11-18 | **Screen check (owner: ".env wala DB use karo") — `sbm_db` on :8001.** Dev par doosri company "St. Joseph's Public School (RBSE)" (short RBSE) banayi; CBSE → company 1, RBSE → company 2 (171 students bina board → default). 12 screens 360 / 768 / 1280: Gateway + chip, picker, Companies, Consolidated, Collect fees (RBSE student, chip), Fee collection report + Fee dues School filter, student edit, staff Salary step (School dropdown), staff Login access (company ticks), Stock in (School accounts), Dashboard (Company filter) — sab render, koi sideways scroll nahi (Fee dues 768 par table apne box mein scroll hoti hai, page nahi). Mila: default company ka short name school code "10534" hai — chip par "COMPANY 10534" (Companies screen sujhav deta hai; naam school badle). Dekha nahi: board-change box (asli student ka board badalna padta), salary pay drawer (dev mein koi payroll run nahi). Guide popovers kai jagah form ke upar aate hain (doosre session ka guide feature) |
