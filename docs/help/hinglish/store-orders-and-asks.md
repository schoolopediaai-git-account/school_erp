---
module: M19
title: Orders to shops, and items staff ask for
roles: [super_admin, admin, principal, store_keeper, head_of_department, class_teacher, teacher, lab_assistant]
abilities: [inventory.entry, inventory.request]
screens:
  - /inventory/orders
  - /inventory/asked-for
  - /inventory/ask
keywords:
  - order to shop
  - orders to shops
  - make an order
  - order low stock
  - order from shop
  - what is still to come
  - got the goods
  - pass an order
  - order limit
  - asked for
  - ask for items
  - ask the store
  - teacher asks
  - department needs
  - give what was asked
  - refuse a request
  - order banao
  - dukaan ko order
  - maal mangwana
  - kitna aana baaki hai
  - saamaan maangna
  - store se maangna
  - teacher ki maang
  - maang kaise kare
  - lab ka saamaan chahiye
audience: store, teacher, principal
---

# Dukaan ko order, aur saamaan maangna

Yahan do kaam hote hain. Store keeper khareedne ki cheezon ke liye **dukaan ko order** banata hai,
aur dekhta hai kya aana baaki hai. Teachers aur heads zaroorat ka **saamaan store se
maangte hain**, aur store keeper use deta hai ya mana karta hai.

Orders ke number **ORD/2026-27/0001** jaise hote hain. Teachers ki maang ke
number **ASK/2026-27/0001** jaise hote hain. Admin ye shuru ke
akshar **Store → Store setup → Settings** par badal sakta hai.

## Dukaan ko order banayein

1. **Store → Orders to shops** kholein.
2. **New order** dabayein. **Shop** chunein. Agar school mein ek se zyada
   store hain, to **Deliver to (store)** bhi chunein.
3. **Order date** check karein. Aap **Send by (optional)** date de sakte hain - jis
   din aapko saamaan chahiye. Ye order par print hoti hai.
4. Items aur **How many** jodein, bilkul Stock in ki tarah. Item dhoondhne ke liye naam ke do
   akshar type karein. **Rate** pichhli baar khareedne ke rate se
   bhar jaata hai.
5. Aap **Note for the shop** likh sakte hain, jaise "Deliver before 10 am".
6. **Place the order** dabayein. Ya baad mein poora karne ke liye **Save draft** dabayein.
7. Order kholein aur dukaan ke liye print karne ya PDF rakhne ke liye **Print** dabayein.
   Bhej dene ke baad **Mark as sent to the shop** dabayein.

### Jin orders ko pass karwana hai

School **Store → Store setup → Settings** par ek seema rakhta hai, jiska naam
**Orders above this need to be passed** hai. Agar order isse zyada ka hai,
aur aap khud orders pass nahi kar sakte, to button par **Place the order** ki jagah
**Send to be passed** likha hota hai. Phir order **Waiting to be passed** dikhata hai.
Pass hone tak ye dukaan ko nahi ja sakta.

- **Pass or refuse store entries** permission wala koi vyakti order kholta hai
  aur **Pass** ya **Refuse** dabata hai. Mana karne ke liye hamesha kaaran chahiye.
- Mana hua order **Change** se badal kar dobara place kiya ja sakta hai.
- Intezaar wala order badalna hai? **Take back to change** dabayein. Ye phir se
  draft ban jaata hai.

### Kam hote saamaan se order shuru karein

- **Store → Stock** par **Low stock only** tick karein, phir **Order these** dabayein.
  Har kam item ke saath naya order khulta hai - itna ki har item apne
  **Remind me below** number ka dugna ho jaaye.
- **Store → What to order** par, students ne jin sets ke paise diye hain unke liye
  abhi zaroori saamaan order karne ke liye **Order these** dabayein.

Zaroorat ho to numbers badlein, dukaan chunein, aur place karein.

### Order ke status ka matlab

| Status | Iska matlab |
|---|---|
| Draft | Save hua, abhi place nahi hua |
| Waiting to be passed | Seema se upar - kisi ke pass karne ka intezaar |
| Refused | Pass nahi hua. Badal kar dobara place karein, ya cancel karein |
| Passed - not sent yet | Taiyaar. Print karke dukaan ko bhejein |
| Sent to the shop | Dukaan ke paas hai. Saamaan ka intezaar |
| Some goods came | Kuch aaya, baaki abhi aana hai |
| All goods came | Sab aa gaya. Aur kuch nahi karna |
| Cancelled | Roka gaya, kaaran ke saath |

Jin orders ka saara saamaan nahi aaya, unhe dekhne ke liye **Status** filter mein **Still to come**
chunein.

## Jab order ka saamaan aaye

1. **Store → Orders to shops** par order kholein aur **Got the goods** dabayein.
2. **Stock in** dukaan aur har baki cheez ki line ke saath khulta hai.
3. **How many** ko utna karein jitna sach mein aaya, aur jo nahi aaya use hatayein.
   Phir **Save** dabayein.
4. Ab order har item ke liye **Came** aur **Still to come** dikhata hai. Jab
   sab aa jaata hai, to **All goods came** dikhata hai.
5. Kuch saamaan kabhi nahi aayega? Order kholein aur **No more is coming** dabayein.
   Jo aaya woh stock mein rehta hai. Agar abhi kuch nahi aaya, to button
   **Cancel order** hota hai.

Agar order se bana Stock in galat tha, to use **Store → All entries** par **Correct a mistake**
se theek karein. Phir order un cheezon ko dobara aana baaki
dikhata hai.

## Store se saamaan maangein (teachers aur heads)

<!-- ability: inventory.request -->

1. **Store → Ask for items** kholein aur **Ask for items** dabayein.
2. **Find an item** ke neeche naam ke do akshar type karein aur item par tap karein.
3. **How many** bharein. Pata ho to **Size** chunein, warna
   **Not sure** rehne dein.
4. **For which department** chunein. Agar saamaan sirf aapke liye hai to
   **Just for me** rehne dein.
5. Aap **Needed by (optional)** date aur **Note (optional)** de sakte hain.
6. **Send** dabayein. Ise ASK/2026-27/0001 jaisa number milta hai.
7. **What I asked for** har maang aur uska status dikhata hai: **Waiting**,
   **Part given**, **Given**, **Refused**, **Part given, rest refused** ya
   **Cancelled**. Jab store deta hai ya mana karta hai, aapko note milta hai. Agar
   store mana kare, to aapko **Store said:** aur kaaran dikhta hai.
8. Mann badal gaya? **Cancel request** dabayein. Ye tabhi ho sakta hai jab abhi
   kuch diya nahi gaya.

## Jo maanga gaya woh dein (store keeper)

1. **Store → Asked for** kholein. **Waiting** dikhata hai kya dena baki hai,
   jinki sabse jaldi zaroorat hai woh upar. Date nikal chuki maang **Late** dikhati hai.
   **Done** dikhata hai kya diya, mana kiya ya cancel hua.
2. Maang par **Give** dabayein. Ek drawer khulta hai jismein kisne maanga, kya
   maanga, aur har baki item se pehle se bhara Stock out hota hai.
3. Jahan teacher ko size nahi pata tha, wahan size chunein. **How many** check karein.
4. **Give** dabayein. Stock kam hota hai aur maang **Given** dikhati hai. Vyakti ke sign ke liye
   **Print slip** dabayein.
5. Store mein kam hai? Abhi kam dein, ya ek line hatayein. Baaki
   intezaar mein rehta hai, aur maang **Part given** dikhati hai.
6. Nahi de sakte? **Refuse** dabayein aur kaaran likhein, taaki teacher ko pata chale. Agar
   kuch pehle diya ja chuka hai, to sirf baaki mana hota hai.

Agar maang se bana Stock out galat tha, to use **Store → All entries** par **Correct a
mistake** se theek karein. Phir maang un items ko
na diya hua ginti hai, aur wapas **Waiting** ya **Part given** par jaati hai. Mana hui ya
cancel hui maang apna status rakhti hai.

## Kya galat ho sakta hai

Dukaan ko orders:

- **"Choose the shop you are ordering from."** — dukaan chunein. List mein koi dukaan
  nahi? Accounts unhe Vendors page par jodta hai.
- **"The order date cannot be in the future."** — aaj ya pehle ki
  date chunein.
- **"The date it should come cannot be before the order date."** —
  **Send by** date theek karein.
- **"Add at least one item."** — order mein kam se kam ek item chahiye.
- **"… cannot be changed now - it is …"** — sirf draft ya mana hua order
  badla ja sakta hai. Intezaar wale par pehle **Take back to change** dabayein.
- **"Say why it is refused."** / **"Say why the order is cancelled."** —
  **Why?** ke neeche kaaran likhein.
- **"… is not passed yet. Goods can come in once it is passed."** — order
  pehle pass hona chahiye.
- **"All goods of … have already come."** — is par aur kuch baki nahi.
- **"Orders to shops need the “Stock in / Stock out” permission."** — admin se
  **Settings → Permissions** par maangein. Wahan iska naam *Stock in, Stock out
  and Store setup* hai.
- **"This needs the “Pass or refuse store entries” permission."** — jo orders pass kar
  sakta hai unse kahein, ya admin se woh permission maangein.
- **"Nothing is running low in that store. Nothing to order."** — har item
  apne **Remind me below** number se upar hai.

Saamaan maangna:

- **"Asking the store for items is switched off for this school."** —
  admin Store setup → Settings par **Staff can ask the store for items** on kar
  sakta hai.
- **"You do not have permission to ask the store for items."** — admin se
  *Ask the store for items* permission maangein.
- **"Choose the department these items are for."** — department chunein.
- **"The date needed cannot be in the past."** — aaj ya baad ki date chunein.
- **"Ask for at most … items at a time."** — ise do maangon mein baantein.
- **"Part of it was already given, so it cannot be cancelled."** — store se
  kahein ki baaki na de.
- **"Only the person who asked can cancel it."** — us vyakti se kahein, ya
  store keeper ise mana kar sakta hai.
- **"Write why, so the teacher knows."** — mana karne ke liye hamesha kaaran chahiye.
- **"This line was asked for as … Choose a size of it."** — maange gaye item ka
  ek size chunein.
- **"Only … is still to give on this line."** — aap maange gaye se zyada
  de rahe hain.
- **"… was already given."** / **"… was already refused."** / **"… was
  cancelled by the person who asked."** — is par aur kuch nahi karna.
- **"Giving or refusing needs the “Stock in / Stock out” permission."** —
  admin se **Settings → Permissions** par maangein. Wahan iska naam *Stock in, Stock
  out and Store setup* hai.
- **"Only … in …"** — store mein kaafi nahi hai. Abhi kuch dein aur baaki
  dukaan se order karein.
