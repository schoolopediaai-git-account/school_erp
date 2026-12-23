---
module: M22
title: Activity log — who changed what, when, and on which screen
roles: [super_admin, admin, principal]
abilities: [settings.activity]
screens:
  - /settings/activity
keywords:
  - activity log
  - audit log
  - audit trail
  - history
  - who changed
  - who deleted
  - who removed
  - who collected
  - changed by
  - old value
  - new value
  - receipt cancelled
  - kisne badla
  - kisne change kiya
  - kisne delete kiya
  - kisne hataya
  - kab badla
  - purana record
  - log dekhna
audience: principal, admin
---

# Activity log (kaam ka record)

**System → Activity log** mein har wo badlaav dikhta hai jo application ne record kiya hai:
kisne kiya, kab kiya, kya hua, aur kis screen par. Ye sirf padhne ke liye hai — ismein
kuch bhi koi bhi edit ya delete nahin kar sakta. Upar daayein badge aaj ke record hue kaam ginta hai.

## Kya record hota hai

Har jodna, badalna aur hatana:

- **Students** aur unke **enrolments** (class, section, saal ka roll number),
  **staff**, aur **logins** (users). Password badalne par sirf itna dikhta hai ki
  password badla, *•••* ke roop mein, password khud kabhi nahin.
- **Fee setup** — fee heads, fee groups, plans aur instalments, price lists,
  fee kin students ko di gayi hai, aur concessions.
- **Masters aur settings** — school details, academic sessions, classes,
  sections, subjects, roles, master lists (aur districts), aur **System → Content**
  par badle gaye shabd.
- **Accounts setup** — ledgers aur ledger groups, accounts settings, har payment mode
  kahan jaata hai, aur month locks.

Aur ye kaam, har ek apni alag line ke saath:

- **Fees** — fees bill aur dobara bill karna, fees collect karna, maafi, late fine
  maafi, balance write off, concessions dena, approve aur wapas lena, aur
  receipts cancel karna.
- **Transfer certificates** — taiyaar, discard, issue, print, reprint,
  cancel.
- **Character certificates** — issue (ek ya poori class), print, reprint, cancel,
  aur certificate template badalna.

Yahan nahin milega: marks (**Marks register → Log** dekhein) aur attendance lagana.

## Kisne kuch badla, ye dhoondhna

1. **System → Activity log** par jaayein.
2. **Search** mein student ya staff ka naam, admission number, badlaav karne wale
   vyakti ka naam, ya kisi screen ka naam jaise *Fee setup* likhein. Search
   vaakya, record ke naam, vyakti ke naam aur screen mein dhoondhta hai.
3. Zaroorat ho to aur chhota karein:
   - **Who** — ek vyakti; sabke liye *Anyone*.
   - **What** — *Everything*, *Money moved*, *Fees*, *Students*, *Staff*,
     *Settings & masters* ya *Sign-ins*.
   - **From** aur **To** — tareekh, dd/mm/yyyy mein likhein.
4. List padhein, sabse naya pehle. Har row mein **When** (tareekh aur samay), **Who**
   (naam aur role — jab koi sign in nahin tha to *System*), **What happened** (ek
   vaakya jaise *Changed student "Riya Sharma (A-1024)" — dob*; field ke naam
   database wale naam mein dikhte hain) aur **Screen** (jis screen par kaam hua,
   jaise *Fees · Fee setup*; server par chalaye gaye command ke liye *console*) hota hai.
5. Jahan **Detail** column mein **3 fields** jaisa button dikhe, use dabayein aur
   **What moved** dekhein: har field ka purana value kata hua aur naya value uske paas,
   aur screen ka poora address. Band karne ke liye dobara dabayein.
6. **Clear filters** saare filter hata deta hai.

Filters page ke address mein rehte hain, isliye aap link copy karke kisi ko bhej sakte hain —
unhe wahi list dikhegi (agar unke paas bhi Activity log hai).

## Kya galat ho sakta hai

- **"Nothing matches"** — tareekh ki range badi karein, search ka chhota shabd likhein, ya
  **Clear filters** dabayein.
- **Money moved mein lagbhag kuch nahin dikhta** — abhi ye sirf cancel hui receipts
  pakadta hai. Collection, maafi, write-off aur concessions dekhne ke liye **Fees** chunein.
- **Fees mein fee head ya price list ka badlaav nahin dikhta** — **Fees** fee ke
  *kaam* dikhata hai (billing, collection, raahat). Fee setup ke badlaav
  **Everything** mein hain: fee head ya plan ka naam search karein.
- **Sign-ins mein kuch nahin dikhta** — sign-ins abhi log mein nahin likhe jaate.
- **Row mein *System* likha hai** — badlaav application ne khud kiya (scheduled job
  ya command), kisi sign in kiye vyakti ne nahin.
- **Jo badlaav aap dhoondh rahe hain wo nahin hai** — ho sakta hai wo *Kya record hota hai*
  ki list mein na ho (marks aur attendance nahin hote). Ya us samay log likha nahin ja saka:
  log ki wajah se asli kaam kabhi nahin rukta, isliye kabhi-kabhi ek khaali jagah ho sakti hai.
- **Page nahin khulta** — iske liye *Activity log* permission chahiye (default mein admin
  aur principal), jo **System → Permissions** par di jaati hai.
