---
module: M19
title: Store reports — stock, buying, giving, selling and losses
roles: [super_admin, admin, principal, store_keeper, accountant]
abilities: [inventory.view, inventory.reports]
screens:
  - /inventory/reports
keywords:
  - store reports
  - stock report
  - stock value
  - low stock report
  - running low
  - item history
  - one item's story
  - bought register
  - given out register
  - sold register
  - department use
  - damaged report
  - lost report
  - not moving
  - not moved
  - still out
  - pdf
  - excel
  - stock ki report
  - kitne ka maal hai
  - kya kharida
  - kisko diya
  - kya becha
  - kaun sa department kitna use karta hai
  - nuksaan kitna hua
  - pada hua saamaan
  - kiske paas kya hai
audience: store, office, principal
---

# Store reports

Har store report ek hi tarah chalti hai: report chunein, dates chunein, aur
screen par dekhein, ya PDF ya Excel file ki tarah download karein. Uske peechhe ki entries dekhne ke liye
kisi line ya total par click karein.

Paise ke figures (stock ki keemat, kitne ka pada, kitna kharch hua) sirf
**Store reports** permission walon ko dikhte hain - principal,
admin aur accountant. Store keeper wahi reports sirf
maatra ke saath dekhta hai, screen par aur files mein.

## Reports

| Report | Ye kya batati hai |
|---|---|
| Stock now | Har item kitna hai, kis store mein, aur uski keemat |
| Running low | Kya apne **Remind me below** number par ya usse neeche hai, kitna kam hai, aur bharne ka kharch |
| One item's story | Ek item har baar kab aaya ya gaya, aur kiske saath |
| Bought | Kya khareeda, kis dukaan se, aur kitna kharch hua |
| Given out | Har department ya staff member ko kya diya gaya |
| Sold to students | Students ne kya khareeda - abhi diya, fees mein joda, ya paisa wapas diya |
| What each department used | Har department ko kya diya gaya, jo wapas aaya use ghata kar |
| Damaged or lost | Kitna nuksaan hua, aur kyun |
| Not moved | Stock ki cheezein jo 90, 180 ya 365 din se hili nahi |
| Still out with staff | Kiske paas lab ya sports ki cheezein hain jo wapas aani chahiye, aur kaun si late hain |

Phone par report ke naam chhote hote hain: Stock, Low, One item, Bought, Given,
Sold, Used, Damaged, Not moved, Still out.

## Report dekhein

1. **Store → Store reports** kholein.
2. Upar naamon ki row se apni report chunein.
3. **From** aur **To** se dates chunein, ya **Any month** chunein. Ya
   **Today**, **This month**, **Last month** ya **This year** (April se
   March) dabayein.
   - **Stock now** aur **Not moved** ek din ka stock dikhate hain - **As on**
     date chunein.
   - **Running low** aur **Still out with staff** hamesha aaj ka dikhate hain. Dates
     inhe nahi badalti.
4. **Store** (jab school mein ek se zyada hon) aur **Category** se chhota karein.
   **One item's story** ke liye **Item** chunein, aur sirf ek size chahiye to
   **Size** bhi. **Not moved** ke liye **Not
   moved for** mein kitna samay chunein.
5. Report screen par dikhti hai, upar uske mukhya figures ke saath.
6. Kisi line ya total par click karke dekhein woh kin entries se bana. Sabko
   **Store → All entries** par dekhne ke liye **See on All entries** dabayein.

## Report save ya print karein

1. Report kholein aur dates aur filters set karein.
2. Print karne ya file ki tarah rakhne ke liye **Download PDF** dabayein.
3. Sheet mein figures par kaam karne ke liye **Download Excel** dabayein.

PDF aur Excel file mein wahi report hoti hai, wahi dates aur
filters ke saath. Screen ek page par 100 lines dikhati hai; files mein har line hoti hai.

## Bina report ke jaldi jawab

- **Kisi item ka kitna bacha hai?** — **Store → Stock**. Uske
  **Recent movements** dekhne ke liye row par click karein.
- **Aaj humne kya liya ya diya?** — **Store → Stock** par **Entries today** tile,
  ya **Today** ke saath **Store → All entries**.
- **Baki sets dene ke liye kya khareedna hai?** — **Store → What to
  order**.
- **Lab ya sports ki cheezein kiske paas hain?** — **Store → Returns**, **Still
  out** ke neeche.

## Kya galat ho sakta hai

- **Keemat ya paise ke columns nahi** — inke liye *Store reports* permission chahiye.
  Admin se **Settings → Permissions** par maangein.
- **Koi figure galat lag raha hai** — uski entries dekhne ke liye us par click karein. Galat entry
  **Store → All entries** par **Correct a mistake** se theek hoti hai, use delete
  karke kabhi nahi. Phir dono entries report mein dikhti hain.
- **"Nothing to show"** — dates badi karein, ya store aur category hatane ke liye
  **Clear filters** dabayein.
- **"Pick an item to see every time it came in or went out."** — **One
  item's story** par pehle item chunein.
- **"Nothing is running low. Only items with a “Remind me below” number are
  checked."** — agar check karwana hai to **Store → Store
  setup** mein item par **Remind me below** set karein.
- **Damaged ya lost entry nahi dikh rahi** — shayad abhi pass hone ka intezaar kar rahi hai.
  Report kehti hai "Entries still waiting to be passed are not counted
  until they are passed." Ye **Store → Pass or refuse** par pass hone ke baad hi
  ginti hai.
