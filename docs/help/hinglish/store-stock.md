---
module: M19
title: Store stock — see the stock, Stock in, Stock out and All entries
roles: [super_admin, admin, principal, store_keeper, accountant]
abilities: [inventory.view, inventory.entry]
screens:
  - /inventory
  - /inventory/stock-in
  - /inventory/stock-out
  - /inventory/entries
keywords:
  - store
  - stock
  - stock in
  - stock out
  - all entries
  - running low
  - low stock
  - out of stock
  - bill
  - shop bill
  - slip
  - print slip
  - give to department
  - give to staff
  - move to another store
  - correct a mistake
  - wrong entry
  - maal aaya
  - maal diya
  - stock kaise dekhe
  - kitna bacha hai
  - saamaan kitna hai
  - bill kaise chadhaye
  - saamaan diya
  - parchi
  - galti sudhaaro
  - galat entry
  - entry kaise mitaye
audience: store, office, principal
---

# Store stock

Store har item ki ginti rakhta hai: kya aaya, kya gaya, aur kya bacha. Stock aap kabhi haath se nahi
likhte. Har **Stock in** usmein jodta hai, har **Stock out** usmein se ghatata hai, aur **Stock** page
dikhata hai kya bacha hai.

Pehli entry se pehle items **Store → Store setup** par hone chahiye.

## Store mein kya hai, dekhein

1. **Store → Stock** kholein.
2. Upar ke tiles **Items**, **Running low** aur **Out of stock** dikhate hain. Store reports permission
   wale **Stock value** bhi dekhte hain.
3. Tiles ki doosri line dikhati hai kya karna hai: **Waiting to be passed**, **Still out past due
   date**, **Still to give** aur **Entries today**. Wo list kholne ke liye tile par click karein.
4. List chhoti karne ke liye **Search** (item ka naam, code ya size), **Store** aur **Category** use
   karein. Sirf kam hone wale dekhne ke liye **Low stock only** par tick lagayein. Tile par **Running
   low** click karne se bhi yahi hota hai.
5. Kam stock wale items pehle aate hain, laal mein, **Low** label ke saath. "Low" ka matlab stock item
   par set **Remind me below** number par ya usse neeche hai.
6. Line par click karein. Side panel **In stock**, **Remind below** aur **Recent movements** dikhata hai
   — har baar item aaya ya gaya.
7. **Export to Excel** dikh rahi list download karta hai.

## Stock in — store mein aaya saamaan

1. **Store → Stock in** kholein.
2. **Stock in (Maal aaya)** dabayein. Side panel khulta hai.
3. **The bill** ke neeche **Shop** chunein. Cash diya aur koi dukaan nahi, to **No shop (cash)** par
   rehne dein.
4. **Bill number** likhein. **Date** dekhein (aaj ki bhari hoti hai). School mein ek se zyada store hon
   to **Store** chunein.
5. **Items** ke neeche item ke naam ya code ke do akshar likhein aur chunein. Size ho to **Choose the
   size** karein.
6. **How many** likhein. **Rate** pichli khareed se bhar jaata hai. Bill mein kuch aur ho to badlein.
   **Total** khud jud jaata hai.
7. Item list mein nahi? **New item** dabayein, **Name** likhein, chunein wo kis mein **Counted in** hai,
   aur **Add item** dabayein. Page chhode bina jud jaata hai.
8. **Bill photo and notes** ke neeche **Photo or PDF of the bill** (phone ki photo chalegi) aur
   **Notes** jod sakte hain.
9. **Save** dabayein. Message kehta hai *… saved. Stock is up.* Panel agle bill ke liye khaali khula
   rehta hai. Khatam hone par **Done** dabayein.

Aaj ke bills **Entered today** ke neeche dikhte hain. All entries par kholne ke liye number par click
karein.

## Stock out — department ya staff ko saamaan dein

1. **Store → Stock out** kholein.
2. **Stock out (Maal diya)** dabayein.
3. **What are you doing?** ke neeche **Give to department / staff** chunein.
4. **Date** aur store dekhein.
5. **Who gets it** ke neeche **A department** chun kar **Department** chunein, ya **A member of staff**
   chun kar naam ke do akshar likhein.
6. Stock in ki tarah items aur **How many** jodein. Har line *In stock: …* dikhati hai taaki pata rahe
   kitna hai.
7. Wapas aane wali cheezon ke liye, jaise lab ya sports items, **Back by** bharein — wapsi ki date. Phir
   wo **Store → Returns** par **Still out** ke neeche dikhti hain.
8. Chahein to **Note** jodein aur **Save** dabayein.
9. **Print slip** dabayein. Saamaan lene wala us par sign karta hai.

Aaj ki slips **Given out today** ke neeche dikhti hain, har ek ke saath dobara print karne ke liye
**Slip**.

## Stock doosre store mein bhejein

Ye tabhi hai jab school ek se zyada store rakhta hai.

1. **Store → Stock out** par **Move to another store** dabayein (ya **What are you doing?** ke neeche
   chunein).
2. **From store** aur **To store** chunein.
3. Items aur **How many** jodein, phir **Save** dabayein. Message kehta hai *… saved. Stock moved.*

## Koi bhi entry dhoondein — All entries

1. **Store → All entries** kholein.
2. Dates chunein: **Today**, **This month**, **All dates** ya **Choose dates**.
3. List chhoti karne ke liye **Search** (entry number, shop, bill number ya student), **Kind** (Stock in,
   Stock out, sale, return …) aur **Store** use karein.
4. Sab dekhne ke liye line par **Open** dabayein: items, kisne bhara, dukaan ya vyakti, bill ki photo,
   aur status.

Entry ka status **Done**, **Waiting to be passed**, **Refused**, **Corrected** ya **Correction** ho
sakta hai.

## Galti sudhaarein

Entry kabhi delete nahi hoti. Isse stock sahi rehta hai aur dikhta hai kisne kya kiya. Galat entry
wapas karne ke liye ERP ulti entry banata hai. Dono list mein rehti hain: purani par **Corrected** lagta
hai, aur nayi par **Correction**.

<!-- ability: inventory.entry -->

1. **Store → All entries** kholein aur galat entry **Open** karein.
2. Side panel ke neeche **Correct a mistake** dabayein.
3. Padhein kya hoga. **Why is it wrong?** ke neeche kuch shabd likhein, jaise "wrong rate" ya "bill
   entered twice".
4. **Correct the entry** dabayein. Message kehta hai *… corrected. … puts the stock back as it was.*
5. Agar entry ka kuch hissa sahi tha, to wo hissa Stock in ya Stock out se phir bharein.

## Kya galat ho sakta hai

- **"Only … in stock."** / **"None in stock."** — stock kabhi zero se neeche nahi ja sakta. Kam dein, ya
  pehle **Stock in** se stock laayein.
- **"Choose the size."** — item sizes mein aata hai. Har line par ek chunein.
- **"Add at least one item."** — entry mein kam se kam ek line chahiye.
- **"Choose the department or the member of staff it is given to."** — Stock out par batayein saamaan
  kisko mil raha hai.
- **"Choose a different store to move it to."** — From aur To store same hain.
- **"The return date cannot be before the entry date."** — **Back by** date theek karein.
- **"The date cannot be in the future."** — aaj ki ya pehle ki date use karein.
- **"Attach a photo or a PDF of the bill."** — bill file photo (JPG, PNG) ya PDF honi chahiye, 10 MB
  tak.
- **Shop list mein koi dukaan nahi** — dukaanein Accounts jodta hai. Tab tak bill **No shop (cash)** ke
  roop mein save karein.
- **"You do not have permission to add items."** — aap **New item** use nahi kar sakte. Admin se Store
  setup par item jodne ko kahein.
- **"There is only one store. Add another on Store setup to move stock between them."** — bhejne ke
  liye do store chahiye. **Several stores** setting chalu honi chahiye.
- **"Only … of … are left in the store, and this correction takes back …"** — is entry ka saamaan pehle
  hi de diya gaya. Pehle un entries ko sudhaarein jinse wo diya gaya.
- **"… has already been corrected."** — ye pehle hi wapas ho chuki hai. Aur kuch nahi karna.
- **"… is waiting to be passed and has moved no stock. Refuse it instead."** — is entry ne abhi stock
  nahi chheda. Use **Store → Pass or refuse** par refuse karein.
- **"… is itself a correction. Enter the stock again instead."** — correction ko wapas nahi kar sakte.
  Naya Stock in ya Stock out karein.
- **"Accounts did not take this entry …"** — aam taur par Accounts mein mahina locked hai. Mahina khulne
  par admin se ise phir Accounts mein bhejne ko kahein.
- **"Correcting an entry needs the “Stock in / Stock out” permission."** — **Settings → Permissions**
  par admin se permission maangein.
