---
module: M10
title: Accounts analysis — charts of income, expense, fees and vendors
roles: [super_admin, admin, principal, accountant, auditor]
abilities: [accounts.analysis]
screens:
  - /accounts/analysis
keywords:
  - analysis
  - charts
  - graph
  - dashboard
  - power bi
  - income vs expense
  - surplus
  - deficit
  - where the money went
  - fee collection
  - payment mode
  - fee ageing
  - cash flow
  - salary ratio
  - vendors
  - forecast
  - saved view
audience: accounts, principal
---

# Accounts analysis

**Accounts → Analysis** school ke paise ko ek nazar mein dikhata hai: kitna aaya, kitna gaya, aur kis cheez ko dekhna zaroori hai. Har figure posted vouchers se padha jaata hai, bilkul waise hi jaise account reports padhte hain — chart aur uski report kabhi alag nahi hote.

## Filter bar

Upar ke filters har tile aur chart par lagte hain:

- **Financial year**, phir uske andar **From month** aur **To month**. Heading ke neeche page batata hai ki wo kaun si exact dates dikha raha hai.
- **Compare with last year** — is saal ke saath pichhle saal ke wahi mahine bhi dikhata hai (dotted lines, grey bars).
- **Ledger group** aur **Ledger** — income aur expense ko ek group (jaise Transport expenses) ya ek ledger tak seemit karein.
- **Cash / bank** — cash aur bank ke figures ko ek account tak seemit karein.
- **Class** aur **Section** — do alag dropdowns; ye fee charts ko seemit karte hain. Pehle class chunein.

Phone par filters chhupe rehte hain; unhe kholne ke liye **Filters** dabayein. Uske paas ka number batata hai ki kitne filters lage hain.

## Chart par click karke page ko seemit karein

- Income/expense, surplus, salary ya payment-mode chart par kisi **month** par click karein: poora page us mahine ka data dikhayega.
- "Where the money went" par kisi **expense group** par click karein: har chart sirf wahi group dikhayega, aur ye chart uske ledgers ki list dikhayega. Aur seemit karne ke liye kisi ledger par click karein.
- Fee chart par kisi **class** par click karein: fee charts us class ka data dikhayenge.
- Cash aur bank line par kisi **day** par click karein: us din ki Day Book khulegi.
- Kisi **vendor** par click karein: usi dates ke liye uske Ledger Vouchers khulenge.
- **Fee still owed** ke kisi bar par click karein: fee dues list us age par khulegi.

Har laga hua filter filter bar ke neeche ek chip ki tarah dikhta hai. Use hatane ke liye chip par × dabayein, ya **Clear all** dabayein.

**Day Book** (upar daayein) page ke peechhe ke vouchers kholta hai: agar ek ledger chuna hai to Ledger Vouchers, warna Day Book, usi dates ke liye.

## Tiles

Income, expense, surplus (ya deficit), range ke ant mein cash + bank, is session mein jitni fee bill hui usme se kitne hisse ki fee collect hui, aur vendor bills jo abhi bhi open hain. Har ek ke neeche: pichhle saal ke usi mahinon ka figure aur kitna badla.

## Charts

1. **Income and expense, month by month** — do lines; Compare on hone par pichhla saal dotted line mein.
2. **Surplus or deficit each month** — zero line ke upar ya neeche bars; deficit ka bar laal hota hai aur tooltip figure batata hai.
3. **Where the money went** — expense groups, sabse bada pehle.
4. **Fee billed and collected, class by class** — collect hua hissa ek line mein (daayein axis). Ye wo academic session padhta hai jo financial year ke saath shuru hota hai.
5. **Fee received, by payment mode** — books mein post hui fee receipts, mahine ke hisaab se, mode ke hisaab se stacked. Cancel hui receipt zero ho jaati hai.
6. **Fee still owed — how old** — wahi buckets jo Fee dues list mein hain.
7. **Cash and bank, day by day** — har din ka closing balance, aur sabse kam wala din.
8. **Salary against fee income** — salary ke bars aur fee income mein salary ka hissa.
9. **Spend by head against last year** — abhi budgets nahi hain, isliye har bar par jo nishaan hai wo pichhle saal usi head par usi mahinon ka kharcha hai.
10. **Top 10 vendors** — billed, paid aur abhi bhi baaki; aur **vendor bills still open — how old**, har bill ki apni date se gina jaata hai.
11. **The next three months, estimated** — har mahina pichhle teen poore mahinon ki average income, salary aur doosre kharche par, aaj ke cash aur bank se shuru karke. Agar cash aur bank zero se neeche ja sakta hai to warning dikhti hai. Ye sirf ek average hai, koi vaada nahi.

Koi pie chart nahi hai: bars chhote fark ko zyada saaf dikhate hain.

Har chart par ek **PNG** button hai jisse aap meeting ke liye use image ki tarah download kar sakte hain.

## Saved views

Filters set karein, **Saved views** ke neeche ek naam type karein ("Monthly review", "Transport") aur **Save view** dabayein. Saved view ko dobara kholne ke liye us par click karein; × use delete karta hai (figures par koi asar nahi hota). Pehle se maujood naam par save karne se wo view badal jaata hai. Aapke views sirf aapke hain — koi aur unhe nahi dekhta.

## Ise kaun dekh sakta hai

Jiske paas **Accounts analysis** (`accounts.analysis`) hai: default mein principal, admin, accountant aur auditor. Baaki logon ko "not allowed" dikhta hai.
