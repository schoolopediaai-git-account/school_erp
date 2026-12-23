---
module: M19
title: Store setup — items and sizes, categories, units, stores, sets, settings and starting stock
roles: [super_admin, admin, principal, store_keeper]
abilities: [inventory.entry, inventory.settings]
screens:
  - /inventory/setup
  - /inventory/opening-stock
keywords:
  - store setup
  - add item
  - new item
  - item size
  - uniform size
  - category
  - unit
  - box of 10
  - dozen
  - add store
  - lab store
  - set
  - uniform set
  - book set
  - kit
  - store settings
  - remind me below
  - starting stock
  - opening stock
  - excel upload
  - entry numbers
  - item kaise banaye
  - naya item
  - size kaise daale
  - uniform ka set
  - pehli baar ka stock
  - excel se stock
  - shuru ka stock
  - kam stock par yaad
audience: store, office, principal
---

# Store setup

Ye pehli entry se pehle ek baar karein. ERP ko batayein school kya rakhta hai (items), unhe kis mein
ginte hain (units), kahan rakhte hain (stores), aur yahan store kaise chalta hai (settings). Phir
**Starting stock** se har store mein pehle se jo hai wo daalein.

Aam units (pcs, box, dozen, kg …), kuch categories (Stationery, Uniform, Books …) aur ek Main store
pehle din se taiyaar hote hain. Inhe kabhi bhi badlein.

Yahan kuch bhi hamesha ke liye delete nahi hota. **Remove** (form ke andar laal button) sirf use
chhupata hai, aur uski history rehti hai.

## Item jodein

1. **Store → Store setup** kholein. **Items** tab khulta hai.
2. **Add item** dabayein.
3. **Name** likhein (jaise "Copy 100 pages" ya "School shirt") aur chunein ki wo kis mein **Counted
   in** hai (pcs, kg …). Sirf ye do zaroori hain.
4. Chahein to **Category** chunein aur apna chhota **Code** likhein.
5. Uniform, joote jaisi cheezon ke liye **Sizes** jodein. Ek size likhein, ya comma laga kar kai (26,
   28, 30), aur Enter ya **Add size** dabayein. Phir stock size ke hisaab se gina jaata hai. Item ka
   size nahi hai to khaali chhodein.
6. **Rates and reminder** ke neeche **Buying rate**, **Selling rate** (sirf agar school ise students
   ko bechta hai) aur **Remind me below** bhar sakte hain — item is number se neeche jaane par low
   stock dikhta hai.
7. **More** ke neeche microscope ya cricket bat jaisi cheezon ke liye **It comes back after use**
   chalu karein. Chalk jaisi khatam hone wali cheezon ke liye band rehne dein.
8. **Save item** dabayein.

Item badalne ke liye uski line par **Edit** dabayein phir **Save changes**. Naye entries mein na
dikhane ke liye **In use** band karein. Uska stock aur history rehti hai.

## Category, unit ya store jodein

1. **Store → Store setup** kholein aur **Categories**, **Units** ya **Stores** tab kholein.
2. **Add category**, **Add unit** ya **Add store** dabayein.
3. Category ke liye **Name** likhein aur **Save category** dabayein.
4. Unit ke liye **Short name** (pcs, box) aur **Full name** likhein. Agar ye pack hai, jaise 10 pcs
   ka box, to **Is it a pack of another unit?** ka jawab dein: chunein wo kis mein **Counted in** hai
   aur usmein kitne hain. 1.5 kg jaisi cheezon ke liye **Can be counted in parts** chalu karein.
   **Save unit** dabayein.
5. Store ke liye **Name** likhein (Main store, Lab room), chunein kaun **In charge** hai, aur **Save
   store** dabayein.

Box jaisa pack Stock in par likha ja sakta hai. Stock phir bhi saade unit (pcs) mein gina jaata hai.

School ek store se shuru hota hai. Aur jodne ke liye **Several stores** setting chalu honi chahiye
(neeche Settings dekhein).

## Set banayein

<!-- ability: inventory.settings -->

Set ek tap mein kai items bikri par daal deta hai — jaise shirt, pant, tie aur belt wala "Class 5
uniform set".

1. **Store → Store setup** kholein aur **Sets** tab kholein.
2. **Add set** dabayein.
3. **Name** likhein aur **Class** (ya **Every class**) chunein. Class ka set us class ke student ko
   bechte samay pehle dikhta hai.
4. Agar parents set ka paisa fees ke saath dete hain, to use **Paid through fee head (optional)** mein
   chunein — jaise "Uniform + Books". Collect fees par wo fee bharte hi student **Store → Still to
   give** par dikhta hai. Agar set sirf counter par bikta hai to khaali chhodein.
5. **Items in the set** ke neeche har item aur kitne, ye jodein. Yahan size na chunein — size bechte
   ya dete samay chuna jaata hai.
6. **Save set** dabayein.

## Store kaise chalta hai, badlein — Settings

<!-- ability: inventory.settings -->

1. **Store → Store setup** kholein aur **Settings** tab kholein.
2. **Change settings** dabayein.
3. **Must be passed above** — isse zyada keemat ki damaged ya lost entry principal ke pass karne ka
   intezaar karti hai. 0 matlab har entry intezaar karti hai.
4. **Several stores** — agar stock ek se zyada jagah rakha jaata hai to chalu karein. **Usual store**
   Stock in aur Stock out par pehle chuna jaata hai.
5. **The school sells items to students** — Sell to a student use karne ke liye chalu karein. **A sale
   can go on the student’s fees** — agar har bikri ka paisa turant dena hai to band karein.
6. **Hand items over only when fully paid** — fees se bhare sets ke liye. Chalu: bachche ko set tabhi
   milta hai jab wo fee poori bhari ho. Band: pehle payment par.
7. **Staff can ask the store for items** — teachers **Store → Ask for items** se request bhej sakte
   hain.
8. **Entry numbers** — har tarah ki entry ka number kin akshar se shuru hota hai. Badlav sirf agli
   entry par lagta hai.
9. **Save settings** dabayein. Message kehta hai *Store settings saved. They apply from the next
   entry.*

## Excel se starting stock daalein

<!-- ability: inventory.settings -->

Ise ek baar, shuru karne ke din, use karein, taaki har store mein pehle se jo hai wo aa jaaye.

1. **Store → Starting stock** kholein.
2. **Download the sheet** dabayein. Ismein pehle se aapke items hain, columns Item, Size, Category,
   Unit, Store, Quantity aur Rate ke saath.
3. Har line par likhein aapke paas kitne hain. Nahi hain to line khaali chhodein — khaali lines bas
   chhod di jaati hain.
4. Naya item apni alag line par ho sakta hai: uska naam aur unit likhein. Uska unit aur category
   Store setup par pehle se hone chahiye.
5. Page par chune store ke liye **Store** khaali chhodein, ya doosre store ka naam likhein.
6. Page par wapas aakar **Store, where the Store column is blank** aur **Date of the stock** chunein.
   File chunein aur **Check the sheet** dabayein.
7. Abhi kuch save nahi hua. **Lines ready**, **New items**, **Left blank** aur **Lines to fix**
   dekhein.
8. Agar kuch lines theek karni hain, to **Download rows not imported (Excel)** dabayein. File mein
   aapki sheet ke columns aur aakhir mein **Why not imported** column hota hai. Lines usi file mein
   theek karein aur baad mein phir upload karein.
9. **Save … good lines** dabayein, phir *Save this starting stock?* poochhne wale box mein **Save**
   dabayein. Badi sheet khud save hoti rehti hai — aap page chhod sakte hain.
10. Galat file? Uski jagah **Throw this sheet away** dabayein.

Store mein ek item ka starting stock sirf ek baar set hota hai. Uske baad aur jodne ke liye **Store →
Stock in**, ya theek karne ke liye **Store → Stock count** use karein.

## Kya galat ho sakta hai

- **"There is already an item called “…”, or with that code."** — doosra naam ya code use karein, ya
  jo item hai use edit karein.
- **"“…” is still in stock. Give it out or mark it damaged or lost first."** — stock wala item hat
  nahi sakta. Uski jagah **In use** band karein.
- **"Size … is still in stock, so it cannot be taken off."** — pehle use de dein ya damaged ya lost
  mark karein.
- **"This item already has stock entries in “…”, so its unit cannot change."** — sahi unit ke saath
  naya item banayein.
- **"Count the item in a plain unit, such as pcs. Boxes can still be typed on Stock in."** — item ko
  box nahi, pcs mein ginne ke liye chunein.
- **"Items are still in “…”. Move them to another category first."** — category hatane se pehle un
  items ko edit karein.
- **"“…” still holds stock. Move it to another store first."** — Stock out → **Move to another
  store** use karein, phir store hatayein.
- **"This school keeps one store. Switch on “Several stores” in store settings to add another."** —
  pehle setting chalu karein.
- **"“…” is in the set twice. Put the total on one line."** — set mein har item ki ek line.
- **"Each kind of entry needs its own starting letters …"** — do tarah ki entries ke akshar same hain.
  Ek ko badlein.
- **"The first row must name the columns …"** — **Download the sheet** se download ki sheet se phir
  shuru karein.
- **"“…” has no size “…”. Add it on Setup first."** — Store setup par item mein size jodein, phir
  lines dobara upload karein.
- **"“…” comes in sizes (…). Write the size."** — Size column bharein.
- **"Unit “…” is not set up. Add it on Setup first."** / **"Store “…” is not set up."** — use Store
  setup par jodein, ya sheet mein spelling theek karein.
- **"“…” already has stock entries in …, so its starting stock cannot be set again."** — aur jodne ke
  liye Stock in, ya theek karne ke liye stock count use karein.
- **"Another starting stock sheet is still saving."** — uske khatam hone ka intezaar karein, phir ise
  save karein.
- **"Saving starting stock needs the “Stock in / Stock out” permission as well."** — **Settings →
  Permissions** par admin se poochhein.
- **Settings tab nahi, ya Add set button nahi** — inke liye *Starting stock and store settings*
  permission chahiye. Admin se poochhein.
