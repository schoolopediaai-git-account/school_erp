# Fees (class-wise, Excel, Monthly): task list

**Status:** ban gaya (2026-10-13). Full suite: 3607 pass; 12 fail fees ke nahi the (naye `devices` migration / time limit) aur dobara chalane par 115/115 pass. Commit nahi hua.
**Date:** 2026-10-13
**Poora plan:** [fees-class-wise-instalments-plan.md](fees-class-wise-instalments-plan.md): kya banana hai (§4), database (§5), sawaal (§7)

---

## Kaise padhein

- **Step** = kis order mein banana hai. Upar se neeche chalo.
- **ID** = task ka number. Fees ke purane task M08-40 tak hain, ye M08-41 se shuru.
- **Type:** Design = pehle tay karna · Build = andar ka kaam (tables, niyam) · UI = screen · API = mobile app · Test = jaanch · Doc = help page
- **Pts** = kaam kitna bada (1 chhota … 13 bahut bada)
- **Pehle chahiye** = ye task tab shuru hoga jab ye wala ho jaaye
- **Kab poora maana jaayega** = ye dikh jaaye tabhi ☑ lagao

Nishaan: ☐ baaki · ◐ chal raha · ☑ ho gaya · ⚠ adhoora (wajah likho)

---

## Pehla hissa: heads aur class-wise group

**Iske baad:** school apne heads bana sakegi (Transport bhi), har head ka plan aur "kis par lagega" set kar sakegi, aur group ko class se jod sakegi.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 1 | M08-41 | ☑ | Design | Plan §7 ke 8 sawaalon ke jawab, plan mein likhna — **default se, plan §7 mein likhe** | Saare jawab plan mein likhe hain | 1 | — |
| 2 | M08-42 | ☑ | Build | Database: group ↔ class table, head naam unique, monthly split record table, demand par "kahan se toota" link. Resumable migration + live ke liye update SQL — **migration + model; update SQL `database/updates/class-wise-fees-2026-10-13.sql`** | Migration do baar chalao to bhi error nahi; update SQL dev DB par chal gaya | 5 | M08-41 |
| 3 | M08-43 | ☑ | UI | Fee heads screen: naam, plan, **kis par lagega** (sab / naye / purane), dropdown lookup table se. Naam same ho to rok | Transport Fee (Monthly, Sab) ban gaya; same naam dobara nahi banta | 3 | M08-42 |
| 4 | M08-44 | ☑ | Build | Billed head ka plan lock, naam badal sakte hain | Bill bane head ka plan dropdown band; naam badla to receipt mein naya naam | 2 | M08-43 |
| 5 | M08-45 | ☑ | UI | Fee group mein class jodna (ek ya kai class, plan §7 Q6 ke hisaab se). Ek class do group mein ek hi head na de | Class I ka group bana; Class I doosre group mein Tuition ke saath nahi jud sakti | 5 | M08-42 |
| 6 | M08-46 | ☑ | Test | Heads + group-class ke feature test, ek school ka data doosre ko nahi | Saare test paas | 2 | M08-45 |

**Pehla hissa: 6 task, 18 points**

---

## Doosra hissa: Excel import (strict match)

**Iske baad:** school ERP se template download karke, bhar ke upload kar sakegi. Kuch bhi na mile to import ruk jaayega aur saaf list dikhegi.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 7 | M08-47 | ☑ | Build | Template banana: rows = classes, columns = har head ki har kisht ("Tuition Fee - April-June"), one-time head ka ek column. Pehle se bhara amount (agar group mein hai) | Download kiya to St. Joseph wale columns aaye; Transport jodne par 12 naye columns | 3 | M08-45 |
| 8 | M08-48 | ☑ | Build | Match check: class, head, kisht, amount, anjaan column. Sirf chhote-bade akshar / space maaf. Kuch apne-aap nahi banega | "Tution Fee" likha to import ruka, list mein "Tution Fee ERP mein nahi hai" | 5 | M08-47 |
| 9 | M08-49 | ☑ | UI | Import screen: upload → galtiyon ki list (row/column ke saath) ya preview (class-wise amount, Existing / New total) → confirm. `ImportsASheet` wala tareeka | St. Joseph ki sheet (ERP template mein) 1 minute mein chadh gayi | 5 | M08-48 |
| 10 | M08-50 | ☑ | Build | Save: group banana / update karna. Billed kisht ka amount nahi badlega, sirf bina-bill wali par naya rate. Kitne bachche asar mein, preview mein dikhe | Paid bachche ki receipt same; naya rate sirf aage ki kisht par | 5 | M08-49 |
| 11 | M08-51 | ☑ | Test | Import ke test: sab match, class na mile, head na mile, kisht na mile, minus amount, anjaan column, billed kisht | Saare test paas | 3 | M08-50 |

**Doosra hissa: 5 task, 21 points**

---

## Teesra hissa: bachchon par fee lagana

**Iske baad:** ek button se class ki fee sab bachchon par lag jaayegi. Admission sirf naye bachche ko. Naya admission hote hi fee apne-aap.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 12 | M08-52 | ☑ | Build | Class ki fee sab par lagana: group → class ke bachche → head ka "kis par lagega" niyam → bakaya. Do baar chalao to double nahi | Class I ke 42 bachche, 5 naye ko +4500; dobara chalaya to kuch nahi badla | 5 | M08-45 |
| 13 | M08-53 | ☑ | UI | "Class ki fee sab par lagao" button + preview (kitne bachche, kitna, kitne naye) + app ka apna confirm modal | Preview mein sahi ginti, confirm ke baad dues mein dikha | 3 | M08-52 |
| 14 | M08-54 | ☑ | Build | Naya admission / class badli to fee apne-aap. Mid-year rule ke saath | Naya bachcha admit kiya, uski class ki fee turant Collect fees mein | 3 | M08-52 |
| 15 | M08-55 | ☑ | Test | Assign ke test: naya/purana, mid-year, do baar chalana, purana tick wala screen bhi chalta rahe | Saare test paas | 2 | M08-54 |

**Teesra hissa: 4 task, 13 points**

---

## Chautha hissa: monthly kisht (ek parent ke liye)

**Iske baad:** kisi bhi bachche (ya parent ke sab bachchon) ka quarter 3 mahine mein toot jaayega, paisa ka hisaab same rahega.

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 16 | M08-56 | ☑ | Build | Split: quarter ke bakaye par ulti entry, 3 monthly bakaya (aakhri mahine mein adjust). Aadha paid ho to sirf bacha hua. Pura paid nahi chhuega. Concession bhi bate | 7500 → 2500 × 3; 1000 → 333/333/334; ledger total same | 8 | M08-42 |
| 17 | M08-57 | ☑ | Build | Wapas quarterly (agar monthly mein payment nahi aayi). Record: kisne, kab, kyun | Wapas kiya to quarter wapas; payment ke baad button band | 3 | M08-56 |
| 18 | M08-58 | ☑ | UI | Student fee panel mein "Quarterly se Monthly karo": kis quarter se, sibling tick, note. Permission ke peeche | Accountant (agar allowed) 30 second mein kar le; bina permission button nahi dikhta | 5 | M08-56 |
| 19 | M08-59 | ☑ | Build | Fine, dues list, receipt, Collect fees nayi monthly dates se | 10 Aug ke baad sirf Aug ki kisht par fine | 3 | M08-56 |
| 20 | M08-60 | ☑ | API | Mobile app mein monthly kishtein dikhna + `docs/api.md` update + mobile repo mein copy | Parent ko app mein July / Aug / Sep dikhe | 2 | M08-59 |
| 21 | M08-61 | ☑ | Test | Split ke test: pura paid, aadha paid, concession, sibling, wapas, fine | Saare test paas | 3 | M08-59 |

**Chautha hissa: 6 task, 24 points**

---

## Paanchva hissa: jaanch aur help

| Step | ID | | Type | Kaam | Kab poora maana jaayega | Pts | Pehle chahiye |
|---|---|---|---|---|---|---|---|
| 22 | M08-62 | ☑ | Test | Full test suite ek baar + St. Joseph ki sheet se asli setup (localhost :8001) | Suite paas; St. Joseph ki sab classes ka total sheet se match | 3 | sab |
| 23 | M08-63 | ☑ | Test | Browser check 360 / 768 / 1280 (drawer, modal, Excel preview table) | Mobile par bhi screen theek | 2 | M08-62 |
| 24 | M08-64 | ☑ | Doc | Help page: heads banana, Excel import, class ki fee lagana, monthly karna. Hindi (`hi.json`) bhi | Naya user help padh ke setup kar le | 2 | M08-62 |
| 25 | M08-65 | ☑ | Build | Live ke liye update SQL + update folder (bina storage / .env) — **SQL ban gaya aur dev DB par 2 baar chala; update folder owner bole tab** | Update folder tayyar, path owner ko diya | 2 | M08-62 |

**Paanchva hissa: 4 task, 9 points**

---

## Kul

| Hissa | Task | Points |
|---|---|---|
| Pehla: heads + class-wise group | 6 | 18 |
| Doosra: Excel import | 5 | 21 |
| Teesra: bachchon par lagana | 4 | 13 |
| Chautha: monthly kisht | 6 | 24 |
| Paanchva: jaanch + help | 4 | 9 |
| **Kul** | **25** | **85** |

**Saath mein kaun kar sakta hai:** M08-42 ke baad, Doosra hissa (Excel) aur Chautha hissa (monthly) alag-alag agent ek saath bana sakte hain. Inki files alag hain. Teesra hissa Pehle hisse ke baad.
