---
module: M16
title: Salary setup — salary components, slabs, templates, each staff member's salary, raises and payroll settings
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.structure]
requires: []
screens:
  - /payroll/setup
  - /payroll/setup?step=2
  - /payroll/setup?step=3
  - /payroll/setup?tab=settings
keywords:
  - salary setup
  - salary structure
  - salary component
  - basic
  - da
  - dearness allowance
  - hra
  - house rent allowance
  - allowance
  - deduction
  - pf
  - esi
  - professional tax
  - pt slab
  - tds
  - salary template
  - pay scale
  - increment
  - raise salary
  - salary hike
  - gross salary
  - payroll settings
  - pf ceiling
  - esi limit
  - days in a month
  - salary kaise set kare
  - salary structure kaise banaye
  - basic kaise badle
  - sabki salary badhao
  - increment kaise lagaye
  - template se alag
  - pt slab kaise bhare
  - accounts ledger
  - hourly rate
  - guest teacher
  - part time staff
  - ghante ke hisaab se salary
  - salary ledger
  - ledger kaise chune
audience: accounts, principal
---

# Salary setup (vetan ki setting)

**Staff → Payroll → Salary setup.** Yahan school tay karta hai ki salary kin cheezon se banti
hai, taiyaar salary dhaanche (templates) rakhta hai, aur har staff ki salary ek tareekh se set
karta hai. Har mahine ki salary sheet yahan ki setting se banti hai.

Page ke do tabs hain:

- **Salary setup** — teen steps: **Components**, **Templates**,
  **Staff salaries**.
- **Payroll settings** — mahine ke din kaise gine jaate hain, aur PF aur ESI ki dar.

**Poore page par ek niyam chalta hai: badlaav kabhi beete samay ko nahin badalta.**
Salary, slab ya setting *ek tareekh se* save hoti hai. Us tareekh se pehle ke mahine wahi
rakhte hain jis par unhe pay kiya gaya, isliye purani payslip hamesha same chhapti hai.

Ye page sirf wahi khol sakte hain jinke paas **Set salaries** (`payroll.structure`) hai —
default mein admin, principal aur accountant.

## Staff records ke gross se shuru karna

<!-- ability: payroll.structure -->

Agar staff records mein pehle se **Gross salary** hai, to sabse tez shuruaat ye hai:

1. **Salary setup** kholein. Jab tak yahan kisi ki salary nahin hai, upar ek note batata hai
   kitne staff ke record par gross hai.
2. **Start from staff gross salary** dabayein.

Har kaam karne wale staff jiske paas gross hai aur yahan salary nahin, use ek salary mil
jaati hai: **poora gross Basic ki tarah**, joining ke din se ya session ki shuruaat se, jo
baad mein ho. UAN wale ke liye PF on hota hai, ESI number wale ke liye ESI. Dobara dabane se
jinki salary pehle se hai unme kuch nahin badalta. Baad mein template se Basic ko todein
(step 3).

## Step 1: components

<!-- ability: payroll.structure -->

Component payslip ki ek line hai — kamai (Basic, DA, HRA) ya katauti (PF, PT, TDS, bus fee
ki katauti).

1. Agar list khaali hai, to **Add the usual components** dabayein: Basic, DA, HRA,
   Conveyance, Special allowance, PF, ESI, Professional tax, TDS aur Advance recovery.
2. Apna jodne ke liye **Add a component** dabayein aur drawer bharein:
   - **Name** aur **Short name on the payslip**.
   - **Kind**: Earning ya Deduction.
   - **Worked out as**: *Fixed rupees*, *Percent of other components* (tick karein ye kiska
     percent hai, jaise Basic), *Percent of gross*, *Slab (by gross)* ya *Typed each month*
     (jaise TDS ya bonus).
   - Percent component ke liye **Default percent**, aur agar ho to **Upper limit a
     month**.
   - Kamai ke liye: **Cut for days not paid**, **Counts for PF**,
     **Counts for ESI**, **Taxable income**.
   - **Accounts ledger** (zaroori nahin): neeche *Ledger* dekhein.
3. **Add component** dabayein.

Row par **Edit** wahi drawer kholta hai naam ya setting badalne ke liye. **↑ ↓** buttons
payslip mein kram tay karte hain.

- **Switch off** component ko nayi salaries par rokta hai; purani payslips mein ye dikhta rehta hai.
- **Remove** aisa component delete karta hai jo abhi kahin use nahin hua. Jise template,
  salary ya payslip ne use kiya hai wo uski jagah switch off hota hai.
- Jab template ya salary component use kar le, to uska **Kind** aur **Worked out
  as** nahin badal sakta — us par save ank ka matlab badal jaayega. Use switch off karein aur
  naya jodein.
- PF, ESI aur PT system nikaalta hai (**Payroll settings** aur PT slab se). Inke naam badal
  sakte hain; nikaalne ka tareeka nahin.

### Ledger: component Accounts mein kahan jaata hai

Jab mahine ki salary di jaati hai, payment apne aap Accounts mein jaata hai. Drawer ka
**Accounts ledger** chunta hai ki har component kis ledger mein jaaye. List account group se
bani hai.

- **Empty (Default)** zyadatar ke liye sahi hai. Kamai *Salary - teaching staff* ya
  *Salary - non-teaching staff* mein jaati hai, is par ki kise pay kiya ja raha hai.
  Katauti *Salary payable* mein jaati hai.
- **Kamai (earning)** kisi bhi **expense** ledger mein ja sakti hai, jaise alag
  *Hostel warden allowance* ledger.
- **Katauti (deduction)** **liability** ledger mein ja sakti hai, kisi aur ke liye rakhe paise
  ke liye (staff society ya insurer). Ye **income** ledger mein bhi ja sakti hai, jo paisa
  school rakhta hai (uniform ya bus ki vasooli).
- **PF, ESI, Professional tax, TDS aur Advance recovery** hamesha apne payable ledger mein
  jaate hain, isliye inka chunne ka box nahin hai.
- Sirf on ledgers chune ja sakte hain. Agar component ka ledger baad mein band ho jaaye, to
  list **Ledger switched off** dikhati hai. Agli salary se pehle doosra chunein, ya khaali
  chhod dein.
- Component list ka **Accounts ledger** column har ek ki pasand dikhata hai.

Badlaav us samay ke baad di gayi salaries par lagta hai. Pehle diye gaye mahine waise hi
rehte hain jaise post hue.

### PT slab bharna

Professional tax khaali slab se shuru hota hai, isliye bharne tak ₹0 kaatta hai.

1. *Professional tax* par **Edit** dabayein.
2. **Slab** ke neeche **Applies from** chunein, phir har band bharein: **Gross from**,
   **Gross up to** (aakhri ko "aur upar" ke liye khaali chhodein) aur **Cuts**.
   **Add a band** ek row jodta hai.
3. **Save slab** dabayein.

Band ek doosre par chadhne nahin chahiye. Slab us tareekh se save nahin ho sakta jo approve
hui salary sheet mein pehle se aati hai — baad ki tareekh se save karein.

## Step 2: templates

<!-- ability: payroll.structure -->

Template ek taiyaar salary dhaancha hai — "TGT Teacher", "Peon". Isse har teacher ke liye
same allowances baar-baar likhne se bachte hain.

1. Step 2 par jaayein aur **Add a template** dabayein.
2. **Template name** dein, is post ko jo components milte hain unhe tick karein, aur aam ank
   likhein: fixed rakam ke liye rupaye, percent ke liye percent (component ka default lene ke
   liye khaali chhodein).
3. **Add template** dabayein.

Template mein Basic sirf naye staff ka shuru ka ank hai — har vyakti apna Basic rakhta hai.
PF, ESI aur PT har vyakti ke liye on hote hain, template mein nahin.

### Jis template par staff hain use badalna

1. Template ko **Edit** karein aur uske ank badlein.
2. **Change the staff on it too** ke neeche **Applies from** chunein aur
   **Show who changes** dabayein.
3. List har us vyakti ko dikhati hai jiski salary badlegi: abhi ka gross, baad ka gross,
   farak aur baad ki take-home, aur har mahine ka kul farak. Jinki salary us tareekh ke baad
   badli hai wo **chhod diye jaate hain** — unki alag se badlein.
4. **Save and change N salaries** dabayein aur confirm karein.

Har vyakti apna Basic, apna gross aur **Own figure** mark kiya har ank rakhta hai.
**Save for new staff only** template save karta hai aur kisi ki salary nahin badalta.

## Step 3: har staff ki salary

<!-- ability: payroll.structure -->

List har kaam karne wale staff ko aaj laagu salary ke saath dikhati hai:
**Template**, **Basic → Gross**, take-home (**Net**) aur **Since**.
*No salary yet* bina salary wale ko dikhata hai; **Own figures** aisi salary dikhata hai
jiska koi hissa template se alag hai. **Template** ya **Show** (*No salary yet*,
*With own figures*) se filter karein.

1. Row par **Edit** (ya **Set salary**) dabayein.
2. **Applies from** chunein — is tareekh se mahine isi par pay honge.
3. **Template** chunein: uske components bhar jaate hain, vyakti ka Basic rehta hai.
4. Koi bhi ank badlein. Template se alag ank **Own figure** mark hota hai aur baad mein
   template badalne par bhi rehta hai.
5. Gross se kaam karna ho to **Gross a month** likhein aur **Split into the template**
   dabayein — Basic aisa nikalta hai ki kamai jodkar gross ho jaaye.
6. **PF**, **ESI**, **Professional tax**, aur **Cut for days not paid** tick karein
   (kisi ke liye band karein, jaise principal, jiski salary kabhi attendance par nahin chalti).
7. **A full month on this salary** (gross, katauti, take-home) dekhein aur
   **Save salary** dabayein.

Nayi tareekh se save karne par nayi salary judti hai; purani pehle ke mahinon ke liye rehti
hai. **Usi** tareekh par dobara save karne se wo salary badal jaati hai — jab tak approve hui
salary sheet ne use use na kiya ho; tab badlaav baad ki tareekh se save karein. Drawer ke
neeche **Salary history** har version dikhata hai.

### Ghante ke hisaab se pay

Guest aur part-time staff ke liye jinhe padhaye ghanton ka paisa milta hai:

1. Drawer mein **How they are paid** ke neeche **Pay basis: By the hour** chunein. Basic
   aapke liye tick ho jaata hai — ghante Basic ki tarah pay hote hain, isliye ise tick rehna
   chahiye; iska ank maayne nahin rakhta.
2. **Hourly rate** likhein aur **Save salary** dabayein.

Har mahine salary sheet par ghante likhe jaate hain, aur Basic rate guna ghante hota hai.
Baaki components, PF, ESI aur PT sabki tarah kaam karte hain. Koi din kabhi nahin katta, aur
is vyakti ke liye attendance ki katauti prastaavit nahin hoti. List Basic → Gross ki jagah
**₹250 / hour** dikhati hai, aur Basic ka **Raise salaries** inhe chhod deta hai: inka hourly
rate inke apne drawer mein badlein. Mahine wali salary par wapas jaane ke liye nayi tareekh se
**By the month** chunein.

## Sabki salary badhana

<!-- ability: payroll.structure -->

1. Step 3 par **Raise salaries** dabayein.
2. Chunein kya **Raise** karna hai (fixed rupaye wali kamai, aam taur par Basic),
   **By** *Percent* ya *Rupees*, kitna, **Applies from**, aur chahein to
   **Only staff on** ek template.
3. **Show who changes** dabayein, list aur total dekhein, phir **Apply to N staff** dabayein
   aur confirm karein.

Percent se badhotri poore rupaye mein round hoti hai. DA, HRA aur jo bhi Basic ka percent hai
wo apne aap peechhe chalte hain.

## Payroll settings

<!-- ability: payroll.structure -->

1. **Payroll settings** tab kholein.
2. **Applies from** chunein, phir set karein:
   - **Days in a month**: calendar ke din, hamesha 30, ya sirf kaam ke din.
   - **Cut salary for absent, half-day and leave-without-pay days** — sirf wahi din katte
     hain jo principal approve karta hai.
   - **Lates for half a day** — jaise 3; khaali ka matlab late se kabhi nahin katta.
   - **PF** staff aur school ka hissa, aur **PF wage ceiling** (khaali = koi seema nahin).
   - **ESI** staff aur school ka hissa, aur kitne gross tak ESI lagta hai.
3. **Save settings** dabayein. **Saved settings** har wo tareekh dikhata hai jab ye badle.

Shuru ke values (calendar ke din, ₹15,000 tak ki wages par PF 12% + 12%, ₹21,000 gross tak ESI
0.75% + 3.25%) default hain, salaah nahin — pehli salary sheet se pehle apne accountant ya
CA se pakka karein.

## Jaanne layak baatein

- Is page ka har badlaav **Activity log** mein likha jaata hai, kya tha aur kya bana.
- Pehle se approve hui salary sheet yahan kuch bhi karne se kabhi nahin badalti.
  Jo badhotri us tareekh se save hui jo approve hui sheet mein aati hai, wo us sheet ko
  dobara nahin kholti; farak baad ki sheet mein barabar karein.
