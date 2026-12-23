---
module: M23
title: Visitor book — write visitors in at the gate, mark them out, print the day's register
roles: [super_admin, admin, principal, vice_principal, coordinator, head_of_department, clerk, receptionist, security]
abilities: [frontdesk.visitors, frontdesk.visitors:add, frontdesk.visitors:edit, frontdesk.visitors:delete]
screens:
  - /front-desk/visitors
keywords:
  - visitor
  - visitor book
  - visitor register
  - gate entry
  - gate pass
  - mark out
  - who is inside
  - security
  - guest
  - aadhaar
  - id proof
audience: office, gate
---

# Visitor book

**Front desk → Visitor book** visitor register rakhta hai: har wo vyakti jo
gate ya front desk par aata hai, kyun aaya, kisse mila, aur kab
aaya aur kab gaya. Ye phone par chalta hai, isliye gate par use ho sakta hai.

## Visitor ki entry karein

1. **Front desk → Visitor book** kholein aur **Visitor in** dabayein.
2. Pehle **mobile** number type karein. Agar ye vyakti pehle aaya tha, to uska naam
   apne aap bhar jaata hai aur page batata hai ki pichhli baar kab aaya tha.
3. **Naam** check karein, aur likhein ki **kitne log** saath aaye.
4. Chunein **kyun aaye** — Admission, Meeting, Parent meeting, Delivery,
   Interview ya Other.
5. **Date** aur **in time** pehle se abhi ke hain. Inhe sirf tab badlein jab aap
   visit der se likh rahe hon.
6. Agar wo kisi se milne aaye, to **staff member** chunein. Parent ke liye
   **class**, phir **section**, phir **child** chunein.
7. **Save — visitor is in** dabayein. Kisi bhi box mein Enter dabane se bhi save hota hai.

Kaarano ki list school ki apni hai: **Settings → Lists → Visit
purpose**. Wahan kaaran jodein ya unka naam badlein.

## ID number aur photo

- **ID number** — agar visitor ID card dikhata hai to type karein. Sirf **aakhri 4
  ank** rakhe jaate hain; poora number (aam taur par Aadhaar) kabhi save nahi hota.
  List aur printed register ise XXXX1234 ki tarah dikhate hain.
- **Photo** — phone par **Take photo** camera kholta hai. **Choose file**
  phone ya computer par pehle se rakhi photo chunta hai. Visitor ki ya
  uske ID card ki photo theek hai. Photo private hai: sirf wahi log dekh sakte hain jo
  visitor book khol sakte hain.

## Visitor ka bahar jaana mark karein

1. **Inside now** tab kholein. Ye aaj ke un visitors ki list hai jo abhi gaye nahi.
2. Jab visitor jaaye, uski row par **Mark out** dabayein. Out time
   apne aap likh jaata hai.

Kisi ko mark out karna bhool gaye? Uske naam par click karein, **out time** likhein, aur
**Save** dabayein. Out time kabhi in time se pehle nahi ho sakta, aur koi bhi
time abhi se baad ka nahi ho sakta.

## Visit dhoondein

- **Inside now** — aaj ke visitors jo abhi andar hain.
- **Today** — aaj aaye sab log, kitni der ruke uske saath.
- **All** — har visit. Ek din dekhne ke liye **date** chunein.
- Naam ya mobile se **Search** karein. **Why they came** sirf ek tarah ki
  visit dikhata hai.

Pichhle din ka visitor jo kabhi mark out nahi hua, All tab par **Not marked
out** dikhata hai.

## Admission visitors — enquiry banayein

Jab kaaran **Admission** ki tarah kaam karta hai, to row par **Make an enquiry** dikhta hai. Ye
**Front desk → Enquiries** kholta hai, visitor ka naam aur mobile pehle se
bhara hua, taaki school parivaar se aage baat kar sake. Ye link sirf unhe dikhta hai jo
enquiries likh sakte hain.

## Din ka register print karein

**Print today's register** dabayein. Ye ek A4 page (landscape) banata hai jisme din ki har
visit aane ke kram mein hoti hai, aur visitor ke signature ke liye ek column.
**All** tab par date chuni ho to button us din ka print karta hai.

## Visit badlein ya hatayein

- Kuch bhi badalne ke liye visitor ke **naam** par click karein (ya row ke menu mein **Edit**)
  — galat spelling wala naam, baad mein likha out time, nayi photo.
- **Remove** pehle poochhta hai. Visit har list se hat jaati hai, par record rakha jaata hai,
  mitaya nahi jaata. Hatane ke liye page ki **Delete** permission chahiye (shuru mein admin aur
  principal ke paas).

## Ise kaun use kar sakta hai

<!-- ability: frontdesk.visitors -->

- **Receptionist, clerk, security**, heads aur admin ise khol sakte hain, visitors ki
  entry kar sakte hain aur unhe mark out kar sakte hain.
- **Security** front desk se sirf Visitor book dekhta hai — Complaints ya
  Enquiries nahi.
- Visit hatana admin aur principal ke liye hai, jab tak
  **Settings → Permissions** par na diya jaaye.

## Kya galat ho sakta hai

- **"The out time cannot be before the in time."** — in time check karein; agar
  galat hai, to usi form mein theek karein.
- **"The in time cannot be later than now."** — phone ki ghadi ya type kiya
  time aage hai. Asli time likhein.
- **"Write at least the last 4 digits of the ID."** — 4 ya zyada ank type karein,
  ya box khaali chhodein.
- **Naam apne aap nahi bhara** — ye tabhi bharta hai jab mobile number
  pichhli visit se poora milta hai, saare 10 ank.
- **Make an enquiry link nahi hai** — chuna gaya kaaran Admission ki tarah kaam nahi karta
  (Settings → Lists), ya aapke paas Enquiries page nahi hai.
