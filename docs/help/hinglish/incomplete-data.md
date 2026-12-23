---
module: M03
title: Incomplete data — the details student records still lack
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, class_teacher, clerk, receptionist, accountant, librarian]
abilities: [students.incomplete, students.incomplete:edit]
screens:
  - /students/incomplete
  - /students/incomplete/students
keywords:
  - incomplete data
  - missing data
  - missing details
  - blank
  - blood group
  - aadhaar
  - apaar
  - pen
  - udise
  - photo missing
  - roll number missing
  - house
  - fill in
audience: office, principal, class teacher
---

# Adhoora data (Incomplete data)

**Students → Incomplete data** dikhata hai ki student records mein kaun si jaankari gayab hai,
class-dar-class, us session ke liye jismein aap kaam kar rahe hain — aur aapko har record
khole bina use bharne deta hai.

## Table padhein

- Har **row** ek jaankari hai: date of birth, gender, blood group, religion,
  category, Aadhaar, PEN, APAAR ID, pita ka mobile, maa ka mobile, parent
  email, photo, permanent address + PIN, roll number aur house.
- Har **column** ek class hai. Number batata hai ki us class ke kitne students ke paas
  woh jaankari nahi hai. Upar **On roll** batata hai ki class mein kitne students hain,
  taaki har number class ke size ke saath padha ja sake.
- **Total** row ko jodta hai; **Complete** ka matlab kisi ki ye jaankari gayab nahi.
  Neeche **Gaps in all** class ki har gayab jaankari ko jodta hai.
- Sirf un students ko ginne ke liye ek **Class**, phir ek **Section** chunein.

Sirf **roll par** wale students gine jaate hain: is session mein enrolled aur active.
Jo student TC lekar chala gaya, inactive mark hai, ya register se hataya gaya,
woh nahi gina jaata.

## Gayab jaankari bharein

1. Kisi number par click karein. Woh jaankari jin students mein gayab hai woh khulte hain, har row mein
   uska ek box hota hai.
2. Value type karein ya chunein. Ye **apne aap** save hoti hai — text tab jab aap agle box
   par jaate hain (Tab), list ya date chunte hi. Koi
   Save button nahi hai.
3. Row **hari** ho jaati hai aur **Saved** dikhta hai. Ye list mein tab tak rehti hai jab tak aap page
   dobara na kholein, taaki class mein neeche kaam karte samay kuch na hile.

Wapas jaaye bina dusri list par jaane ke liye upar **Detail**, **Class** aur **Section** use karein.
**Search** naam ya admission number se student dhoondhta hai.

Admission form wali hi jaanch laagu hoti hai: Aadhaar 12 ankon ka, mobile
number 10 ankon ka aur 6–9 se shuru, PIN 6 ankon ka, date of birth
aage ki nahi ho sakti. Jo value fail hoti hai woh apne box mein rehti hai, neeche kaaran ke
saath, aur kuch save nahi hota.

- **Father's / mother's mobile** aur **parent email** parivaar ke hote hain:
  ek bachche ke liye bharne se har bhai aur behen ke liye bhar jaate hain.
  Parent email pita ke record par save hota hai, ya pita na hon to maa ke record par.
  Jis student ke pita (ya maa) record mein nahi hain, wahan box ki jagah **Add on
  Parents** dikhta hai — parent pehle unke naam ke saath joda jaata hai.
- **Permanent address + PIN** mein do boxes hain; har ek apne aap save hota hai.
- **Roll no** aur **House** sirf is session ke liye hain. Band session ki
  list padhi ja sakti hai par badli nahi.
- **Photograph**: ek image chunein (4 MB tak). Ye turant student ki photo ki tarah
  save ho jaati hai.
- **Aadhaar** save hone ke baad chhupa kar dikhta hai (aakhri chaar ank).

## Ye kaun kar sakta hai

- *Incomplete data* par **View** (Settings → Permissions) page dikhata hai.
  Shuru mein office, heads aur class teachers ke paas ye hota hai.
- Kuch bhi bharne ke liye *Incomplete data* par **Edit** chahiye. Shuru mein admin aur
  principal ke paas hai; clerk ko Settings →
  Permissions par dein.
- Teacher ko sirf woh classes aur sections dikhte hain jo woh padhata hai.
- Parents ko ye page kabhi nahi dikhta.

**Export to Excel** (*Export students to Excel* ke saath) list ke students ko unki saari
jaankari ke saath download karta hai, Aadhaar chhupa kar.
