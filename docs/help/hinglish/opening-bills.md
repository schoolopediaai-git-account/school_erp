---
module: M10
title: Opening bills — bill-wise Opening Balance of Sundry Creditors
roles: [super_admin, admin, principal, accountant]
abilities: [accounts.journal]
requires: [accounts-setup]
screens:
  - /accounts/opening-bills
keywords:
  - opening bills
  - opening bill
  - vendor opening balance
  - unpaid bills
  - old bills
  - go-live
  - bill wise opening
  - bill-wise balance
  - supplier opening balance
  - purane bill
  - purana udhaar
  - vendor ka purana baaki
  - opening bill kaise daalein
audience: accountant, principal
---

# Opening bills

Books Beginning date par school par aam taur par kuch vendors ke aise bills baki hote hain
jo abhi nahi chukaye gaye. **Opening Balances** har Sundry Creditor ka total ek Cr
figure ki tarah rakhte hain. **Opening bills** iska bill-wise hissa hai (har bill ka New Ref)
— Bill No., date aur rakam — taaki baad mein har bill **Payment** mein Agst Ref se chukaya ja sake,
aur uski umar bill ki date se gini jaaye.

Yahan kuch naya post nahi hota: rakam Opening Balances ke zariye pehle se books mein hai.
Sirf uska bill-wise hissa joda jaata hai.

## Shuru karne se pehle

1. Vendor **Accounts → Vendors** par hona chahiye (vendors guide dekhein).
2. **Opening Balances** post hone chahiye, us vendor par **Cr** balance ke saath,
   jitna school par Books Beginning date ko baki tha (accounts setup guide mein *Opening
   Balances* dekhein).

Yahan sirf woh vendors dikhte hain jinka post kiye Opening Balances mein Cr balance hai.

## Vendor ke opening bills bharein

1. **Accounts → Opening bills** kholein. **Sundry Creditors with an
   Opening Balance** card har vendor ko uske **Opening Balance** (Cr), ab tak ke
   **Bills entered**, aur ek **Status** ke saath dikhata hai: *Not entered*, *₹… short*, ya
   *Matched*.
2. Vendor ki row par **Enter bills** dabayein. Vendor ke naam aur Opening Balance
   ke saath ek side panel khulta hai.
3. Har baki bill ke liye **Bill No.**, **Bill date** (bill par chhapi
   date — ye Books Beginning date se pehle honi chahiye) aur
   **Amount** bharein.
4. Agle bill ke liye **Add bill** dabayein. **Remove bill** ek row hatata hai.
5. Neeche ke totals dekhein: **Total of bills**, **Opening Balance** aur
   **Difference**. Difference mein **Matches** aana chahiye; warna ye batata hai kitna
   *short* ya *over* hai.
6. **Save bills** dabayein. Message batata hai kitne opening bills save hue,
   aur vendor ka status *Matched* ho jaata hai.

Ab bills **Payment** (Bill-wise details) mein aur vendor ke **Bill-wise** aur **Ageing**
tabs mein dikhte hain, har ek apni date aur saal ke saath.

## Vendor ke opening bills badlein

1. **Accounts → Opening bills** kholein aur vendor ki row par **Change bills**
   dabayein.
2. Bills theek karein, jodein ya hatayein jab tak difference mein **Matches** na aaye.
3. **Save bills** dabayein. Poori list nayi list se badal jaati hai — purani
   rows cancel hoti hain, kabhi delete nahi hoti.

Ye tabhi ho sakta hai jab us vendor ke kisi opening bill par **kuch chukaya ya adjust nahi
hua**. Pehle payment ke baad button par **View bills** likha hota hai: list sirf padhne ke
liye dikhti hai, aur baaki **Accounts → Vendors** par nipataya jaata hai.

## Kya galat ho sakta hai

- **"Nothing here yet — Post the Opening Balances first."** — opening bills
  vendor ke Opening Balance ko todte hain, isliye pehle Opening Balances post karein
  (**Opening Balances**).
- **"No vendor balances"** — post kiye Opening Balances kisi Sundry
  Creditor ko Cr balance nahi dete. Jis vendor ka Books Beginning date par paisa baki tha,
  uska wahan balance hona chahiye.
- **"The bills add up to … but … opened at … They must match exactly."** —
  list tabhi save hoti hai jab uska total vendor ke opening balance ke paise-paise
  barabar ho. Gayab ya extra bill dhoondhein. Agar opening balance khud
  galat hai, to pehle use **Opening Balances** par theek karein (**Cancel and re-enter**).
- **"An opening bill is dated before the go-live day"** — Books Beginning date ko ya
  uske baad ki date wala bill opening bill nahi hai. Use
  **Accounts → Vendors** par **Purchase bill** se bharein.
- **"Bill … is in the list twice."** / **"Bill … of … is already booked."** —
  ek vendor ke liye ek hi bill number do baar use nahi ho sakta, yahan ya Vendors page par
  pehle se likhe bills mein.
- **"Type an amount in rupees, like 12000 or 12000.50."** — ya *A bill's amount
  is more than zero.* Rakam theek karein.
- **"Some of …'s opening bills are already paid or adjusted"** — list
  lock hai. Baaki Vendors page par nipatayein.
- **Opening Balances cancel karke dobara bhare gaye** — vendors phir se
  *Not entered* dikhate hain. Naye figures ke saath unke bills dobara bharein.
- Ek vendor ke liye ek baar mein zyada se zyada 200 bills save ho sakte hain.
