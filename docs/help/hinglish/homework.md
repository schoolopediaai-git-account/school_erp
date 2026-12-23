---
module: M06
title: Homework — setting it to a class, and reading it as a parent
roles: [super_admin, admin, principal, class_teacher, teacher, parent]
abilities: [homework.view, "homework.view:add", "homework.view:edit", "homework.view:delete"]
screens:
  - /homework
keywords:
  - homework
  - assign homework
  - class work
  - worksheet
  - assignment
  - due date
  - homework file
  - homework link
audience: teacher, principal, parent
---

# Homework (gruhkarya)

Class aur section ko homework dein, file, link, ya dono ke saath. Us section ke parents use
save hote hi mobile app par dekhte hain, aur web par login karein to is page par. Ye
**Academics → Homework** mein milta hai.

Yahan jama karna ya number dena nahi hota. Wapas sirf ek baat aati hai: jab bachcha homework
karke school mein jama kar deta hai, uske **parent use done mark karte hain** (app par, ya is
page par **Mark as done** se), aur jis teacher ne diya use notification milta hai jismein
bachcha, class, parent aur samay hota hai. **Done** column dikhata hai section ke kitne mark hue
("3 / 30"); kaun, ye roll number se dekhne ke liye homework kholein. Parent galat tap ko **Undo**
kar sakte hain.

## 1. Homework dein

**Assign homework** (upar daayein) daayein taraf ek panel kholta hai.

- **Class**, phir **Section** — do lists. Sirf wahi classes aur sections dikhte hain jo aap
  padhate hain (class teacher, ya *Academics → Class teachers* par set subject teacher). Ek
  section wali class mein section khud bhar jaata hai.
- **Subject** mein sirf wahi dikhta hai jo aap de sakte hain: jis section ke aap class teacher
  hain uske saare subjects, aur baaki jagah sirf wo subject jo aap wahan padhate hain. Subject
  teacher ko apna subject chunna zaroori hai; sirf class teacher ise khaali chhod sakta hai.
  Subject teacher sirf apne subject ka homework dekhta hai.
- **Title** wo hai jo parent sabse pehle padhte hain. Asli baat likhein — *"Chapter 4,
  exercise 2"*, *"Homework"* nahi.
- **What to do** mein detail: sawaal, pages, kya laana hai.
- **Set on** aaj ki date hai jab tak na badlein. **Due on** zaroori nahi, aur dene ke din se
  pehle nahi ho sakta.
- **Link** — video ya online worksheet. Ye naye tab mein khulta hai.
- **File** — PDF ya Word file (.doc, .docx), 10 MB tak.

Neeche **Assign homework** dabane se save hota hai.

Agar list kisi class aur section par filter hai, to form unhe pehle se chun kar shuru hota hai.

## 2. Dhoondein, padhein aur badlein

List mein sabse naya pehle hai. **Class**, phir **Section**, phir **Subject** se chhota karein,
ya title search karein. Poora padhne ke liye homework par click karein; file aur link naye tab
mein khulte hain.

**Actions → Edit** ise badalta hai. File ho to **Remove file** save karne par use hata deta hai
— **Keep it** ise wapas kar deta hai. Nayi file chunne se purani badal jaati hai.

**Actions → Remove** pehle homework ka naam lekar poochhta hai. Hataya hua homework class aur
parents ko nahi dikhta; record aur file rakhe jaate hain.

Aap sirf apne padhaye section ka homework badal ya hata sakte hain.

## 3. Parents ke liye

Parent is session mein apne har bachche ke section ka homework dekhte hain, aur kuch nahi. School
mein ek se zyada bachche hon to upar ke chips ek samay mein ek bachcha dikhate hain, ya **All
children**. Parent homework de, badal ya hata nahi sakte.

## Permissions

**Settings → Permissions** par *Homework* mein View, aur Add, Edit aur Delete hain. Teachers ke
paas default se chaaron hain — homework dena roz ka kaam hai, hajiri lagane jaisa. Parents ke
paas sirf View hai. Add ke bina **Assign homework** button nahi dikhta, aur koshish karne par bhi
kaam mana ho jaata hai.

## Files

Homework file private rakhi jaati hai. Page aur app use ek link se kholte hain jo 30 minute
chalta hai, isliye forward kiya link apne aap band ho jaata hai.
