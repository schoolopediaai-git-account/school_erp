---
module: M10
title: Bank and cash — cash closing, petty cash, cheques and bank reconciliation
roles: [super_admin, admin, principal, accountant]
abilities: [accounts.bank]
screens:
  - /accounts/bank
keywords:
  - cash closing
  - cash count
  - day end
  - shortage
  - excess
  - petty cash
  - float
  - top up
  - cheque
  - cheque register
  - bounce
  - bounced cheque
  - deposit
  - bank reconciliation
  - brs
  - bank statement
  - bank charges
  - bank interest
audience: accounts, principal
---

# Bank and cash (bank aur nakad)

**Accounts → Bank and cash** kholein. Iske chaar hisse hain: **Cash closing**,
**Petty cash**, **Cheque register** aur **Bank Reconciliation**.

## Cash closing — din ke ant mein cash ginna

**Close the day** dabayein.

1. Cash-in-Hand ledger (*Cash* ya *Petty cash*) aur din chunein.
2. Har note aur sikka uske box mein ginkar bharein — total apne aap jud jaata hai. Ya
   **Or the total counted** mein total likhein.
3. Panel **as per books** balance, gini gayi rakam, aur ye dikhata hai ki wo
   **Short**, **Over** ya **Matches** hai.
4. Agar kam ya zyada hai, to kaaran likhein, phir **Close the day** dabayein.

Kami ya zyaadti turant ek Journal ki tarah post hoti hai, taaki closing ke baad
books haath ke cash se mel khaayein:

- **Short** — kam rakam ke liye Cr Cash.
- **Over** — zyada rakam ke liye Dr Cash.

Doosri taraf **Cash shortage** (Indirect Expenses) ya **Cash excess**
(Indirect Incomes) mein jaati hai. Jab kaaran pata chal jaaye — jaise kisi staff par
paisa baaki hai — to use Journal se transfer karein (jaise staff advance mein).

Har account din mein ek baar close ho sakta hai. List aapki chuni do tareekhon ke beech
ki har closing dikhati hai.

## Petty cash — ise float par rakhna

**Float** wo tay rakam hai jo cashier chhote kharchon ke liye rakhta hai (jaise
₹5,000). Ise **Accounts settings** mein set karein.

Page petty cash ka balance (Dr), float, aur kami dikhata hai. Jis ledger se paisa
aayega wo chunein (Cash / Bank) aur **Top up** dabayein — theek kami jitna ek Contra
voucher banta hai, taaki petty cash wapas float par aa jaaye. Chhote kharche khud
**Petty cash** se Payment vouchers hote hain.

## Cheques — counter se bank tak

**Fee ke cheques apne aap aa jaate hain.** Jab fee cheque se li jaati hai, to cheque
register mein **In hand** ki tarah Receipt ki rakam ke saath jud jaata hai. Agar cheque
number aur bank nahin hain, to use kholein (uske number par dabayein) aur bharein.

Koi bhi doosra cheque — daan dene wale ka cheque, vendor ko diya cheque — **Add cheque**
se jodein. Jis Receipt ya Payment ko wo chukata hai uska Vch No. dein (jaise
`RV/2026-27/0012`) taaki bounce hone par use ulta kiya ja sake.

Har khule cheque par:

- **Deposit** — jis din bank mein jama hua.
- **Cleared** — jis din bank ne paas kiya. Bank ledger ki entry bhi Bank Reconciliation
  ke liye cleared ho jaati hai.
- **Bounced** — tareekh aur kaaran. **Fee cheque ke liye fee receipt cancel ho jaati
  hai**: fee phir se parent par baaki ho jaati hai aur uska Receipt voucher ulta ho jaata
  hai. Kisi doosre cheque ka voucher ulta ho jaata hai.

Jo cheque diya gaya aur phir phaad diya gaya, use uske panel se **Cancel cheque** se
cancel karein. Fee counter par cancel ki gayi fee receipt uska cheque bhi cancel kar deti hai.

Register ko cheque ki tareekh, mila ya diya, aur status se filter karein. *Not yet
cleared* har wo cheque dikhata hai jo abhi haath mein hai ya jama hua hai.

## Bank Reconciliation — bank statement ko books se milana

1. **Bank ledger** aur **Reconcile up to** (statement ki aakhri tareekh) chunein.
2. **Upload statement** dabayein aur bank ki website wali file chunein (CSV ya
   Excel). Page tareekh, vivaran, nikasi, jama aur balance ke column unki headings se
   pehchaanta hai; agar aapka bank unhe kuch aur kehta hai, to **Columns** mein chunein.
   Jis file mein ek hi rakam ka column ho, nikasi minus mein, wo dono ke liye wahi column
   leti hai.
3. **Read and match** dabayein. Statement ki har line books ki usi rakam wali entry se
   milayi jaati hai, jiski tareekh dono taraf 3 din tak ho. Wahi statement dobara upload
   karne par pehle padhi gayi lines chhod di jaati hain.

Jo bacha wo do lists mein dikhta hai:

- **On the statement, not matched** — aam taur par bank charges aur interest.
  Books mein daalne aur ek hi step mein milane ke liye **Post as bank charges** ya
  **Post as bank interest** dabayein. Agar ye sach mein books mein pehle se hai, to
  **Pick to match** dabayein aur phir us entry par **Clear** dabayein.
- **In the books, not cleared** — jama kiye cheque jo bank ne abhi credit nahin kiye,
  aur diye gaye cheque jo abhi bank mein nahin aaye. Jab bank ek paas kare to **Clear**
  dabayein (tareekh **Clear on** box ki hoti hai, ya chuni statement line ki tareekh).
  *Cleared in the last 45 days* ke neeche **Unclear** nishaan hata deta hai.

**Auto-match** kabhi bhi milaan dobara chalata hai.

### Bank Reconciliation Statement (BRS)

Neeche:

| | |
|---|---|
| Company Books ke hisaab se balance | |
| Ghatayein: jama jo bank ne abhi credit nahin kiye | |
| Jodein: payments jo bank ne abhi debit nahin kiye | |
| Jodein: statement ke credits jo books mein nahin hain | |
| Ghatayein: statement ke debits jo books mein nahin hain | |
| **Bank ke hisaab se balance** | |

Ye **statement ke closing balance** ke barabar hona chahiye. Agar statement mein balance
column tha, to ye ank apne aap bhar jaata hai; nahin to likhein. Page **Agrees** ya kitna
farak hai ye batata hai. **Download PDF** file ke liye statement deta hai.

## Kaun use kar sakta hai

Jinke paas **Bank and cheques** (`accounts.bank`) hai — accountant,
principal aur admin.
