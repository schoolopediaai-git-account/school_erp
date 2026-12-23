---
module: M08
title: Concessions and waivers report — who was let off how much
roles: [super_admin, admin, principal, accountant]
abilities: [fees.dues]
requires: [concessions, collect-fees]
screens:
  - /reports/fees/concessions
keywords:
  - concession report
  - concessions and waivers
  - waive off report
  - waiver report
  - waived fees report
  - late fee waived report
  - fine waived report
  - counter concession report
  - discount report
  - relief given
  - who got concession
  - concession given by
  - chhoot ki report
  - chhoot report
  - maafi ki report
  - kis bachche ko concession mila
  - kisko kitni chhoot di
  - kitna fees maaf kiya
  - late fee maaf report
audience: principal, admin, accountant
---

# Concessions aur waivers ki report (chhoot aur maafi)

**Reports → Concessions and waivers** dikhata hai ki kuch dinon mein school ne students ko
kitne rupaye ki chhoot di: concessions aur maaf ki gayi fees. Ye sirf padhne ke liye hai —
yahan se kuch nahin badalta. Jo **Fee dues** khol sakta hai wo ise bhi khol sakta hai,
**Fee collection** report ki tarah.

Ye chaar tarah ki raahat dikhata hai:

- **Concession from list** — school ki apni list (**Fees → Concessions**) ka concession,
  jo student ko diya gaya aur approve hua.
- **Concession at counter** — **Collect fees** par ek student ke liye likha gaya
  concession, rupaye ya percentage mein, kaaran ke saath.
- **Waive off — fee** — due hone ke baad chhodi gayi fee: Collect fees par **Waive off**,
  student ke ledger par maafi, write off kiya balance, ya hataya gaya library fine.
- **Waive off — late fee** — ek instalment par maaf kiya late fee
  (Collect fees par **Waive fine**). Fee khud baaki rehti hai.

Har rakam jitni di gayi utni dikhti hai, isliye ₹500 maaf hua to 500 dikhta hai.

## Report dekhna

1. **Reports → Concessions and waivers** par jaayein.
2. **From** aur **To** — kin dinon ko dekhna hai. Ye session ke pehle din se aaj tak
   khulta hai (khatm ho chuke session ke liye, uske aakhri din tak). List ka concession
   us din gina jaata hai jab wo student ki fees par laga; maafi us din jab di gayi.
3. **Class** aur **Section** — ek class, phir uska ek section. Pehle class chunein;
   section uska intezaar karta hai.
4. **Type** — upar ki chaar tarah mein se ek, ya **All types**.
5. **Fee head** — sirf ek fee head ke saamne di gayi chhoot, jaise *Tuition*.
6. **Given by** — sirf ek vyakti ki di gayi chhoot. List ke concession ke liye ye wo
   vyakti hai jisne student ko diya; baaki sab ke liye, jisne likha.
7. **Search** — student ke naam ya admission number ka hissa.
8. **Show reversed too** — baad mein wapas li gayi entries bhi dikhayein. Ye kati hui,
   **Reversed** likhi hoti hain, aur kisi total mein nahin judtin.
9. **Clear filters** sab kuch wapas session ki ab tak ki sthiti par le aata hai.

## Ankon ka matlab

Upar ke tiles wo sab ginte hain jo filters andar aane dete hain, sirf screen wala page nahin:

- **Total relief** — chaaron tarah ek saath, kitne students ke saath.
- **Concession from list**, **Concession at counter**, **Waive off — fee**,
  **Waive off — late fee** — har tarah alag.
- **Pending approval** — tiles ke neeche ek line jab list ke concessions abhi bhi kisi ke
  approve karne ka intezaar kar rahe hain. Inhone abhi kuch kam nahin kiya, isliye ye kisi
  total mein **nahin** hain. **Open Concessions** unhe approve karne le jaata hai.

## Entries aur By student

Upar ke do buttons table badalte hain:

- **Entries** — har concession ya maafi ki ek line: **Date**,
  **Student** (admission number ke saath), **Class**, **Fee head** (neeche instalment
  ke saath), **Type**, **Amount**, **Reason** aur **Given by**.
  List ke concession ke liye kaaran concession ka naam aur student ko kyon mila hai, hota
  hai, aur dene wale ke neeche **Approved by** dikhta hai.
- **By student** — har student ki ek line, har tarah kitna hua aur ek **Total**.
  "Kis bachche ko kitna mila" jaanne ka sabse tez tareeka.

Teer wali heading (**Date**, **Student**, **Type**, **Amount**, **Total**) par click
karke sort karein; dobara click karein to order ulta ho jaata hai. Table ke neeche
**Total (all pages)** line poori range ka total hai. Student ka fee page kholne ke liye
uske naam par click karein.

Phone par har line ek card ban jaati hai.

## Download

- **Excel** — filters ke baad bachi har line (sirf ye page nahin), neeche Total ke saath;
  ek **By student** sheet; aur ek **Summary** sheet jismein har tarah, total, students ki
  ginti, pending ginti aur lage hue filters hote hain.
- **PDF** — filters ke baad ki list, A4 ko tircha karke, upar school ka naam aur pata,
  filters aur totals ke saath. Print karne ya management ko bhejne ke liye achha. PDF 1,500
  lines par ruk jaata hai; zyada ke liye filters chhote karein ya Excel use karein.

Buttons tabhi dikhte hain jab download karne ko kuch ho.

## Jaanne layak baatein

- Jo concession ya maafi wapas li gayi (reversed), wo nahin dikhti — report wahi dikhati hai
  jo aaj bhi laagu hai.
- Late-fee ki maafi aur fee ki maafi system ke record karne ke tareeke se alag pehchaani
  jaati hain, isliye dono kabhi milti nahin.
- Jab sarkar RTE student ki fee se kam deti hai, to wo farak kisi ka diya concession nahin
  hai, aur yahan nahin dikhta (**RTE claims** dekhein).
- Ye screen ke upar chuna gaya session padhta hai. Pichhla saal dekhne ke liye session
  badlein.
