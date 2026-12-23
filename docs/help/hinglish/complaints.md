---
module: M23
title: Complaints — writing them down, giving them to somebody, and solving them
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, receptionist, clerk, teacher]
abilities: [frontdesk.complaints, "frontdesk.complaints:add", "frontdesk.complaints:edit", "frontdesk.complaints:delete", frontdesk.complaints.resolve]
screens:
  - /front-desk/complaints
  - /front-desk/complaints/given-to-me
keywords:
  - complaint
  - grievance
  - parent complaint
  - shikayat
  - resolve complaint
  - close complaint
  - complaint register
audience: receptionist, clerk, principal, teacher
---

# Complaints (shikayat)

School mein aane wali har shikayat — saamne, phone par, ya chitthi se — yahan likhi jaati
hai, kisi ko jaanch ke liye di jaati hai, aur kya kiya gaya uske note ke saath rakhi jaati
hai. Ye **Front desk → Complaints** mein milti hai.

## 1. Tabs

**Open**, **Being worked on**, **Solved** aur **Closed**. Har tab par number batata hai
usmein kitni shikayatein hain. Open aur Being worked on dikhate hain ki shikayat kitne din se
ruki hai — **7 din se laal rang mein**, taaki sabse purani pehle dekhi jaaye.

Search naam, mobile number ya shikayat ke shabd dhoondta hai. List ko **Type**, **Given to**
(ya "Nobody yet") aur dates se chhota kar sakte hain.

## 2. Nayi shikayat likhein

**New complaint** daayein taraf ek panel kholta hai.

- **Who complained** — Parent, Student, Staff ya Someone else.
  - *Parent*: naam ya mobile ke do akshar likhein aur parent chunein.
  - *Student*: pehle **Class**, phir **Section**, phir student chunein.
  - *Staff*: list se chunein.
  - *Someone else*: naam likhein.
  **mobile** unke record se khud bhar jaata hai; aap use badal sakte hain.
- **Type** (Transport, Fees, Canteen…) aur **Came in by** (In person, Phone…) *Settings →
  Lists* se aate hain, jahan school apne jod sakta hai.
- **What is the complaint?** — unke shabdon mein. **Date** aaj ki hoti hai jab tak aap na
  badlein; ye bhavishya ki nahi ho sakti.
- **Give to** — wo staff jo ise dekhega. Unhe unki **bell** mein message milta hai.
- **Photo or file** — chahein to: photo, PDF ya Word file, 10 MB tak.

**Save complaint** ise **Open** ke roop mein rakhta hai.

## 3. Shikayat kholein

Shikayat par dabayein. Aapko dikhega kisne shikayat ki, kya kaha, kisko di gayi, koi file, aur
**history** — har note aur badlav, sabse naya pehle, kisne likha aur kab. **History mein kuch
bhi badla ya hataya nahi ja sakta.** Galat note ko naya note likh kar theek karein.

- **Give it to somebody** — staff chunein aur **Give** dabayein. Unhe bell mein bataya jaata
  hai. Ye sirf front desk kar sakta hai.
- **Write what happened** — note likhein, ya naya status chunein:
  - **Being worked on** — front desk ka koi bhi.
  - **Solved** — aapko likhna hoga **what was done to solve it**.
  - **Closed** — bina hal ke band; aapko likhna hoga **why**.
  Solved aur Closed (aur dobara kholna) heads ke liye hain, ya us vyakti ke liye jise shikayat
  di gayi hai.

Agar aapke khule rehte kisi aur ne shikayat badli, to page aapko unka badlav mitaane ki jagah
dobara dekhne ko kehta hai.

## 4. Aapko di gayi shikayat

Agar aap teacher ya doosre staff hain aur aapko shikayat di gayi hai, to bell dikhati hai
**"… gave you a complaint to look into"**. Use dabayein: page usi shikayat par khulta hai.
Aapko **sirf aapko di gayi shikayatein** dikhti hain — kabhi kisi aur ki nahi — aur aap note
likh sakte hain, use being worked on mark kar sakte hain, solve ya close kar sakte hain.

## 5. Hatayein

**Remove** (laal, Actions menu mein ya panel ke neeche) aapse poochh kar shikayat list se hata
deta hai. Ye mitti nahi — uski history aur files rakhi jaati hain. Hatana admin aur principal
ke liye hai.

## Kaun kya kar sakta hai

| Ability | Kya karne deta hai |
|---|---|
| Complaints (View) | Har shikayat dekhna |
| Add / Edit | Shikayat likhna; uski details badalna; kisi ko dena; note likhna |
| Delete | Shikayat hatana |
| Resolve or close complaints | Solved ya Closed mark karna, ya dobara kholna |
| — (given to you) | Sirf apni dekhna; note likhna; apni solve ya close karna |

Ye page **front desk** licence module ka hai. Jab wo band hai, koi bhi — jise shikayat di gayi
ho wo bhi — ise nahi khol sakta.
