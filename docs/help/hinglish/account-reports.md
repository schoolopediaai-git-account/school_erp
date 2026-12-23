---
module: M10
title: Account reports — Cash Book, Bank Book, Ledger Vouchers and the final accounts
roles: [super_admin, admin, principal, accountant, auditor]
abilities: [accounts.reports]
screens:
  - /accounts/reports
keywords:
  - cash book
  - bank book
  - ledger statement
  - ledger vouchers
  - khaata statement
  - income and expenditure
  - receipts and payments
  - trial balance
  - balance sheet
  - month-wise comparison
  - expense by category
  - account reports excel
  - account reports pdf
---

# Account reports (khaate ki reports)

**Accounts → Account reports** par nau reports milti hain. Sab seedhe post kiye gaye
vouchers se padhi jaati hain. Yahan se koi voucher badalta nahin hai.

## Tareekh chunna

Har report mein ek **From** aur ek **To** tareekh hoti hai. Quick buttons ye tareekh
bhar dete hain: **Today**, **This month**, **Last month**, **This FY** (1 April se aaj tak)
aur **Last FY** (pichhle saal ka 1 April se 31 March tak).

- **Trial Balance** aur **Balance Sheet** To tareekh *tak* ki sthiti dikhate hain.
- **Month-wise comparison** hamesha us financial year ka April se March dikhata hai
  jismein From tareekh aati hai.

## Reports

| Report | Kya dikhata hai |
|---|---|
| Cash book | Cash ledgers ki har line — sab ek saath, ya ek — opening balance, chalta balance aur closing balance ke saath |
| Bank Book | Yahi cheez ek bank ledger ke liye (kuch na chunein to pehla bank ledger) |
| Ledger Vouchers | Kisi bhi ledger ke vouchers in tareekhon ke liye, Opening Balance, chalta balance (Dr / Cr) aur Closing Balance |
| Income & Expenditure | Tally jaisa layout, kharch baayein aur aamdani daayein. Pehle direct hissa (Sales aur Direct Incomes saamne Purchase aur Direct Expenses), jo gross surplus par khatm hota hai; phir indirect hissa, jo gross surplus ko laata hai aur surplus ya deficit par khatm hota hai |
| Receipts & Payments | Shuru ka cash aur bank, jo aaya aur jo gaya — doosre account ke hisaab se group karke — aur aakhir ka cash aur bank. Opening + receipts − payments hamesha closing ke barabar hota hai. Cash aur bank ke beech transfer nahin dikhte, aur cancel ki gayi entry bhi nahin dikhti jab uska reversal unhi tareekhon mein ho |
| Trial Balance | Group ke hisaab se: har primary group, apne sub-groups aur ledgers mein khulta hai, debit aur credit column mein. Group apne ledgers ke debit balance aur credit balance alag dikhata hai, isliye dono total hamesha barabar hote hain |
| Balance Sheet | Tally jaisa layout: Liabilities (Capital Account ke saath) baayein, assets daayein, primary groups ke roop mein. Jab tak saal ke ant ka close nahin hota, aaj tak ki saari aamdani aur kharch ka net ek line mein dikhta hai, "Income & Expenditure A/c" |
| Month-wise comparison | Har aamdani aur kharch ledger, baarah mahine saath-saath, total aur har mahine ke surplus ke saath |
| Expense by category | Kharch ke groups aur unke ledgers, sabse bada pehle, har ek ka total mein hissa ke saath |
| Group Summary | Ek group khula hua: uske sub-groups aur ledgers, opening balance, debit, credit aur closing balance ke saath. Group ka total uske neeche ki cheezon ka jod hai |
| Group Vouchers | Ek group ke neeche ke ledgers ki har entry, chalte balance ke saath |
| Columnar (month by month) | Ek group ya ek ledger, har mahine ka ek column (zyada se zyada baarah) |
| Outstanding payables | Vendor ke bill jo abhi baaki hain, bill-wise, bill ki tareekh se 0–30, 31–60, 61–90 aur 90 din se zyada purane. Pehle diye gaye advance billon ke saamne lagte hain; ledger par baaki sab "On account" dikhta hai |
| Outstanding receivables | School ko jo milna baaki hai — Sundry Debtors aur RTE receivable |
| Cash Flow | Cash aur bank mahine-wise: opening, har group mein kya aaya aur kya gaya, closing |
| Funds Flow | In tareekhon mein paisa kahan se aaya aur kahan gaya, group-wise |
| Ratio Analysis | Salary aur fee aamdani ka anupaat, current ratio, working capital, cash aur bank kitne mahine ka kharch chala sakte hain, surplus aur aamdani ka anupaat, fee aamdani aur kul aamdani ka anupaat |

Balance ek rakam ke saath **Dr** ya **Cr** likha hua dikhta hai. Cancel kiya gaya voucher
bhi books mein dikhta hai, "(cancelled)" likha hua, apne reversal ke paas; dono milkar zero hote hain.

## Kisi rakam ke peeche ke vouchers kholna

Kisi bhi underline wale ledger naam par click karein, usi tareekh ke liye uske **Ledger Vouchers**
khul jaayenge. Books mein *Particulars* ka underline naam entry ke doosri taraf ka account hai.
Group ke naam par click karein to uska **Group Summary** khulta hai, aur voucher number par
click karein to voucher khulta hai. **Back** (ya Esc) ek-ek step peechhe le jaata hai.

Group ke paas **+** dabayein to uske neeche ki cheezein dikhti hain; **Open every group** (Alt+F1)
sab group khol deta hai, aur tab Excel aur PDF files mein bhi ye sab aata hai.

Keys, Tally jaisi: **Enter** jis naam par aap hain use kholta hai, **↑ ↓** naamon ke beech chalte hain,
**Esc** peechhe jaata hai, **F2** tareekh par le jaata hai, **Alt+F1** har group kholta hai.

## Excel aur PDF

Upar **Excel** aur **PDF** dabayein, screen wali report usi tareekh ke saath download ho jaati hai.
Files mein har line hoti hai, chahe screen lambi book ko page-page karke dikhaye. Excel mein
rakam number hoti hai, isliye aap column ka total laga sakte hain.

## Kaun dekh sakta hai

Jiske paas **Account reports** (`accounts.reports`) hai: default mein principal,
accountant aur auditor. Baaki logon ko screen aur files par "403 — not allowed" dikhta hai.
