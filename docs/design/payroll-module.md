# Payroll (M16): staff ki salary ka plan

**Status:** build shuru (2026-10-06). §14 ke sawaalon ke default jawab aur build ka contract §15–§16 mein hain.

---

## 1. Payroll kya karega (ek line mein)

Har mahine sab staff ki salary ek saath banegi. Isme chhutti aur absent ki katauti, PF, ESI aur advance ki kisht apne aap lagegi. Principal approve karega, phir payment hogi. Payslip banegi aur Accounts mein entry apne aap chali jayegi.

---

## 2. Abhi project mein kya pehle se hai

| Cheez | Kahan | Payroll mein kaam kaise aayegi |
|---|---|---|
| Staff record | Staff page | Naam, designation, department, teaching ya non-teaching |
| `gross_salary`, PF UAN, ESI no., bank name, account no., IFSC | Staff form | Salary structure ki shuruaat yahin se hogi. Bank details NEFT file mein jayengi |
| Staff attendance (P, A, L, H, LV, OD) | Attendance → Staff | Absent aur half day ki katauti |
| Leave (CL, SL, EL, ML, **LWP**) | Leave module | LWP yaani bina pay ki chhutti salary se katega. Baaki leave paid hain |
| Accounts ledgers: `salary_teaching`, `salary_non_teaching`, `salary_payable`, `pf_payable`, `esi_payable`, `tds_payable`, `pt_payable`, `staff_advance` | Accounts | Salary ki entry yahin jayegi |
| `PostingService` (accounts mein entry ka ek hi rasta) | Accounts | Payroll yahi use karega |
| Menu mein **Staff → Payroll** | Sidebar | Abhi "coming soon" (`ready => false`) hai |
| Ability `payroll.manage` | Abilities | Isko chhote hisson mein todna hai (§11) |
| Licence | `staff` module | `payroll.*` pehle se staff licence ke andar hai |

---

## 3. Har mahine ka flow (seedhi bhasha mein)

```
1. Salary structure     →  har staff ka basic, allowance aur katauti (ek baar set, badlav date ke saath)
2. Katauti approve      →  principal absent, LWP aur half day ke din dekhe: kaato / maaf / leave mein badlo (§5.4)
3. Sheet banao          →  "October 2026 ki salary banao", ek click mein sab staff
4. Check aur badlav     →  accountant arrear, bonus, hold ya advance ki kisht dekhe
5. Approve              →  principal approve kare, sheet lock ho jaye
6. Pay karo             →  bank (NEFT file) ya cash se, accounts mein entry apne aap
7. Payslip              →  PDF print, aur staff ke mobile app mein bhi
8. Sarkaar ko jama      →  PF, ESI, PT aur TDS jama karne par payable khaata clear
```

Sheet ke chaar status hain: **Draft → Approved → Paid**, aur galti hone par **Reversed**. Approve ke baad koi number badla nahi ja sakta. Galti ho to ulti entry banegi, purani row delete nahi hogi (ADR-009, jaise fees mein hai).

---

## 4. Salary structure: school apne hisaab se banayega

**Mool baat:** salary ka structure **poori tarah school ke haath mein** hoga. System sirf ginti karega. Kaun sa hissa hoga, kitna hoga, kis par % lagega aur payslip par kya naam dikhega, ye sab school khud tay karega. Inme se kuch bhi code mein fixed nahi hoga.

Ye sab ek screen par hoga: **Payroll → Salary setup**, Fee setup jaisa, 3 step mein:

```
Step 1: Salary ke hisse (components)  →  kya-kya milta hai, kya-kya katta hai
Step 2: Templates                     →  "TGT Teacher", "Peon" jaise ready structure
Step 3: Staff ka structure            →  har staff ko template + uska amount
```

### 4.1 Step 1: Salary ke hisse (components)

School khud ye kar sakega:

- **Naya hissa jodna**, jaise "Smart class allowance", "Hostel warden allowance", "Uniform katauti", "Bus fee katauti"
- **Naam badalna**, jaise "Special allowance" ko "Other allowance" kar dena
- **Band karna:** jo school HRA nahi deta, wo HRA band kar dega. Band hisse purani payslip par dikhte rahenge, bas aage nahi lagenge
- **Order badalna:** payslip par hisse kis kram mein dikhein

Har hisse ke liye school ye cheezein bharega:

| Kya bharna hai | Options | Example |
|---|---|---|
| Naam | Kuch bhi | "Dearness allowance" |
| Payslip par chhota naam | Kuch bhi | "DA" |
| Type | Kamaai (earning) / Katauti (deduction) | Kamaai |
| **Ginti kaise ho** | Fixed rupaye / Kisi hisse ka % / Gross ka % / Slab | Basic ka % |
| % kis par lage | Ek ya zyada hisse chunna (jaise Basic + DA) | Basic |
| % kitna | School khud bharega | 17% |
| Upar ki limit (max) | Khaali ya rupaye | — |
| **Chhutti par katega?** | Haan / Nahi | Haan |
| PF ke liye gina jaye? | Haan / Nahi | Haan |
| ESI ke liye gina jaye? | Haan / Nahi | Haan |
| Tax wali kamaai hai? | Haan / Nahi | Haan |
| Accounts ka khaata | Default: salary khaata | — |

**"Chhutti par katega?"** ka matlab: absent ya LWP par ye hissa bhi din ke hisaab se kam hoga ya nahi. Jaise Basic aur DA katenge, lekin "Phone allowance" poora milega.

**Shuruaat mein ye hisse ready milenge.** School inhe badal sakta hai, hata sakta hai, ya naye jod sakta hai:

| Hissa | Type | Default ginti (school badal sakta hai) |
|---|---|---|
| Basic | Kamaai | Fixed rupaye |
| DA | Kamaai | Basic ka % |
| HRA | Kamaai | Basic ka % ya fixed |
| Conveyance | Kamaai | Fixed |
| Special allowance | Kamaai | Fixed |
| PF (staff) | Katauti | PF wale hisson ka 12%, limit ke saath (§6) |
| ESI (staff) | Katauti | Gross ka 0.75% (§6) |
| Professional tax | Katauti | Slab (§6) |
| TDS | Katauti | Har mahine accountant khud bharega |
| Advance ki kisht | Katauti | Advance se apne aap (§8) |

**Kya code mein rahega:** sirf ginti ke **4 tareeke** (fixed, hisse ka %, gross ka %, slab). Ye system ka behaviour hain, school ki list nahi. Hisse, unke naam, %, limit aur slab, sab table mein rahenge (Settings → Lists wala pattern, `maps_to` ke saath).

**Do hisse thode khaas hain: PF aur Advance ki kisht.** Inka naam aur % school badal sakta hai. Lekin system ko pata rehna chahiye ki "ye PF hai", taaki PF report aur `pf_payable` khaata sahi bane. Isliye inke peeche ek fixed code rahega (`PF`, `ESI`, `PT`, `TDS`, `ADVANCE`), jaise fees mein `kind_code` hai.

### 4.2 Slab (PT jaisi cheezon ke liye)

Slab ka matlab hai "kitni salary par kitna". School khud table bharega:

| Gross se | Gross tak | Katauti |
|---|---|---|
| ₹0 | ₹10,000 | ₹0 |
| ₹10,001 | ₹15,000 | ₹150 |
| ₹15,001 | aur upar | ₹200 |

Kisi bhi hisse par slab lag sakta hai, sirf PT par nahi.

### 4.3 Step 2: Templates

- School apne templates khud banayega: "PGT Teacher", "TGT Teacher", "Primary Teacher", "Clerk", "Peon", "Driver".
- Template mein hisse aur unke default %/amount honge. Naye staff ko template chunke sirf Basic (ya gross) bharna hoga, baaki apne aap ban jayega.
- **Template badlo to kya hoga?** Pehle **preview** dikhega: "Is template wale 12 staff ki salary badlegi, total farak +₹8,400". Phir school chunega ki badlav **kis date se lagu** ho. Purane mahine nahi badlenge.

### 4.4 Step 3: Staff ka structure

- Har staff: template + Basic. Ek line mein: "Ramesh Sir · TGT Teacher · Basic ₹18,000 → Gross ₹30,000".
- **Ek staff ke liye alag:** template ke bahar kisi ek staff ka koi hissa badla ja sakta hai, jaise sirf Ramesh Sir ka HRA fixed ₹3,000. Wo row par "Template se alag" tag dikhega.
- **Ulta bhi chalega:** school gross bhare (₹30,000) aur system template ke % se Basic, DA aur HRA khud tod de. Kai school gross mein hi sochte hain.
- **Sabki salary ek saath badhao:** "Sab staff ki Basic 5% badhao, 1 April 2027 se". Pehle preview dikhega, phir lagu hoga.

### 4.5 Date se lagu (ADR-011)

Koi bhi badlav, chahe hisse ka %, template ya staff ki salary, **purana record nahi badlega**. Har badlav "kis date se lagu" ke saath save hoga. September 2026 ki payslip dobara nikalne par September wali salary hi dikhegi. Agar badlav pichhli date se lagu kiya, to farak **arrear** ban kar agli sheet mein aayega (§8).

### 4.6 Kaun badal sakta hai

Hisse, templates aur staff ki salary sirf `payroll.structure` wala badal sakta hai (Principal aur Accountant, §11). Har badlav activity log mein jayega: kisne, kab, purana kya tha aur naya kya.

### 4.7 Shuruaat kaise hogi

Staff record mein jo `gross_salary` pehle se bhara hai, wahi pehla structure banega. Usme pura Basic hoga, jise school baad mein template se todega. Isse go-live ke din kisi staff ki salary khaali nahi rahegi.

---

## 5. Mahine ki sheet: katauti ki ginti

### 5.1 Ek din ki salary

```
Ek din ki salary = Mahine ki gross ÷ mahine ke din
```

"Mahine ke din" kaise gine jayenge, ye school ki setting hogi (sawaal Q1):

- calendar ke din (October = 31)
- fixed 30 din
- sirf working days (Sunday aur staff ki holiday hata kar)

### 5.2 Kya katega aur kya nahi

| Attendance / Leave | Salary |
|---|---|
| Present, Late, On duty | Puri |
| Paid leave (CL, Medical, EL…), approved aur balance ke andar | Puri |
| **Bina pay ki chhutti (LWP)** | 1 din katne ka **prastav** |
| Paid leave, lekin saal ka balance khatam | 1 din katne ka **prastav** |
| **Absent** (bina chhutti ke) | 1 din katne ka **prastav** |
| **Half day** | ½ din katne ka **prastav** |
| Late | Kuch nahi, jab tak school "3 late = ½ din" jaisa rule na chune (Q3) |
| Sunday aur staff ki holiday (§5.3) | Puri, kabhi nahi katega |

**Prastav** ka matlab: system sirf batayega ki kitna katna chahiye. **Salary tabhi kategi jab principal approve karega** (§5.4).

"Attendance se katauti" ek **setting** hogi (on/off). Kuch school attendance se salary nahi kaatte.

### 5.3 Leave aur holiday: school apne hisaab se set karega

**Leave ke prakar (Staff → Leave → Leave types):**

Ye screen pehle se bani hai. School khud leave jod sakta hai, naam badal sakta hai, aur har leave ke liye ye set kar sakta hai:

| Kya set karna hai | Example |
|---|---|
| Naam aur code | Casual leave (CL), Medical leave (ML), Earned leave (EL), Maternity leave, Bina pay ki chhutti (LWP) |
| **Saal mein kitne din** | CL 12, Medical 10, EL 15. Khaali chhodo to koi limit nahi |
| Paid hai ya nahi | CL paid, LWP bina pay |
| Aadha din le sakte hain? | CL haan, EL nahi |
| Bacha hua agle saal jayega? | EL haan, CL nahi |
| Kitne din ke baad certificate chahiye | Medical: 3 din se zyada par |

Payroll ke liye isme **koi naya kaam nahi**. Payroll sirf padhega ki leave paid hai ya nahi, aur saal ka balance kitna bacha hai.

**Ek staff ke liye alag din (naya):** kisi ek staff ke saal ke din badalne ka option bhi pehle se hai ("allotted" days). Jaise naye staff ko is saal 12 ki jagah sirf 6 CL.

**Holiday staff ke liye bhi (naya):**

Abhi holiday list ek hi hai aur sabke liye lagu hoti hai. Isme ek choice judegi: **"Kis par lagu: Students / Staff / Dono"**.

- **Dono:** Diwali, 15 August. School band hai, sabki chhutti.
- **Sirf students:** jaise PTM ka din ya result ka din. Bachche nahi aayenge, lekin staff aayega.
- **Sirf staff:** jaise staff ki koi alag chhutti.

Jo din **staff ke liye holiday** hai:
- Us din staff ki salary **kabhi nahi kategi**.
- Wo din attendance mein absent nahi gina jayega.
- Agar kisi ki leave us din ko cover karti hai, wo din leave mein bhi nahi gina jayega. Leave module ye pehle se karta hai: "holiday inside a leave is not leave".

Purani holidays "Dono" maani jayengi, taaki aaj ka behaviour na badle.

### 5.4 Katauti sirf principal ki approval se

**Mool niyam:** leave ya attendance ki wajah se staff ki salary **tabhi kategi jab principal us katauti ko approve kare**. Bina approval kuch nahi katega.

Mahine ki sheet banne se pehle ek alag step aayega: **"Katauti approve karo"**.

```
1. System har staff ke katne wale din dikhayega  (absent, LWP, half day, balance khatam)
2. Principal har din ke saamne chunega:
     ✔ Kaato
     ✘ Maaf karo  (wajah likhni hogi, jaise "bimaar tha, baad mein application di")
     ⇄ Leave mein badlo  (jaise absent ko CL maan lo, agar CL bachi hai)
3. "Sab approve karo" ka button bhi hoga, ek-ek din na dekhna ho to
4. Approve ke baad hi wo katauti salary sheet mein jayegi
```

Example (principal ko ye dikhega):

| Staff | Din | Kyon | Katega | Principal |
|---|---|---|---|---|
| Ramesh Sir | 7 Oct | Absent, koi application nahi | ₹1,000 | ✔ Kaato |
| Ramesh Sir | 14 Oct | Absent | ₹1,000 | ⇄ CL mein badlo |
| Sunita Ma'am | 21–22 Oct | LWP (approved leave) | ₹2,000 | ✔ Kaato |
| Mohan (Peon) | 28 Oct | Half day | ₹350 | ✘ Maaf (doctor ke paas gaya tha) |

Is step ke niyam:
- Jo din principal ne approve nahi kiya, wo **katega nahi**. Sheet par "approval baaki" dikhega, aur accountant use khud nahi kaat sakta.
- Pehle se approved LWP leave ki katauti bhi isi list mein aayegi. Leave approve karna aur paisa kaatna, dono alag faisle hain.
- Har faisla record hoga: kisne, kab, kya chuna aur kyon. Ye staff ki payslip ke saath bhi dikh sakta hai.
- Ye approval sirf `payroll.approve_deductions` wala kar sakta hai. Shuruaat mein ye sirf Principal ke paas hogi (§11).
- Sheet banne ke baad agar attendance badli (jaise absent ko present kiya), to wo din dobara approval ke liye aayega.

**"Leave mein badlo"** chunne par us din ki ek approved leave apne aap ban jayegi, aur staff ka leave balance kam ho jayega.

### 5.5 Example

> Ramesh Sir, October 2026. Gross ₹30,000, Basic ₹18,000. Setting: 30 din.
> Attendance: 2 din absent, 1 half day. Principal ne teeno katauti approve ki.
>
> - Ek din = 30,000 ÷ 30 = ₹1,000
> - Katauti = 2.5 din × ₹1,000 = **₹2,500**
> - Kamaai = 30,000 − 2,500 = ₹27,500
> - PF = Basic ka 12% = ₹1,800 (katauti ke baad wale Basic par, Q2)
> - Advance ki kisht = ₹2,000
> - **Haath mein (net) = 27,500 − 1,800 − 2,000 = ₹23,700**

### 5.6 Mahine ke beech join ya chhodna

- Joining date ya relieving date ke bahar ke din salary mein nahi gine jayenge.
- 15 October ko join kiya to 15–31 October ki salary banegi.
- Jo staff pehle hi chhod chuka hai, wo sheet mein aayega hi nahi.

`docs/help/staff.md` isi galti ki chetavani deta hai: resign kar chuke teacher ko March mein salary chali gayi thi.

---

## 6. PF, ESI, PT, TDS (sarkari katauti)

> ⚠️ Ye sab numbers **accountant aur CA ke confirm karne ke baad hi** final honge (M16-01, ADR-015). Neeche aaj ke aam rule likhe hain, sign-off nahi hai.

| | Kaun katega | Aam rule (confirm karna hai) | School ka hissa |
|---|---|---|---|
| **PF** | Jinka PF UAN hai | Basic + DA ka 12%. Kai school ₹15,000 ki limit par lagate hain, yaani max ₹1,800 | School bhi 12% deta hai (`employer_pf` kharcha) |
| **ESI** | Jinki gross ₹21,000 tak hai | Staff 0.75% | School 3.25% (`employer_esi` kharcha) |
| **PT** | State par depend | State ka slab, jaise ₹200 mahina | — |
| **TDS** | Jinki saal ki income tax ke daayre mein hai | Accountant mahine ka amount dalega. Pehle version mein system tax calculate nahi karega | — |

- Ye rates aur limits **ek setting/table mein** rahenge, code mein nahi. Sarkaar rate badle to school khud badal sake, aur badlav date se lagu ho.
- Har staff ke record par "PF lagta hai?" aur "ESI lagta hai?" ka tick hoga.

---

## 7. Approve aur payment, aur accounts mein kya jayega

**Approve:** sirf principal ya owner. Approve ke baad sheet lock ho jayegi.

**Pay:** kahan se diya (bank ya cash) aur kis din. Payment ke din accounts mein ye entry apne aap jayegi (example: sheet ka total):

| Khaata | Debit (kharcha) | Credit |
|---|---|---|
| Salary – teaching staff | ₹3,00,000 | |
| Salary – non-teaching staff | ₹80,000 | |
| Employer PF | ₹20,000 | |
| SBI bank | | ₹3,30,000 (haath mein di salary) |
| PF payable | | ₹40,000 (staff + school, sarkaar ko dena hai) |
| PT payable | | ₹6,000 |
| Staff advance | | ₹24,000 (kisht wapas aayi) |

- Ye entry ek **event listener** se jayegi (`PayrollPaid`, ADR-008). Dobara chalne par bhi double entry nahi banegi, kyunki `source_key = payroll_run:<id>:paid` hai.
- Baad mein PF, ESI aur PT sarkaar ko jama karne par "payable" khaata clear hoga (M16-12).
- March ki salary April mein di to **Salary payable** agle saal mein chala jayega. Accounts ka "open item" ye pehle se sambhalta hai.

---

## 8. Baaki zaroori cheezein

| Feature | Kya hoga |
|---|---|
| **Advance / loan** | ₹10,000 advance diya, ₹2,000 ki 5 kisht. Har mahine sheet mein kisht apne aap kategi. Baaki advance ki report bhi milegi (M16-11) |
| **Salary hold** | Kisi ki salary rok lo (jaise documents baaki hain). Hold hatane par alag se payment hogi (M16-13) |
| **Aadhi payment** | Abhi aadhi do, baaki agle hafte (M16-13) |
| **Arrear** | Salary pichhli date se badhi to farak (arrear) ek line ban kar is mahine mein aayega |
| **Bonus / one-time** | Accountant sheet mein ek line jod sakta hai. Approve se pehle hi |
| **Guest / part-time staff** | Ghante ke hisaab se rate × ghante. Ya sheet ke bahar Expense form se |
| **Galti sudhaar** | Paid sheet badli nahi jayegi. Ulti entry (reversal) aur nayi sahi entry banegi |

---

## 9. Payslip, NEFT file, mobile app

- **Payslip PDF** numbered hogi (PS/2026-27/0001, ADR-010), school ke letterhead ke saath. Ek staff ki ya poore mahine ki ek saath print ho sakegi.
- **Bank NEFT file:** account no., IFSC, naam aur amount, Excel/CSV mein, bank ke format mein (M16-14).
- **Mobile app:** staff apni payslip khud dekhega (M16-15). Kisi aur ki nahi. Change ke baad `docs/api.md` mobile repo mein copy hogi.

---

## 10. Reports

- Salary register: mahine ki puri sheet, Excel mein
- PF, ESI, PT aur TDS report: sarkaar ko jama karne ke liye
- Staff advance baaki
- Staff-wise saal bhar ki salary (Form 16 mein madad ke liye)
- Bank transfer list
- Principal dashboard par "Is mahine ki salary" ka tile

---

## 11. Kaun kya kar sakta hai

Salary ek **private** cheez hai. Teacher ko kisi doosre ki salary kabhi nahi dikhni chahiye.

| Ability | Kaam | Admin / Principal | Accountant | Clerk | Staff (khud) |
|---|---|---|---|---|---|
| `payroll.view` | Sheet aur report dekhna | ✓ | ✓ | | |
| `payroll.structure` | Salary structure set karna | ✓ | ✓ | | |
| `payroll.approve_deductions` | Leave/attendance ki katauti approve, maaf ya leave mein badalna | ✓ (sirf Principal) | | | |
| `payroll.prepare` | Sheet banana aur badlav | ✓ | ✓ | | |
| `payroll.approve` | Approve karna | ✓ | | | |
| `payroll.pay` | Payment karna, NEFT file | ✓ | ✓ | | |
| (koi ability nahi) | Apni payslip | | | | ✓ (sirf apni) |

Abhi ka `payroll.manage` in sab mein toot jayega. Staff page aur API par salary, bank, PF aur ESI ke fields bhi isi ability ke peeche jayenge.

---

## 12. Database (tables)

| Table | Kya rakhega |
|---|---|
| `salary_components` | School ke hisse: naam, chhota naam, kamaai ya katauti, ginti ka tareeka, %, kis par, limit, chhutti par katega, PF/ESI/tax mein gina jaye, khaata, order, band/chalu, aur fixed code (PF, ESI, PT, TDS, ADVANCE) |
| `salary_component_bases` | % kis-kis hisse par lagega (jaise Basic + DA) |
| `salary_component_slabs` | Slab ki rows: se, tak, katauti. Date se lagu |
| `salary_templates` + `salary_template_lines` | "TGT Teacher" jaise templates, har hisse ka default %/amount. Date se lagu |
| `staff_salary_structures` + lines | Har staff ka structure, **kis date se lagu**. Template se alag wale hisse yahin |
| `payroll_settings` | Din kaise gine, attendance se katauti on/off, PF/ESI/PT rates (date se lagu) |
| `payroll_deductions` | Har staff ke har katne wale din ka prastav: din, kyon (absent/LWP/half day/balance khatam), amount, principal ka faisla (kaato/maaf/leave), wajah, kisne aur kab |
| `holidays.applies_to` (naya column) | Students / Staff / Dono. Purani rows "Dono" |
| `payroll_runs` | Ek mahine ki sheet: mahina, status, kisne banaya / approve kiya / pay kiya |
| `payroll_lines` | Sheet ki ek staff ki row: din, katauti, gross, net |
| `payroll_line_components` | Us row ke har component ka amount (payslip isi se banegi) |
| `staff_advances` + `staff_advance_recoveries` | Advance aur uski kishtein |

Saari payroll rows **append-only** hongi. Galti ka sudhaar sirf reversal se hoga (ADR-009).

---

## 13. Kaam kis order mein hoga

| Hissa | Kya bana | TASKS id |
|---|---|---|
| **A. Rules** | Accountant/CA ke saath PF, ESI, PT, TDS aur din ginne ke rules sign-off | M16-01 |
| **B. Structure** | Salary setup screen: school ke apne hisse, slab, templates, staff ka structure, sabki salary ek saath badhana. Sab date se lagu, preview ke saath. `gross_salary` se shuruaat | M16-02 |
| **C. Ginti** | Holiday par "kis par lagu", katauti ka prastav, **principal ki katauti approval**, PF/ESI/PT, join/chhodne ke din | M16-03 |
| **D. Sheet** | Banao → check → approve → pay, append-only | M16-04, M16-06 |
| **E. Accounts** | `PayrollPaid` listener, idempotent | M16-07 |
| **F. Payslip** | Numbered PDF | M16-05 |
| **G. Extra** | Advance/loan, hold/aadhi payment, NEFT file, sarkaar ko jama | M16-11 … M16-14 |
| **H. App** | Staff ki apni payslip API | M16-15 |
| **I. Test** | **Ek poora mahina accountant ke saath, zero mismatch** | M16-08 |
| **J. Help** | Help pages, mobile layout check | M16-09, M16-10 |

Leave ka "payroll mein reflect" wala hissa (M17 exit gate) bhi **C** ke saath poora ho jayega.

---

## 14. Aapse ye sawaal (kaam shuru karne se pehle)

1. **Q1 · Ek din ki salary:** mahine ke din kaise ginein? Calendar din (28–31), fixed 30, ya sirf working days?
2. **Q2 · PF kis par:** pura Basic, ya ₹15,000 ki limit tak? Absent ki katauti ke baad wale Basic par ya poore par?
3. **Q3 · Late aane par:** kuch katega (jaise 3 late = ½ din), ya kuch nahi?
4. **Q4 · Attendance se katauti:** sab staff par, ya kuch par nahi (jaise principal)?
5. **Q5 · PT:** school kis state mein hai? Slab usi hisaab se lagega.
6. **Q6 · TDS:** pehle version mein accountant khud amount dalega, theek hai? Ya system tax calculate kare?
7. **Q7 · Payment:** zyada tar bank (NEFT) se ya cash se? Kis bank ka NEFT format chahiye?
8. **Q8 · Approve:** sirf principal, ya owner bhi? Accountant approve kar sakta hai?
9. **Q9 · Pehla version kitna bada:** sab ek saath (A–J), ya pehle sirf **B + C + D + F**? Yaani structure, sheet, approve aur payslip pehle, aur advance, NEFT aur app baad mein.

---

## 15. Sawaalon ke default jawab (2026-10-06, build ke liye chune gaye)

Owner ne "apni expertise se build karo" kaha. Isliye har sawaal ka ek default chuna gaya hai. **Har default ek setting hai**, school baad mein badal sakta hai. CA/accountant sign-off (M16-01) abhi bhi baaki hai.

| Sawaal | Default | Kahan badlega |
|---|---|---|
| Q1 ek din ki salary | **Calendar din** (October = 31). Options: fixed 30, working days | Payroll settings → `day_basis` |
| Q2 PF | Basic + DA (jin hisson par "PF mein gina jaye" tick hai), **katauti ke baad wali** kamaai par, **₹15,000 ki limit** (max ₹1,800). School bhi 12% | Settings: `pf_wage_ceiling` (khaali = koi limit nahi), rates |
| Q3 Late | **Kuch nahi katega.** Setting `lates_per_half_day` (jaise 3) bharne par har 3 late = ½ din ka prastav | Payroll settings |
| Q4 Attendance se katauti | Sab par chalu. Staff ke structure par "Attendance se katauti" ka tick (jaise principal ka band) | Settings + staff structure |
| Q5 PT | PT ka hissa ready milega, **slab khaali** (₹0). School apne state ka slab bharega | Salary setup → PT → slab |
| Q6 TDS | Accountant har mahine sheet par khud amount bharega | Sheet |
| Q7 Payment | Bank ya cash, dono. NEFT file (M16-14) baad mein | — |
| Q8 Approve | Admin aur Principal (`payroll.approve`). Accountant nahi | Settings → Permissions |
| Q9 Pehla version | **B + C + D + E + F**: structure, katauti approval, sheet, approve/pay, accounts entry, payslip. Advance, hold, NEFT, app aur sarkaar ko jama baad mein (Phase 2) | — |

Template ke baare mein ek saral faisla: **template sirf default hai, date se lagu staff ka structure hota hai.** Template badalne par preview dikhega aur chune hue din se un staff ke naye structure version banenge. Isse purane mahine kabhi nahi badalte (ADR-011), aur template ki apni versioning nahi chahiye.

---

## 16. Build contract (for the build agents)

All money is `decimal(12,2)`, handled as strings with bcmath, never floats. Every table has `school_id` (BelongsToSchool) and timestamps. Ability checks per §11.

### 16.1 Tables

- **`salary_components`**: `name`, `short_name`, `kind` (`earning`|`deduction`), `calc` (`fixed`|`percent_of`|`percent_of_gross`|`slab`|`manual`), `percent` decimal(7,3) null (default for new structures), `max_amount` null, `prorate` bool (cut for absent/LWP days), `counts_for_pf`, `counts_for_esi`, `taxable` bools, `ledger_id` null (accounts ledger; null = the default salary ledger), `system_code` null (`BASIC`,`DA`,`HRA`,`PF`,`ESI`,`PT`,`TDS`,`ADVANCE`; unique per school when set), `sort_order`, `is_active`.
  - `PF` and `ESI` are computed from payroll settings (rates, ceiling, limit) over the `counts_for_*` earnings, not from `percent`. `TDS` and `manual` components are typed on the sheet. `ADVANCE` is Phase 2 (always 0 for now).
- **`salary_component_bases`**: `component_id`, `base_component_id` (what a `percent_of` is a percent of).
- **`salary_component_slabs`**: `component_id`, `effective_from`, `from_amount`, `to_amount` null, `amount`. Looked up on the month's earned gross.
- **`salary_templates`**: `name`, `is_active`, `sort_order`. **`salary_template_lines`**: `template_id`, `component_id`, `value` decimal(12,3) (rupees for fixed, % for percent).
- **`staff_salary_structures`** (append-only versions): `staff_id`, `template_id` null, `effective_from`, `gross` (snapshot), `attendance_deduction` bool (default true), `pf_applicable`, `esi_applicable`, `pt_applicable` bools, `note`, `created_by`. Unique (`staff_id`,`effective_from`); saving the same date again replaces that version only while no approved run has used it.
- **`staff_salary_structure_lines`**: `structure_id`, `component_id`, `value` decimal(12,3), `is_override` bool ("Template se alag").
- **`payroll_settings`** (effective-dated rows): `effective_from`, `day_basis` (`calendar`|`fixed_30`|`working`), `attendance_deduction` bool, `lates_per_half_day` int null, `pf_employee_rate` 12, `pf_employer_rate` 12, `pf_wage_ceiling` 15000 null, `esi_employee_rate` 0.75, `esi_employer_rate` 3.25, `esi_gross_limit` 21000.
- **`holidays.applies_to`**: `students`|`staff`|`both`, default `both` (existing rows become `both`).
- **`payroll_deductions`**: `staff_id`, `date`, `reason` (`absent`|`half_day`|`lwp`|`over_balance`|`late`), `days` decimal(3,1), `status` (`pending`|`deduct`|`waive`|`convert`), `leave_type_id` null, `leave_request_id` null (the leave made by "convert"), `decision_note`, `decided_by`, `decided_at`, `superseded_at` null (attendance changed after the proposal; a fresh pending row replaces it). One live (not superseded) row per (`staff_id`,`date`,`reason`).
- **`payroll_runs`**: `year`, `month`, `period_start`, `period_end`, `status` (`draft`|`approved`|`paid`|`reversed`), totals (`total_gross`, `total_deductions`, `total_net`, `total_employer_pf`, `total_employer_esi`), `prepared_by`, `approved_by`/`approved_at`, `paid_by`/`paid_at`, `paid_on`, `paid_through_ledger_id`, `voucher_id` null, `reversed_by`/`reversed_at`/`reversal_reason`. One non-reversed run per (school, year, month).
- **`payroll_lines`**: `run_id`, `staff_id`, `structure_id`, `is_teaching`, `staff_name`/`employee_code`/`designation` snapshots, `days_in_month`, `eligible_days` (clipped to joined_on/left_on), `lop_days` (approved cuts), `pending_days` (awaiting the principal, not cut), `payable_days`, `gross_full`, `gross_earned`, `total_deductions`, `net`, `employer_pf`, `employer_esi`, `payslip_no` null, `remarks`.
- **`payroll_line_components`**: `line_id`, `component_id`, snapshots `name`, `short_name`, `kind`, `system_code`, `full_amount`, `amount`, `is_manual`, `sort_order`.

A **draft** run may be rebuilt (lines replaced). From **approved** on nothing in it changes; a mistake is a reversal (ADR-009).

### 16.2 Services every part relies on

- `App\Services\Payroll\SalaryCalculator` (pure, no writes): `compute(StaffSalaryStructure $s, PayrollSetting $settings, string $ratio = '1', array $manual = [], ?CarbonInterface $on = null): array` (`$on` = the day slabs are read on; the run passes its `period_end`, see §16.4) returning `lines` (component_id => full, amount, kind, ...), `gross_full`, `gross_earned`, `deductions`, `net`, `employer_pf`, `employer_esi`. `$ratio` = payable ÷ days in month (bcmath, 6 dp); only `prorate` earnings are cut. Order: fixed → percent_of (dependency order) → percent_of_gross → slab → PF/ESI/PT → manual. Each component rounded to whole rupees. `splitGross(SalaryTemplate $t, string $gross): array` for the gross-first path.
- `App\Services\Payroll\PayrollSettingsService`: `on(CarbonInterface $date): PayrollSetting` (defaults if none), `save(array $data, $from)`.
- `App\Services\Payroll\SalarySetupService`: components + slabs, templates, `structureOn(Staff, $date): ?StaffSalaryStructure`, `saveStructure(Staff, array, $from)`, `previewTemplateChange`/`applyTemplate`, `previewRaise`/`applyRaise`, `seedDefaults()` (§4.1), `seedFromGrossSalary()` (§4.7).
- `App\Services\Payroll\PayrollDeductionService`: `propose(int $year, int $month): int` (idempotent; supersedes changed days), `forMonth(...)`, `decide(PayrollDeduction, string $status, ?string $note, ?int $leaveTypeId)`, `decideAll(int $year, int $month, ?int $staffId = null)`, `approvedDays(Staff, $from, $to): string`, `pendingDays(Staff, $from, $to): string`.
- `App\Services\Payroll\PayrollRunService`: `generate(int $year, int $month): PayrollRun`, `setManual(PayrollLine, int $componentId, string $amount)`, `approve(PayrollRun)` (payslip numbers, series `PS`), `pay(PayrollRun, int $throughLedgerId, $paidOn)` → `App\Events\PayrollPaid`, `reverse(PayrollRun, string $reason)` → `App\Events\PayrollReversed`.
- `App\Listeners\Accounts\PostPayrollToAccounts`: source keys `payroll_run:<id>:paid` / `payroll_run:<id>:reversed`, through `PostingService`; failures logged, never thrown (like `PostFeesToAccounts`).

### 16.3 Screens and routes (Staff → Payroll)

| Route name | Path | Class | Ability |
|---|---|---|---|
| `payroll.index` | `/payroll` | `Livewire\Payroll\PayrollRuns` | `payroll.view` |
| `payroll.run` | `/payroll/runs/{run}` | `Livewire\Payroll\PayrollRunSheet` | `payroll.view` |
| `payroll.setup` | `/payroll/setup` | `Livewire\Payroll\SalarySetup` | `payroll.structure` |
| `payroll.deductions` | `/payroll/deductions` | `Livewire\Payroll\DeductionApprovals` | `payroll.approve_deductions` |
| `payroll.payslip` | `/payroll/payslips/{line}` | `PayslipController@show` (PDF) | `payroll.view` |
| `payroll.payslips` | `/payroll/runs/{run}/payslips` | `PayslipController@run` (PDF) | `payroll.view` |

### 16.4 What phase 1 built (read before building on it)

Everything in §16.1 exists as migrations `2026_10_06_300000` … `301300` (resumable), with models in `App\Models\Payroll\*`. Additions and exact semantics the other parts rely on:

**Schema additions to §16.1**
- Every child table also carries `school_id` (BelongsToSchool everywhere). `salary_components` and `salary_templates` carry `created_by`/`updated_by`; `salary_component_slabs` and `payroll_settings` carry `created_by`.
- `salary_templates.name` is unique per school. `salary_template_lines` and `staff_salary_structure_lines` are unique per (parent, component). `salary_template_lines.value` is nullable.
- `payroll_runs.live_month` is a stored generated column (`year*100+month` while not reversed, else NULL) with unique (`school_id`, `live_month`): the "one non-reversed run per month" rule is in the database. Never write it.
- `payroll_deductions.live` is a stored generated column (1 while `superseded_at` is NULL) with unique (`staff_id`, `date`, `reason`, `live`). Supersede a row by setting `superseded_at`, then insert the fresh pending one. Use the `live()` scope.
- `payroll_lines`: unique (`run_id`, `staff_id`) and (`school_id`, `payslip_no`). Lines and line components cascade-delete with a draft run, so "rebuild a draft" may delete its lines.

**Append-only guards (model events throw `App\Exceptions\LedgerIsAppendOnly`)**
- `PayrollRun`: a draft changes freely. After that only the next status (`PayrollRun::TRANSITIONS`: draft→approved, approved→paid|reversed, paid→reversed) and the step columns (`approved_*`, `paid_*`, `paid_on`, `paid_through_ledger_id`, `voucher_id`, `reversed_*`) may change. Only a draft may be deleted. Set totals **before or in the same save** as `status = approved`.
- `PayrollLine`: changes only while its run is a draft (read fresh from the DB). Once approved the one write allowed is setting `payslip_no` from NULL, once — so `approve()` may set the status first and number the lines after.
- `PayrollLineComponent`: changes only while its run is a draft.

**Constants**: `SalaryComponent::KIND_*`, `CALC_*`, `SYSTEM_CODES`, `STATUTORY` (PF, ESI, PT), `DEFAULTS` (the §4.1 list for `seedDefaults()`, `bases` given as system codes); `PayrollSetting::DAY_BASIS_*`; `PayrollDeduction::REASON_*`, `STATUS_*`; `PayrollRun::STATUS_*`, `TRANSITIONS`; `Holiday::APPLIES_STUDENTS|STAFF|BOTH`, `APPLIES_TO`. `Staff::salaryStructures()` (oldest first).

**`PayrollSettingsService`**: `on($date)` returns the latest row on or before the date, else an **unsaved** `PayrollSetting` with `DEFAULTS` (§15). `save($data, $from)` fills missing keys from what is in force on `$from`, validates (DomainRefusal with a field), replaces a row of the same date. Rates are percents; `pf_wage_ceiling` NULL/'' = no ceiling; `lates_per_half_day` NULL/0/'' = never.

**`SalaryCalculator::compute()`**
- Returns `lines` keyed by component_id, each `{component_id, name, short_name, kind, calc, system_code, full, amount, is_manual, sort_order}`, sorted by `sort_order`; plus `gross_full`, `gross_earned`, `deductions`, `net`, `employer_pf`, `employer_esi`, `pf_wage`, `esi_wage`, `esi_applicable`, `ratio`. All money is a 2-dp string.
- Only **active** components on the structure count; PF/ESI/PT come from the structure's flags plus an active component with that system code (their structure value and `percent` are ignored).
- `percent_of_gross` on an **earning** is a percent of the structure's stated `gross` (the gross-first path); on a **deduction** it is a percent of the earned gross. Earnings are resolved in dependency order (so "DA = % of Basic" works when Basic is itself % of gross); a loop, or an earning that is a percent of a deduction, or any percent of a statutory/manual/slab component, is a DomainRefusal. A null structure value on a percent component falls back to the component's `percent`.
- `max_amount` caps the full month; a prorated amount is cut from the capped full amount.
- `manual` components and TDS: amount = `$manual[id]` if given, else the structure line's value, else 0; rounded to the rupee; negative, non-numeric or over `max_amount` is refused, and typing an amount for a non-manual component is refused. Manual earnings do not count for PF/ESI/PT or slabs. ADVANCE is always 0 (Phase 2).
- ESI eligibility is `gross_full` (before manual amounts) ≤ `esi_gross_limit`; employee and employer shares are rounded **up**. Everything else rounds half up to the rupee, per component; totals are sums of rounded components.
- `$ratio` must be 0–1 (InvalidArgumentException otherwise). Pass `bcdiv(payable_days, days_in_month, 6)`, and `'1'` when the structure's `attendance_deduction` is off.

**`SalaryCalculator::splitGross($template, $gross)`** returns `{values: component_id => value for structure lines, amounts: component_id => full rupees, gross, unallocated, solved_component_id}`. When the template has an active `BASIC` with calc `fixed`, Basic is solved so the earnings add up to the gross; otherwise the template's values stand and the shortfall is `unallocated`. Fixed parts above the gross are a DomainRefusal on field `gross`.

**Money helper**: `App\Support\Payroll\Rupees` (bcmath: `add`, `sub`, `mul`, `div`, `percent`, `cmp`, `min`, `max`, `round` half up, `ceil`, `money`). The fees module's float-based `Support\Fees\Money` is not used by payroll.

**Abilities**: `payroll.view` is the menu page; `payroll.structure`, `payroll.approve_deductions`, `payroll.prepare`, `payroll.approve`, `payroll.pay` are entries in `Abilities::ACTIONS`. Defaults per §11; migration `301300` moves stored `payroll.manage` grants. Menu: Staff → Payroll (ready) with children Salary sheets (`payroll.index`), Deduction approval (`payroll.deductions`, `payroll.approve_deductions`), Salary setup (`payroll.setup`, `payroll.structure`). All §16.3 routes are registered; the four Livewire classes and `PayslipController` (were stubs, now built - see §17) — no other agent needs to edit `routes/web.php` or `Menu.php`.

**Tests**: `Tests\Concerns\SetsUpPayroll` (`setUpPayroll()`, `payComponent('BASIC'|name)`, `salaryFor($staff, ['BASIC' => '18000', …], [attrs])`, `slabFor($component, [[from, to, amount], …], $from)`, `payrollStaff()`, `payrollUser('accountant')`) — it writes `SalaryComponent::DEFAULTS` directly, not through SalarySetupService. Factories in `Database\Factories\Payroll`: `SalaryComponent::factory()` (`earning()`, `deduction()`, `fixed()`, `percentOf(...$bases)`, `percentOfGross($pct)`, `slab()`, `manual()`, `inactive()`), `SalaryComponentSlab`, `SalaryTemplate` (`withLines([id => value])`), `StaffSalaryStructure` (`withLines([id => value | [value, is_override]])`, `statutory()`), `PayrollDeduction` (`halfDay()`, `decided($status)`), `PayrollRun` (`month($y, $m)`), `PayrollLine`.

---

## 17. Pehla version bana (2026-10-06)

**Bana:** B + C + D + E + F (§15 Q9). Salary setup, katauti approval (holiday "kis par lagu" ke saath), mahine ki sheet → approve → pay → reverse, accounts mein entry, numbered payslip PDF, aur chaar help pages.

**Build ke dauran liye gaye faisle** (CA sign-off M16-01 mein dobara dekhna hai):

- Template sirf default hai. Template badalne se kisi staff ka Basic nahi badalta. Salary badhani ho to "Raise salaries".
- Jo hissa kisi salary mein use ho chuka hai, uska type (fixed ya %) lock ho jaata hai. Badalna ho to band karo aur naya jodo.
- "Leave mein badlo" sirf Absent aur Half day par milta hai, kyunki LWP pehle se leave hai.
- Attendance se katauti band ho tab bhi join aur chhodne ki date mahina kaatti hai.
- Fixed 30 din aur mahine ke beech join: eligible = 30 − jitne calendar din roll par nahi the.
- Sheet approve nahi hogi agar koi din principal ki approval mein baaki hai, ya sheet banne ke baad kisi ki salary badli. Is case mein "Build again" karna hoga.
- Salary mahina khatam hone se pehle bhi di ja sakti hai (period start se aaj tak koi bhi din).
- Reversal `PostingService::cancel()` se hota hai (jaise fees mein), isliye ulti entry ka source key `reversal:<voucher_id>` hai.
- Payslip ke liye department, PF/ESI number aur bank, sheet banne ke din `payroll_lines` par copy ho jaate hain (migration `301400`).

**Abhi baaki (Phase 2):** M16-01 CA sign-off, M16-08 ek mahina accountant ke saath, guest staff ka ghante ka rate, advance/loan (M16-11), sarkaar ko jama (M16-12), hold/aadhi payment (M16-13), NEFT file (M16-14), app mein payslip (M16-15), reports (§10), har hisse ka alag accounts khaata chunne ka option screen par, aur dashboard tile.
### Phase 2D (2026-10-06): payslips in the app, a ledger per component

- **M16-15, staff's own payslips on `/api/v1`:** `GET /payslips`, `GET /payslips/{id}`, `GET /payslips/{id}/pdf` (`Api\V1\PayslipController`, `PayslipResource` / `PayslipDetailResource`). No ability; `App\Support\Access\StaffSelfScope` (a scope class of its own, apart from ParentScope and TeachingScope) keeps every lookup to the token's own `staff` record. An admin sees only their own here. Everybody's payslips stay on the web behind `payroll.view`. The detail and the PDF come from `PayslipService::slip()` and the same `pdf.payroll.payslips` view, with the account masked.
  - **Decided:** only **approved** and **paid** sheets are shown. **Draft** and **reversed** sheets are left out entirely, not flagged: a reversed month is replaced by its corrected sheet, so the phone never shows two payslips for one month. Another person's payslip, a draft or a reversed one answers 404. A login with no staff record answers 403. If the licence leaves out the staff module, the answer is 403 `forbidden` (not `module_disabled`, which shuts the whole app).
  - `docs/api.md` → "My payslips", copied to the mobile repo.
- **Ledger per component:** the component drawer has an optional **Accounts ledger** (`salary_components.ledger_id`, which the poster already used). `SalarySetupService::ledgerOptions()` lists live, non-cash/bank ledgers of the school, group first. `saveComponent()` checks that the ledger belongs to the school, is switched on and has the right nature. Empty means the default.
  - **Deviation from the brief:** a deduction may go to a **liability or an income** ledger, not liability only. A uniform or bus recovery is income the school keeps; the run-service test already posted a deduction to `misc_income`. An earning goes to an **expense** ledger only.
  - PF, ESI, PT, TDS and ADVANCE always post to their own payable (or staff advance) ledger (`PayrollPoster::BY_CODE`), so they get no picker, and the service saves NULL for them.

### Phase 2A (2026-10-06): advances, hold and part payment, hourly pay

Built: M16-11 (advance / loan) and M16-13 (salary hold, part payment), plus pay by the hour for guest and part-time staff (§8). Migrations `2026_10_06_400100` … `400500`, all resumable.

**Schema**
- `staff_advances`: `staff_id`, `given_on`, `amount`, `instalment_amount`, `instalments` (planned count), `starts_year`/`starts_month`, `through_ledger_id`, `voucher_id`, `status` (`open`|`closed`|`cancelled`, CHECK), `note`, `closed_*`, `cancelled_*`, `cancel_reason`, `created_by`/`updated_by`. What was given (staff, day, amount, ledger) never changes; the schedule (instalment, status, note) may. Never deleted. The balance is `amount − SUM(recoveries)`, never stored.
- `staff_advance_recoveries` (append-only): `advance_id`, `kind` (`payroll`|`cash`|`reversal`), `payroll_line_id`, `year`, `month`, `recovered_on`, `amount` (negative only on a reversal), `through_ledger_id`/`voucher_id` (cash rows), `reversal_of_id` (unique), `note`, `created_by`.
- `staff_advance_skips`: (`advance_id`, `year`, `month`) unique, `note`. A schedule note, not money: un-skipping deletes the row, allowed only while that month's sheet is not approved.
- `payroll_lines`: `hours` decimal(6,2) (hourly lines only, else NULL); `held` bool default false, `pay_now` (the part paid with the sheet on a held line; NULL = a plain hold), `hold_reason`, `held_by`, `held_at`; `released_at`, `released_by`, `release_paid_on`, `release_through_ledger_id`, `release_voucher_id`. Two **stored generated** columns for reports and the NEFT file, never written: `paid_with_sheet` = held ? COALESCE(pay_now, 0) : net, and `held_amount` = held ? net − COALESCE(pay_now, 0) : 0. **Reports and the bank file should use `paid_with_sheet`, not `held`**: a part-paid line is `held = 1` and still pays `pay_now` with the sheet.
- `staff_salary_structures`: `pay_basis` (`monthly` default | `hourly`), `hourly_rate` decimal(12,2) NULL.

**Rules decided while building** (to confirm with the CA in M16-01)
- Advances and instalments are whole rupees, as every payslip figure is.
- A month's instalment = for each open advance that has started and is not skipped that month, min(instalment, balance); the sheet cuts min(that total, net before the advance). A short month does not catch up later; the schedule simply runs longer. Two advances are cut together, oldest first.
- Recoveries are written on **approve** (not on a draft), split oldest first (up to each one's instalment, then up to its balance). An advance at zero is closed. **Reverse** writes a mirror row for each and reopens a closed advance. Approve is refused (and the draft shows *Advance changed*) when the instalment the sheet would cut today differs from what it cut — an advance given, skipped, changed or closed after the build.
- Give: PV Dr `staff_advance` / Cr cash-bank, source key `staff_advance:<id>:given`, posted **inside** the giving transaction (a locked month refuses the advance). Close early: RV Dr cash-bank / Cr `staff_advance` for the whole balance, `staff_advance:<id>:repaid`, a `cash` recovery row, status closed. Cancel: only with no recoveries; `PostingService::cancel()` of the given voucher.
- Recovery starts no earlier than the month given, and never in a month whose sheet is approved or paid.
- Hold: on a draft or approved sheet (ability `payroll.pay`), reason required, `pay_now` optional and less than net. A hold survives a rebuild (like typed amounts and hours). Approve refuses a held line whose `pay_now` is no longer below its net. Lines may write the hold columns only while their sheet is approved, the release columns only once while it is paid (the `PayrollLine` guard).
- Pay: `PayrollPaid.heldNet` = SUM(`held_amount`); the poster credits the bank with `totalNet − heldNet` and `salary_payable` with `heldNet`.
- Release (*Pay rest*): only on a paid sheet whose voucher is in accounts, dated between the sheet's payment day and today; PV Dr `salary_payable` / Cr cash-bank, source key `payroll_line:<id>:released`, posted inside the transaction. One release per line pays everything still held.
- Reverse of a paid sheet: `PayrollReversed.releasedLineIds` lists released lines; the poster cancels each release voucher as well as the sheet's.
- Hourly: `SalaryCalculator::compute(..., ?string $hours = null)` — Basic's full and earned amount = round(hourly_rate × hours), whatever Basic's own calc; the day ratio is ignored; other components and PF/ESI/PT work as usual. Needs an active, non-manual Basic. `PayrollRunService::setHours()` on a draft; hourly lines are never cut for days and their pending days do not block approval. Attendance proposals (`PayrollDeductionService::propose()`) skip staff whose structure in force at the month end is hourly (wrap-up); proposals made before that are superseded on the next refresh.
- The payslip prints the advance still owed after that month (by recoveries up to that month, so a reprint reads the same) and, for a held line, what was held and when it was paid.

**Salary setup for hourly staff** (built in the wrap-up, 2026-10-06; the staff list shows "₹X / hour", a raise of Basic skips hourly staff, and the run sheet has a **Bank file** (Excel) button for `payroll.pay` on an approved or paid sheet): on the staff structure form, a **Pay basis** choice (By the month / By the hour) saving `pay_basis`, and an **Hourly rate** money field saving `hourly_rate`, required when hourly. An hourly structure needs the Basic line present (any value; it is replaced by rate × hours). `SalarySetupService::saveStructure()` should accept and validate both (`pay_basis` in `StaffSalaryStructure::PAY_BASES`, `hourly_rate` ≥ 0 when hourly, NULL when monthly) and include them in "did the version change" comparisons.

### Phase 2C (2026-10-06): reports, the NEFT file, the dashboard tile

Built: §10 reports and M16-14. `App\Services\Payroll\PayrollReportService` (read only, from the sheet's snapshots — nothing is worked out again), `PayrollReportExport` (OpenSpout via `Support\Imports\Sheet`), `PayrollExportController`, the **Payroll reports** screen (`payroll.reports`) and help page `docs/help/payroll-reports.md`.

- **Reports:** salary register (month: a column per component, earnings then deductions by sort order, gross, deductions, net, employer PF/ESI, totals), staff-wise annual (April–March, everyone or one person, month by month with totals — for Form 16) and the bank transfer list. Only **approved** and **paid** sheets; draft and reversed never.
- **Bank list / NEFT:** the amount is `paid_with_sheet` where the hold columns exist (a plain hold is left out, a part payment pays `pay_now`, marked "Part, rest on hold"); net pay otherwise. Bank details are the line's snapshot, falling back to the staff record for an older line (as the payslip). The NEFT file (`payroll.bank-file`, `payroll.pay`, `?format=xlsx|csv`) is a **generic** layout — beneficiary name, account no., IFSC, amount, narration `Salary Oct 2026`; each bank has its own bulk template. It is refused (422, naming who) while any row lacks an account number or IFSC or has an IFSC that is not `AAAA0XXXXXX`; the screen shows the same sentence and hides the buttons. Account numbers are masked on screen and in the Excel list unless the person holds `payroll.pay`. A release of held salary later is **not** in any NEFT file yet.
- **Dashboard tile** `dashboard.payroll` ("This month's salary", data ability `payroll.view`): the latest non-reversed sheet (a draft says so), net pay, staff count, link to the sheet. It is a finance card: listed in `DashboardSections::MONEY` (so admin, principal and the accountant start with it, through the existing `Abilities` lists) and boxed on Permissions as **Dashboard · salaries**. The books' cards are now `DashboardSections::BOOKS_CARDS`; the web dashboard reads the books only for those. Migration `2026_10_06_420000` gives the card to admin/principal/accountant roles the school already edited.

### Phase 2B (2026-10-06): PF, ESI, PT and TDS to the government (M16-12)

Built: `statutory_payments` (migration `2026_10_06_410000`), `App\Models\Payroll\StatutoryPayment`, `App\Services\Payroll\StatutoryService`, `App\Services\Payroll\StatutoryReportService`, the **PF, ESI, PT and TDS** screen (`payroll.statutory`, `Livewire\Payroll\StatutoryDues`) and help page `docs/help/statutory-dues.md`.

- **Schema:** `kind` (`PF`|`ESI`|`PT`|`TDS`, CHECK), `year`/`month` (the salary month, not the deposit day), `amount` (> 0, CHECK), `paid_on`, `through_ledger_id`, `challan_no`, `note`, `exceeds_due`, `voucher_id`, `status` (`posted`|`reversed`, CHECK), `reversal_voucher_id`, `reversed_by`/`reversed_at`/`reversal_reason`, `created_by`. Append-only: the model allows only linking the voucher once and posted → reversed.
- **Due** for a month = what its **paid** sheet put into the payable, from the snapshots: PF = SUM(PF component) + SUM(`employer_pf`), ESI likewise, PT and TDS their components — the same figures `PayrollPoster` credits. An approved-only sheet owes nothing yet; a reversed sheet drops out. **Balance** = due − posted deposits; it can go negative (a sheet reversed after its PF was deposited) and the screen says *Deposited extra*.
- **Pay:** PV Dr `<kind>_payable` / Cr cash-bank, source key `statutory:<id>:paid`, posted **inside** the recording transaction (a locked month or closed year refuses the deposit). More than the balance is refused unless `allowExcess` with a note (`exceeds_due` set). Dated between the 1st of the salary month and today. Concurrent deposits for one month serialise on the month's `payroll_runs` row (`FOR UPDATE`). Ability `payroll.pay`.
- **Reverse:** `PostingService::cancel()` of the deposit's voucher (so the mirror's source key is `reversal:<voucher_id>`), reason required, row marked reversed. Ability `payroll.pay`.
- **Returns** (from the approved or paid sheet, never a draft): PF with the EPFO split — EPF wages = the earned non-typed `counts_for_pf` earnings capped at the month's `pf_wage_ceiling`; EPS and EDLI wages = min(EPF wages, ₹15,000); EPS = min(round(8.33% × EPS wages), ₹1,250, employer PF); employer EPF = employer PF − EPS; NCP days = `lop_days`. ESI (IP number, paid days, gross, shares at the month's rates), PT and TDS (with PAN from the staff record) staff-wise. Excel through OpenSpout, and the PF **ECR** text file (`UAN#~#NAME#~#GROSS#~#EPF WAGES#~#EPS WAGES#~#EDLI WAGES#~#EPF EE#~#EPS ER#~#EPF ER#~#NCP DAYS#~#REFUND`, whole rupees, members without a UAN left out and named on screen).
- **To confirm in M16-01:** the EPS rate, wage ceiling and ₹1,250 cap (`StatutoryReportService::EPS`); members over 58 or joined after 01/09/2014 above the ceiling (no EPS — not modelled); NCP days rounded to whole days in the ECR; and the ECR layout itself against EPFO's current spec before any upload. Due dates (PF/ESI by the 15th, TDS by the 7th) are not shown — not signed off.
