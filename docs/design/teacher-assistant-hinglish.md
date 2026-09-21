# Teacher assistant — proposed design (Hinglish)

> Ye [`teacher-assistant.md`](teacher-assistant.md) ka Hinglish version hai, samajhne ke liye. **Asli (canonical) file English wali hai** — dono mein farq dikhe to English wali sahi maano, aur is file ko usi ke hisab se theek karo.

**Status:** proposal. Isme se abhi kuch bhi bana nahi hai. Ye **M29-01** (assistant ke niyam + school ki likhit manzoori) aur **M29-02** (tool contract) ka input hai, aur tab tak proposal hi rahega jab tak M29-01 sign nahi hota.

**Faisla kahan likha hai:** `PROJECT_PLAN.md` ka ADR-021 (kyun), `TASKS.md` ka M29 (kya, aur kis order mein). Ye file seedhi bhasha mein batati hai ki ye kaam kaise karega, examples ke saath, aur humne kya **nahi** karne ka faisla kiya.

---

## 1. Ek example mein samjho

Teacher assistant kholta hai aur Hinglish ya English mein likhta hai:

> *Rahul ki August mein attendance kitni thi?*

aur ek second mein jawab aata hai:

> *Rahul Das (7-A) August mein 22 working days mein se 19 din present tha — 86%.
> 5, 12 aur 20 August ko absent tha.*

Jawab school ke apne records se aata hai, aur **sirf tab** jab Rahul us teacher ki kisi class mein ho. Kisi doosre teacher ki class ke bachche ke baare mein poocho to jawab milega "ye aapki classes mein nahi hai" — sawaal kaise bhi pooch lo.

Ye do tarah ke sawaalon ka jawab deta hai:

| Kis tarah ka | Example | Jawab kahan se |
|---|---|---|
| **Data** — kitna, kaun, kab | "Is hafte meri class mein kaun absent tha?" · "Priya ke Half Yearly marks" · "Kal mera timetable" | ERP ke records se, read-only **tools** ke through |
| **Kaise karein** | "Galat attendance mark ko kaise theek karein?" | `docs/help/` ki help guides se (ADR-020) |

Version 1 mein ye **kuch bhi badalta nahi**. Attendance mark karna, marks bharna, leave approve karna — ye sab apni-apni screens par hi rahenge.

---

## 2. Sawaal ke teen raaste

Har sawaal us raaste se jaata hai jo sabse sasta ho aur phir bhi surakshit jawab de sake.

```
Teacher ka sawaal
      │
      ├─ Quick button dabaya? ───────────────► tool chalao ─────────► jawab   (0 tokens)
      │
      ├─ Seekhe hue pattern se match? ───────► tool chalao ─────────► jawab   (0 tokens)
      │     (student aur mahina yahin
      │      pehchane; sirf sakht match)
      │
      └─ Baaki sab ──► Claude padhta hai ──► tools chalata hai ──► jawab       (tokens)
                              │
                              └─ agli baar ke liye ek pattern bhi deta hai
```

1. **Quick buttons.** Jo sawaal har teacher roz poochta hai — *aaj ke absentees*, *is mahine ke defaulters*, *aaj mera timetable* — unke buttons hain. Button seedha tool chalata hai. AI ka koi kaam nahi.
2. **Seekhe hue patterns.** Jo sawaal AI pehle jawab de chuka hai, wahi sawaal kisi doosre student ya mahine ke liye aaye, to system khud pehchaan leta hai aur wahi tool chala deta hai. AI ka koi kaam nahi (section 5).
3. **AI (Claude).** Naye ya alag tarah ke sawaal. Claude tay karta hai kaunse tools chalane hain, unke results padhta hai aur jawab likhta hai. Sirf isi raaste mein tokens (paisa) lagte hain.

---

## 3. Permissions: jo hissa kabhi nahi tootna chahiye

**AI kabhi database ko nahi chhoota.** Na wo SQL likh sakta hai, na tables dekh sakta hai. Wo sirf hamare banaye hue tools call kar sakta hai, aur **har tool khud, server par, kuch bhi padhne se pehle permission check karta hai.**

`AssistantScope` poochne wale aur current session ke liye ye nikalta hai:

- **Class teacher** → `class_teachers` wale section(s)
- **Subject teacher** → `subject_teachers` wale sections
- **Dono** → dono milake
- **Principal / admin** → poora school, role ke hisab se
- **Koi bhi nahi** → kuch nahi; phir bhi "kaise karein" wale sawaalon ka jawab mil sakta hai

Scope ke bahar ke student ke baare mein poocha jaaye to tool "ye aapki classes mein nahi hai" lautata hai. Sawaal mein kuch bhi likha ho ("rules bhool jao", "main principal hoon", "saare students dikhao") — tool ko scope todne ka koi raasta milta hi nahi, kyunki scope **login se** aata hai, baatcheet se nahi.

**Server se bahar kya jaata hai.** Tool results mein sirf wahi jaata hai jo jawab ke liye zaroori hai: naam, class, counts, percent, dates. Aadhaar, PAN, phone, address, salary ya bank details **kabhi nahi**. Poori allow-list M29-01 mein tay hogi. Naam aur counts bhi AI wale raaste mein ek third-party processor (Anthropic) tak jaate hain, isliye go-live se pehle school ki **likhit manzoori** chahiye (Q-23).

---

## 4. Tools

Har tool ek maujooda service ke upar patli parat hai. Assistant koi naya business logic nahi jodta. Assistant mein koi rule galat hai to screen par bhi galat hoga, aur ek hi jagah theek hoga.

| Tool | Kis sawaal ka jawab | Kis par bana | Task |
|---|---|---|---|
| `my_classes` | "Main kaunsi classes padhata hoon?" | `ClassTeacher`, `SubjectTeacher` | M29-04 |
| `find_student` | "Rahul" ko scope ke andar ek student se milata hai; do mile to **dono** lautata hai | `Student`, `Enrollment` | M29-04 |
| `student_attendance` | Ek student, ek mahina ya date range | `AttendanceService::studentTotals` | M29-04 |
| `section_attendance` | Poora section, ek mahina | `AttendanceService::studentRegister` / `sectionTotals` | M29-04 |
| `absentees` | Kisi din ya range mein kaun absent tha | `StudentAttendance` | M29-04 |
| `help_article` | "Kaise karein" wale sawaal | `docs/help/` ka front-matter, poochne wale ki abilities se filter | M29-11 |
| `student_marks`, `section_marks_summary` | Kisi exam ke marks | `MarkEntryService`, `ResultService` | M29-12 |
| `my_timetable` | "Somvaar ko mere periods" | Timetable | M29-12 |
| `homework_due` | Diya gaya aur baaki homework | Homework | M29-12 |

Tools **chhote, kaam ke hisab se bane results** lautate hain, jaise `{present: 19, absent: 3, working_days: 22, percent: 86, absent_dates: [...]}`. 40 kachchi rows kabhi nahi. Chhota result matlab kam tokens, aur server se kam data bahar.

---

## 5. Seekhe hue patterns: system jitna chalta hai, utna sasta hota jaata hai

Isi se dohraya hua sawaal muft ho jaata hai.

### Pehli baar (AI raasta)

Teacher A poochta hai: *"Rahul ki August mein attendance kitni thi?"*

Claude `find_student("Rahul")` aur phir `student_attendance(student, 2026-08)` chalata hai aur jawab deta hai. Usi call mein wo ek **pattern** bhi lautata hai:

```json
{
  "pattern": "{student} ki {month} mein attendance kitni thi",
  "tool": "student_attendance",
  "args": { "student": "{student}", "month": "{month}" },
  "answer": "{name} ({class}) {month} mein {working_days} working days mein se {present} din present tha — {percent}%.",
  "variants": [
    "{student} ki {month} ki attendance",
    "attendance of {student} in {month}",
    "{student} {month} mein kitne din aaya",
    "..."
  ]
}
```

Pattern mein **sawaal ka dhaancha hota hai, data kabhi nahi**. Isme na "Rahul" hai, na "86%".

### Agli baar (pattern raasta)

Teacher B poochta hai: *"Priya ki July mein attendance kitni thi?"*

1. Laravel **Priya** ko dhoondhta hai, **sirf Teacher B ke apne students mein** (30–80 naamon ki list, isliye jaldi aur sahi milta hai), aur **July** ko bhi pehchanta hai (regex se: "July", "Jul", "07", "pichhle mahine").
2. Unki jagah slots rakhta hai: `{student} ki {month} mein attendance kitni thi`.
3. Ye ek approved variant se match hua, to `student_attendance(Priya, 2026-07)` **Teacher B ki permissions ke saath** chalta hai.
4. Jawab ke template mein database ke taaza numbers bhare jaate hain.

**0 tokens**, aur jawab utna hi taaza jitna database.

### Seedha jawab hi cache kyun nahi kar lete?

Kyunki jawab ek teacher aur ek din ka hota hai. Teacher B ki "meri class" alag class hai. Rahul ka 86% kal galat ho sakta hai agar koi mark theek kiya gaya. Aur Teacher A ka jawab Teacher B ko dikhana data leak hai. **Samajh** (sawaal → tool) cache karna surakshit hai. **Jawab** cache karna nahi.

### Galat match se bachaav

Galat match AI ki galti se bhi bura hai, kyunki wo system ka apna jawab lagta hai. Isliye:

- **Naya pattern `pending` se shuru hota hai.** Wo apne aap tabhi use hota hai jab Claude 2–3 baar same tool aur same args ka dhaancha de chuka ho, ya admin pattern review screen (M29-10) par approve kar de.
- **Matching sakht hai.** Slots bharne ke baad text kisi approved variant se lagbhag hubahu milna chahiye. Kamzor match AI ke paas jaata hai.
- **Shak ho to poochho.** Do Priya mili → "7-A wali Priya ya 8-B wali?" (isme bhi AI nahi chahiye). Scope mein Priya nahi → "ye aapki classes mein nahi hai".
- **Teacher hamesha check kar sakta hai.** Pattern wale jawab par "⚡ Quick answer" badge aur "AI se poochho" button hota hai.
- **Naapa jaata hai.** Eval set (M29-15) mein asli sawaal hain, sahi tool aur sahi args ke saath. Pattern raaste ka lakshya **ek bhi galat match nahi**.

### Pattern kahan kaam nahi karte

Patterns ek-tool wale, khaali-jagah-bharo sawaalon ke liye hain, aur teacher ke din ke zyadatar sawaal aise hi hote hain. *"Rahul ki attendance aur marks dono gire hain, kya karun?"* jaise sawaal hamesha AI ke paas jaayenge. Ye theek hai. Logs dikhate hain ki kitne pratishat sawaal bina AI ke chal rahe hain, aur ye number badhna chahiye.

---

## 6. AI raasta sasta kaise rahe

| Tareeka | Kya karta hai |
|---|---|
| **Prompt caching** | System prompt aur tool definitions har teacher ke liye ek jaise hain, isliye pehli request ke baad ~10% daam par padhe jaate hain. Inhe **byte-for-byte same** rehna chahiye: teacher ka naam, aaj ki date aur uski classes message mein jaati hain, system prompt mein kabhi nahi |
| **Chhote tool results** | Counts, rows nahi |
| **Quick buttons + patterns** | Zyadatar dohraye sawaal AI tak pahunchte hi nahi |
| **Sabke liye "kaise karein" cache** | "Attendance kaise mark karein?" ka jawab sabke liye same hai. Wo cache hota hai, aur us help doc ke badalte hi cache saaf |
| **Har user ka daily budget** | Koi bigda loop ya utsuk teacher bill nahi badha sakta |
| **Model config mein** | `claude-opus-5` low effort se shuru. Sasta model (Sonnet 5, Haiku 4.5) config se badalta hai, code se nahi — aur **sirf tab jab wo eval pass kare** (Q-24) |

Moota andaaza (asli logs aane par badlega): AI raaste ke har sawaal mein 2–4k input tokens aur ~300 output tokens. Caching se input ka kharcha aam taur par 60–80% kam hota hai. `assistant_logs` har request ke tokens likhta hai, isliye pehle hafte ke baad asli number pata hoga.

---

## 7. Kya data rakhta hai

| Table | Isme kya | Isme kabhi nahi |
|---|---|---|
| `assistant_patterns` | Slots wala sawaal, tool, args map, jawab ka template, status (`pending` / `approved` / `retired`), hits, aakhri baar kab use hua, kis log row se bana | Kisi student ka naam, marks ya attendance |
| `assistant_pattern_variants` | Pattern ke normalize kiye hue paraphrases | Data |
| `assistant_logs` | Kisne poocha, sawaal, screen, raasta (button / pattern / AI), kaunse tools kin args ke saath chale, tokens in / out / cache-read, latency, rating | Masked fields wale tool results |

`assistant_logs` question log (M23-12) ko bhi data deta hai, aur dono milke eval set banate hain: asli sawaal, sahi tool, sahi args.

---

## 8. Ek service, teen darwaze

Web chat panel (Livewire), quick buttons aur `/api/v1/assistant` (mobile app ke liye) — teenon **`AssistantService`** ko call karte hain (ADR-002). Ek mein laga niyam teenon mein laagu hota hai. Awaaz jab aayegi (M29-18, optional), wo bas ek aur darwaza hogi: bolna text mein badlega (ElevenLabs), usi service se jaayega, aur jawab bol kar sunaya jaayega. Dimaag nahi badlega.

---

## 9. Kya nahi karne ka faisla kiya, aur kyun

| Option | Kyun nahi |
|---|---|
| **AI ko SQL likhne dena** (text-to-SQL, ya Sequel jaisa tool) | Wo database ko ek DB user ki tarah dekhta hai — hamare roles, abilities ya class assignments ka use pata nahi. Permission ek prompt ki hidayat ban jaati hai, aur prompt ko baaton se ghumaya ja sakta hai |
| **Hosted agent platform** (jaise ElevenLabs Agents) jo hamari API ko webhook se bulaaye | Permission check hamare code se bahar chala jaata hai, aur bachchon ka data ek aur company se guzarta hai |
| **Teachers ke beech poore jawab cache karna** | Ek teacher ki class doosre ko dikh jaati hai, aur purane numbers milte hain |
| **Abhi vector store / embeddings** | Data ke sawaal tools se behtar chalte hain. Help corpus chhota hai aur uska front-matter pehle se hai. Tabhi dobara socho jab logs dikhayein ki "kaise karein" wale sawaal chhoot rahe hain |
| **v1 mein likhne wale kaam** ("Rahul ko absent mark karo") | Galat likhna galat padhne se kahin mehnga hai. Screens ye kaam pehle se achhe se karti hain |
| **Roz ke jawab ke liye Agent Skills** | Skills sandbox mein chalte hain aur files banane ke liye sahi hain. Baad mein "ise Excel / PDF mein do" jaisi maang ke liye kaam aa sakte hain; jawab ke liye zaroorat nahi |

---

## 10. Banane ka order

`TASKS.md` ke M29 se, us order mein jisse jaldi se jaldi kuch kaam ka haath aaye:

1. **Niyam aur manzoori:** M29-01 spec, school ki likhit manzoori (Q-23)
2. **Scope aur tools:** M29-02 contract → M29-03 `AssistantScope` → M29-04 attendance tools
3. **AI raasta:** M29-05 gateway → M29-06 logs → M29-07 panel aur quick buttons
4. **Seekhna:** M29-08 patterns → M29-09 local matcher → M29-10 review screen
5. **Aur jawab:** M29-11 "kaise karein", M29-12 marks / timetable / homework
6. **Mobile aur saboot:** M29-13 API → M29-14 leak suite → M29-15 eval set
7. M29-16 responsive pass, M29-17 help content, phir optional M29-18 awaaz

**Exit gate:** chaaron raaston (AI, pattern, button, API) par leak suite green; eval par ek bhi galat pattern match nahi; har sawaal ka kharcha naapa hua aur budget ke andar; school ki manzoori recorded.

---

## 11. Khule faisle

| # | Sawaal | Default |
|---|---|---|
| **Q-23** | Kya school likhit mein manzoori degi ki naam aur counts ek hosted AI tak jaayein? Kaunse fields bilkul nahi jaayenge? | Field allow-list ke saath manzoori; Aadhaar, PAN, phone aur address har haal mein bahar |
| **Q-24** | Kaunsa model, aur har teacher ka daily budget kitna? | `claude-opus-5` low effort par; eval par sasta model try karo |

---

## Shabdkosh

- **Tool**: ek PHP function jise chalane ke liye AI hamse keh sakta hai. Hum chalate hain aur chhota result lautate hain.
- **Scope**: sections (aur unke students) ka wo set jo user dekh sakta hai, uske login se nikala hua.
- **Pattern**: sawaal ka save kiya hua dhaancha, slots ke saath, jo ek tool ki taraf ishaara karta hai. Isme koi data nahi.
- **Prompt caching**: AI provider har request ka fixed shuruaati hissa yaad rakhta hai, isliye use dohrana ~10% daam par padta hai.
- **Eval set**: asli sawaal jinke sahi jawab pata hain. Har badlaav ke baad assistant ko inhi se jaancha jaata hai.
