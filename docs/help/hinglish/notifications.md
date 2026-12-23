---
module: M23
title: Notifications — the bell, and everything the school has told you
roles: [everyone]
abilities: [notifications.view]
screens:
  - /notifications
  - /notifications?show=unread
  - /notifications?show=notices
keywords:
  - notification
  - notifications
  - bell
  - unread
  - mark read
  - mark all read
  - clear read
  - alert
  - leave approved
  - task assigned
  - notice
  - suchna
  - soochna
  - ghanti
  - naya message
  - notification kahan hai
  - notification hatana
audience: everyone
---

# Notifications (soochnaayein)

Jab kuch aisa hota hai jo aapko pata hona chahiye, to top bar mein **bell** bajti hai aur
wo **Communication → Notifications** par aa jaata hai. Sign in kar sakne wale har vyakti ke
paas ye page hai; ise hataya nahin ja sakta.

Aapko notification milta hai jab, udaharan ke liye:

- aapke liye koi **notice** ya event lagaya jaata hai (event ke liye *Coming up: …*);
- koi staff **leave maangta hai** (agar aap leave approve karte hain), ya **aapki leave par
  faisla hota hai**;
- koi **aapko task deta hai**, ya aapke diye task ko shuru, poora ya dobara khulta hai;
- koi parent **aapka diya homework** apne bachche dwara poora mark karta hai;
- **har mahine ka (recurring) kharch aaj due hai** (jo aamdani aur kharch bharte hain unke
  liye).

Bell sirf wahi dikhati hai jo aapne **nahin padha**. Padhne ke baad notification bell se
hat jaata hai aur Notifications page par rehta hai. Bell lagbhag har minute naye dekhti hai.

## Apne notifications padhna

1. Top bar mein **bell** dabayein. Uspar ka number batata hai kitne bina padhe hain;
   panel unmein se sabse naye dikhata hai.
2. Notification par click karke wo kholein jiske baare mein hai — leave, task,
   notice. Kholte hi wo padha hua ho jaata hai.
3. Sab dekhne ke liye panel ke neeche **See all notifications** dabayein, ya
   **Communication → Notifications** par jaayein.
4. Tabs use karein: **All**, **Unread**, aur **Notices** (notice board — neeche dekhein).
   Notifications din ke hisaab se group hote hain: *Today*, *Yesterday*, phir tareekh.
   Bina padhe wale rang mein hote hain, ek rangeen nishaan aur *Unread* shabd ke saath.
5. Har notification par:
   - **Open** — jiske baare mein hai wahan jaayein, aur padha hua mark karein.
   - **Mark read**, ya baad ke liye bell mein wapas daalne ke liye **Mark unread**.
   - **Remove** — wo ek notification delete karein. (Computer par row par pointer le jaane
     se dikhta hai.)

## Sab padha hua mark karna, ya purane hatana

1. **Communication → Notifications** par jaayein.
2. **Mark all read** — har bina padha notification padha hua ho jaata hai aur bell se hat
   jaata hai. (Bell panel mein bhi apna **Mark all read** hai.)
3. **Clear read** — jo notifications aap padh chuke hain sab hata deta hai. Ek message
   confirm karne ko kehta hai aur batata hai kitne jaayenge. **Bina padhe hamesha rehte
   hain.**

Notification hatane se sirf aapki message ki copy hatti hai. Jis notice, leave ya task ki
taraf wo ishaara karta tha, use kuch nahin hota.

## Notice board padhna
<!-- ability: notices.view -->

1. **Communication → Notifications** par jaayein aur **Notices** tab chunein. Tab par ka
   number batata hai board par aapke liye kitne notices hain.
2. Aapko aapke liye bheje gaye notices dikhte hain. Notice lagana notice board guide
   (**Communication → Notice board**) mein samjhaya gaya hai.

## Kya galat ho sakta hai

- **"You are all caught up"** — kuch bhi bina padha nahin hai. Jo aapne padha sab
  **All** mein hai.
- **"No notifications yet"** — abhi tak aapko kuch nahin bheja gaya. Jab notice lagega,
  leave par faisla hoga ya koi aapko task dega, to yahan dikhega.
- **Jo notification chahiye tha wo bell mein nahin hai** — shayad wo pehle hi padha ja
  chuka hai (**All** mein dekhein), ya ek minute se kam purana hai: bell lagbhag har minute
  refresh hoti hai, ya page reload karein.
- **Notices tab nahin hai** — notices padhna aapke role mein nahin hai. Admin se
  System → Permissions par *Read notices* dene ko kahein.
- **Open aisa page kholta hai jo kehta hai aapko anumati nahin** — notification aise page
  ki taraf hai jo aapka role ab nahin khol sakta.
- **Hataya gaya notification wapas nahin aa sakta.** Clear read sirf padhe hue hatata
  hai, isliye is tarah koi bina padha kabhi nahin khota.
