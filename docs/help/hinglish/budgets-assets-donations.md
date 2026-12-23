---
module: M10
title: Budget, fixed assets, donations and monthly expenses
roles: [super_admin, admin, principal, accountant, clerk, auditor]
abilities: [accounts.reports, accounts.settings, accounts.view, accounts.journal, accounts.entry, accounts.approve]
screens:
  - /accounts/budgets
  - /accounts/fixed-assets
  - /accounts/donations
  - /accounts/recurring
keywords:
  - budget
  - budget vs actual
  - variance
  - over budget
  - fixed asset
  - asset register
  - depreciation
  - wdv
  - slm
  - written down value
  - donation
  - donor
  - 80g
  - pan
  - receipt
  - monthly expense
  - recurring
  - rent
  - reminder
audience: accounts, principal
---

# Budget, fixed assets, donations aur monthly expenses

## Budget — Accounts → Budget

**Set budget** (*Accounts settings* chahiye): har income aur expense ledger ke liye ek saal ki
amount. Agar budget nahi rakhna hai to box khaali chhod dein.

- **Copy last year's actuals** boxes mein wo bhar deta hai jo pichhle financial year mein sach mein
  aaya aur kharch hua, rupaye tak round karke.
- **Copy last year's budget** unhe pichhle saal ke budget se bharta hai.
- Copy karne se sirf boxes bharte hain — unhe rakhne ke liye **Save budget** dabayein. Band ho chuke
  financial year ka budget badla nahi ja sakta.

**Against actual** (jiske paas *Account reports* hai): har ledger jiska budget ya voucher hai,
chart of accounts ki tarah group karke, saath mein

- **Actual** — saal ke liye books kya dikhati hain (ya *Actuals up to* ki date tak);
- **Variance** — actual minus budget;
- **Used** — budget ka kitna percent actual hua.

Jo expense apne budget se upar hai wo shaded hota hai aur **Over budget** likha hota hai. Jo income apne budget se
kam hai us par **Short of budget** likha hota hai. Pending (bina approve hue) vouchers nahi gine jaate.

## Fixed assets — Accounts → Fixed assets

Register har asset ko uske ledger ke hisaab se dikhata hai (Furniture, Computers, Lab equipment, Vehicles,
Building, ya *Fixed assets* ke neeche aapka joda koi bhi ledger): cost, is saal ka depreciation,
ab tak ka kul depreciation aur chune hue saal ke 31 March ko **written-down value**.

**Add asset** (*Post journal entries* chahiye): tag, naam, ledger, jagah, purchase date, cost,
method aur rate. Rate ledger ke aam rate se apne aap bhar jaata hai — Furniture 10%,
Computers 40%, Lab equipment 15%, Vehicles 15%, Building 10% (WDV) — aur badla ja sakta hai.

- Kharid ko usi samay post karne ke liye (Dr asset ledger, Cr Cash / Bank) **Post a Payment voucher now**
  par tick karein. Agar kharid pehle se kisi Purchase bill ya Opening Balances se books mein hai
  to tick na karein.
- Books Beginning date se pehle khareede gaye asset ke liye **depreciation charged
  before these books** type karein, taaki uski value sahi se shuru ho.

### Depreciation kaise nikalta hai

- **WDV (written-down value):** saal ki shuruaat mein asset ki jo keemat hai uska rate %
  (cost minus pehle laga saara depreciation).
- **SLM (straight line):** har saal cost ka rate %, jab tak uski keemat zero na ho jaaye.
- **Part year:** jis saal khareeda gaya, us saal sirf purchase date se din gine jaate hain —
  *rakhe gaye din ÷ saal ke din*. Jis saal hataya gaya us saal bhi aisa hi (disposal
  date tak). Poora saal rakha to poora rate.
- Kabhi zero se neeche nahi; paise tak round kiya jaata hai.

**Run depreciation** pehle har asset ka figure dikhata hai. Phir **Post depreciation** **31 March ki date
ka ek Journal** post karta hai: Dr Depreciation, Cr har asset ledger. Ise us saal ki
1 March se chalaya ja sakta hai. Do baar chalane par doosri baar kuch nahi hota. Dobara karne ke liye (galat
rate), Day Book mein wo Journal cancel karein, asset theek karein, aur phir se chalayein.

Asset par ek baar depreciation lag jaaye to uski cost, ledger, method, rate aur purchase date
fix ho jaate hain. Naam, tag, jagah, notes aur disposal ab bhi badle ja sakte hain.

**Disposal:** becha gaya, scrap hua ya kho gaya — date aur kitne mein becha wo bharein. Us date se depreciation
band ho jaata hai. Register khud bikri post nahi karta: paisa *Scrap sale* mein
ek **Receipt** voucher se book karein, aur asset ledger par jo bacha hai use **Journal** se write off karein.

**Remove** sirf galti se daale gaye asset ke liye hai, aur agar us par depreciation ya
koi chalu purchase voucher hai to mana ho jaata hai.

## Donations — Accounts → Donations

**Record donation** (*Enter income and expenses* chahiye): donor, PAN, pata, date, amount,
credit hone wala ledger, maksad, debit hone wala account (Cash / Bank) aur cheque ya UTR number.

- **Ledger (Cr)** — aam daan ke liye *Donations*; agar donor kisi kaam ke liye deta hai to koi fund jaise **Building fund**.
- Har donation ka apna receipt number hota hai, har financial year nayi series:
  `DON/2026-27/0001`. Usi samay ek Receipt voucher (RV) post hota hai.
- **80G receipt:** *Give an 80G receipt* par tick karein, donor ka PAN aur school ka 80G
  registration number type karein. Tab printed receipt par section 80G statement aata hai. Abhi
  registration number har donation par type hota hai (wo us receipt ke saath save hota hai, isliye dobara print
  original jaisa hi aata hai).

**Receipt** donation receipt (PDF) print karta hai. **Cancel** (*Approve entries* chahiye) voucher ko
ulat deta hai; receipt ka number wahi rehta hai aur us par "Cancelled" print hota hai.

## Monthly expenses — Accounts → Monthly expenses

Rent, internet, AMC — har mahine ek Payment voucher. **Add monthly expense**: narration,
expense ledger, kise diya, amount, mahine ka kaun sa din due hai, aur account (Cash / Bank). Chhote
mahine mein ye aakhri din padta hai (31 ka matlab "mahine ka aakhri din").

- Due wale din subah 8 baje **bell** har us vyakti ko yaad dilati hai jo expenses daalta hai — din mein ek baar.
- **Post now** is mahine ka Payment voucher post karta hai (Dr expense ledger, Cr Cash / Bank), aaj ki
  date ke saath. Cashier aur approval limits kisi bhi Payment ki tarah lagte hain: approval limit se upar ho to approval ka intezaar karta hai.
- Har ek mahine mein ek baar post hota hai; list mein **Due**, **Posted**, **Upcoming** ya **Paused** dikhta hai.
- Kisi ko bina khoye rokne ke liye **Active** se tick hata dein.
