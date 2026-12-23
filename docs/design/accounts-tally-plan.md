# Accounts — Tally jaanne wale Accountant ke liye plan

**Status:** plan (proposal). Abhi koi code nahi badla.
**Date:** 2026-10-14 · **Ye file update hoti rahegi** — har decision aur har task ka status yahin badlega, neeche §9 changelog mein entry ke saath.
**Kis par based:**
- Abhi bana hua Accounts module (code: `app/Services/Accounts`, `app/Livewire/Accounts`) — purana plan [`accounts-module.md`](accounts-module.md) ab history hai, uske zyada tar tasks ban chuke hain
- Tally ke 28 predefined groups + common ledger heads ki list (owner ne di, §3.1)
- Tally se comparison (2026-10-14): kya hai, kya missing hai

---

## 1. Ek line mein

Accounts module **sirf Accountant ke hisaab se** banega — aur accountant woh hai jo **Tally jaanta hai** (India mein accounting ka standard yahi hai). Koi "simple mode" nahi, koi do raaste nahi.

Accountant ko kuch naya seekhna na pade — **jo Tally mein karta hai, wahi yahan kare.** Tally ke groups, Tally ke shabd (Voucher, Payment, Receipt, Contra, Journal, Dr/Cr, Sundry Creditors), keyboard se entry, Tally jaisi reports.

---

## 2. Accounts screens kaise honge (sab ke liye ek hi)

| | Aaj | Naya |
|---|---|---|
| Entry | Income / Expense / Transfer form (drawer) | **Voucher entry** screen — Payment / Receipt / Contra / Journal, F4–F9 se (§4.2) |
| Shabd | Income, Expense, Transfer, Vendor, "Debit/Credit" chhupa hua | Tally ke shabd: Voucher, Payment, Receipt, Contra, Journal, Sundry Creditors, Dr/Cr |
| Balance | `₹12,500` | `12,500.00 Dr` / `Cr` |
| Groups | School wale group (Fee income, Running expenses…) | Tally ke 15 primary group → uske andar school wale sub-group |
| Reports | Aaj jaisi | Tally format: Balance Sheet do taraf, Group Summary, Enter se andar, Esc se bahar (§4.5) |

**Rules:**
- Data aur posting nahi badlenge — sirf screens aur shabd Tally jaise
- Accounts screens accountant / auditor / principal ke liye hain. **Clerk ki `accounts.entry` ability** (aaj chhota cash expense daal sakta hai) — rakhni hai ya hatani hai, §8 q5
- Fees collect karna (Fees module) waisa hi rahega — wo accounts screen nahi hai, wahan se entry apne aap Accounts mein jaati hai
- Purana rule "Accounts mein Dr/Cr, voucher, contra, journal mat likho" (2026-10-11) **ab lagu nahi** — owner, 2026-10-14

---

## 3. Chart of accounts — Tally ke 28 groups par

### 3.1 Owner ki di hui Tally list ka kya use hoga

| Use | Kahan |
|---|---|
| **1. Group tree ki neev** — 15 primary + 13 sub-group, naam bilkul Tally jaise | `account_groups` seed + existing school ke liye update SQL (§3.5) |
| **2. Direct / Indirect ka farak** — Income & Expenditure mein pehle "Direct" hissa, phir "Indirect" (Tally ka Trading + P&L) | Group par naya flag `affects_gross` (§3.4) |
| **3. Tally import / export ki chaabi** — Tally XML mein group ka naam hi pehchaan hai | Har group par `tally_name` (§4.10) |
| **4. Naya ledger banate waqt madad** — "Office Rent" likho to system group suggest kare (Indirect Expenses) | Ledger form ka suggestion, list table se (hard-coded nahi — memory "Dropdowns come from tables") |
| **5. Suspense ka rule** — samajh na aaye to Suspense A/c, baad mein sahi jagah | Year-end checklist: Suspense ka balance zero nahi to warning |

**Jo school ke kaam ka nahi (seed nahi karenge):** Owner's/Partner's Capital, Drawings, Freight Inward, Carriage Inward, Wages, Factory Rent, Power & Fuel, Job Work Income, Dividend, Preliminary Expenses. Group (jaise Investments, Branch / Divisions, Misc. Expenses (Asset)) **khaali rahenge** lekin dikhenge — accountant ko poora Tally tree milna chahiye.

### 3.2 Groups ka naya tree

Moti line = Tally ka group (naam fix, delete nahi). *Tirchha* = school ka sub-group (aaj wala, naam badal sakte hain).

| Tally primary group | Nature | Uske andar |
|---|---|---|
| **Capital Account** | Fund | **Reserves & Surplus** |
| **Loans (Liability)** | Liability | **Bank OD A/c**, **Secured Loans**, **Unsecured Loans** |
| **Current Liabilities** | Liability | **Duties & Taxes**, **Provisions**, **Sundry Creditors** |
| **Suspense A/c** | Liability | — |
| **Branch / Divisions** | Liability | — (khaali) |
| **Fixed Assets** | Asset | — |
| **Investments** | Asset | — (khaali; FD yahan) |
| **Current Assets** | Asset | **Bank Accounts**, **Cash-in-Hand**, **Deposits (Asset)**, **Loans & Advances (Asset)**, **Stock-in-Hand**, **Sundry Debtors** |
| **Misc. Expenses (Asset)** | Asset | — (khaali) |
| **Sales Accounts** | Income | *Store sales* |
| **Direct Incomes** | Income | *Fee income* |
| **Indirect Incomes** | Income | *Other income* |
| **Purchase Accounts** | Expense | — (khaali; store ki kharid stock mein jaati hai) |
| **Direct Expenses** | Expense | *Store expenses* (cost of goods sold) |
| **Indirect Expenses** | Expense | *Staff expenses*, *Running expenses*, *Academic expenses*, *Transport expenses*, *Administrative expenses* |

Aaj ke top-level groups **Income / Expenses / Assets / Liabilities** hata diye jayenge (inme koi ledger nahi hai) — Tally mein bhi ye group nahi hote, sirf nature hoti hai.

### 3.3 Aaj ke ledgers kahan jayenge

| Aaj ka group → ledgers | Tally group |
|---|---|
| Fee income → har Fee Head, RTE fee income | Direct Incomes › *Fee income* |
| Other income → late fine, form sale, bank interest, donations, rent received, scrap sale, discount received, misc income, cash excess | Indirect Incomes › *Other income* |
| Other income → uniform and book sale | Sales Accounts › *Store sales* |
| Staff / Running / Academic / Transport / Administrative expenses → sab ledgers | Indirect Expenses › wahi sub-group |
| Store expenses → stores consumed, stock damaged, count difference | Indirect Expenses › *Store expenses* |
| Store expenses → cost of store goods sold | Direct Expenses |
| Fixed assets → building, furniture, computers, lab equipment, vehicles | Fixed Assets |
| Current assets → staff advances | Loans & Advances (Asset) |
| Current assets → stock | Stock-in-Hand |
| Current assets → RTE receivable - Govt | Sundry Debtors |
| Cash in hand → cash, petty cash | Cash-in-Hand |
| Bank accounts → har bank | Bank Accounts |
| Current liabilities → PF / ESI / TDS / PT payable | Duties & Taxes |
| Current liabilities → salary payable | Provisions |
| Current liabilities → fees received in advance, caution money | Current Liabilities (seedha) |
| Current liabilities → suspense | Suspense A/c |
| Vendors → har vendor (party ledger) | Sundry Creditors |
| Loans → vehicle loan, building loan | Secured Loans |
| Capital and funds → capital fund, building fund | Capital Account |
| Capital and funds → surplus | Reserves & Surplus |
| Capital and funds → opening balance difference | Suspense A/c (Tally ise "Difference in opening balances" kehta hai) |

**Naye ledgers (seed):** Audit fees payable (Provisions), Electricity / security deposit (Deposits (Asset)), Prepaid expenses + TDS receivable + Advance to vendors (Loans & Advances (Asset)), Interest paid (Indirect Expenses), Bank OD (Bank OD A/c — sirf agar school ka OD hai, warna nahi).

### 3.4 Group par naye field

| Field | Kya |
|---|---|
| `tally_name` | Tally ka asli naam — import/export isi se. School ke sub-group par khaali |
| `affects_gross` | Direct Incomes / Direct Expenses / Sales / Purchase par `true` — I&E ka pehla hissa |
| `is_primary` | Tally ke 28 group — rename/delete nahi, sirf school ke sub-group badlenge |

Nature waise hi rahenge (`asset / liability / income / expense / fund`) — reports nature par chalti hain, isliye kuch nahi tootega.

### 3.4a Rishta hamesha id se, naam se kabhi nahi (owner, 2026-10-14)

Group → sub-group → ledger ka rishta **sirf id se**: `account_groups.parent_id` aur `ledgers.account_group_id` (dono foreign key). Naam sirf dikhane ke liye hai.

**Aaj ka code check kiya (2026-10-14) — sahi hai:**
- Dono columns foreign key hain (`2026_10_02_130000_create_account_groups_table.php`, ledgers migration)
- Code group / ledger ko `system_key` ya id se dhoondhta hai (jaise `ChartOfAccountsService:261` — `system_key = 'funds'`)
- `where('name', …)` sirf teen kaam mein hai, rishta banane mein kahin nahi: naam do baar na ho (`VendorService:837`, `BankAccounts:149`, `SupplierBill:195`, `ChartOfAccountsService:447`), search (`Ledgers:313`, `Vendors:481`), aur demo command mein "naam abhi default hai kya" check (`InstallAccounts:48` — ledger `system_key` se hi milta hai)

**Is plan mein iska matlab:**
- Group ka naam badalna (jaise "Vendors" → "Sundry Creditors") sirf `name` column badalta hai — koi ledger, voucher ya report nahi hilti
- Update SQL (§3.5) mein parent id **`system_key` se nikaala jayega** (`SET parent_id = (SELECT id … WHERE system_key = 'current_liabilities')`), naam se kabhi nahi
- Code mein koi naya `where('name', …)` group ya ledger dhoondhne ke liye nahi — `system_key` ya id hi
- `tally_name` sirf **Tally XML ki seema par** (import / export) — import par naam se group mila to us group ki **id** save hogi; aage sab id se
- Test (M10-62 mein): kisi group ka naam badlo → har ledger ka group, balance aur Balance Sheet same

### 3.5 Pehle se chal rahe school (live DB)

- **Koi voucher, koi line nahi badlegi.** Sirf `account_groups` mein naye groups bante hain aur purane groups/ledgers ka `parent_id` / `account_group_id` badalta hai
- Update SQL (memory "Live DB + licence: update only") — `INSERT IGNORE` aur `UPDATE ... WHERE system_key = ...`, koi DROP/DELETE nahi. Purane 4 top-level group soft delete
- School ne apna group / ledger banaya hai to wo jahan tha wahan ke naye parent ke neeche chala jayega. Accountant ke liye ek **"Group check"** list: "ye 3 ledger aapne banaye the, sahi Tally group mein hain?"
- Pehle check: `system_key` se kaunse group code mein use hote hain (`fee_income`, `funds`, `bank_accounts`, `vendors`, `cash_in_hand`…) — sab ke key wahi rahenge

---

## 4. Accountant ko kya-kya milega

### 4.1 Accountant desk (Tally ka "Gateway")

Ek page — Tally ke Gateway jaisa: baayein menu (Vouchers, Day Book, Balance Sheet, Trial Balance, I&E, Ledger, Group Summary, Outstandings, Bank Reconciliation), keyboard se chalega (upar-neeche arrow, Enter, pehla akshar dabao to wahi item). Daayein current period, financial year aur cash/bank balance.

### 4.2 Voucher entry — keyboard se

**Reference design (owner, 2026-10-14):** [`reference/accounts-voucher-entry.png`](reference/accounts-voucher-entry.png)

![Voucher entry reference](reference/accounts-voucher-entry.png)

Is image se kya lena hai:
- Upar voucher type ke tabs (Payment / Receipt / Contra / Journal) — F-keys inhi tabs ko badlengi
- Ek card mein Date, Paid from, Pay to, Mode, Cheque / UTR no., Narration
- Baayein **Pending bills** — vendor ke bill, source tag (Opening / Purchase / Advance), "Paying now" amount. Yahi §4.2 ka bill-wise (New Ref / Agst Ref / Advance) hai
- Daayein **Accounting entry (auto)** — Dr/Cr lines live dikhti hain, neeche Total, phir "Save & print" aur "Post voucher"

Image ka sidebar (Getting started, Vouchers, Purchase Bills…) — §8 q9 mein faisla. Rang aur font design tokens se aayenge.

| Key | Kaam |
|---|---|
| F4 / F5 / F6 / F7 | Contra / Payment / Receipt / Journal |
| F8 / F9 | Sales / Purchase |
| Ctrl+F8 / Ctrl+F9 | Credit Note / Debit Note (§4.4) |
| F2 | Date badlo |
| Alt+C | Ledger field mein khade-khade naya ledger banao |
| Alt+2 | Voucher duplicate |
| Ctrl+A | Save |
| Esc | Peeche / band |
| Alt+X | Voucher cancel (reason ke saath, apne modal mein — native dialog nahi) |

- Ledger type karte hi naam aaye, saath mein **Cur Bal: 45,000 Dr**
- Do tareeke, Tally jaisa: **Dr/Cr lines** (By / To) aur Payment/Receipt mein **single entry mode** (upar Account, neeche ledgers)
- Enter se agla field; amount ke baad baaki farak apne aap agli line mein
- Narration har voucher par, line narration bhi
- Bill-wise: vendor ledger chuno to **New Ref / Agst Ref / Advance** — Tally jaisa (andar wahi `open_items`)
- Browser ke F5 / Ctrl+A sirf is screen par roke jayenge; baaki ERP mein normal

### 4.3 Alter (voucher badalna) — edit log ke saath

Accountant galti ko **Alter** karke theek karta hai. Hamara rule "delete nahi, sirf cancel" nahi tootega:

- Alter karte hi system peeche se purana voucher cancel karta hai aur naya banata hai — **wahi number**
- **Edit log:** kisne, kab, purani aur nayi value — voucher par "Edit log" button (TallyPrime ka Edit Log bhi yahi karta hai, MCA audit trail rule)
- Locked mahine mein Alter nahi
- Fees / salary / store se **apne aap bani** entry yahan alter nahi hogi — message: "Ye entry Fees se aayi hai, wahan receipt cancel karo" + link

### 4.4 Debit Note / Credit Note

Do naye voucher type: **DN** (vendor ko maal wapas, rate kam) aur **CN**. Vendor ke bill ke against (Agst Ref) — bill ka baaki ghatega. Pichhle (closed) saal ke bill ki galti bhi isi se (purane plan §5.9).

### 4.5 Reports — Tally format

| Report | Kya |
|---|---|
| **Balance Sheet** | Baayein Liabilities, daayein Assets; primary groups, Enter → group → ledger → voucher; Alt+F1 detailed |
| **Income & Expenditure** | Pehle Direct (Sales, Direct Incomes − Direct Expenses) → Gross surplus, phir Indirect → Net surplus |
| **Trial Balance** | Group-wise, khul-band ho sake, Dr / Cr do column |
| **Group Summary / Group Vouchers** | Koi bhi group kholo — ledgers, phir vouchers |
| **Ledger Vouchers** | Running balance `Dr/Cr` ke saath, opening + closing |
| **Day Book** | Voucher type filter (F4–F9 wale) |
| **Columnar / Monthly** | Ek ledger ya group, 12 mahine side-by-side |
| **Outstandings** | Payables (Sundry Creditors bill-wise, ageing), Receivables (Sundry Debtors — RTE, accrual mein fees) |
| **Cash Flow / Funds Flow** | Mahine-wise kahan se aaya, kahan gaya |
| **Ratio Analysis** | School ke kaam ke: salary / fee income %, current ratio, cash + bank kitne mahine ka kharcha chala sakta hai |

Har report par: F2 period, Enter andar, Esc bahar, PDF + Excel (aaj jaisa).

### 4.6 Cost Centres

Ek hi kharcha kis hisse ka — Transport, Hostel, Primary / Secondary wing, Sports. Ledger par "Cost centre lagega?" on ho to voucher line par cost centre chuno (kai mein baant bhi sakte ho). Report: **Cost Centre Break-up** — "Transport ka poora kharcha vs transport fee".
Cost centres ki list table se (lookup), hard-coded nahi.

### 4.7 Post-dated voucher

Aage ki date ka cheque abhi daalo — status "Post-dated", balance us date par hi badlega. Cheque register (aaj wala) se juda.

### 4.8 Optional / Memorandum voucher

Books par asar nahi — sirf yaad / proposal ke liye. Report mein "Optional bhi dikhao" on/off. **Kam zaroori** — sabse baad.

### 4.9 Voucher numbering + cheque printing

- Har voucher type ka prefix aur series setting se (aaj `PV/2026-27/0042` fix hai)
- Payment voucher se seedha cheque print (bank-wise cheque layout)

### 4.10 Tally import / export (XML)

- **Import (go-live):** Tally se Masters (groups + ledgers) aur opening balance. Group `tally_name` se milega; jo na mile wo "Group check" list mein
- **Export:** saal ya mahine ke vouchers Tally XML mein — CA apne Tally mein import kar le
- Pehle dry-run: "kitne ledger naye banenge, kitne milenge, kitne nahi mile"
- Tally version: TallyPrime (ERP 9 ke saath bhi chale) — open question §8

### 4.11 GST — sirf zaroorat par

School ki fees mostly GST se bahar hai. Chahiye tab, jab school store se uniform/books bechta ho ya CA maange: purchase par Input GST (CGST / SGST / IGST ledgers Duties & Taxes mein), HSN, GST reports. Abhi plan mein rakha, **build nahi** jab tak koi school na maange.

---

## 5. Jo nahi badlega

- Sab entry sirf `PostingService` se, Dr = Cr, append-only (ADR-009), financial year (ADR-022)
- Fees, payroll, inventory, RTE apne aap post karte rahenge — Tally se aage yahi hai
- Fees collect, payroll aur store ki screens waisi hi — sirf Accounts ki screens Tally jaisi banengi
- Drawers, apne modal (native dialog nahi), dropdown tables se, hi.json mein naye shabd

---

## 6. Phases

```
Phase T1  Tally groups        28 groups, field, update SQL, group check     ← sab isi par
   │
Phase T2  Tally shabd + menu  saari screens par Tally shabd, Dr/Cr, sidebar, Accountant desk
   │
   ├── Phase T3  Voucher keyboard + Alter + edit log + DN/CN
   │
   ├── Phase T4  Tally reports  (T1 ke baad, T3 ke saath parallel)
   │
Phase T5  Cost centre, post-dated, numbering, cheque print
   │
Phase T6  Tally XML import / export
   │
Phase T7  Optional voucher, GST   (zaroorat par)
```

T3 aur T4 alag files par — do agent ek saath (memory "Split work across agents").

---

## 7. Task list

Status: ☐ shuru nahi · ◐ chal raha · ☑ ho gaya. IDs M10-58 se aage ([`TASKS.md`](../../TASKS.md) ki M10 list M10-57 tak hai) — **TASKS.md mein abhi nahi jode**, plan approve hone par.

### Phase T1 — Tally groups

| ID | | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|
| M10-58 | ☐ | School ke CA / accountant ke saath §3.2–3.3 ki mapping aur §8 ke sawaal final | 2 | — |
| M10-59 | ☑ | `account_groups` par `tally_name`, `affects_gross`, `is_primary`; `ChartOfAccountsService::definition()` naye tree par | 3 | M10-58 |
| M10-60 | ☑ | Existing school ke liye migration + update SQL — re-parent, purane 4 top-level soft delete, koi voucher nahi chhoona | 3 | M10-59 |
| M10-61 | ☑ | Group check list (school ke banaye ledgers / groups) + ledger form mein group suggestion (table se) | 2 | M10-60 |
| M10-62 | ☑ | Test: migration se pehle aur baad har ledger ka balance, trial balance, Balance Sheet bilkul same | 2 | M10-60 |

### Phase T2 — Tally shabd + menu

| ID | | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|
| M10-63 | ☑ | Sidebar ka Accounts group accountant ke hisaab se (§8 q9); Income / Expense drawer forms ki jagah Voucher entry; clerk ki ability ka faisla (§8 q5) | 2 | M10-58 |
| M10-64 | ☑ | Saari Accounts screens par Tally shabd (Receipt/Payment/Contra/Journal, Sundry Creditors…), balance `Dr/Cr`, Tally group naam; `hi.json` bhi | 3 | M10-59 |
| M10-65 | ☑ | Accountant desk (Gateway) page — keyboard menu, period, balances | 3 | M10-64 |

### Phase T3 — Voucher keyboard + Alter

| ID | | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|
| M10-66 | ☑ | Voucher screen — F4–F9, F2, Ctrl+A, Esc, Alt+2; Dr/Cr aur single entry mode; Cur Bal; line narration | 8 | M10-64 |
| M10-67 | ☑ | Alt+C — voucher ke andar se naya ledger | 2 | M10-66 |
| M10-68 | ☑ | Bill-wise New Ref / Agst Ref / Advance (andar `open_items`) | 3 | M10-66 |
| M10-69 | ☑ | Alter = cancel + naya, wahi number; edit log table + "Edit log" view; locked mahine aur auto-posted entry par mana | 5 | M10-66 |
| M10-70 | ☑ | Debit Note / Credit Note (DN / CN voucher type), vendor bill ke against | 5 | M10-68 |
| M10-71 | ☑ | Test: Alter ke baad number same, purana cancel dikhe, log mein dono value; DN se bill ka baaki ghate | 2 | M10-69, M10-70 |

### Phase T4 — Tally reports

| ID | | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|
| M10-72 | ☑ | Balance Sheet do taraf + I&E Direct/Indirect (gross surplus) | 5 | M10-59 |
| M10-73 | ☑ | Trial Balance group-wise, Group Summary, Group Vouchers, drill Enter/Esc, Alt+F1 | 5 | M10-72 |
| M10-74 | ☑ | Columnar / monthly ledger, Day Book voucher-type filter | 3 | M10-73 |
| M10-75 | ☑ | Outstandings — payables + receivables, ageing | 3 | M10-73 |
| M10-76 | ☑ | Cash Flow / Funds Flow + Ratio analysis (school wale ratio) | 5 | M10-73 |
| M10-77 | ☑ | Test: Tally format ka har total = aaj ki report ka total | 2 | M10-72 |

### Phase T5 — Cost centre, post-dated, numbering

| ID | | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|
| M10-78 | ☐ | Cost centres (lookup), ledger par on/off, voucher line par baantna, Cost Centre Break-up report | 8 | M10-66 |
| M10-79 | ☐ | Post-dated voucher, cheque register ke saath | 3 | M10-66 |
| M10-80 | ☐ | Voucher numbering setting (prefix / series) + cheque printing | 3 | M10-66 |

### Phase T6 — Tally XML

| ID | | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|
| M10-81 | ☐ | Import masters + opening balance, dry-run, group check | 8 | M10-61 |
| M10-82 | ☐ | Export vouchers (mahina / saal) Tally XML mein | 5 | M10-59 |
| M10-83 | ☐ | Test: export → asli TallyPrime mein import → Trial Balance same | 3 | M10-82 |

### Phase T7 — Zaroorat par

| ID | | Kaam | Pts | Pehle chahiye |
|---|---|---|---|---|
| M10-84 | ☐ | Optional / Memorandum voucher | 3 | M10-66 |
| M10-85 | ☐ | GST — Input GST ledgers, HSN, GST reports (koi school maange tab) | 13 | M10-58 |

### Kitna kaam (andaza)

| Phase | Points |
|---|---|
| T1 — Tally groups | 12 |
| T2 — Tally shabd + menu | 8 |
| T3 — Voucher + Alter | 25 |
| T4 — Reports | 23 |
| T5 — Cost centre waghera | 14 |
| T6 — Tally XML | 16 |
| T7 — Zaroorat par | 16 |
| **Total** | **114** |

Andaza hai, waada nahi.

---

## 8. Khule sawaal (owner / school ke CA)

1. **Fee income → Direct Incomes?** (default: haan — school ka core kaam padhana hai)
2. **Teaching salary aur academic expenses Direct Expenses mein, ya sab Indirect?** (default: sab Indirect Expenses — zyada tar CA school ke liye aise hi rakhte hain; Direct sirf store ka cost of goods sold)
3. **Concession / waiver:** Indirect Expenses mein (aaj jaisa) ya Direct Incomes se minus? (default: aaj jaisa)
4. **Students Sundry Debtors mein?** (default: nahi — fees ka hisaab Fees module mein; sirf accrual basis mein ek "Fees receivable" control ledger Sundry Debtors mein. RTE receivable Sundry Debtors mein)
5. **Clerk / cashier Accounts mein kuch karega?** Aaj clerk ke paas `accounts.entry` hai (limit tak chhota cash expense). (default: hata do — Accounts sirf accountant, principal aur auditor; clerk sirf Fees collect kare)
6. **Browser ke F5 / Ctrl+A** voucher screen par rokna theek? (default: haan, sirf us screen par)
7. **Alter kaun kar sake, kab tak?** (default: `accounts.journal` wala, mahina lock hone tak)
8. **Tally version** — school / CA kaunsa use karte hain? (default: TallyPrime)
9. **Sidebar:** aaj ke 3 dropdown (Income / Expenses / Accounts reports) + Accounts setup layman ke liye bane the. Accountant ke liye reference image jaisa seedha list (Getting started, Ledgers, Vendors, Opening Balance, Purchase Bills, Vouchers, Reports) karein? (default: haan, image jaisa; Accounts ka pehla page Accountant desk)
10. **Live school par Accounts already chal raha hai?** Haan to T1 ka update SQL pehle demo DB par, phir live — backup ke baad

---

## 9. Changelog

| Date | Kya badla |
|---|---|
| 2026-10-14 | Pehla draft — Tally comparison + owner ki 28 groups list se |
| 2026-10-14 | Voucher entry ka reference design jod diya (§4.2, `reference/accounts-voucher-entry.png`) |
| 2026-10-14 | Build shuru (owner: "apna understanding ke hisaab se") — §8 ke default maan liye: q1 fee → Direct Incomes, q2 sab kharche Indirect (sirf store COGS Direct), q3 concession Indirect, q4 students Sundry Debtors mein nahi, q6 F5/Ctrl+A sirf voucher screen par, q7 Alter `accounts.journal` + mahina lock tak, q8 TallyPrime. T1, T3, T4 ◐ (teen agent parallel); T2 (shabd + sidebar, q5, q9) inke baad. Column migration `2026_10_14_100000_add_tally_fields_to_account_groups` ban gaya |
| 2026-10-15 | **T2 ☑ — T1–T4 sab ban gaye.** Poora suite `school_erp_test` par (ek process, owner ka niyam: koi naya test DB nahi): ~3,850 tests pass. Fail sirf `PushNotificationsTest` (2, device-register API 422 — kisi aur session ka adhoora push feature, Accounts se juda nahi) aur `LibraryFineTest` ek baar (akele chalane par pass, pehle run mein bhi pass — order par nirbhar). Test DB ab har run mein dobara nahi banta (`tests/Concerns/ReusesTestDatabase.php`). Live par jaane ke liye `accounts-tally-update.sql` Parts 1–6 |
| 2026-10-15 | **Resume 2.** `VoucherEntryTest` clerk → cashier fix; fail hui 7 files dobara: 55/55 pass. Dev par `2026_10_14_400000` chala (dev ke roles code defaults par hain, isliye koi row nahi hati). Scratchpad session restart par saaf ho gaya (hi-t2a/t2b.json aur dev backup gaye) — Accounts ki saari 1225 bina-Hindi lines ka Hindi dobara bana kar hi.json mein joda (ab koi Accounts string bina Hindi nahi). Dusk: Gateway, Day Book, Ledgers, Vendors 360/1280 par bina sideways scroll. Full suite chal raha hai |
| 2026-10-14 | **Pause 2 (owner) — T2 ◐.** T2a: naya sidebar (Gateway / Vouchers / Masters / Display / Banking / Setup), Gateway page, `/accounts/entry` → voucher redirect, EntryDesk hataya, clerk se `accounts.entry` hata (migration `2026_10_14_400000` + SQL Part 6, dev par abhi nahi chala). T2b: saari Accounts screens + PDFs + help par Tally shabd, ek `LedgerBalanceService::drCr()`. Tests adhoore: T2a 367 pass / 7 fail (5 clerk-as-cashier tests, 4 fix ho chuke; `VoucherEntryTest` ~406 baaki; 2 LedgersScreen ₹→Dr fix ho chuke), T2b: OpeningBalancesScreen + AccountSettingsScreen fail ka kaaran nahi padha, kai files chali hi nahi. Baaki: ye fix, poora Accounts suite, dev migrate 400000, hi-t2a/t2b.json merge, Dusk dekhna. Owner se: clerk ke paas aaj `fees.collect` bhi nahi hai |
| 2026-10-14 | **Resume — T1, T3, T4 ☑.** Accounts tests 251/251, accounts se jude baaki tests (API, payroll, store, fees posting) 423/423, Dusk voucher + 11 reports 360/768/1280 pass. Dev DB par sirf ye 7 migrations chale (devices / attendance_pushes jaan-boojh kar nahi), har ledger ka balance pehle = baad. Live SQL `accounts-tally-update.sql` mein T3 ka Part 5 juda, structure copy par do baar chala. hi.json mein 254 strings, api.md mobile repo mein copy. Ab T2 (§8 q5: clerk se `accounts.entry` hatana; q9: sidebar accountant / Tally jaisa) |
| 2026-10-14 | **Pause (owner).** T1, T3, T4 ka code ban gaya, verify baaki: TallyGroupsTest 9/10 (fix re-run baaki), VoucherEntryTest 17/17 (regression run adhoora), T4 43/47 (4 fix re-run baaki). Dev DB migrate nahi hua. Baaki: tests re-run, dev migrate, screens dekhna, hi-t1/t3/t4.json merge, T3 ke 3 migrations ka update SQL, api.md mobile repo mein copy, phir T2 |
| 2026-10-14 | §3.4a — group / sub-group / ledger ka rishta sirf id se; aaj ka code check kiya, sahi hai |
| 2026-10-14 | Owner: "sirf accountant ke hisaab se" — Simple / Tally do mode hataye; poora Accounts module Tally jaanne wale accountant ke liye (§1, §2, T2 tasks, §8 q5 + q9) |
