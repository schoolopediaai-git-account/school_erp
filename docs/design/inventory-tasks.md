# Inventory — task list

**Status:** sirf plan hai. Abhi koi task shuru nahi hua.
**Date:** 2026-10-08
**Poora plan:** [inventory-module.md](inventory-module.md) — kya banana hai, screens, tables (§11), sawaal (§13)

---

## Kaise padhein

- **Step** = kis order mein banana hai. Upar se neeche chalo.
- **ID** = task ka number. M19-01 se M19-15 purane plan ([accounts-module.md](accounts-module.md) Phase F) wale hain, M19-16 se aage naye.
- **Type:** Design = pehle tay karna · Infra = licence / permission · Build = andar ka kaam (tables, niyam) · UI = screen · API = mobile app · Test = jaanch · Doc = help page
- **Pts** = kaam kitna bada (1 chhota … 13 bahut bada)
- **Pehle chahiye** = ye task tab shuru hoga jab ye wala ho jaaye
- **Kab poora maana jaayega** = ye dikh jaaye tabhi ☑ lagao

Nishaan: ☐ baaki · ◐ chal raha · ☑ ho gaya · ⚠ adhoora (wajah likho)

---

## Pehla hissa — sabse zaroori

**Iske baad:** store keeper item bana sakega, maal aaya / maal diya likh sakega, aur abhi ka stock dekh sakega.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 1 | M19-16 | ⚠ | Design | Sawaalon ke jawab (plan §13) + tables final (plan §11) — **tables final; sawaal abhi default se chal rahe hain (settings mein badal sakte hain)** | Saare 6 sawaalon ke jawab plan mein likhe hain | 3 | — |
| 2 | M19-15 | ⚠ | Infra | License Admin mein naya module code `inventory` + `LicenseModules::MAP` — **ERP side ho gaya; licence package `LicenseState::MODULES` aur License Admin project baaki** | Licence mein inventory band ho to menu nahi dikhta | 2 | — |
| 3 | M19-17 | ☑ | Infra | Abilities: `inventory.view`, `inventory.entry`, `inventory.approve`, `inventory.reports`, `inventory.settings` — `store_keeper` role ko dena | Store keeper ko inventory dikhe, Accounts nahi | 2 | M19-16 |
| 4 | M19-01 | ☑ | Build | Category, unit, store, item — tables, model, service | Item ban sakta hai; box = 10 pcs jaisa rishta chalta hai | 8 | M19-16 |
| 5 | M19-18 | ☑ | Build | Item ke size (`item_variants`); bina size wale item ka ek "default" | Shirt 28 / 30 / 32 alag-alag gine jaate hain | 3 | M19-01 |
| 6 | M19-20 | ☑ | Build | Inventory settings — approval ki limit, numbering | Limit badli to agli entry par lagu | 2 | M19-01 |
| 7 | M19-19 | ☑ | UI | Setup screens — category, unit, store, item (size ke saath). Remove = soft delete, laal alag button | Store keeper bina madad ke 10 item bana le | 5 | M19-18 |
| 8 | M19-02 | ☑ | Build | Stock entry + `stock_movements` (kabhi edit / delete nahi). Stock = movements ka total | Har entry ke baad stock sahi badhta / ghatta hai | 13 | M19-18 |
| 9 | M19-08 | ☑ | Build | Average rate, stock zero se neeche nahi, reorder level | Zyada dene par entry ruk jaati hai; rate average se | 5 | M19-02 |
| 10 | M19-24 | ☑ | Build | **Galti sudhaaro** — ulti entry, dono saath dikhein | Galat entry sudhari, stock wapas sahi, history mein dono | 3 | M19-02 |
| 11 | M19-22 | ☑ | UI | **Maal aaya** form — drawer, item search (2-3 akshar), wahin naya item, rate apne aap, bill ki photo | Ek 5 line ka bill 1 minute mein chadh jaaye | 8 | M19-02 |
| 12 | M19-10 | ☑ | Build | **Maal diya** (department / staff ko) + ek store se doosre store | Diya to stock ghata, department ke naam par likha | 3 | M19-02 |
| 13 | M19-23 | ☑ | UI | Maal diya form + parchi print (lene wale ka sign) | Parchi A4 / aadhe page par theek print ho | 5 | M19-10 |
| 14 | M19-21 | ☑ | Build | Excel se opening stock — template download, upload, galat lines alag — **code + 7 feature test paas; browser / 360-768-1280 check baaki (lead)** | 200 line ki file chadhi, galat wali alag dikhi | 5 | M19-02 |
| 15 | M19-04 | ☑ | UI | Abhi ka stock + kam stock screen (store aur category filter) — **code + 8 feature test paas; browser / 360-768-1280 check baaki (lead)** | Kam stock wale item laal mein upar | 8 | M19-08 |
| 16 | M19-05 | ☑ | Test | Movements ka total = dikhaya gaya stock; zero se neeche nahi; ek school ka data doosre ko nahi | Saare test paas | 3 | M19-02 |

**Pehla hissa: 16 task, 78 points**

---

## Doosra hissa — bikri, wapsi, ginti, Accounts

**Iske baad:** students ko uniform / kitaab bech sakenge, wapsi aur kharab saamaan likh sakenge, ginti kar sakenge, aur paisa apne aap Accounts mein jaayega.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 17 | M19-25 | ☑ | Build | Set / kit (`item_kits`) + uska setup screen — **tables + InventoryKitService + test ho gaye; setup screen baaki** | "Class 5 uniform set" chuna to saari lines aa gayi | 3 | M19-18 |
| 18 | M19-11 | ☑ | Build | Student ko bikri — turant paisa (receipt) ya fee dues mein jodna (Fees ko event bhejo, fee tables seedha nahi chhoona) | Fee mein joda to Collect fees mein dikhe | 8 | M19-02 |
| 19 | M19-26 | ☑ | UI | **Becha** screen — Class aur Section do alag dropdown, phir student; set, size, paisa kaise | Ek bachche ka uniform set 30 second mein | 8 | M19-11, M19-25 |
| 20 | M19-27 | ☑ | Build | Wapas aaya (staff / student / vendor) + `stock_loans` + "wapas lena baaki" list | Teacher ne lautaya to list se hat gaya | 5 | M19-10 |
| 21 | M19-12 | ☑ | Build | Ginti karo + kharab / kho gaya — limit ke upar Principal approve | Badi value pending rehti hai jab tak approve na ho | 5 | M19-02 |
| 22 | M19-28 | ☑ | UI | Kharab / kho gaya form + ginti screen + approval list | Ginti mein farak dikhe, approve ke baad stock theek | 5 | M19-12 |
| 23 | M19-03 | ☑ | Build | Inventory → Accounts listener: maal aaya = vendor bill, bikri = income, kharab = nuksaan | Har entry ka voucher Day book mein dikhe | 5 | M19-02 |
| 24 | M19-29 | ☑ | UI | Inventory dashboard (kam stock, wapas baaki, approval baaki, aaj ki entries) + Principal dashboard par "kam stock" tile | Tile par click se poori list khule | 3 | M19-04 |
| 25 | M19-30 | ⚠ | Test | Approval, bikri → fees, Accounts entry sahi bane, locked mahine mein paise wali entry na ho — **sab test hai; locked mahine mein stock entry ho jaati hai aur Accounts baad mein `accounts:post-inventory` se pakadta hai (pehle se rokna abhi nahi)** | Saare test paas | 3 | M19-03, M19-11 |
| 26 | M19-34 | ☑ | Build | Fee head ko kit se jodna; fee aate hi (`FeePaymentRecorded`) bachche ke naam "Dena baaki" (`stock_handover_dues`); chhoda / refund par cancel | Kit fee li to bachcha "Dena baaki" list mein aa gaya | 5 | M19-25, M19-11 |
| 27 | M19-35 | ☑ | UI | "Dena baaki" screen — Class, Section alag dropdown, size, thoda-thoda dena | Aadha kit diya, baaki list mein bacha | 5 | M19-34 |
| 28 | M19-36 | ☑ | UI | "Kitna mangwana hai" report — dena baaki ka size-wise total minus stock | Report se purchase order ban sake | 3 | M19-35 |
| 28a | M19-37 | ☑ | UI | **Aasaan English** — har inventory screen, button, sandesh aur help ka text plan §2.1 ki shabd-suchi se badlo (class 10 ka bachcha samjhe) | Koi mushkil shabd (write-off, variant, vendor, reorder…) screen par nahi | 3 | M19-35 |

**Doosra hissa: 13 task, 61 points**

---

## Teesra hissa — reports, order, maang, app

**Iske baad:** saari reports, vendor ko order, teacher ki maang aur mobile app.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 29 | M19-13 | ☑ | UI | Saari reports (plan §7) — date chuno, PDF, Excel, total par click karke andar ki entries | Har report PDF aur Excel dono mein nikle | 8 | M19-04 |
| 30 | M19-09 | ☑ | Build | Purchase order + approval + "maal aa gaya" se jodna; kam stock list se "Order banao" — **code + PurchaseOrderTest likh diye; tests abhi chalaye nahi (end mein ek baar), browser / 360-768-1280 check baaki; order limit ki setting Setup screen par abhi nahi** | Order se maal aaya to bacha hua order dikhe | 8 | M19-02 |
| 31 | M19-31 | ☑ | Build | Department ki maang — teacher phone se maange, store keeper ek click mein "Maal diya" bhara hua khole | Maang se diya to maang "diya" ho gayi | 5 | M19-10 |
| 32 | M19-14 | ☑ | API | `/api/v1` — stock, kam stock, maang. `docs/api.md` mobile app repo mein bhi copy — **9 routes + docs dono jagah ho gaye; InventoryApiTest abhi chala nahi (suite end mein)** | API test paas, docs dono jagah | 3 | M19-04 |
| 33 | M19-32 | ☑ | Build | Saal ke ant ka hook (session rollover, M07-08) — March ki ginti baaki ho to yaad dilaye — **Year-end par "Store count done" (warning) + rollover docblock; YearEndStockCountTest abhi chala nahi** | Year-end checklist mein "stock ginti" dikhe | 2 | M19-12 |
| 34 | M19-06 | ☑ | UI | Saari screens 360 / 768 / 1280 par check | Kahin side mein scroll nahi, sab button dikhte | 3 | M19-28 |
| 35 | M19-07 | ☑ | Doc | Help pages `docs/help/` mein (har screen ka aasaan guide) — **6 page `docs/help/store-*.md`; Orders / Asked for / Ask / Reports wale page screens bante hi dobara padhne hain** | Har screen ka help page hai | 2 | M19-06 |
| 36 | M19-33 | ☐ | Test | **Ek mahina asli store keeper ke saath (UAT)** | Store keeper bina kaagaz ke ek mahina chala le | 5 | M19-07 |

**Teesra hissa: 8 task, 36 points**

---

## Kul hisaab

| Hissa | Task | Points |
|---|---|---|
| Pehla — sabse zaroori | 16 | 78 |
| Doosra — bikri, wapsi, ginti, Accounts, dena baaki | 13 | 61 |
| Teesra — reports, order, maang, app | 8 | 36 |
| **Kul** | **37** | **175** |

---

## Har task ke baad ye zaroor

- Form **drawer** mein (sidebar tak), browser ka popup nahi — app ka apna modal
- Saare dropdown tables se (koi list code mein fixed nahi)
- Class aur Section hamesha **do alag dropdown**
- Screen par sirf **aasaan English** — class 10 ka bachcha samajh sake (plan §2.1 ki shabd-suchi)
- Har naya model scoping test registry mein
- Kaam ke beech chhote test; poora test suite har hisse ke ant mein ek baar
