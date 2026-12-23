---
module: M10
title: Accounts setup — ledgers, opening balances, payment modes and month locks
roles: [super_admin, admin, principal, accountant]
abilities: [accounts.view, accounts.settings, accounts.journal, accounts.lock]
screens:
  - /accounts/ledgers
  - /accounts/opening-balances
  - /accounts/settings
keywords:
  - ledger
  - chart of accounts
  - account group
  - bank account
  - opening balance
  - go-live
  - books beginning
  - sundry creditors
  - tally groups
  - opening balance difference
  - payment mode
  - cash ledger
  - month lock
  - lock month
  - unlock month
  - approval limit
  - cashier limit
  - petty cash
  - cash basis
  - accrual basis
  - financial year
audience: accountant, principal
---

# Accounts setup

Pehle voucher se pehle chaar cheezein ek baar set hoti hain: **groups aur ledgers**,
**Opening Balances**, **har payment mode ka Cash / Bank ledger**, aur baad mein, mahine
dar mahine, **month locks**.

## Groups aur ledgers

**Accounts → Ledgers** par Chart of Accounts Tally ke 28 predefined groups par dikhta hai —
Capital Account, Loans (Liability), Current Liabilities (Duties & Taxes, Provisions,
Sundry Creditors), Suspense A/c, Fixed Assets, Investments, Current Assets (Bank Accounts,
Cash-in-Hand, Deposits, Loans & Advances, Stock-in-Hand, Sundry Debtors), Sales Accounts,
Direct / Indirect Incomes, Purchase Accounts, Direct / Indirect Expenses — aur unke neeche
school ke sub-groups (Fee income, Staff expenses …). Har ledger aaj ki tareekh ka
**Closing Balance** Dr ya Cr mein dikhata hai (`12,500.00 Dr`), jo posted vouchers se
nikalta hai.

- Ledger ke naam ya code se **Search** karein, ya **Nature** chunein (Assets,
  Liabilities, Income, Expenses, Capital).
- Ledger ke naam (ya **Ledger Vouchers**) par click karein, is financial year ka har
  voucher dikhega, Opening Balance se Closing Balance tak, chalte balance ke saath.
- **Add ledger** — naam (group naam se suggest hota hai), kis group ke **Under**, code
  (chahein to), aur type:
  - *Cash* ya *Bank* — Cash-in-Hand ya Bank Accounts ke neeche. Bank ke liye bank,
    account number, IFSC aur branch bharein.
  - *Party* — Sundry Creditor ya Sundry Debtor, bill-wise rakha jaata hai.
  - *General* — baaki sab.
- **Add group** — kisi maujooda group ke neeche sub-group, jaise Indirect Expenses ke
  neeche "Hostel Expenses". Iska nature parent se aata hai. Tally ke 28 groups ka naam
  nahi badal sakte, unhe hila ya hata nahi sakte.
- **Group check** un ledgers aur groups ko dikhata hai jo school ne khud banaye, jab tak
  accountant har ek ko sahi Tally group mein confirm na kare, ya use hila na de.
- Jo ledger kaam mein nahi hai use **Switch off** karein. Purane vouchers har report mein
  rehte hain; naye vouchers mein ye nahi aata. Automatic posting wale predefined ledgers
  (Cash, fee heads, Late fine, Opening balance difference …) hamesha on rehte hain.
- **Remove** (Edit ke andar laal button) sirf galti se bane ledger ke liye hai. Predefined
  ledger, kisi bhi voucher wala ledger (use switch off karein), aur jis ledger mein payment
  mode post karta hai — inke liye ye mana ho jaata hai.
- Vouchers wale ledger ka naam badal sakte hain aur use same nature ke doosre group mein
  le ja sakte hain, alag nature mein kabhi nahi.

Banane, badalne aur hatane ke liye **Accounts settings** permission chahiye.

## Opening Balances

**Accounts → Ledgers → Opening Balance** (iske liye *Post journal entries* chahiye).
**Books Beginning** date par har ledger ka balance bharein: Cash-in-Hand, har bank,
Fixed Assets, loans, Sundry Creditors, Capital Account.

1. **Books Beginning from** set karein — aam taur par 1 April.
2. Har balance **Debit (Dr)** box (cash, bank, assets) ya **Credit (Cr)** box (loans,
   creditors, capital) mein likhein. Ek ledger mein ek hi bharein, dono nahi.
3. Neeche ki bar likhte samay **Total Dr**, **Total Cr** aur **Difference** dikhati hai.
   Jo bhi difference hai wo posting par *Opening balance difference* (Suspense A/c) mein
   jaata hai — baad mein pata chalne par Journal se use saaf karein.
4. **Post Opening Balances** dabayein. Ek hi Journal mein sab jaate hain, Books Beginning
   se ek din pehle ki date par, taaki us din se har report inhi se shuru ho.

Post hone ke baad Journal sirf padhne ke liye dikhta hai. Theek karne ke liye **Cancel and
re-enter** dabayein aur kaaran likhein: ek reversal Journal post hota hai (kuch delete nahi
hota), aur figures form mein wapas aa jaate hain, theek karke phir post karein. Agar Books
Beginning se pehle wala mahina locked hai to ye mana ho jaata hai.

## Payment mode → Cash / Bank ledger

**Accounts → Accounts settings.** Har payment mode (Cash, Cheque, UPI, Card…) ek
Cash-in-Hand ya Bank Accounts ledger mein post karta hai. Shuru mein Cash *Cash* mein jaata
hai aur baaki sab pehle bank account mein; jis mode ki apni choice nahi hai wo **Default**
dikhata hai. Doosra ledger chunein, wo turant save ho jaata hai; iska asar sirf naye
vouchers par hota hai. Yahan doosra bank dikhane ke liye pehle uska ledger Bank Accounts
ke neeche banayein.

Isi card mein **basis** (cash ya accrual — accrual save hota hai, par fees due hote hi post
karna baad ke release mein aayega), **approval limit** (isse bada Payment voucher principal
ka intezaar karta hai), **cashier limit** (cashier ka isse bada Payment approval ka intezaar
karta hai) aur **petty cash float** (imprest) bhi hain.

## Month locks

Jab mahine ki books check ho jaati hain, principal use lock karta hai (iske liye *Lock and
unlock months* chahiye): **Accounts settings → Month locks**, phir mahine ke bagal mein
**Lock**. Locked mahine mein koi voucher na bhara ja sakta hai, na approve, na cancel; us
mahine ki date wala voucher mahine ke naam ke message ke saath mana ho jaata hai. **Unlock**
use phir khol deta hai, aur kisne aur kab unlock kiya ye record hota hai. Card ke upar doosra
**financial year** chunein to uske mahine dikhenge.

**Financial years** list har saal (1 April – 31 March) dikhati hai aur batati hai ki wo
khula hai ya nahi. Saal apne pehle voucher ke saath khud ban jaata hai. Saal band karna, aur
audit ke baad dobara kholna, Year-end page par hota hai.
