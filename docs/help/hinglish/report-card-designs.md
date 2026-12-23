---
module: M12
title: Report card designs — what a report card prints, and how
roles: [super_admin, admin, principal]
abilities: [results.manage]
screens:
  - /exams/report-card-designs
keywords:
  - report card design
  - report card template
  - marksheet format
  - report card layout
  - signature
  - principal signature
  - watermark
  - landscape report card
  - student photo on report card
audience: office, principal
---

# Report card designs

**Examination → Results → Report card designs.** Design tay karta hai ki report card par kya
print ho aur kis kram mein. Usmein marks, grades aur result hamesha save kiye result ke hote hain
— design sirf unka layout badalta hai.

Jo result banata hai (admin aur principal) wahi designs banata hai.

## Designs aur results

School ke kai designs ho sakte hain — *Primary*, *Middle*, *Board classes*. Ek **default** hota
hai. **Results** par result set karte samay *Report card design* batata hai ki uske cards kis
design mein print honge; khaali chhodein to default mein.

Screen pehli baar kholne par school ko *Standard* naam ka design milta hai: card bilkul waisa jaisa
designs se pehle print hota tha. Wahin se shuru karein.

## Blocks

Card blocks ka ek column hai, upar se neeche print hota hai:

| Block | Kya print karta hai | Kya badal sakte hain |
|---|---|---|
| Letterhead | School details ka print header, ya school ke naam, logo aur address se bana header | School details par badlein |
| Title | Result ki heading — *Annual Report Card 2026-27* | Apne shabd; bagal mein session dikhe ya nahi |
| Student details | Naam, admission no., class, roll no., father, mother, date of birth, attendance, gender, house, address | Kaun se, kis kram mein, ek line mein do; heading; student ki photo |
| Marks | Marks wale subjects, har report card part ki ek table | Columns: har exam ke marks, unka total, grade, pass ya nahi, grade ka remark; marks *out of* (32/40) dikhein ya nahi; heading |
| Co-scholastic grades | Grade wale subjects | Grade aur remark columns; heading |
| Result summary | Boxes ki ek line | Total, percentage, grade, rank, section rank, attendance, result mein se kaun se — kis kram mein |
| Class teacher's remark | Results par likha remark | Heading |
| Signatures | Sign karne wale har vyakti ki ek line | Ek se chaar log; har line ke neeche ke shabd; naam; scan kiya signature |
| Note at the foot | *Made on … valid with the school's seal and signatures* | Apne shabd |

- **Block hilayein**: ⋮⋮ se kheenchein, ya ↑ aur ↓ use karein (phone par arrows).
- **Block chhodein**: uska tick hatayein. Wo list mein kata hua rehta hai, phir se chalu karne ke
  liye taiyaar.
- **Block badlein**: uske naam par tap karein.

## Page

Headings ka rang, text size (small, normal, large), kaagaz (A4 ya Letter), kis taraf (portrait ya
landscape), aur watermark — page par halke shabd, jaise school ka naam ya *ORIGINAL*.

## Signatures

Sign karne wale har vyakti ka **scanned signature** ho sakta hai: safed kaagaz par signature ki
PNG ya JPG. Ye line ke upar print hota hai. Sirf signature rakhein — ise fit karne ke liye chhota
kiya jaata hai.

*This is the principal* par tick lagayein, to koi naam na likha ho tab **School details** se
principal ka naam line ke neeche print hota hai.

Signature files private rakhi jaati hain aur sirf isi design par print hoti hain; design ki copy ko
unki apni copy milti hai.

## Preview

Blocks ke bagal ka page (phone par unke neeche) card waisa dikhata hai jaisa print hoga, aur aapke
badalte hi dobara banta hai. Ye school ka sabse naya result dikhata hai — ya jab tak result na ho
tab tak sample card. **Open as PDF** bilkul print wala page deta hai.

**Save design** ke bina badlav print mein use nahi hote. **Undo changes** save kiye par wapas le
jaata hai.

## Jaanne layak baatein

- Design card ka roop badalta hai, uspar kya hai wo nahi: mark ya grade sirf result dobara banakar
  badal sakta hai.
- Design badalne se uske baad us design mein print hone wala har card badalta hai, purane results ke
  reprint bhi. Purana roop rakhna hai to copy banayein aur copy badlein.
- Design hatane se uske results default par chale jaate hain.
- Marks table ka *total of the exams* tabhi dikhta hai jab result ek se zyada exam se bana ho.

## Jab kuch kaam na kare

| Kya dikhta hai | Matlab | Kya karein |
|---|---|---|
| "There is already a design called …" | Do designs ka ek naam nahi ho sakta | Doosra naam chunein |
| "Upload the signature as a picture — PNG or JPG." | File image nahi hai | Signature scan karein ya photo lein aur wo upload karein |
| Preview khaali hai | Page abhi load ho raha hai, ya connection toot gaya | Thoda rukein, ya reload karein |
| Card mein block nahi hai | Wo band hai | List mein uspar tick lagayein |
