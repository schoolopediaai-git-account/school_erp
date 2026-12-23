---
module: M16
title: PF, ESI, PT and TDS — what a salary month owes the government, recording the deposit, and the returns
roles: [super_admin, admin, principal, accountant]
abilities: [payroll.view, payroll.pay]
requires: [payroll]
screens:
  - /payroll/statutory
keywords:
  - pf
  - provident fund
  - epf
  - eps
  - ecr
  - ecr file
  - uan
  - esi
  - esic
  - ip number
  - professional tax
  - pt
  - tds
  - income tax
  - challan
  - trrn
  - statutory
  - statutory dues
  - pf deposit
  - pf payable
  - esi payable
  - tds payable
  - pf report
  - esi report
  - pf kaise jama kare
  - pf jama karna
  - esi jama karna
  - tds jama karna
  - sarkar ko jama
  - challan kaise daale
  - pf return
audience: accounts
---

# PF, ESI, PT aur TDS

**Staff → Payroll → PF, ESI, PT and TDS.** Jab kisi mahine ki salary di jaati hai, to
usse kata gaya PF, ESI, professional tax aur TDS — aur school ka apna PF aur
ESI hissa — accounts mein *payable* ki tarah rehta hai jab tak sarkar ke paas
jama nahi hota. Ye page ek salary mahine ke liye dikhata hai ki har ek ka kitna
due hai, kitna jama hua aur kitna baaki hai; har deposit record karta hai; aur
file karne ke liye returns deta hai.

Sirf **paid** salary sheet gini jaati hai. Jo sheet approve hai par paid nahi,
uska abhi kuch due nahi (uske returns abhi se check kiye ja sakte hain); reversed sheet
bahar ho jaati hai.

## Dekhein kya due hai

1. **Staff → Payroll → PF, ESI, PT and TDS** par jaayein. Ye us aakhri mahine par khulta hai
   jiski salary di gayi.
2. Zaroorat ho to doosra **Month** chunein.

Chaaron cards mein se har ek dikhata hai:

| Line | Ye kya hai |
|---|---|
| **Due** | Paid sheet ne us payable mein kitna daala. PF aur ESI ke liye *Staff … + school …* ise salary se kate staff hisse aur school ke apne hisse mein baantta hai |
| **Deposited** | Us mahine ke record hue deposits, reversed wale chhod kar |
| **Balance** | Due minus deposited. Jab tak kuch baaki hai *To deposit*, sab jama ho jaaye to *Settled* |
| **Deposited extra** | Balance ki jagah tab dikhta hai jab due se zyada jama hua — jaise jab PF jama hone ke baad salary sheet reverse hui. Ye laal mein *More than due* kehta hai |

**Other months not settled** har us pichhle mahine ki list deta hai jiska abhi bhi
balance (ya extra deposit) hai. **Show …** wo mahina kholta hai.

## Deposit record karein

<!-- ability: payroll.pay -->

1. Card (PF, ESI, PT ya TDS) par **Record deposit** dabayein. Ek side panel
   khulta hai jisme balance pehle se **Amount deposited** mein hota hai.
2. Amount check karein. **Paid from** chunein — kis bank account ya cash se paisa
   gaya — aur **Date deposited**.
3. **Challan no.** type karein — portal ne jo challan number, CIN ya TRRN diya.
4. **Record deposit** dabayein.

Accounts mein ek payment voucher jaata hai: PF (ya ESI, PT, TDS) payable
utni amount se kam hota hai, aur bank ya cash account bhi. Card ka balance
turant kam ho jaata hai.

Deposit balance ka ek hissa bhi ho sakta hai; baaki baad mein isi tarah record karein.

### Due se zyada

Amount galti se balance se zyada nahi ho sakti. Agar zyada hai — late deposit ke saath
diya byaaj ya damages, ya salary sheet paid hone se pehle kiya gaya deposit —
to panel **More than due: record it anyway** dikhata hai. Us par tick karein
aur **Note** mein kaaran likhein; tick aur note ke bina deposit mana ho jaata hai.

Date bhavishya ki nahi ho sakti, ya salary mahine ke pehle din se pehle
nahi ho sakti.

## Deposit reverse karein

<!-- ability: payroll.pay -->

Galti se record hua deposit (galat mahina, galat amount, do baar record hua)
reverse kiya jaata hai, kabhi edit ya delete nahi:

1. **Deposits for …** ke neeche, deposit par **Reverse** dabayein.
2. **Reason** type karein aur **Reverse deposit** dabayein.

Uska voucher accounts mein cancel hota hai aur amount phir se due ho jaati hai. Deposit
list mein rehta hai, kata hua, *Reversed* mark ke saath, kisne, kab aur kyun.
Sahi deposit naye sire se record karein.

Reverse karna record karne ki galti ke liye hai. Sarkar jo paisa wapas karti hai wo
reversal nahi hai.

## Returns

**Returns for …** ke neeche **PF**, **ESI**, **PT** ya **TDS** chunein. Har ek
mahine ki approved ya paid salary sheet se banta hai, jaisi sheet bani thi —
baad mein salary ya staff record ka badlav ise nahi badalta.

| Return | Columns |
|---|---|
| **PF** | UAN, naam, gross, EPF wages (PF wage ceiling ke baad), EPS aur EDLI wages (₹15,000 tak), staff ka 12%, school ka hissa **EPS** (pension, ₹15,000 tak ki wages ka 8.33% — zyada se zyada ₹1,250) aur **EPF** (baaki) mein bata hua, NCP days (loss of pay mein kate din) |
| **ESI** | IP number, naam, paid days, gross, mahine ke ESI rates par staff aur school ke hisse |
| **PT** | Har staff ka professional tax |
| **TDS** | Har staff ka TDS, staff record se PAN ke saath |

**Download Excel** return ko spreadsheet ki tarah save karta hai.

PF par, **Download ECR file** wo text file save karta hai jo EPFO ka portal leta hai (har
member ki ek line, fields `#~#` se jude hue). Jin staff ka UAN nahi hai wo bahar rehte hain aur
**No UAN** ke neeche unke naam aate hain — file karne se pehle staff record par UAN jodein aur mahina
dobara banayein.

> **File karne se pehle check karein.** EPS ka bantwara aur ECR layout un niyamon par chalte hain
> jo ise banate samay pata the aur abhi bhi accountant/CA ke
> sign-off ka intezaar hai. Upload karne se pehle pehli ECR file ko EPFO ke current format (aur
> portal ne jo file maani thi) se milayein.

## Kaun kya kar sakta hai

| Action | Ability |
|---|---|
| Page, returns aur downloads dekhna | `payroll.view` |
| Deposit record ya reverse karna | `payroll.pay` |

## Kya galat ho sakta hai

- **Salary approve hai phir bhi kuch due nahi.** Dues tab shuru hote hain jab sheet
  paid hoti hai. Pehle salary sheet par use pay karein.
- **“Nothing of PF is due for …”** — mahine ki koi paid sheet nahi hai. Sahi
  mahina chunein, ya agar ye sach mein advance deposit hai to note ke saath *More than due* par tick karein.
- **“… is more. Tick More than due and say why”** — amount
  balance se zyada hai. Use theek karein, ya tick karke kaaran batayein.
- **Band saal ya lock mahine ke liye deposit mana hota hai.** Voucher
  accounts mein nahi ja saka, isliye kuch record nahi hua. Accountant se mahina
  kholne ko kahein (Accounts → Year end) ya khule mahine ki date dein.
- **PF return mein koi staff member nahi hai.** Sirf wahi staff dikhte hain jinka
  sheet par PF hai; unke salary structure par *PF applies* check karein.
