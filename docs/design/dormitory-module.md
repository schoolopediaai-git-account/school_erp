# Dormitory / Hostel — plan

**Status:** sirf plan hai. Abhi kuch bana nahi hai.
**Date:** 2026-10-08
**Purana plan:** [TASKS.md](../../TASKS.md) mein M21 (sirf 6 task). Ye file usko aasaan bhasha mein aur poori detail mein samjhati hai.

---

## 1. Ek line mein

Hostel mein **kaun sa bachcha kis room ke kis bed par hai**, **raat ko sab hazir hain ya nahi**, **kaun ghar gaya aur kab lautega**, aur **hostel ki fees** — ye sab ek jagah dikhe. Warden ko kaagaz ka register na rakhna pade, aur parents ko zaroori baat turant pata chale.

---

## 2. Entry aasaan kaise hogi

1. **Room aur bed tasveer jaisa dikhega.** Har room ek dabba (box), andar bed ke chhote dabbe:
   - 🟩 hara = khaali bed
   - 🟦 neela = bhara hua (bachche ka naam dikhega)
   - 🟨 peela = bachcha chhutti par ghar gaya hai
   - ⬜ grey = bed kharab / band hai

   Khaali bed par click karo → "Bachcha do" form khul jaayega.
2. **Bachcha dhoondhna aasaan.** Pehle **Class**, phir **Section** (do alag dropdown), phir bachcha. Ya seedha naam / admission number se search.
3. **Bachche ki saari jaankari pehle se bhari hogi.** Naam, class, parent ka phone, photo, blood group student record se apne aap aayenge. Dobara likhna nahi padega.
4. **Raat ki hazri ek screen par.** Sab bachche pehle se "Hazir" maane jaayenge. Warden sirf jo nahi hai uspar tap kare. Jo bachche chhutti par hain, wo pehle se "Chhutti par" dikhenge.
5. **Phone par chalega.** Warden raat ko room-room ghoom kar phone se hazri le sake.
6. **Galti sudhaarna aasaan.** Galat room mein daal diya? "Room badlo" button. Purana record mitega nahi, history mein dikhega.

> Har form baaki ERP jaisa **drawer** mein khulega (sidebar tak). Browser ka popup nahi, sirf app ka apna modal. "Remove" = chhupa dena (soft delete), laal alag button.

---

## 3. Kaun kya karega

| Kaun | Kya kar sakta hai |
|---|---|
| **Warden** (`hostel_warden` role pehle se hai) | Apne hostel ke bachche, bed dena, hazri, chhutti / gate pass, visitor, shikayat |
| **Admin / Principal** | Sab hostel, setup, fees, reports, bade approval |
| **Accountant** | Hostel fees (Fees module se), reports |
| **Parent** (app se) | Bachcha kis room mein hai, raat ki hazri, chhutti ki maang, kab gaya / kab lauta |
| **Teacher** | Kuch nahi (sirf class teacher apne bachche ka hostel dekh sake — optional) |

Ladkon aur ladkiyon ke hostel ka warden alag ho sakta hai — **warden ko sirf apna hostel dikhega**.

---

## 4. Shuruaat mein kya set karna padega (ek baar)

Sab dropdown tables se aayenge (koi list code mein fixed nahi):

| Kya | Example |
|---|---|
| **Hostel** | Boys Hostel, Girls Hostel — kiske liye (ladke / ladkiyan / dono), warden kaun |
| **Floor / Block** (optional) | Ground floor, First floor, Block A |
| **Room type** | AC / Non-AC, Dormitory (bada hall), Private room — naam school khud rakhega |
| **Room** | Room 101 — kaun sa hostel, floor, room type, **kitne bed (school khud likhega)** |
| **Bed** | Jitne bed likhe, utne apne aap ban jaayenge (101-A, 101-B…). Kharab bed band kar sakte ho |
| **Chhutti ki wajah** | Ghar jaana, Bimaar, Function / shaadi, Exam ke baad |
| **Shikayat ki type** | Bijli, Paani, Furniture, Safai, Khana |

> Exam aur timetable wale "Rooms" (classroom, lab) alag cheez hain — hostel ke room unme nahi milenge.

### Har room mein kitne bed — school decide karega

Koi fixed niyam nahi. Har school apne hisaab se har room ke bed rakhega:

- Room 101 mein **3 bed**, Room 102 mein **5 bed**, Room 103 (bada hall) mein **20 bed** — sab chalega
- Room type mein ek **"aam taur par kitne bed"** likh sakte ho (jaise Non-AC = 4). Naya room banate time ye number pehle se bhara aayega — par us room ke liye badal sakte ho
- **Baad mein bed badhana:** room kholo → "+ Bed jodo" → naya bed (101-E) ban gaya
- **Baad mein bed ghatana:** sirf **khaali bed** hata sakte ho. Jis bed par bachcha hai, wo nahi hatega — pehle bachche ko doosre bed par bhejo
- Bed ka naam bhi school badal sakta hai (101-A ki jagah "Window wala bed" ya "Bed 1")
- Room ki tasveer wali screen par har room ke aage likha hoga: **"4 mein se 3 bhare"**

**Ek saath kai room:** "Room 101 se 120 tak, har ek mein 4 bed" — ek form se 20 room ban jaayenge. Phir jis room mein kam ya zyada bed chahiye, sirf usko badal do.

---

## 5. Roz ke kaam — step by step

### 5.1 🛏️ Bachche ko bed dena (allot)

1. Khaali bed par click karo (ya "Bed do" button)
2. Bachcha chuno (Class → Section → bachcha)
3. Kab se (date pehle se aaj ki)
4. Hostel fee plan chuno (jaise "Hostel fee — 4 bed room")
5. Entry ke time **saamaan ki list** (optional): bistar, balti, trunk… — tick karo
6. **Save**

Niyam:
- Ek bed par ek hi bachcha
- Ek bachcha ek time par ek hi bed par
- Ladke ko girls hostel mein nahi daal sakte (aur ulta bhi)
- Room bhara hai to bed dikhega hi nahi

Kya hoga: bachche ki fees mein hostel fee apne aap jud jaayegi (Fees module ke through). Parent ko message: "Aapka bachcha Room 101, Bed A mein hai."

### 5.2 🔁 Room badlo

Bachcha chuno → naya khaali bed chuno → wajah (optional) → **Save**. Purana bed apne aap khaali. History mein dono dikhenge. Room type badla (jaise Non-AC se AC) to agle mahine se nayi fee.

### 5.3 🚪 Hostel chhodna (vacate)

1. Bachcha chuno → "Hostel chhoda" → date
2. Saamaan wapas mila? — entry wali list dikhegi, tick karo
3. Hostel ki fee baaki hai to **laal mein dikhega** (rokega nahi, bas batayega)
4. **Save** → bed khaali, aage ki hostel fee band

Bachche ka TC bana ya school chhoda → warden ko yaad dilayega ki bed khaali karo.

### 5.4 🌙 Raat ki hazri (roll call)

1. Hostel chuno → saare bachche room ke hisaab se
2. Sab pehle se "Hazir"
3. Jo nahi hai uspar tap → "Gair hazir"
4. **Save**

Kya hoga:
- Koi bachcha gair hazir aur chhutti par bhi nahi → **Principal aur parent ko turant message**
- Din mein kitni baar hazri (subah / raat) — settings mein

### 5.5 🏠 Chhutti / Gate pass (bachcha ghar ja raha hai)

1. Bachcha chuno → kab ja raha, kab lautega, wajah
2. **Kaun le ja raha hai** — parent ya koi aur (naam, phone, rishta, photo optional)
3. Parent ka approval (optional): parent app par "Haan" daba de, ya warden phone karke tick kare
4. **Save** → gate pass print ho sakta hai

Lautne par: "Wapas aaya" button → time apne aap. Date nikal gayi aur nahi lauta → dashboard par laal + parent ko message.

Parent bhi app se chhutti maang sakta hai → warden ke paas approve ke liye.

### 5.6 👪 Visitor (milne wale)

Bachcha chuno → **parent ki list se naam chuno** (pehle se bhare guardian) ya naya naam → aane ka time → jaane ka time. Jo log "milne ki ijaazat" list mein nahi hain, unke liye warden ko alert.

### 5.7 🔧 Shikayat (room mein kuch kharab)

Room, type (bijli / paani…), photo, likho → **Save**. Status: Naya → Kaam chal raha → Ho gaya. Kitne din se pending hai, dikhega.

### 5.8 🩺 Bimaar bachcha (optional)

Bachcha, kya hua, dawai di, doctor ko dikhaya ya nahi. Parent ko message. Bachche ki allergy / bimaari student record se dikhegi.

---

## 6. Hostel fees

- Hostel fee **Fees module** mein ek fee head hogi (jaise "Hostel fee", "Mess fee")
- Room type ke hisaab se alag rate (jaise AC mehenga, Dormitory hall sasta). Kisi ek room ka rate alag rakhna ho to wo bhi ho sakega
- Bed diya → fee shuru; bed chhoda → fee band. Beech mahine mein aaya / gaya to kaise lagegi — settings mein (poora mahina ya din ke hisaab se)
- Collect pehle jaise **Collect fees** screen se hi — alag counter nahi
- Hostel module khud paisa nahi likhega, sirf Fees ko batayega

---

## 7. Mess / khana (optional — school chahe to)

- Hafte ka menu (Somvar subah: poha…) — parents app par dekh sakein
- Veg / non-veg / Jain — bachche ki pasand
- Kis din kitne bachche khayenge (hazri aur chhutti se apne aap ginti) — kitchen ko pata ho kitna banana hai
- Mess ka saamaan (atta, daal) **Inventory module** se aayega

---

## 8. Dashboard

Hostel ke pehle page par:

- **Kitne bed** — kul / bhare / khaali (hostel aur room type ke hisaab se)
- **Aaj raat ki hazri** — ho gayi ya baaki, kitne gair hazir
- **Abhi ghar gaye hue** — kitne, aur kaun lautne mein late hai (laal)
- **Shikayat pending**
- **Aaj ke visitor**

Principal ke main dashboard par chhoti tile: "Hostel: 180 / 200 bhare, aaj 2 gair hazir".

---

## 9. Reports (date chuno + PDF + Excel)

| Report | Kya batayegi |
|---|---|
| Room ki list | Kis room mein kaun-kaun |
| Khaali bed | Kahan jagah hai |
| Bachche ka hostel record | Kab aaya, kaun sa room, kab badla, kab chhoda |
| Raat ki hazri register | Mahine bhar ki hazri |
| Chhutti / gate pass register | Kaun kab gaya, kab lauta, kaun le gaya |
| Late lautne wale | Kaun date ke baad lauta |
| Visitor register | Kaun kab milne aaya |
| Shikayat register | Kya kharab hua, kitne din mein theek hua |
| Hostel fees baaki | Fees module wali report, sirf hostel bachche |

---

## 10. Saal ka ant (session rollover)

- Naye session mein bachche **usi bed par** rahenge (default), jab tak badla na jaaye
- Jo bachche school chhod gaye / pass out — unka bed khaali karne ki list
- Naye session ki hostel fee apne aap naye rate se
- Purane saal ka record (hazri, chhutti) safe rahega

---

## 11. Kis order mein banayenge

**Pehla hissa (sabse zaroori)**
1. Setup: hostel, floor, room type, room, bed (ek saath kai room)
2. Bed dena, room badlo, hostel chhodna — room-bed ki tasveer wali screen
3. Hostel fee ko Fees se jodna
4. Room ki list, khaali bed report

**Doosra hissa**
5. Raat ki hazri + gair hazir par message
6. Chhutti / gate pass, wapas aaya, late wale
7. Parent app: room, hazri, chhutti ki maang

**Teesra hissa**
8. Visitor, shikayat, bimaar bachcha
9. Mess (agar chahiye)
10. Baaki reports, session rollover

Har hisse ke baad help page (`docs/help/`) aur 360 / 768 / 1280 screen check. Hostel ke liye License Admin mein alag module code `dormitory` hoga.

**Task IDs:** TASKS.md wale M21-01 se M21-06 rahenge; nayi cheezein (hazri, chhutti, visitor, shikayat, mess, parent app) M21-07 se aage judengi.

---

## 12. Aapse poochhne wale sawaal (banane se pehle)

1. Kitne hostel hain? Ladke aur ladkiyon ke alag?
2. Raat ki hazri din mein kitni baar hoti hai — sirf raat, ya subah bhi?
3. Bachcha ghar jaaye to **parent ka approval** zaroori hai, ya warden khud de sakta hai?
4. Hostel fee mahine ki hai, term ki, ya saal ki? Beech mahine mein aaye to poori lagegi ya din ke hisaab se?
5. Mess (khana) ka hisaab bhi ERP mein chahiye?
6. Visitor ko sirf parent list wale log mil sakte hain, ya koi bhi?
7. Kya din mein padhne wale (day scholar) bachche bhi kabhi-kabhi hostel mein rukte hain?
