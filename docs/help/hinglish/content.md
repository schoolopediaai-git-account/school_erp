---
module: M22
title: Content — changing the words on the screens
roles: [super_admin]
abilities: [settings.content]
screens:
  - /settings/content
keywords:
  - content
  - wording
  - reword
  - change label
  - rename label
  - change heading
  - change button text
  - words on screen
  - text on screen
  - spelling mistake
  - pencil
  - edit wording
  - use the original
  - shabd badalna
  - label badalna
  - naam badalna screen par
  - heading kaise badlein
  - spelling theek karni hai
audience: super admin
---

# Content — screens par likhe shabd

Application ki har heading, vaakya, field label aur button ke shabd
**super admin** bina programmer ke badal sakta hai. Badlav har us screen par pahunchta hai
jahan wahi shabd hain — do screens par ek jaise shabd ek hi entry hote hain.

Ye sirf super admin kar sakta hai. Kisi aur ke liye page aur pencil nahi dikhte,
chahe Permissions par unke role ke liye *Content* tick ho.

## List se shabd badlein

1. **System → Content** kholein. Upar ke teen figures hain **Strings** (application ka
   har text), **In your words** (school ne kya badla hai) aur **Showing** (aapke filters se
   kitne milte hain).
2. Shabd dhoondhein:
   - **Search** — vaakya ka koi bhi shabd type karein; ye vaakya ke andar,
     asli shabdon mein aur aapke shabdon mein dhoondhta hai.
   - **Screen** — sirf ek screen par mila text; sabke liye *Every screen*.
   - School ke apne shabd dekhne ke liye **Only what I have changed** tick karein
     (**In your words** dabane se bhi yahi hota hai).
3. Har row dikhati hai **What it says**, **Where** ye aata hai (pehli do screens,
   phir *and n more screens*) aur kisne badla (**Changed by**). Badli hui row
   *Originally: …* bhi dikhati hai.
4. Row par **Reword** dabayein. Uske neeche ek box khulta hai: **What this should say**.
5. Naye shabd likhein aur **Save** dabayein. **Never mind** bina save kiye box band
   karta hai.

Message *Saved. Every screen that says this now says it your way.*
ise pakka karta hai.

## Screen par hi shabd badlein

1. Woh screen kholein jiske shabd badalne hain.
2. Upar ki bar mein **pencil** dabayein (*Edit the wording on this screen*).
   Page reload hota hai, aur neeche ek bar kehti hai *Editing the wording. Click any
   heading, label or sentence to change it.*
3. Shabdon par click karein. Ek chhota panel khulta hai: **Reword this**, box ke upar asli
   shabd ke saath.
4. Naye shabd likhein aur **Save** dabayein — page par shabd turant
   badal jaate hain. **Never mind** (ya Esc key) panel band karta hai.
5. Editing band karne ke liye pencil dobara dabayein. Jab tak ye on hai, mark kiye shabdon par
   click karne se unka normal kaam nahi hota, panel khulta hai.

Neeche ki bar mein **See every string** System → Content kholta hai.

## Asli shabd wapas laayein

- **System → Content** par row par **Undo** dabayein, ya
- pencil on karke shabdon par click karein aur **Use the original** dabayein.

Bilkul asli jaise shabd save karna bhi asli par wapas jaana hi ginta
hai.

## Kya galat ho sakta hai

- **"Has a filled-in part — keep the :word bits"** — text mein khaali jagah hain jo
  application bharta hai, jaise *:name* ya *:count*. Har *:word* bilkul waise hi
  rakhein, warna naam ya number nahi dikhega. Aise text screen par pencil se
  click nahi hote; inhe System → Content se badlein.
- **Jo shabd chahiye woh list mein nahi hain** — list application ki screens se bharti
  hai aur shayad nayi bani screen abhi usmein na ho. Woh
  screen kholein, pencil on karein aur shabdon par click karein: woh phir bhi le liye jaate hain.
- **Pencil on hone par shabdon par click karne se kuch nahi hota** — shabdon mein shayad
  bhara jaane wala hissa hai (upar dekhein), ya page pencil on karne se pehle khula tha;
  use reload karein.
- **"Only the super admin may change the wording."** — aap super admin ki tarah
  sign in nahi hain.
- **"That could not be saved."** — internet chala gaya ya server ne mana kiya;
  dobara try karein.
- **Box kehta hai shabd zaroori hain** — khaali box save nahi hota. Asli par
  wapas jaane ke liye iski jagah **Undo** use karein. Zyada se zyada 2,000 akshar.
- **Badlav har jagah dikh raha hai, sirf ek screen par nahi** — yahi tareeka hai:
  ek jaise shabd ek entry hain. Agar ek screen ko alag shabd chahiye, to
  us screen ko hi badalne ke liye kahein.
- Har badlav **System → Activity log** par likha jaata hai (*Content* ya
  shabd search karein).
