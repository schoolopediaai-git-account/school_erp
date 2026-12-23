# Inventory (school ka saamaan) — plan

**Status:** sirf plan hai. Abhi kuch bana nahi hai.
**Date:** 2026-10-08
**Purana plan:** [accounts-module.md](accounts-module.md) ka Phase F (M19). Ye file usi ko aasaan bhasha mein aur detail mein samjhati hai — khaas kar **entry kaise aasaan ho**.

---

## 1. Ek line mein

School mein jo bhi saamaan hai — copy, pen, chalk, uniform, kitaabein, lab ka saamaan, sports ka saamaan — **kitna aaya, kisko diya, kitna bacha**, ye sab ek jagah dikhe. Aur entry itni aasaan ho ki store wala bhaiya bina training ke kar le.

---

## 2. Sabse zaroori baat — entry aasaan kaise hogi

Ye 9 rule poore module par lagenge:

1. **Bade-bade buttons, seedhe naam.** Screen par sirf ye dikhega:
   - 📥 **Maal aaya**
   - 📤 **Maal diya**
   - 💰 **Becha** (student ko)
   - ↩️ **Wapas aaya**
   - ❌ **Kharab / Kho gaya**
   - 🔢 **Ginti karo** (stock check)

   "Debit", "credit", "GRN", "voucher" jaise mushkil shabd **kahin nahi dikhenge**.

2. **Item dhoondhna aasaan.** Ek hi search box — naam ka 2-3 akshar likho (jaise "cop") to "Copy 100 page", "Copy 200 page" turant aa jaayega. Item ke code se bhi mil jaayega.

3. **Item nahi mila? Wahin bana lo.** Search mein naya naam likha aur nahi mila, to neeche **"+ Naya item banao"** aayega. Chhota sa form (naam, unit, rate) wahin khulega — page chhodna nahi padega.

4. **Rate apne aap bhar jaayega.** Pichhli baar jis rate par kharida tha, wahi rate pehle se bhara hoga. Badalna ho to badal lo.

5. **Kitna bacha hai, saath-saath dikhega.** Har line ke saath likha hoga: "Stock mein: 45 pcs". Jitna hai usse zyada dene ki koshish ki to wahin laal mein likha aayega — form submit hi nahi hoga.

6. **Set / Kit — ek click mein poori list.** Jaise "Class 5 ka uniform set" = shirt + pant + tie + belt. Ya "Class 3 ki book set" = 8 kitaabein. Set chuno → saari lines apne aap aa jaayengi. Bas size chuno aur save.

7. **Keyboard se tez entry.** Enter dabao to agla khaana. Line poori hui to Enter se nayi line. Mouse ki zaroorat kam se kam.

8. **Galti ho gayi? "Galti sudhaaro" button.** Purani entry mitegi nahi (taaki hisaab kabhi na bigde). System ek ulti entry bana dega aur dono saath dikhenge. Har badlav ka record rahega — kisne, kab.

9. **Phone par bhi chalega.** Store wala phone se bhi entry kar sake — 360 px screen par bhi form theek dikhe.

> Har form ERP ke baaki forms jaisa **drawer** mein khulega (sidebar tak). Koi browser ka popup (alert/confirm) nahi — sirf app ka apna modal.

### 2.1 Screen par aasaan English

Is module mein screen par jo bhi English shabd dikhe — menu, button, heading, sandesh, galti ka sandesh, help — wo itna aasaan ho ki **class 10 ka bachcha bina dictionary ke samajh le**. Chhote vaakya, roz ke shabd, accounting ya computer ke mushkil shabd nahi.

| Mushkil (mat likho) | Aasaan (ye likho) |
|---|---|
| Inventory | Store / Stock |
| Stock entries | All entries |
| Write-off | Damaged or lost |
| Adjustment | Count correction |
| Reorder level | Remind me below |
| Variant | Size |
| Handover dues | Still to give |
| Shortfall | What to order |
| Vendor | Shop / Supplier |
| Reversal / Reverse | Correct a mistake |
| Approve / Reject | Pass / Refuse |
| Requisition | Ask for items |
| Consumable / Returnable | Gets used up / Comes back |
| Valuation | Value |
| Pending | Waiting |

Naya shabd chahiye to pehle socho: "kya class 10 ka bachcha ise samjhega?" Nahi, to aasaan shabd lo. Code ke andar (class, table, column ke naam) ye niyam nahi lagta, sirf screen par dikhne wale text par.

---

## 3. Kaun kya karega

| Kaun | Kya kar sakta hai |
|---|---|
| **Store keeper** | Maal aaya, maal diya, becha, wapas, ginti. Paise wali reports nahi dekh sakta |
| **Accountant** | Sab dekh sakta hai, kharidi ka bill aur payment Accounts mein |
| **Principal / Admin** | Sab kuch + bade kaam approve (bada purchase, kharab saamaan likhna) |
| **Teacher / Department head** | Apne department ka saamaan maang sakta hai (request), mila kya nahi dekh sakta hai |

`store_keeper` role pehle se code mein hai — bas use inventory ke kaam dene hain.

---

## 4. Shuruaat mein kya set karna padega (ek baar)

Sab dropdown tables se aayenge (koi list code mein fixed nahi hogi):

| Kya | Example |
|---|---|
| **Category** | Stationery, Uniform, Books, Lab, Sports, Cleaning, Electrical |
| **Unit** | pcs, box, packet, dozen, kg, litre, set. Box = 10 pcs jaisa rishta bhi |
| **Store / Jagah** | Main store, Lab room, Sports room, Library |
| **Department** | Office, Science lab, Sports, Primary wing, Kitchen |
| **Vendor (dukaandaar)** | Accounts wale vendors hi use honge — dobara banana nahi |
| **Kharab hone ki wajah** | Toota, Kho gaya, Expire, Chuha kha gaya 🙂 |

### Item mein kya-kya bharna hai

Sirf **naam aur unit zaroori**. Baaki sab optional:

- Category
- Size (uniform ke liye: 26, 28, 30, 32…) — ek hi item ke kai size
- Kharid rate, bikri rate
- **Kam hone par yaad dilao** (reorder level) — jaise "chalk 10 box se kam ho to batao"
- Wapas aane wala hai ya khatam hone wala (jaise chalk khatam hota hai, lab ka microscope wapas aata hai)

### Pehli baar ka stock (opening stock)

Do tarike:
- **Excel se** — ek template download karo, bharo, upload karo. Galat lines alag dikh jaayengi, sahi wali chadh jaayengi.
- **Ginti screen se** — store mein jaake ginte jao, likhte jao.

---

## 5. Roz ke kaam — step by step

### 5.1 📥 Maal aaya (kharida)

1. Vendor chuno (ya "bina vendor" — jaise cash mein khareeda)
2. Bill number aur date (date pehle se aaj ki)
3. Items daalo — naam, kitna, rate. Total apne aap
4. Bill ki photo laga sakte ho (optional)
5. **Save**

Kya hoga: stock badh jaayega. Accounts mein vendor ka bill apne aap ban jaayega (accountant ko dobara nahi likhna).

### 5.2 📤 Maal diya (department ya teacher ko)

1. **Kisko** — department ya staff (search se)
2. Items aur kitna
3. Wapas aane wala saamaan hai to **"Kab tak wapas"** date
4. **Save** → chhoti si parchi print ho sakti hai, lene wale ka sign

Kya hoga: stock ghatega. Us department ke kharche mein judega.

### 5.3 💰 Becha (student ko — uniform, book, diary)

1. **Class** chuno, phir **Section** chuno (do alag dropdown), phir student
   — ya seedha naam / admission number se search
2. Set chuno (jaise "Class 5 uniform set") ya item ek-ek karke
3. Size chuno
4. Paisa kaise:
   - **Abhi paisa liya** (cash / UPI) → receipt print
   - **Fee mein jod do** → student ki fee dues mein chala jaayega, baad mein fees ke saath collect
5. **Save**

### 5.4 ↩️ Wapas aaya

- Teacher ne lab/sports ka saamaan lauta diya → **"Wapas lena hai" list** se tick karo, save
- Student ne galat size lauta diya → badal do (ek wapas, ek naya)
- Vendor ko kharab maal wapas kiya

### 5.5 ❌ Kharab / Kho gaya

1. Item, kitna, wajah (dropdown), photo (optional)
2. Chhoti value → seedha ho jaayega
3. Badi value (limit settings mein) → **Principal approve karega**, tab tak "pending" dikhega

### 5.6 🔢 Ginti karo (stock check)

1. Store chuno → saare items ki list aa jaayegi
2. Har item ke aage **asli ginti** likho
3. System dikhayega: "Computer mein 50, ginti mein 47 → 3 kam"
4. Farak ki wajah likho → Principal approve → stock theek ho jaayega

Saal mein kam se kam ek baar (March mein) zaroori.

### 5.7 Ek store se doosre store

Main store se Lab room — "Kahan se", "Kahan", items. Bas.

### 5.8 Department ki maang (request) — optional

Teacher phone se maange: "Science lab ko 2 beaker chahiye". Store keeper ki list mein aayega → ek click mein "Maal diya" form bhara hua khulega.

---

### 5.9 Admission par poora paisa — saamaan baad mein ("Dena baaki")

Kai school admission ke time hi uniform aur kitaabon ka paisa fees ke saath le lete hain.

1. **Setup:** Fees mein fee head (jaise "Uniform + Books") ko ek **set / kit** se jodo (jaise "Class 5 kit")
2. **Paisa liya:** Collect fees se pehle jaise. Stock abhi nahi ghatega, lekin bachche ke naam par **"Dena baaki"** line apne aap ban jaayegi
3. **Saamaan diya:** "Dena baaki" list → Class, Section (alag dropdown) → bachcha → size chuno, jo diya tick karo → Save. Ab stock ghatega. Paisa nahi maanga jaayega — "Paisa fees mein aa chuka"
4. **Thoda diya, thoda baaki:** jo nahi diya wo list mein rahega

| Kya hua | Kya hoga |
|---|---|
| Kit fee ka aadha paisa diya | Setting: poora paisa aane par hi saamaan, ya aadhe par bhi |
| Kit fee par concession | Saamaan poora milega |
| Saamaan se pehle school chhod diya | "Dena baaki" cancel, refund Fees se |
| Galat size diya | Wapas aaya + naya size, paisa nahi |

**Fayda:** "Kitna mangwana hai" report — jaise "120 bachchon ka kit baaki: shirt 28 × 40, 30 × 55" — admission season se pehle sahi order.

## 6. Dashboard aur yaad dilana

Inventory ke pehle page par:

- **Kam stock** — kaun se item reorder level se neeche (laal)
- **Wapas lena baaki** — kisne kya liya, date nikal gayi
- **Approval baaki** — kharab saamaan, ginti ka farak, bada purchase
- **Aaj ki entries** — aaj kya aaya, kya gaya
- Kam stock list se **"Order banao"** button — saare kam items ek purchase order mein, vendor ko PDF/WhatsApp

Principal ke main dashboard par bhi "Kam stock" ki chhoti tile.

---

## 7. Reports (sab mein date chuno + PDF + Excel)

| Report | Kya batayegi |
|---|---|
| Abhi ka stock | Har item kitna hai, kis store mein, kitne ka |
| Kam stock | Kya mangwana hai |
| Item ka hisaab | Ek item kab aaya, kab gaya, kisko — poori kahani |
| Kharidi register | Kis vendor se kya kharida |
| Diya register | Kis department / teacher ko kya diya |
| Bikri register | Students ko kya becha, paisa aaya ya fee mein gaya |
| Department ka kharcha | Kaun sa department kitna saamaan use karta hai |
| Kharab / Kho gaya | Kitna nuksaan, kyun |
| Pada hua saamaan | 90 / 180 din se jo hila hi nahi |
| Wapas lena baaki | Kiske paas kya hai |

Kisi bhi total par click karo → andar ki entries khul jaayengi.

---

## 8. Paisa aur Accounts se rishta (store keeper ko ye dikhega nahi)

- Maal aaya → vendor ka bill Accounts mein apne aap
- Student ko becha → income Accounts mein (ya fee dues mein)
- Kharab hua → nuksaan ki entry apne aap
- Stock ki value **average rate** se — jaise 10 copy ₹20 mein aur 10 copy ₹22 mein aayi, to ek copy ₹21 ki maani jaayegi
- Badi cheezein (computer, projector, furniture) inventory mein nahi — wo pehle se bane **Fixed Asset register** (Accounts) mein jaayengi

---

## 9. Kuch pakke niyam (galti na ho isliye)

- Stock **zero se neeche nahi** ja sakta
- Koi entry mitti nahi — galti ki ulti entry banti hai (stock ka hisaab hamesha sahi)
- Item ka "Remove" = chhupa dena (soft delete), laal alag button — jaise baaki ERP mein
- Jo mahina Accounts mein lock hai, us date ki paise wali entry nahi hogi
- Har entry ka number apne aap: jaise `IN/2026-27/0012` (maal aaya), `OUT/2026-27/0034` (maal diya)
- Inventory ka alag **licence module** hoga (`inventory`) — jis school ne liya, usi ko dikhega

---

## 10. Kis order mein banayenge

**Pehla hissa (sabse zaroori — isi se kaam shuru ho jaayega)**
1. Setup: category, unit, store, item (size ke saath), Excel se opening stock
2. Maal aaya, Maal diya, Abhi ka stock, Kam stock
3. Galti sudhaaro

**Doosra hissa**
4. Student ko becha + set/kit + fee mein jodna
5. Wapas aaya, kharab/kho gaya (approval ke saath)
6. Ginti karo
7. Accounts se jodna

**Teesra hissa**
8. Saari reports
9. Purchase order, department ki maang
10. Mobile app ke liye API

Har hisse ke baad help page (`docs/help/`) aur 360 / 768 / 1280 screen check.

Poori task list alag file mein hai: [inventory-tasks.md](inventory-tasks.md).

---

## 11. Kaun-kaun si tables banengi

Table matlab database mein ek register — jaise ek copy jismein ek hi tarah ki cheez likhi jaati hai.

**Har table mein ye common hoga:** `school_id` (kis school ka data), kisne banaya / kab, aur paisa hamesha `decimal(12,2)` mein (float nahi, taaki paise ka hisaab kabhi na bigde). Maatra (quantity) `decimal(12,3)` mein — taaki 1.5 kg ya 2.25 litre bhi likh sakein. Har naya model scoping test registry mein jaayega (ek school ka data doosre ko na dikhe).

### 11.1 Jo pehle se bana hai — dobara nahi banega

| Pehle se hai | Inventory mein kaam |
|---|---|
| `lookups` | Dropdown: **department** (staff wala hi), **kharab hone ki wajah** |
| `ledgers` + `vendor_profiles` | Vendor (dukaandaar) — Accounts wale hi |
| `students`, `staff` | Kisko diya / kisko becha |
| `document_sequences` | Entry ka number (`IN/2026-27/0012`) |
| `vouchers` (`PostingService` se) | Paise wali entry Accounts mein |
| `fixed_assets` | Badi cheezein (computer, furniture) |
| Fee tables | Student ki bikri "fee mein jodo" — Fees module apne aap karega, inventory seedha nahi chhuega |

### 11.2 Setup wali tables (masters)

| Table | Kya rakhegi | Example |
|---|---|---|
| `item_categories` | Saamaan ki category + Accounts mein kis khaate mein jaaye | Stationery, Uniform, Books, Lab |
| `units` | Unit aur unka rishta | pcs; box = 10 pcs; dozen = 12 pcs |
| `stores` | Saamaan kahan rakha hai + incharge kaun | Main store, Lab room |
| `items` | Item: naam, code, category, unit, kharid / bikri rate, reorder level, wapas aane wala ya nahi | Copy 100 page |
| `item_variants` | Item ke size. Jis item ka size nahi, uska ek hi "default" row. **Stock isi ka gina jaayega** | School shirt — 28, 30, 32 |
| `item_kits` | Set ka naam, kis class ke liye (optional) | Class 5 uniform set |
| `item_kit_lines` | Set mein kaun sa item, kitna | Shirt × 2, Tie × 1 |
| `inventory_settings` | School ki settings: approval ki limit, bikri fee mein jodna on/off, kis fee head mein | Kharab > ₹500 → approval |

### 11.3 Roz ki entry wali tables

| Table | Kya rakhegi |
|---|---|
| `stock_entries` | Har entry ka "upar wala hissa" — kis tarah ki (maal aaya / diya / becha / wapas / kharab / store se store / ginti ka farak), number, date, store, vendor ya department ya staff ya student, bill no., photo, status (pending approval / ho gaya / ulti ho gayi), kisne approve kiya, total |
| `stock_entry_lines` | Entry ki har line — kaun sa item (size), kitna, rate, total, wapas kab tak, wajah |
| `stock_movements` | **Asli hisaab.** Har line se ek row: kis store mein, kaun sa item, +10 ya −3, us waqt ka average rate. **Ye kabhi edit / delete nahi hogi** — galti ki ulti row banti hai |
| `stock_balances` | Har store × har item ka abhi ka stock aur value — sirf tez dikhane ke liye. Kabhi bhi `stock_movements` se dobara ban sakti hai |
| `stock_handover_dues` | "Dena baaki" — kis bachche ko kit ki kaun si cheez deni hai, kitni di, kis fee receipt se aayi |
| `stock_loans` | Wapas aane wala saamaan kiske paas hai — kitna gaya, kitna lauta, kab tak lautana tha. "Wapas lena baaki" list isi se |

### 11.4 Ginti, order aur maang

| Table | Kya rakhegi |
|---|---|
| `stock_counts` | Ginti kab, kis store ki, kisne ki, status |
| `stock_count_lines` | Har item: computer mein kitna, ginti mein kitna, farak, wajah |
| `purchase_orders` | Vendor ko order — number, vendor, date, status (draft / approved / bheja / maal aa gaya) |
| `purchase_order_lines` | Order mein kya-kya, kitna, rate |
| `stock_requests` | Teacher / department ki maang — kisne maanga, status (naya / diya / mana kiya) |
| `stock_request_lines` | Kya maanga, kitna |

### 11.5 Excel se opening stock

| Table | Kya rakhegi |
|---|---|
| `stock_imports` | Kaun si file, kab, kitni lines sahi / galat (students import jaisa hi) |
| `stock_import_rejects` | Galat lines aur kyun galat |

**Kul naye tables: 22.**

---

## 12. Task list

Alag file mein hai: [inventory-tasks.md](inventory-tasks.md) — 36 task, 3 hisse, lagbhag 172 points. Har task ke saath "kab poora maana jaayega" bhi likha hai.

---

## 13. Aapse poochhne wale sawaal (banane se pehle)

1. Students ko saamaan **bechte** ho, ya sirf school ke andar use hota hai?
2. Bechte ho to — **fee mein jodna** chahiye, ya hamesha turant paisa?
3. Kitne store / room hain jahan saamaan rakha jaata hai? Ek hi ya kai?
4. Kharab saamaan likhne ki **limit** kitni ho jiske upar Principal approve kare? (jaise ₹500)
5. Teachers ko phone se **maang (request)** karne dena hai, ya sirf store wala entry karega?
6. Uniform alag dukaan / vendor bechta hai, ya school khud?
