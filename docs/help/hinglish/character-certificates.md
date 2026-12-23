---
module: M14
title: Character certificates — issue one, or a whole class's, in the school's own words
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, clerk]
abilities: [students.character, students.character:add, students.character:edit, students.character:delete]
screens:
  - /students/character-certificates
  - /students/character-certificates/template
keywords:
  - character certificate
  - conduct certificate
  - conduct
  - good conduct
  - certificate template
  - wording
  - signature
  - reprint
  - cancel certificate
  - whole class
  - bulk print
audience: office, principal
---

# Character certificates (charitra praman patra)

**Students → Character certificates** student ke liye character certificate banata hai:
number ke saath, school ke apne shabdon mein, aur letterhead ke saath A4 par print. Har
certificate register mein rakha jaata hai, aur kabhi bhi dobara print ho sakta hai.

## Shabd ek baar set karein (Template)

Page ke upar **Template** dabayein. Iske liye page ki **Edit** permission chahiye.

- **Title** — shuru mein "CHARACTER CERTIFICATE".
- **Wording** — certificate ka matter. Braces wale shabd, jaise `{student_name}`,
  **tokens** hain: certificate banne par har ek student ki apni jaankari se badal jaata hai.
  Token button dabayein, wo cursor ki jagah aa jaata hai.
  - Khaali line naya paragraph shuru karti hai.
  - Shabdon ke aas-paas `**Two stars**` unhe **bold** print karta hai.
  - Iske alawa koi formatting nahi hai. Jo bhi aur likhein — HTML bhi — waisa hi print
    hota hai jaisa likha.
- **Closing line / remarks** — wording ke baad print hota hai, jaise "We wish
  {him_her} every success in life." Har certificate banate samay ise badal sakte hain.
- **Place** — date ke upar "Place: …" ke roop mein print hota hai. `{school_place}` school
  ka shehar hai.
- **Signed by** — ek ya do log, jaise Class Teacher aur Principal. Har ek ka scan kiya hua
  signature ho sakta hai (PNG ya JPG, 2 MB se kam).
- **Look** — letterhead print karein ya nahi (jis kaagaz par letterhead pehle se chhapa hai
  uske liye band karein), student ki photo print karein ya nahi, border, aur text size.

Form ke bagal ka preview certificate waisa dikhata hai jaisa print hoga. **A girl**,
**A boy** aur **Gender not recorded** ke beech badal kar dekhein ki wording sabke liye sahi
padhi jaati hai, ya kisi asli student ka naam likhein.

**Save template** dabayein. Pehle se bane certificates kabhi nahi badalte.

### Tokens

| Token | Kya print hota hai |
|---|---|
| `{student_name}` | Student ka poora naam |
| `{father_name}`, `{mother_name}` | Parents ke naam |
| `{admission_no}` | Admission number |
| `{dob}`, `{dob_words}` | Janam tithi, 26/06/2012 ki tarah aur shabdon mein |
| `{class}`, `{section}`, `{session}`, `{roll_no}` | Is session ki student ki class se (ya jis aakhri class mein padha) |
| `{date_of_admission}` | Admission ki date |
| `{date_of_leaving}` | Certificate par school chhodne ki date — TC ho to usse |
| `{study_period}` | "from 12/04/2019 to 31/03/2026", ya roll par rehte hue "since 12/04/2019" |
| `{conduct}` | Banate samay chuna gaya conduct |
| `{school_name}`, `{school_place}` | School ka naam aur shehar |
| `{today}` | Banane ki date |
| `{he_she}`, `{He_She}`, `{his_her}`, `{His_Her}`, `{him_her}`, `{son_daughter}` | he/she, his/her, him/her, son/daughter — student ke gender se. Gender record na ho to "the student", "the student's" aur "child" print hota hai, jo default wording mein sahi padha jaata hai |

Jo jaankari record mein nahi hai wo khaali line (`__________`) ke roop mein print hoti hai,
haath se bharne ke liye. Galat spelling wala token, jaise `{studnet_name}`, wording ke neeche
peele rang mein dikhta hai aur jaisa likha waisa print hota hai.

## Ek certificate banayein

1. **Issue a certificate** ke neeche naam ya admission number likhein, ya **Class** aur
   **Section** chunein.
2. Student ke bagal mein **Issue** dabayein. Agar is session mein uska certificate pehle se
   hai, to button uska number dikhata hai aur use kholta hai.
3. **Conduct** chunein (Excellent, Very good, Good, Satisfactory — school ki apni list
   **Settings → Lists → Conduct** par).
4. **Date of leaving** student ke transfer certificate se bhar jaati hai agar TC hai. Roll
   par maujood student ke liye ise khaali chhodein.
5. Zaroorat ho to is certificate ki **Closing line** badlein.
6. Preview dekhein, **Issue certificate** dabayein, aur confirm karein.
7. **Print** dabayein.

Aap student ke record se bhi shuru kar sakte hain: student panel mein ya line ke actions mein
**Character certificate**.

## Poori class ko certificate dein

**A whole class** ke neeche **Class**, **Section** (ya saare sections) aur wo **Conduct**
chunein jo har certificate mein likha hoga, phir **Issue to the class…** dabayein.
Confirmation batata hai kitne certificate banenge aur kitne students chhoot jaayenge kyunki
unka is session mein pehle se certificate hai. Banane ke baad **Print all … certificates**
dabayein, har student ka ek page wali ek PDF milegi.

## Dobara print aur cancel

- Register ya certificate ke panel se **Print** / **Reprint** karein. Pehle ke baad har print
  gina jaata hai, aur register use dikhata hai.
- **Cancel certificate** ke liye kaaran aur page ki **Delete** permission chahiye. Cancel hua
  certificate apna number rakhta hai, phir kabhi print nahi hota, aur student ko naya
  certificate diya ja sakta hai.

## Kya galat ho sakta hai

| Message | Kya karein |
|---|---|
| "… already has character certificate 0004 for this session." | Usi ko dobara print karein, ya use cancel karein (kaaran ke saath) aur phir se banayein. |
| "Pick the student's conduct." | Banane se pehle conduct chunein. |
| "Everybody on this roll already has a certificate this session." | Us class ke liye banane ko kuch nahi; register se dobara print karein. |
| "Somebody issued a certificate to a student of this class while this ran…" | Issue phir se dabayein; wo unhe chhod dega. |
| "Keep this under … characters." | Wording chhoti karein — certificate ek A4 page mein aata hai. |

## Kaun kya kar sakta hai

- **View** — register, aur print aur dobara print.
- **Add** — certificate banana, ek student ko ya poori class ko.
- **Edit** — template.
- **Delete** — bana hua certificate cancel karna.

Jis teacher ko ye page mila hai wo sirf apni padhayi wali classes dekhta hai. Parents ye page
kabhi nahi dekhte, chahe unke liye kuch bhi tick ho.

Hindi (Devanagari) naam abhi PDF par sahi print nahi hote — PDF font mein Devanagari akshar
nahi hain. Abhi ke liye record par naam English mein rakhein.
