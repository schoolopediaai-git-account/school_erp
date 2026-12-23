---
module: M01
title: Academic sessions — the school year, the default, and your own view
roles: [super_admin, admin, principal]
abilities: [settings.sessions]
screens:
  - /settings/sessions
keywords:
  - academic session
  - session
  - academic year
  - new session
  - add session
  - next year
  - school default session
  - make default
  - switch session
  - change session
  - previous year
  - last year data
  - locked session
  - lock session
  - delete session
  - naya session
  - naya session kaise banaye
  - session badlo
  - session change kaise kare
  - pichla saal
  - purane saal ka data
  - default session
audience: office, principal
---

# Academic sessions (school ka saal)

Students ki class, attendance, exam, result aur fees sab ek **academic session**
se jude hote hain — yaani school ka saal, jaise *2026-27*, April se March tak.

Aap kaun sa session dekhte hain, ye do cheezein tay karti hain:

- **school default** — ek session, jo **System → Academic sessions** par set hota hai.
  Jisne apna session nahi chuna, wo yahi session dekhta hai;
- **aapki apni pasand** — header mein session button. Ye sirf *aapka* view badalta hai,
  kisi aur ka kabhi nahi.

Nayi installation mein koi session nahi hota. Jab tak session nahi banta, jo use bana
sakta hai use har page se **System → Academic sessions** par bheja jaata hai.

Students ko agle saal mein bhejna yahan nahi hota — wo **Academics → Promotion** par hota
hai (promotion.md dekhein). Promotion ke liye naya session pehle se hona chahiye, isliye
shuru karne se pehle use yahan banayein.

## Naya session banayein

<!-- ability: settings.sessions:add -->

1. **System → Academic sessions** kholein. **New session** form list ke bagal mein hai
   (phone par list ke neeche).
2. **Session name** likhein, jaise *2027-28*. Do session ka naam ek jaisa nahi ho sakta.
3. **Starts on** aur **Ends on** chunein (dd/mm/yyyy). CBSE aur ICSE dono April se March
   chalte hain, isliye aam taur par 01/04 se 31/03. End date start ke baad honi chahiye.
4. Chahein to **Note** likhein.
5. **Make this the school default** par tick tabhi lagayein jab sabko abhi isi session mein
   kaam shuru karna ho. Agle saal ka session pehle se bana rahe hain to tick na lagayein.
6. **Add session** dabayein.

## Session ko school default banayein

<!-- ability: settings.sessions:edit -->

Ye kaam naya saal shuru hone par karein.

1. **System → Academic sessions** kholein.
2. Session ki line par **Actions → Make default** kholein.
3. Box padhein aur **Make default** dabayein.

**School default** label us session par chala jaata hai. Jisne apna session nahi chuna,
wo ab yahi dekhega. Jisne pehle se apna session chuna hai, uski pasand waisi hi rehti hai.

## Session ki dates ya naam badlein

<!-- ability: settings.sessions:edit -->

1. **System → Academic sessions** kholein.
2. Session ki line par **Actions → Edit** kholein. List ke bagal wala form **Edit session**
   ban jaata hai.
3. Naam, dates ya note badlein. **Locked** tick session ko badlav ke liye band kar deta hai;
   saal aam taur par **Academics → Promotion** se band hota hai (promotion.md dekhein), isliye
   jab tak zaroorat na ho ise waisa hi rehne dein.
4. **Save session** dabayein (ya **Cancel** dabayein, sab waisa hi rahega).

## Jis session mein kaam kar rahe hain use badlein

Login wala koi bhi ye kar sakta hai; iske liye permission nahi chahiye.

1. Header mein upar daayein **session button** dabayein — us par session ka naam dikhta hai,
   jaise *2026-27*.
2. List mein saare session dikhte hain; **Default** school default ko dikhata hai aur
   **Locked** band session ko. Jo session chahiye wo chunein.
3. Page us session mein dobara khulta hai aur ek message batata hai (*You are now
   working in 2025-26. No other user is affected.*).

Jab aap apne chune hue session mein hote hain, button par copper border aur ek chhota
square dikhta hai. Wapas jaane ke liye button kholein aur **Follow the school default** dabayein.

**System → Academic sessions** par *You are working in this session* line batati hai ki
aap kis session mein hain.

## Session hatayein

<!-- ability: settings.sessions:delete -->

1. **System → Academic sessions** kholein.
2. Session ki line par **Actions → Delete** kholein.
3. Box padhein aur **Remove session** dabayein.

Sirf wahi session hat sakta hai jo school default nahi hai aur jismein **koi enrolment
nahi** hai — yaani galti se bana hua session.

## Kya galat ho sakta hai

- **"This is the school default session. Make another session the default
  first."** — default session nahi hat sakta. Pehle kisi aur session ko default banayein,
  phir ise hatayein.
- **"This session has enrolments in it…"** — jis saal mein students hain wo kabhi nahi
  hatta; pichle saal ki reports us par nirbhar hain. Use rehne dein.
- **"The session must end after it starts."** — dates ulti hain. **Ends on** theek karein.
- **"The session name has already been taken."** — kisi aur session ka yahi naam hai.
  Doosra naam rakhein.
- **Maine default badla par kisi ko abhi bhi purana saal dikhta hai** — unhone khud session
  chuna hai. Wo header mein session button dabayein aur **Follow the school default** chunein.
- **Mujhe har jagah pichle saal ka data dikhta hai** — aapne header se wo session chuna hai.
  Wapas badlein, ya **Follow the school default** dabayein.
- **Session mein kuch bhi badal nahi sakta** — wo **Locked** hai (saal khatam hone par band).
  Uske records padh aur print kar sakte hain, par badal nahi sakte. Saal band karna aur
  dobara kholna **Academics → Promotion** par hota hai (promotion.md dekhein).
- **Har page mujhe Academic sessions par wapas laata hai** — school mein abhi koi session
  nahi hai. Is saal ka session banayein aur **Make this the school default** par tick lagayein.
