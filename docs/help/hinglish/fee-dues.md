---
module: M08
title: Fee dues and the fee collection report — who owes what, and what came in
roles: [super_admin, admin, principal, accountant]
abilities: [fees.dues]
requires: [fee-setup]
screens:
  - /fees/dues
  - /reports/fees/collection
  - /fees/students/{student}
keywords:
  - fee dues
  - dues
  - outstanding
  - pending fees
  - balance
  - defaulters
  - defaulter list
  - overdue
  - aging
  - 90 days
  - fee collection report
  - collection report
  - daily collection
  - day collection
  - monthly collection
  - receipts list
  - cash collected
  - payment mode
  - export fee collection
  - fee record
  - baki fees
  - bakaya fees
  - kiski fees baki hai
  - fees kisne nahi di
  - defaulter list dikhao
  - aaj ka collection
  - aaj kitni fees aayi
  - mahine ka collection
  - fee collection report dikhao
  - concession in collection report
  - waive off in collection report
  - receipts and relief
  - relief only
  - fees settled
  - collection report mein concession
  - collection report mein waive off
  - waive off bhi dikhao
  - concession bhi dikhao
  - sirf receipt dikhao
  - rte dues
  - rte defaulter
audience: accounts, principal
---

# Fee dues aur fee collection report

Do read-only screens. **Student fees → Fee dues** batata hai *kiska kitna baaki hai, aur kab
se*. **Reports → Fee collection** batata hai *do dates ke beech kitna paisa
aaya* — din ki wo kamai jo cashier saunpta hai, ya wo mahina jo accountant
band karta hai. Dono **Student fees → Fee setup** par assign hui fees par chalte hain; kuch
assign na ho to kuch nahi dikhate.

## Dekhein kiska kitna baaki hai

1. **Student fees → Fee dues** par jaayein. Ye **All dues** par khulta hai: har wo student jiska
   balance hai, un instalments ke saath jo abhi due nahi hue.
2. List har student ki **Class**, **Oldest due** date, **Age** (kitni
   der, ya *Not due yet*), kitni bill **Lines** khuli hain, aur
   **Balance** dikhati hai. List ka total upar daayein hai.
3. Filters se list chhoti karein (neeche *Report dekhein — Fee dues* dekhein).
4. Kya baaki hai dekhne ke liye kisi row par **Lines** dabayein — har head, instalment,
   due date aur balance — list chhode bina. **Hide** use band karta hai.
5. Counter par student ko kholne ke liye row par **Collect** dabayein. <!-- step-ability: fees.collect -->
6. Student ka poora fee record kholne ke liye uske naam par click karein: session ka har charge,
   concession, fine aur payment, aur uski receipts.

## Defaulters dekhein, kitni der hui uske hisaab se

1. **Student fees → Fee dues** par upar daayein **Defaulters** dabayein. Sirf wo paisa
   dikhta hai jo sach mein late hai.
2. Upar ke chaar box aging bands hain — **0-30 days**, **31-60 days**,
   **61-90 days** aur **90+ days** — har ek mein amount aur kitne students.
3. Sirf us band ke defaulters dekhne ke liye band par click karein. Use hatane ke liye
   wahi band dobara click karein.
4. Kaun se instalments late hain dekhne ke liye row par **Lines** use karein.

Late fees har raat post hoti hai, aur jab bhi paisa liya jaata hai tab bhi, isliye balance
raat bhar mein badh sakta hai.

## Dues mein RTE students

RTE student ke jo instalments sarkar dwara paid mark hue hain (Collect fees
par) wo kabhi due nahi hote: wo
**All dues**, **Defaulters**, aging bands aur har balance se bahar rehte hain,
aur un par kabhi late fee nahi lagti. RTE student yahan sirf us cheez ke liye dikhta hai jo RTE
cover nahi karta (jaise transport, ya wo mahina jis par kisi ne tick nahi kiya). Sarkar ka kitna baaki hai wo **Student fees → RTE
claims** par hai. <!-- step-ability: fees.rte -->

## Report dekhein — Fee dues

**Student fees → Fee dues** ka har filter, aur wo kya karta hai:

- **All dues / Defaulters** — har wo jiska balance hai, ya sirf wo paisa jo due date
  nikal chuka hai.
- **Aging bands** (**0-30**, **31-60**, **61-90**, **90+ days**) — har student
  ki sabse purani bina chukayi due date se gina jaata hai. Band par click karne se
  us band ke **Defaulters** khulte hain. Bands hamesha chuni hui class, section aur search ke
  andar ka saara overdue ginte hain, isliye ek chunne par wo khaali nahi hote.
- **Search** — student ka naam ya admission number.
- **Class** — ek class (sab ke liye *Every class*).
- **Section** — ek section. Class badalne se ye saaf ho jaata hai.
- **At least** — is amount se kam balance chhupata hai, jaise chhote
  bache hue paise chhodne ke liye 1000.
- **Clear filters** — koi filter lagte hi dikhta hai; sab reset karta hai.
- **Sorting** — sort karne ke liye **Student**, **Class**, **Oldest due** ya
  **Balance** heading par click karein; ulta karne ke liye dobara click karein. List class
  ke kram mein khulti hai.

Filters page address mein rehte hain, isliye filter ki hui list bookmark
ki ja sakti hai ya same permission wale kisi ko bheji ja sakti hai. Poori list
ek hi page par hai. Fee dues mein export nahi hai; kaun kaun si fees deta hai
aur kya due hai uski spreadsheet ke liye **Student fees → Fee setup → Who pays
what** par **Export to Excel** use karein. <!-- step-ability: fees.setup -->

## Report dekhein — Fee collection

1. **Reports → Fee collection** par jaayein. Ye is mahine par khulta hai.
2. Filters set karein (neeche). Figures aur list turant badal jaate hain.
3. Upar ke chaar figures padhein: **Collected** (receipts ki ginti ke saath),
   **Fees**, **Late fee** aur **Advance held**. Agar range mein koi receipt
   cancel hui thi, to aakhri box batata hai kitni — wo gini nahi jaati.
4. Unke neeche, **Relief given - not money, not in
   Collected** heading wali doosri row **Concessions** (list se aur counter par),
   **Waive off** (fees aur late fees), **Total relief** aur **Fees settled**
   (collected + relief) dikhati hai. Relief kabhi **Collected** mein nahi judta. Link
   **See the concessions and waivers report** wahi report usi
   dates aur class ke liye kholta hai.
5. **By mode** (Cash, UPI, Cheque …) har mode ki receipts aur
   total deta hai, cash drawer aur bank se milane ke liye. **By class** sirf tab dikhta hai
   jab koi class nahi chuni ho. Dono sirf paisa ginte hain.
6. List date ke hisaab se har receipt aur har concession ya waive off dikhati hai.
   Har line par **Type** tag batata hai wo kya hai: **Receipt**,
   **Concession**, **Concession at counter**, **Waive off — fee** ya
   **Waive off — late fee**. Relief lines halki patti par hoti hain; unki amount
   **Relief** column mein italics mein hoti hai, kabhi **Collected** mein nahi, aur wo
   fee head aur instalment, kaaran aur kisne diya ye dikhati hain. Relief line par Mode, Fees,
   Fine aur Collected mein "—" dikhta hai.
7. Table ke neeche, **Receipts - collected (all pages)** paise ka total deta hai, aur
   har tarah ke relief ki ek line plus **Total relief** relief ka total deta hai —
   alag alag. Phone par har line ek card hoti hai jisme type tag student ke
   naam ke upar hota hai.
8. Receipt PDF naye tab mein kholne ke liye **Receipt no** par click karein. <!-- step-ability: fees.collect -->
9. Student ka fee record kholne ke liye uske naam par click karein.
10. Har milti hui line download karne ke liye **Export to Excel** (upar daayein) dabayein —
    saare pages, sirf screen wala nahi — same filters ke saath. Pehli
    sheet mein **Type** column aur alag **Relief (not cash)** column hota hai,
    **Total collected** aur **Total relief** apni alag lines par; **Summary**
    sheet collected aur relief alag alag dikhati hai.

Har filter, aur wo kya karta hai:

- **From** aur **To** — kin receipt dates ko lena hai, dono din gine jaate hain. Dono mein
  aaj ki date din ka collection deti hai. Ulti bhari dates seedhi
  padhi jaati hain.
- **Class** — ek class ke students ki receipts (sab ke liye *All classes*).
- **Section** — us class ka ek section. Ye class chunne ke baad hi khulta hai
  (*Pick a class first*).
- **Payment mode** — sirf ek mode (sab ke liye *Every mode*). Ye sirf receipts ko
  chhota karta hai: relief ka koi mode nahi, isliye wo list mein rehta hai.
- **Show** — **Receipts and relief** (default), **Receipts only** ya
  **Relief only**. Concessions aur waive offs dates, class aur
  section ke hisaab se chalte hain; jo concession ya waive off baad mein ulta diya gaya wo list mein nahi aata.
- **Show cancelled receipts** — default mein off. Tick karne par cancel hui receipts bhi
  dikhti hain, kati hui aur *Cancelled* mark ke saath, lekin har total se phir bhi
  bahar rehti hain.
- **Rows a page** — har page par 25, 50 ya 100 receipts.
- **Clear filters** — wapas is mahine par, har class aur mode, cancelled
  chhupi hui, receipts aur relief dikhte hue.

Filters page address mein rehte hain, isliye report bookmark ki ja sakti hai — jaise
har mahine ke ant mein wahi view.

## Kya galat ho sakta hai

- **"Nothing outstanding" / "Nobody is late"** — bada filter try karein (**At least**,
  class ya band saaf karein), ya check karein ki fees
  **Student fees → Fee setup → Assign fees to students** par assign hui hain.
- **"No receipts in this range"** (ya *No receipts, concessions or waive offs
  in this range*) — **Show** check karein, dates badhayein ya filters saaf karein.
  Check karein ki **From** aur **To** sahi mahine mein hain.
- **Student ne paise diye phir bhi balance dikhta hai** — ho sakta hai uske baad late fee judi ho,
  ya payment sabse purane instalment mein pehle gaya. **Lines** dabayein,
  ya har entry dekhne ke liye student ka fee record kholein.
- **Fee collection ka total drawer se nahi milta** — cancel hui receipts
  har total se bahar rehti hain; unhe dekhne ke liye **Show cancelled receipts** par tick karein.
  Cheque aur UPI jo cash nahi hain unke liye **By mode** dekhein. Concessions aur
  waive offs kabhi **Collected** mein nahi hote — unhe list se chhupane ke liye **Show → Receipts only**
  chunein.
- **Receipt number par click karne par permission nahi hai likha aata hai** — receipt
  kholne ke liye Collect fees permission chahiye; report ke liye sirf Fee
  dues chahiye.
- **Figures galat saal ke hain** — Fee dues page ke upar chuna hua session
  padhta hai. Wahan session badlein.
- **Ek RTE student tuition ke liye defaulter list mein hai** — wo instalments
  RTE par nahi hain: Collect fees par un rows par **Govt pays (RTE)** dabayein.
- **Student ka quarter teen monthly bills ki tarah dikhta hai** — parent ko
  Collect fees par **Pay monthly** par daala gaya tha. Har mahina apni date par due hota hai.
- **Menu item nahi dikhta** — dono screens ke liye *Fee dues* permission chahiye, jo
  **Settings → Permissions** par di jaati hai.
