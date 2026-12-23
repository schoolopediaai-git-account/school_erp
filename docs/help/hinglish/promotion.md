---
module: M07
title: Promotion — moving the school up a class, and closing the year
roles: [super_admin, admin, principal]
abilities: [sessions.rollover, session.reopen]
screens:
  - /academics/promotion
keywords:
  - promotion
  - promote
  - detain
  - rollover
  - session rollover
  - next class
  - new session
  - passed out
  - close session
  - reopen session
  - academic year end
audience: office, principal
---

# Promotion

**Academics → Promotion** kholein. Saal ka ant: har student naye session mein apni
class mein jaata hai. Ye school ke apne records mein sabse bada ek badlav hai,
isliye ye teen steps mein hota hai aur jab tak koi list padhkar approve na kare,
kuch nahi hilta.

Ye admin aur principal karte hain. Ye teacher ki screen nahi hai.

## Shuru karne se pehle

- saal ke results ban kar publish ho chuke hon (**Examination → Results**);
- naya session bana ho (**System → Academic sessions**), uski dates ke saath;
- classes ka padhaai ka kram ho — **Academics → Classes** par *sequence* hi
  tay karta hai ki agli class kaun si hai. Agar VII aur VIII ka sequence ek hi hai,
  to promotion nahi bata sakta ki kaun upar hai.

## 1. Niyam

**New move** chaar cheezein poochta hai:

| Box | Iska matlab |
|---|---|
| The year that is ending | Woh session jise students chhod rahe hain |
| Students move into | Naya session. Ye purane ke baad shuru hona chahiye, aur band nahi hona chahiye |
| Decided by which result | Woh result jiska pass aur fail tay karta hai kaun upar jaayega. Junior school mein jahan sab promote hote hain, ise khaali chhodein |
| A student with a compartment | Promote karein, ya usi class mein rakhein — aapke school ka niyam |
| A student with no result | Promote karein, rakhein, ya bahar chhodein — der se aaya, ya uski class ka result nahi bana |

**copy this year's class and subject teachers into the new year** bhi hai:
ye naye routine ki shuruaat hai, faisla nahi. Staff badalne par inhe badlein.

Inmein kuch bhi badalne se list saaf ho jaati hai, kyunki list purane niyamon
se bani thi.

## 2. List

**Make the list** purane session ke har active student ko padhta hai aur likhta hai
ki woh kahan jaayenge. Kuch nahi hilta. Ye kya tay karta hai:

| Result kehta hai | Kya hota hai |
|---|---|
| Passed | Agli class mein |
| Compartment | Aapka niyam — default mein promote |
| Not passed | Usi class mein rehta hai |
| Not eligible — attendance | Usi class mein rehta hai |
| Marks missing | Bahar chhoda jaata hai, taaki adhoore result par koi promote na ho |
| Koi result nahi | Aapka niyam — default mein promote |

School ki **aakhri class** — sabse ooncha sequence — ke student ko *passed out* mark kiya
jaata hai. Unhe naye session mein koi class nahi milti, aur unka status
inactive ho jaata hai. Class XII ke upar kuch nahi hai.

Section naam se aage jaata hai: VII A ban jaata hai VIII A, agar VIII mein A hai. Agar
nahi hai, to student bina section ke aata hai aur baad mein use section diya jaata hai.

**Har student ka faisla alag se ho sakta hai.** List ek baar mein ek class dikhati hai
(*Class this year*); har student ki row mein:

| Box | Chunein |
|---|---|
| **What happens** | Promoted · Stays in the same class · Passed out · Left out |
| **Class next year** | Promote hue student ke liye: koi bhi class — agli class aapke liye chuni hoti hai; double promotion ke liye, ya jis class mein school unhe bhej raha hai, koi aur chunein |
| **Section** | Us class ka koi bhi section, ya baad mein dene ke liye *Not yet* |

Har badlav turant save hota hai. Haath se badli row par *changed by hand* likha hota hai aur **list dobara
banane par bhi woh bani rehti hai** — der se aaye result ke baad list dobara chalane se
ghante bhar ke sudhaar mit-te nahi. Uske saath **undo** us student ko wapas
result ke faisle par le aata hai.

**Kai ek saath:** students tick karein (heading ka box dikh rahi poori class
tick karta hai), phir *What happens* chunein — aur promotion ke liye class, aur
section — aur **Apply to the ticked** dabayein. *Back to the result's decision* sabko
wapas kar deta hai.

Row badalne se list ka approval hat jaata hai. Koi use dobara padhe.

## 3. Approve karein, phir move karein

**Approve the list** likhta hai ki kisne padha. Phir **Move everybody** naye session mein
har student ka ek enrolment likhta hai:

- roll numbers aage **nahi** jaate. Class jam jaane ke baad woh dobara diye jaate hain
  — promote hui class shayad hi usi kram mein hoti hai;
- stream aur house aage jaate hain;
- marks, results, attendance aur fees purane saal mein jahan hain wahin rehte hain.
  Promotion unhe nahi chhoota;
- ise dobara chalana surakshit hai. Jo student pehle move ho chuka woh chhod diya jaata hai, isliye
  1,200 students ke beech internet chala jaaye to kuch nahi khota.

## Saal band karna

Band saal **read-only** hota hai: uske exams set up ya delete nahi ho sakte, uske
marks bhare, dobara khole ya band nahi ho sakte, uske results banaye,
publish ya remark nahi ho sakte, aur uske seat plans generate nahi ho sakte. Sab kuch
phir bhi padha aur print kiya ja sakta hai.

Results publish hone aur sabke move hone ke baad ise band karein.

Jis saal mein school abhi kaam kar raha hai, use band nahi kar sakte. Pehle naye session ko
default banayein (**System → Academic sessions**), phir purana band karein.

**Reopen** ki apni permission chahiye — *Reopen a closed session* — kyunki agar peechhe koi mark
badle to pehle print hua report card mel nahi khaayega.
Ise sirf principal ko dein, kisi aur ko nahi.

## Ye kya mana karta hai, aur kyun

| Message | Kyun |
|---|---|
| *Choose the session students move into — a different one* | Dono sessions ek hi hain |
| *The new session starts before the one that is ending* | Dates ulti hain; **Academic sessions** check karein |
| *That move is already set up* | Har sessions ke jode ka ek hi move. Jo bana hai use kholein |
| *Make the list first, then read it and approve it* | Approval list ka hota hai, aur abhi list nahi hai |
| *The list has to be approved before anybody moves* | Is screen ka yahi poora maqsad hai |
| *This rollover has already run* | Chal chuka move jo hua uska record hai. Kuch aur badalna ho to naya banayein |
| *Make another session the default before closing this one* | Jis saal mein sab kaam kar rahe hain use band karne se likhne ki jagah nahi bachegi |
| *:name is closed. Its marks and results cannot change until somebody reopens the session* | Saal band hai. Use dobara kholein, ya badlav chalu saal mein karein |

## Jo abhi yahan nahi hai

Fees, library aur transport ke apne saal-ant ke steps hain aur woh unhi
modules ke saath aayenge. Aaj promotion students ko move karta hai aur saal ka exam wala hissa band karta hai.
