---
module: M01
title: Master lists — the choices every form offers
roles: [super_admin, admin]
abilities: [settings.lists]
screens:
  - /settings/lists
keywords:
  - master list
  - dropdown
  - add option
  - rename option
  - board
  - state
  - stream
  - house
  - fee concession
  - admission type
  - student status
  - staff status
  - document type
  - exam kind
  - exam term
  - room kind
  - subject kind
  - subject category
audience: office, principal
---

# Master lists

## Ye screen kis liye hai

Har form ki har choice yahin se aati hai: board, states, streams, houses, fee concessions,
admission types, statuses, document types, exam kinds aur terms, room kinds, subject ki choices
aur staff lists. Software mein kuch bhi fixed nahi hai. Yahan jodi gayi value turant har us form
mein dikhti hai jo wo list deta hai, aur record khud value rakhta hai, isliye naam badalne se
har jagah naam badal jaata hai.

**Settings → Lists** kholein aur **List** se list chunein. Lists is hisaab se group hain ki kahan
use hoti hain:

| Group | Lists |
|---|---|
| School | Boards, States |
| Students | Admission types, Student statuses, Streams, Houses, Fee concessions, Student document types |
| Staff | Designations, Departments, Employment types, Qualifications, Staff statuses, Staff document types |
| Subjects | Whose subject, Examined as, Subject categories, Result types |
| Exams | Exam kinds, Exam terms |
| Timetable | Room kinds |
| People | Genders, Categories, Religions, Mother tongues, Nationalities, Blood groups, Marital statuses, Relationships |

## Values jodna aur badalna

- **Add value**: naam aur chhota code dein (bade akshar, jaise `LATERAL_ENTRY`).
- **Edit**: kisi bhi value ka naam badlein, built-in wali ka bhi. Built-in value ka code hamesha
  wahi rehta hai. Aapki jodi value ka code tabhi badal sakta hai jab koi record use na rakhe.
- **Deactivate**: value dikhana band karein. Jin records mein pehle se hai unmein rehti hai.
- **Delete**: sirf aapki jodi value ke liye jo kisi record mein nahi. **In use** batata hai har
  value kitne records mein hai.

Sarkari return wali chhe lists — genders, categories, religions, mother tongues, nationalities
aur blood groups — band ho sakti hain par naam nahi badal sakta, taaki UDISE+ return ka matlab
wahi rahe.

## Values jo app ka kaam tay karti hain

Kuch lists sirf naam nahi rakhti. Unki har value batati hai **wo kaise kaam karti hai**, aur app
usi hisaab se chalta hai:

| List | Har value kis tarah kaam karti hai | Kya badalta hai |
|---|---|---|
| Boards | CBSE, ICSE, State, Other | School ko kaun se mark patterns aur board wali values milti hain |
| Admission types | New, Transfer, Re-admission | Transfer pichla school aur TC maangta hai |
| Student statuses | Active, Inactive, Transferred | Sirf active students registers aur marks lists mein hote hain |
| Staff statuses | Active, On long leave, Resigned, Retired, Terminated | Roll par kaun hai; jo chhod gaya uski leaving date chahiye |
| Student / staff document types | Photograph, document (staff: *expires* bhi) | Kaun sa upload photo hai; kaun dates maangta hai |
| Exam kinds | Unit test, Periodic test, Term exam, Pre-board, Practical, Other | Term exam kin tests ke marks le sakta hai |
| Room kinds | Classroom, Science lab, Computer lab… | Icon, aur kya section us room ko apna room bana sakta hai |
| Subject lists | *Subjects* dekhein | Marks ya grade, theory ya practical, TC |

Isliye school *Lateral entry* jod sakta hai jo transfer ki tarah kaam kare, *On deputation* jo
long leave ki tarah, *Weekly test* jo unit test ki tarah, ya *IB* jo doosre board ki tarah. Agar
aap badlein ki value kaise kaam karti hai, to use rakhne wala har record uske saath chalta hai.

Aapka joda room kind usi roop mein milaya jaata hai: jis subject ko *Music room* chahiye use Music
room milta hai, koi bhi activity room nahi.

## Sirf board wali values

Kuch built-in values sirf board ke saath aati hain. ICSE school ko subject categories *Group I*,
*Group II*, *Group III* aur *SUPW and Community Service* bhi milti hain, har ek report card ka
alag hissa. CBSE school inhe nahi dekhta. **Settings → School** par board badalne se badalta hai ki
inmein se kaun si milti hain.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab | Kya karein |
|---|---|---|
| "Records already hold this code, so it cannot change." | Kisi record mein ye value hai | Naam badlein; code wahi rahega |
| Built-in value ka code nahi badla | Built-in codes fixed hain | Sirf naam badlein |
| Form mein value nahi dikhti | Wo inactive hai | Yahan use activate karein |
| Delete mana hua | Records mein ye hai | Uski jagah deactivate karein |
| "That choice is not on the list." | Kisi ne aisi value bheji jo list mein nahi | List se chunein, ya pehle yahan value jodein |
