# Fees Setup Plan: Class-wise fee, Excel import, Monthly option

> **Status:** sirf plan hai. Abhi code nahi likha. Owner "shuru karo" bolenge tab development hoga.
> **Date:** 2026-10-13 (owner ke 2 points ke baad update kiya)
> **Task list:** [fees-class-wise-instalments-tasks.md](fees-class-wise-instalments-tasks.md)
> **Purana fees design:** [fees-module.md](fees-module.md)
> **Example school:** St. Joseph First Step School, Patan (Session 2026-27)

---

## 0. Owner ke points (2026-10-13)

1. **Excel import tabhi hoga jab sab match kare.** Excel ke fee heads, classes aur kishton (quarter/month) ke naam ERP mein bane hue naamon se milne chahiye. Ek bhi cheez na mile to import nahi hoga. ERP batayega ki kya nahi mila.
2. **Fee heads dynamic rahenge.** Admission fee, Tuition fee fixed nahi hain. School apne heads khud bana sakti hai, jaise Transport fee, Computer fee, Exam fee. Excel ke columns bhi ERP ke heads ke hisaab se banenge.

---

## 1. Sheet ko kaise samjha

| Column | Matlab |
|---|---|
| **Admission Fee** | Ek baar lagti hai, sirf **naye bachche** ko |
| **fees (2024) / (2025)** | Purane saal ki **monthly** fee. Sirf record ke liye |
| **April-June, July-Sept, Oct-Dec, Jan-Mar** | Tuition fee ki 4 quarterly kishtein (installments) |
| **Existing Student** | 4 quarter ka total (Class I: 6900 × 4 = 27600) |
| **New Student** | Existing + Admission (Class I: 27600 + 4500 = 32100) |

**Kaam ki baat:** quarter ki fee = 2025 wali monthly fee × 3 (Class I: 2300 × 3 = 6900).
Isliye quarter ko 3 mahine mein todna aasaan hai, har mahine ki fee seedhi 2300 aayegi.

---

## 2. Abhi ERP mein kya hai

Kaafi kuch pehle se bana hai:

- **Fee heads:** school khud bana sakti hai (naam, code, type, default amount). Ye pehle se dynamic hain.
- **Head kis par lagega:** database mein pehle se hai (`applies_to`: sab par / sirf naye / sirf purane). Screen par ye theek se dikhana hai.
- **Installment plans:** One-time / Annual / Termly / Quarterly / Monthly / Custom, har kisht ka naam aur due date.
- **Head ka plan:** har head kisi ek plan par chalta hai (Tuition → Quarterly, Admission → One-time, Transport → Monthly).
- **Fee groups:** ek group mein kuch heads, har head ka group mein apna amount (jaise "CLASS (I-V) FEE").
- **Assign to students:** group chuno, class chuno, bachchon par tick karo, save karo.
- **Bakaya (demand):** har bachche ki har head ki har kisht ka alag bakaya. Payment, fine, receipt, dues report sab isi se chalte hain.
- **Mid-year rule, fine rule, concession, waive off:** pehle se bane hain.

**Kya kami hai:**

1. Group kisi class se juda nahi hai. Har class ke liye haath se group chuno aur bachchon par tick karo.
2. Excel se fee import nahi hoti. 10-12 classes ka rate haath se bharna padta hai.
3. Kisi **ek** bachche ki kisht quarterly se monthly nahi ho sakti.
4. "Sirf naye bachche ko" wala niyam database mein hai, par setup screen par saaf nahi dikhta.

---

## 3. Kaunsa better hai: abhi wala ya naya?

### Seedha jawab

**Naya wala better hai, lekin purane ko hata kar nahi, uske upar bana kar.**
Naya plan abhi ke setup ka hi agla kadam hai. Heads, plans, groups, bakaya, ledger sab waise hi rahenge.

### Comparison

| Baat | Abhi wala setup | Naya plan |
|---|---|---|
| Fee heads | Dynamic | Dynamic (waise hi), "kis par lagega" saaf dikhega |
| Fee kis hisaab se | Group (class band), class se juda nahi | Group class se juda, class ke bachche apne-aap |
| Rate bharna | Har group mein haath se | Excel (ERP ka template) ya haath se |
| Bachchon par lagana | Har class par tick karke | Ek button, preview ke saath. Naya admission auto |
| Admission fee | Galti se sab par lag sakti hai | Sirf naye bachche par, apne-aap |
| Ek parent ko monthly | Nahi ho sakta | Ho sakta hai, sirf usi bachche/parent ka |
| Live school par asar | Chal raha hai | Kuch nahi tootega, sirf naye option judenge |

### Naya kyun better hai

1. **Bharat ke zyadatar school class-wise fee lete hain.** St. Joseph ki sheet bhi class-wise hai.
2. **Galti kam hogi.** Haath se tick karne mein bachcha chhoot jaata hai. Auto-assign + preview se nahi hoga.
3. **Setup jaldi hoga.** Excel import se pura session ka rate 5 minute mein. Naye school ko jodna bhi aasaan.
4. **Monthly option asli zaroorat hai.** Mushkil wale parent ko quarter ka paisa ek saath bhaari padta hai.
5. **Paisa ka hisaab safe rehta hai.** Monthly karne par purana bakaya mitaya nahi jaata. Ledger mein ulti entry (reversal) karke naya bakaya banta hai. Total wahi, receipt pehle jaisi sahi.
6. **Strict Excel match se galat data andar nahi aata.** Naam na mile to import ruk jaata hai, isliye "Tution" jaisi spelling galti se naya head nahi banta.

### Kahan dhyan rakhna hai (risk)

- **Live school (1.6.0) abhi wala setup use kar raha hai.** Purana tarika (band group + tick) chalta rahega. Class link **optional** hoga.
- **"Fees class-wise nahi" wala purana faisla (2026-09-25):** tab group ko class band ke liye banaya tha. Naya plan usi group ko class se jodta hai. Purana "class price list" wapas nahi la rahe.
- **Monthly ka galat use:** ye option permission ke peeche hoga aur har badlaav ka record rahega.

### Jo nahi karna chahiye (galat raaste)

- Har class ke liye alag "Monthly" aur "Quarterly" group banana. Groups double ho jaayenge.
- Monthly karne ke liye bachche ka pura group badalna. Paid quarter ka record toot jaata hai.
- Excel import mein jo naam na mile uska naya head / class apne-aap bana dena. Galat spelling se kachra banega.
- Excel bina preview ke seedha save karna.

---

## 4. Kya banayenge: 5 hisse

### Hissa A: Fee heads dynamic (pehle se hai, thoda saaf karna hai)

- School **Fee heads** screen par naya head bana sakti hai: Transport fee, Computer fee, Exam fee, Annual charge, kuch bhi.
- Har head par 3 cheezein:
  1. **Naam** (yahi naam Excel ke column mein aayega)
  2. **Kisht ka plan:** One-time / Quarterly / Monthly / jo school ne banaya
  3. **Kis par lagega:** sab bachche / sirf naye bachche / sirf purane bachche
- Example:

  | Head | Plan | Kis par |
  |---|---|---|
  | Admission Fee | One-time | Sirf naye |
  | Tuition Fee | Quarterly | Sab |
  | Transport Fee | Monthly | Sab (jo bus lete hain unhi ko group mein) |

- Head ka naam ek school mein do baar same nahi ho sakta (Excel match ke liye zaroori).
- Jis head par bill ban chuka hai uska plan nahi badlega. Naam badal sakte hain.

### Hissa B: Class-wise fee setup

- Har class ka apna fee group: P.Group, Nursery, LKG, HKG, I … VI.
- Group mein jitne heads chahiye utne, har head ka class-wise amount.
- **Naya:** group ko class se jodna ("ye group Class I ka hai").
- Har plan ki kishton ki due dates ek baar set hongi (jaise Quarterly: 10 April, 10 July, 10 Oct, 10 Jan). Saari classes par lagengi.

### Hissa C: Excel import, strict match ke saath

**Template ERP se hi download hoga**, taaki naam pehle se sahi hon.

- Rows = school ki classes (ERP ke naam se).
- Columns = har head ki har kisht, ERP ke naam se. One-time head ka ek column.
- St. Joseph ka template aisa banega:

  | Class | Admission Fee | Tuition Fee - April-June | Tuition Fee - July-Sept | Tuition Fee - Oct-Dec | Tuition Fee - Jan-Mar |
  |---|---|---|---|---|---|
  | P.Group | 0 | 3600 | 3600 | 3600 | 3600 |
  | Class I | 4500 | 6900 | 6900 | 6900 | 6900 |

- School baad mein Transport Fee (Monthly) jode to template mein 12 naye columns aa jaayenge: "Transport Fee - April" … "Transport Fee - March".

**Match ka niyam (owner point 1):**

| Kya check hoga | Na mile to |
|---|---|
| Har **class** ka naam ERP ki class se mile | Import ruk jaayega. List: "Ye classes ERP mein nahi hain" |
| Har **head** ka naam ERP ke head se mile | Import ruk jaayega. List: "Ye heads ERP mein nahi hain" |
| Har **kisht** ka naam us head ke plan ki kisht se mile | Import ruk jaayega. List: "Tuition Fee ki ye kisht ERP mein nahi hai" |
| Amount number ho, minus na ho | Import ruk jaayega. Row aur column number ke saath |
| Koi extra / anjaan column ho | Import ruk jaayega. List: "Ye columns samajh nahi aaye" |

- Sirf **chhote-bade akshar aur faltu space** ka farak maaf hai ("tuition fee" = "Tuition Fee"). Baaki sab exact.
- ERP **apne-aap kuch nahi banayega**: na head, na class, na kisht. Pehle ERP mein banao, phir import karo.
- Sab match ho to **preview** dikhega: class-wise amount, aur total (Existing / New student). Confirm par hi save.
- Jis bachche ka bill ban chuka hai uska purana bill nahi badlega. Naya rate sirf bina-bill wali kishton par lagega.
- Sheet mein 2024/2025 jaise column hon to unhe hata kar upload karna hoga (ERP ka template use karo).

### Hissa D: Installment bachchon par lagana

- Button: **"Class ki fee sab bachchon par lagao"**. Pehle preview: "Class I: 42 bachche, 27600 har ek, 5 naye bachche +4500".
- Head ka "kis par lagega" niyam chalega: Admission sirf naye bachche ko (jinka admission isi session mein hua).
- Naya admission hote hi uski class ki fee apne-aap lag jaayegi.
- Beech saal mein aaye bachche par pehle se bana "mid-year" rule chalega.
- Purana "tick karke assign" wala screen bhi chalta rahega (jaise Transport sirf bus wale bachchon ko).

### Hissa E: Kisi parent ko monthly kisht

Student ke fee panel mein button: **"Quarterly se Monthly karo"**.

Example, Class III (7500 ka quarter):

| Pehle | Baad mein |
|---|---|
| Jul-Sep: 7500 (10 July) | July: 2500 (10 July) |
| | Aug: 2500 (10 Aug) |
| | Sep: 2500 (10 Sep) |

**Niyam:**

- Sirf un heads par jo Quarterly (ya kisi badi kisht) par hain. One-time head (Admission) nahi tootega.
- Jo quarter **pura paid** hai, wo waise hi rahega.
- **Aadha paid** quarter ho to bacha hua paisa hi mahino mein bantega.
- School chun sakti hai ki **kis quarter se** monthly shuru ho.
- Amount 3 se barabar na bate to aakhri mahine mein adjust (jaise 1000 → 333 + 333 + 334).
- **Bhai-behen (siblings):** ek tick, "is parent ke sabhi bachchon par lagao".
- **Wapas quarterly:** tab tak ho sakta hai jab tak monthly wali kisht mein payment nahi aayi.
- Concession pehle se laga ho to wo bhi mahino mein usi hisaab se batega.
- Fine, dues list, receipt aur mobile app sab nayi monthly dates ke hisaab se chalenge.
- Har badlaav ka record: kisne, kab, kyun (note zaroori).

---

## 5. Database mein kya badlega (chhota sa)

| Kya | Kyun |
|---|---|
| Fee group ↔ class ka rishta (nayi chhoti table) | Group kis class ka hai. Ek group kai class ka ho sake |
| Fee head ke naam par unique niyam | Excel match ke liye ek naam = ek head |
| Monthly split ka record (nayi table: kis bachche ka, kaunsa quarter, kab, kisne, note) | Wapas quarterly karna aur history dikhana |
| Bakaya (demand) par "kahan se toota" ka link | Monthly bakaya ko uske quarter se jodna |

- Ledger mein kuch delete / update nahi hoga. Sirf ulti entry + nayi entry.
- Live DB par sirf **update SQL** jaayega. Data replace nahi hoga, licence ko haath nahi lagayenge.

---

## 6. Kaam ka order (detail task file mein)

| Hissa | Kaam |
|---|---|
| 1 | Sawaalon ke jawab + database |
| 2 | Hissa A: heads screen saaf karna |
| 3 | Hissa B: class-wise group |
| 4 | Hissa C: Excel template + strict import + preview |
| 5 | Hissa D: auto-assign + naye admission par auto |
| 6 | Hissa E: monthly split |
| 7 | Test + St. Joseph ki sheet se asli test + help page + mobile api.md |

---

## 7. Owner se faisle chahiye

> **2026-10-13: owner ne "kardo" bola, isliye neeche ke default se build ho raha hai.** Koi jawab alag ho to batao, badal denge.
>
> 1. Quarter ki dates school ke plan wali hi (setup mein badal sakte hain). Monthly mein quarter ki due date wala hi din, har mahine (10 July → 10 July, 10 Aug, 10 Sep).
> 2. Admission fee sirf school mein naye bachche ko. P.Group → Nursery wale ko nahi (wo pehle se enrolled hai).
> 3. Monthly: nayi permission `fees.split`, Admin aur Accountant ko.
> 4. Monthly par koi extra charge nahi, amount bilkul same.
> 5. Sibling tick default OFF.
> 6. Ek group kai classes ka ho sakta hai. Ek class ko ek head do group se nahi mil sakta.
> 7. Anjaan column par import ruk jaata hai.
> 8. 0 amount = wo head us class ke group mein nahi. Pehle se hai aur kisi ka bill nahi bana to hata diya jaata hai.

1. **Due dates:** Quarterly: 10 April / 10 July / 10 Oct / 10 Jan theek hai? Monthly mein har mahine ki 10 tareekh?
2. **Admission fee:** P.Group ka bachcha Nursery ya LKG mein jaaye to admission fee lagegi? (Sheet ke hisaab se nahi.)
3. **Monthly kaun kar sakta hai:** sirf Admin, ya Accountant bhi?
4. **Monthly par extra charge:** koi extra paisa, ya amount bilkul same?
5. **Sibling option:** default "sabhi bachchon par" ON ya OFF?
6. **Class link:** ek group kai classes ka ho sakta hai? (III, IV, V, VI ka rate same hai, toh ek group kaafi hoga.)
7. **Excel mein extra column:** anjaan column (jaise 2024/2025) par import ruk jaaye (plan mein abhi yahi hai), ya wo column chhod kar baaki import ho?
8. **Excel mein 0 amount:** 0 likha ho (jaise P.Group ki Admission Fee) to us head ko group mein rakhein (0 ka) ya group se hata dein?
