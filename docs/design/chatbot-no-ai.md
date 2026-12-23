# Chatbot — bina AI ke (Hindi + English, role ke hisaab se jawab)

> **Status:** Draft plan, 2026-10-04; Claude se seekhna joda 2026-10-05 (§12). Module M29.
> **ADR-021 ke saath rishta:** ADR-021 Claude API (LLM) wala assistant maanta hai. Ye plan **bina AI** ka hai — ADR-021 ka "pattern path" hi poora product ban jaata hai. LLM baad mein sirf "nahi mila" wale case par optional fallback reh sakta hai; permission, knowledge base aur learning ka dhaancha waisa hi rahega.

---

## 1. Bina AI ke chalega kaise?

AI "samajhta" hai. Hum uski jagah **4 simple cheezein** use karenge:

| AI ka kaam | Hamara tareeka |
|---|---|
| Sawaal samajhna | **Keyword + synonym dictionary** — "hajiri" = "upasthiti" = "attendance" |
| Spelling galti jhelna | **Fuzzy match** (Levenshtein + soundex) — "atendence", "attandance" bhi chalega |
| Sawaal ka matlab pakadna | **Intent patterns + slots** — `{student} ki {month} ki attendance` |
| Naye sawaal seekhna | **Staff ke sawaal log → admin jawab jodta hai → bot seekh jaata hai** |

Jawab hamesha **pehle se likha hua (help)** ya **database se taaza (data)** hoga. Bot apne se kuch nahi banata, isliye galat jawab "ghadne" ka khatra zero hai.

---

## 2. Knowledge base kahan se aayega?

### A. Maujooda application se (din 1 se, bina kuch naya likhe)

1. **`docs/help/*.md`** — har file ka front-matter (`module`, `roles`, `abilities`, `screens`, `keywords`) pehle se hai. Ye "**kaise karein**" ke jawab hain.
2. **`Support\Navigation\Menu`** — har screen ka naam, route aur ability. Isse "**kahan hai?**" ke jawab apne aap bante hain:
   *"Student ID card kahan banta hai?" → "Students → Student ID cards [kholo]"*
3. **Error catalogue (M01-26)** — "ye error kyun aa raha hai" ke jawab.
4. **Data tools** — maujooda services ke upar patli, read-only parat: attendance, absentees, fee dues, marks, timetable. "**Kitna / kaun**" ke jawab.

**Sync:** `php artisan kb:sync` — help docs + Menu padh kar `kb_articles` bharta hai. Deploy ke steps mein shaamil. Help doc badla → sync → jawab badla.

### B. Staff ke sawaalon se (lagaatar badhta hua)

Section 5 dekho.

---

## 3. Role / permission ke hisaab se jawab

**Niyam: permission ka filter search se *pehle* lagega, jawab ke baad nahi.**

1. Har article, intent aur quick button par ek **`ability`** — wahi jo `Menu.php` aur route ke `can:` middleware mein hai.
2. Bot sirf wahi articles search karta hai jahan `Gate::allows($user, $ability)` true ho. Jo user ke paas nahi, wo **dikhega hi nahi** — suggestion mein bhi nahi.
3. Data tools ke andar maujooda **`App\Support\Access\TeachingScope`** — teacher sirf apni classes/sections; principal/admin ka scope role se. Parent ke liye alag `ParentScope` — dono mix nahi honge.
4. Sawaal samajh aaya par permission nahi: *"Ye kaam aapke role mein nahi hai, admin se baat karein."* Data ka koi ishaara nahi.
5. **Read-only.** Bot kuch likhta/badalta nahi — attendance mark, fee lena, leave approve sab screen par; bot sirf link deta hai.
6. **Sensitive data (Aadhaar, PAN, phone, address, bank account, salary) bhi role ke hisaab se milega** — neeche 3.1.

### 3.1 Sensitive data — role mein allow ho to bot poora jawab dega

Examples:
- Office staff: *"Rahul Sharma (7-B) ka Aadhaar number?"* → poora number, agar uske role mein allow hai
- Accountant: *"Suresh sir ki salary kitni hai?"* → gross salary, agar uske role mein allow hai

**Har sensitive field ki apni permission.** Ye Settings → Permissions par maujooda `<ability>:<action>` tareeke se, alag tick ke roop mein di jaayegi:

| Field | Permission | Kis ke liye (default) |
|---|---|---|
| Student Aadhaar | `students.view:aadhaar` | super_admin, admin, office |
| Student / parent phone, address | `students.view:contact` | super_admin, admin, office, class teacher |
| Staff Aadhaar, PAN | `staff.view:identity` | super_admin, admin |
| Staff bank account | `staff.view:bank` | super_admin, admin, accountant |
| Staff salary | `staff.view:salary` | super_admin, admin, accountant |

Default list sirf seeder ka shuruaati suggestion hai. Asli faisla school ka admin Permissions screen par karega, code mein kuch hard-coded nahi.

**Teen jawab, permission ke hisaab se:**

| User ke paas | Bot ka jawab |
|---|---|
| Record ka scope **+** field ki permission | Poora value: "Aadhaar: 1234 5678 9012" |
| Sirf record ka scope (jaise `students.view`) | Masked value (`Mask::aadhaar` → "XXXX XXXX 9012") + *"Poora number aapke role mein nahi hai"* |
| Record ka scope hi nahi | *"Ye record aapke role mein nahi hai"* — record hai ya nahi, ye bhi nahi bataya jaata |

**Salary aur payroll:** payroll module (M-payroll, `payroll.manage`) abhi bana nahi hai. Tab tak `staff_salary` intent `staff.gross_salary` column se jawab dega. Payroll banne par wahi intent payslip ka detail (basic, allowances, deductions, net, mahina-wise) dikhayega. Permission `staff.view:salary` hi rahegi, isliye bot ka niyam nahi badlega.

**Suraksha ke niyam:**
- **Har sensitive jawab `activity_log` mein**: kisne, kab, kis student/staff ka, kaunsa field. Value log mein nahi.
- `chat_logs` mein sirf sawaal aur matched intent save hoga. **Jawab ka text save nahi hoga**, taaki log padhne wale ko Aadhaar/salary na dikhe.
- Ek sawaal mein **ek hi record**. "Sab students ke Aadhaar" ya "sabki salary list" jaise bulk jawab bot nahi dega. Uske liye export screen hai, apni permission ke saath.
- Mobile/API par bhi yahi niyam, kyunki dono `ChatbotService` hi call karte hain.
- Koi LLM nahi, isliye ye data server se bahar kisi third party tak nahi jaata. Ye DPDP ke hisaab se bina-AI wale raaste ka bada fayda hai.

### 3.2 Process guide — kisi bhi kaam ke steps, role ke hisaab se

Staff kisi bhi kaam ka tareeka pooche, bot **step-by-step guide** dega:

- Office staff: *"Naya student kaise add karein?"* → Students screen kholne se Save tak ke saare steps
- Accountant: *"Fees setup kaise hoga?"* → fee heads → fee groups → structure → instalments → students ko assign
- Teacher: *"Marks kaise bharein?"* / *"मार्क्स कैसे भरें?"*

**Steps kahan se aayenge.** `docs/help/*.md` mein har kaam pehle se isi dhaanche mein likha hai: `## <kaam ka naam>`, uske neeche numbered steps (`1. Go to **Admissions → Admission settings**…`), aur aakhir mein `## Things that go wrong`. `kb:sync` har `##` section ko ek **process** bana dega aur har numbered line ko ek **step**. Koi naya content likhne ka alag kaam nahi, help doc hi guide hai.

**Role ke hisaab se:**
1. **Poora process ki ability.** Ye help doc ke front-matter (`abilities`) se aayegi. Kisi section ka kaam alag ability maange, to heading ke neeche ek marker lagega: `<!-- ability: fees.setup:add -->`. Jaise "Student add karna" ke liye `students.view:add`, "Fee setup" ke liye `fees.setup`.
2. User ke paas process ki ability **nahi**, to wo guide search mein dikhega hi nahi. Seedha pooche to jawab hoga *"Ye kaam aapke role mein nahi hai"*.
3. **Beech ka koi step kisi aur ka kaam ho.** Jaise admission mein "Approve & admit" sirf principal kare. Us step par marker hoga `<!-- step-ability: admissions.approve -->`. Jiske paas wo ability nahi, use step chhupa hua nahi dikhega. Usko likha milega: *"Ye step principal/admin karenge"*, taaki poora process samajh aaye.
4. Jis screen ka link step mein hai, wo link bhi sirf tab clickable hoga jab user ke paas us screen ki ability ho.

**Chat mein kaisa dikhega:**
- Pehle kaam ka 1 line ka saar aur kitne steps hain ("6 steps, ~3 minute")
- Phir steps ek-ek karke, **"Agla step"** button ke saath, ya **"Saare steps dikhao"**
- Har step mein jis screen par jaana hai uska **[Screen kholo]** link
- Aakhir mein us kaam ke **"Kya galat ho sakta hai"** points (help doc ke `## Things that go wrong` se)
- Jo kaam kisi doosre kaam ke baad hi ho sakta hai, uske liye pehle wala yaad dilaaya jaayega. Jaise fee collect karne se pehle *"Pehle fee setup hona chahiye"*. Ye help doc ke front-matter mein `requires: [fee-setup]` se aayega.

**Hindi mein steps.** Help docs English mein hain. Hindi ke liye `docs/help/hi/<same-name>.md` same dhaanche mein. Hindi file na ho to English steps dikhenge, aur Bot training screen par "Hindi guide baaki" list aayegi.

**Abhi ki kami — pehle ye docs chahiye.** `docs/help/` mein abhi **students (add / edit)** aur **fees** ki guide nahi hai (M03-16, M08-21 baaki hain). In dono ke bina office staff aur accountant ke sabse aam sawaal ("student kaise add karein", "fees setup kaise hoga") ka jawab nahi milega. Isliye P1 se pehle in dono modules ke help docs likhne honge.

### 3.3 Report maangna — link + dekhne ke steps, role ke hisaab se

Staff koi report maange, bot teen cheezein dega: **report ka link**, **filters pehle se bhare hue**, aur **report dekhne ke steps**.

- Class teacher: *"6-A ki August ki attendance report"* → [Attendance · students] link, Class 6 + Section A + August pehle se chune hue
- Accountant: *"Aaj ka fee collection dikhao"* → [Fee collection] link, aaj ki date ke saath
- Principal: *"Staff attendance is mahine ki"* → [Attendance · staff] link

**Report catalogue kahan se aayega.**
- `Menu.php` ka **Reports** group, aur doosre groups ki report wali screens (Fee dues, Results, Accounts reports, Exam reports). Menu entry par ek naya flag `'report' => true` lagega, taaki `kb:sync` jaane ki kaunsi screen report hai.
- Har report ke filters uske Livewire component ki `#[Url]` properties se aate hain (`ReportsTheMonth`, `StudentAttendanceReports`, `FeeCollectionReport` mein pehle se hain). Isliye bot URL mein filter bhar kar link bana sakta hai, jaise `/reports/attendance/students?class=6&section=A&month=2026-08`.
- Dekhne ke steps us report ke help doc ke `##` section se aayenge (3.2 wala hi tareeka): kaunsa filter kya karta hai, Excel/PDF kaise nikalein, aur "kuch nahi dikh raha" ho to kya check karein.

**Role ke hisaab se:**
1. Report ki ability (`reports.attendance.students`, `reports.attendance.staff`, `fees.dues`, `accounts.reports` …) user ke paas nahi, to wo report suggestion mein bhi nahi aayegi. Seedha maange to jawab: *"Ye report aapke role mein nahi hai"*.
2. **Filter bhi scope ke andar.** Teacher ne kisi aur ki class ki report maangi, to bot us class ka link nahi banayega. Jawab hoga: *"Aap sirf 6-A aur 7-B ki report dekh sakte hain"*. Report screen khud bhi `TeachingScope` lagaati hai, bot ka check usse alag doosri parat hai.
3. Report ke andar sensitive column (salary, Aadhaar) ho, to wo report screen ke apne niyam se dikhega. Bot sirf link deta hai, data nahi.

**Chat mein kaisa dikhega:**
- Report ka naam aur 1 line ka matlab ("Har bachche ki mahine bhar ki hajiri, %")
- **[Report kholo]** button, filters bhare hue. Jo filter samajh nahi aaya wo khaali, aur bot bata dega *"Mahina chunna baaki hai"*
- **"Kaise dekhein"** steps, collapse mein
- Ek se zyada report match hon ("attendance report" = students ya staff?) to dono ke button, jitni ability hai utne hi

**Naya intent:** `open_report` — slots: report ka naam, class, section, mahina / date range, staff. Synonyms: "report", "list", "register", "rajistar", "रिपोर्ट", "suchi", "dikhao", "nikalo".

---

## 4. Do bhasha — Hindi + English

> **2026-10-22 — search-engine jaisa (owner):** words root se milte hain (adding/added → add), title mein same order mein words ho to thoda bonus; pakka jawab ke neeche 3 *Related answers* (`ChatbotService::open`, kuch seekhta nahi); spelling sudhri ho to "Showing results for"; box mein type karte hi *Suggested answers* (`ChatbotService::autocomplete`, sirf role ke andar wale); `thresholds.low` 0.3 → 0.2, halka match bhi "Did you mean" list deta hai.

> **2026-10-22 — sirf English (owner):** chatbot ab Hindi/Hinglish mein na sawaal leta hai na jawab deta hai. Hindi, Hinglish ya kisi aur bhasha ka sawaal aaye to jawab: "Please ask your question in English…" (`Phrases` key `english_only`, `Normalizer::isEnglish`). `docs/help/hinglish/` ab engine nahi padhta. Neeche ke bhasha wale points purane hain.

- **Bhasha pehchaan:** sawaal mein Devanagari (U+0900–U+097F) → Hindi. Roman Hinglish ("attendance kaise lagaye") bhi chalega; jawab user ki **pasand** (profile setting / chat toggle) ke hisaab se.
- **Har jawab do baar likha:** `answer_en` + `answer_hi`. Hindi khaali ho to English dikhe, aur admin ki list mein "Hindi baaki" flag.
- **Ek hi matching index:** Hindi sawaal pehle **normalize** — Devanagari → Roman (हाजिरी → hajiri), phir synonym table se canonical shabd (attendance). Dono bhasha ek hi index par chalti hain.
- Chat drawer ke upar **EN / हिं toggle**.

---

## 5. Learning loop — staff ke sawaal se KB badhega

```
Staff sawaal poochta hai
     ↓
Normalize → synonyms → permission filter → score
     ↓
├─ Score >= high   → seedha jawab + 👍 / 👎
├─ low..high       → "Kya aapka matlab ye tha?" top 3 options
└─ Score < low     → "Abhi nahi pata, admin ko bhej diya" + log
```

**Seekhne ke teen raaste:**

1. **"Kya matlab ye tha?" chunna** — staff ne option #2 chuna → wo sawaal us article ka **paraphrase candidate** (`pending`). **3 alag users** ne same choice ki → apne aap `approved`. Ek aadmi galti se bot kharab nahi kar sakta.
2. ~~**Settings → Bot training** (admin) — Teach~~ — **hata diya 2026-10-05, ab Claude sikhata hai (§12).** Unanswered list System → Bot training par sirf dekhne ke liye hai. Purana tareeka:
   - maujooda article se jode → sawaal paraphrase ban jaata hai
   - naya jawab likhe (EN + HI, ability chune)
   - naya synonym jode ("rokad" = "cash")
3. **👎** — wo jawab review queue mein.

Seekhe hue mein sirf **sawaal ka dhaancha** save hota hai, kisi ka data kabhi nahi. Data ka har jawab har baar database se taaza, us waqt ke user ki permission ke saath.

---

## 6. Database tables

| Table | Columns (mukhya) |
|---|---|
| `kb_articles` | `title_en`, `title_hi`, `answer_en`, `answer_hi`, `ability`, `route`, `source_id` (lookup: help_doc / menu / error / manual), `source_ref`, `status` |
| `kb_steps` | `kb_article_id`, `position`, `text_en`, `text_hi`, `route`, `step_ability` (khaali = article ki ability) |
| `kb_questions` | `kb_article_id` *ya* `kb_intent_id`, `text`, `normalized`, `language`, `status` (pending / approved / rejected), `confirm_count`, `created_by` |
| `kb_synonyms` | `word`, `canonical`, `language`, `status` |
| `kb_intents` | `key`, `pattern`, `slots` (json), `tool`, `ability`, `answer_template_en`, `answer_template_hi` |
| `chat_logs` | `user_id`, `text`, `normalized`, `language`, `matched_type`, `matched_id`, `score`, `outcome` (answered / suggested / unanswered / denied) |
| `chat_feedback` | `chat_log_id`, `user_id`, `vote` (up / down), `chosen_article_id` |

- `kb_articles.normalized_text` aur `kb_questions.normalized` par **MySQL FULLTEXT** index.
- Dropdown wali values (source, language, status) `lookups` table se — koi hard-coded list nahi.
- Sab models `BelongsToSchool`; logs session-scoped nahi.

---

## 7. Matching engine

`App\Services\Chatbot\ChatbotService::answer(User $user, string $text, ?string $screen = null)`

1. **Normalize** — lowercase, punctuation hatao, Devanagari → Roman, stop-words ("kaise", "ka", "ki", "how", "the") hatao, synonyms lagao.
2. **Intent pehle** — data patterns match. Slots:
   - student ka naam **sirf user ke scope ke students** mein (fuzzy)
   - mahina: "august / agast / अगस्त"; din: "aaj / kal / today / yesterday"
   - class / section **alag-alag** slot
   - do Rahul mile → *"Kaunsa Rahul? 6-A ya 8-B"*
3. **Article search** — FULLTEXT candidate list (pehle hi ability se filtered), phir scoring: keyword match + title bonus + fuzzy + current screen ka bonus (`$screen` article ke `screens` mein ho).
4. **Thresholds** — `high` aur `low`, `config/chatbot.php` mein.
5. Jawab ke saath **screen ka link** aur "Help mein poora padho" link.

**Ek service, teen raaste** (ADR-002): Livewire chat drawer, quick buttons, `/api/v1/chatbot` (mobile app; `docs/api.md` update + mobile repo mein copy).

### Pehle data intents (P4)

| Intent | Example | Tool | Ability |
|---|---|---|---|
| `absentees_today` | "Aaj kaun absent hai?" / "आज कौन अनुपस्थित है" | `AttendanceService` | `attendance.view` |
| `student_attendance` | "Rahul ki August ki attendance" | `AttendanceService` | `attendance.view` |
| `section_attendance` | "6 A ki aaj ki hajiri" | `AttendanceService` | `attendance.view` |
| `student_fee_due` | "Rahul ki kitni fee baaki hai" | fee ledger | fees ki view ability |
| `my_timetable` | "Mera aaj ka timetable" | timetable | `timetable` ki ability |
| `open_report` | "6-A ki August attendance report" | report catalogue + `#[Url]` filters → link | report ki apni ability + scope |
| `student_aadhaar` | "Rahul 7-B ka Aadhaar" | student record | `students.view` + `students.view:aadhaar` (bina iske masked) |
| `student_contact` | "Rahul ke papa ka phone number" | student / guardian record | `students.view` + `students.view:contact` |
| `staff_salary` | "Suresh sir ki salary" | abhi `staff.gross_salary`, payroll ke baad payslip | `staff.view` + `staff.view:salary` |
| `staff_bank` | "Suresh sir ka account number" | staff record | `staff.view` + `staff.view:bank` |

Tool results chhote — counts aur percent, poori rows nahi.

---

## 8. Screens

1. **Chat drawer** — har page par button; `<x-drawer>` (sidebar tak poori jagah). Upar **us page ke quick buttons** (attendance page: "Aaj kaun absent?", "Attendance kaise lagaye?").
2. **Settings → Bot training** — ability `chatbot.train`. Unanswered queue, pending paraphrases, synonyms.
3. **Settings → Knowledge base** — ability `chatbot.manage`. Manual articles (EN/HI), ability chunna; help_doc / menu wale articles yahan read-only (unka source file hai).
4. **Report** — sabse zyada pooche gaye sawaal, answered / unanswered %, 👎 rate.

Har nayi screen: `Menu.php` entry + route par `can:` middleware (`PermissionsTest`).

---

## 9. Phases

| Phase | Kya | Nateeja |
|---|---|---|
| **P0** | Har ready screen ka help doc (jo baaki hain, khaas kar students aur fees — M03-16, M08-21), `##` heading + numbered steps ke dhaanche mein, reports ke "kaise dekhein" steps ke saath | Har process aur report ka content |
| **P1** | Tables, `kb:sync` (help docs + Menu + steps), normalize + FULLTEXT, permission filter, **process guide (step-by-step)**, chat drawer (English) | "Kaise karein / kahan hai" chalne lage |
| **P2** | Hindi — transliteration, `kb_synonyms`, `answer_hi`, language toggle | Dono bhasha |
| **P3** | Learning loop — `chat_logs`, "kya matlab ye tha?", 👍/👎, Bot training screen | Staff ke sawaal se KB badhe |
| **P4** | Data intents (upar wali table) + `open_report` (filters bhare link), `TeachingScope` ke saath | "Kitna / kaun" ke sawaal, report ke link |
| **P5** | `/api/v1/chatbot` + mobile app, report, page-wise quick buttons | Har jagah |

---

## 10. Testing — iske bina done nahi

- **Leak test:** teacher A, teacher B ki class ka data kisi bhi raaste se na dekhe — chat, quick button, API. Bina ability wale user ko article suggestion mein bhi na dikhe. Parent sirf apne bachche.
- **Eval set:** 200 asli sawaal (Hindi + Hinglish + English) + sahi jawab, har release par. Lakshya **0 galat match** — "nahi pata" theek hai, galat jawab nahi.
- Spelling galti, Devanagari, do same naam wale students ke tests.
- Learning loop: ek hi user 3 baar choose kare to approve **na** ho.
- **Sensitive field test:** har field ke liye teeno case. Field permission ho to poora value, sirf record scope ho to masked, scope na ho to "role mein nahi". Har poora jawab `activity_log` mein aaye, aur `chat_logs` mein value kabhi na aaye.
- Teacher ke paas `students.view:aadhaar` ho, tab bhi doosre teacher ki class ke student ka Aadhaar na mile (scope pehle, field permission baad mein).
- Bulk sawaal ("sabki salary") par bot mana kare.
- **Report link test:** bina report ability wale ko link na mile; teacher ko doosri class ka filtered link na bane; bana hua link khulne par wahi filters chune hue hon.
- **Process guide test:** `kb:sync` har help doc ke `##` section ko process aur numbered lines ko steps banaye. Bina ability wale user ko guide na mile. `step-ability` wala step "ye step X karenge" dikhaye. Bina screen ability ke screen ka link clickable na ho.

---

## 11. Bina AI ki seemayein (imaandari se)

- Lambe, ghuma-phira ke sawaal ("pichhle mahine jo bachche 3 din se zyada absent the unme se kitno ki fee baaki hai") **nahi chalenge** — sirf banaye hue patterns.
- Shuru mein accuracy kam; pehle 2–4 hafte admin ko roz ~10–15 minute training queue dekhni hogi.
- Quick buttons aur "kya matlab ye tha?" isi kami ko bharte hain.
- AI kabhi jodna ho to LLM sirf `unanswered` case par fallback — baaki dhaancha same.

---

## 12. Claude se seekhna — admin Teach ki jagah (2026-10-05)

Owner ka faisla: admin ka **Teach** option hata diya. Ab bot khud jawab na de paaye to **Claude** sikhata hai.

- **Claude jawab nahi deta, sirf sawaal ko pehchaanta hai:** sawaal (student ke naam ki jagah `[name]`) aur bot ke saare jawabon ki list (help guides, data sawaal, screens) jaati hai; Claude batata hai kaunsa jawab fit hai (+ naye synonyms). Jawab hamesha hamara apna engine banata hai — permission, `TeachingScope`, sensitive fields ke niyam waise hi.
- **School ka koi data Claude tak nahi jaata.** Naam, records, jawab — kuch nahi; sirf sawaal ka dhaancha.
- **Kab:** sirf `unanswered` / `suggested` par, jab AI on ho, key set ho, roz ki limit baaki ho, aur wahi sawaal pichhle 30 din mein Claude ko na bheja gaya ho.
- **Ek baar seekha, hamesha free:** Claude ka jawab approved `KbQuestion` (source `claude`) ban jaata hai; agli baar wahi sawaal bina Claude ke.
- **Key sirf super admin set karega** — System → Bot training → Claude AI tab. DB mein encrypted (`chatbot_settings`), `.env` mein nahi.
- **Kharcha kam:** catalogue prompt-cached system prompt mein, effort `low`, chhota JSON jawab, roz ki call limit, har call ke tokens `chatbot_ai_calls` mein. Model super admin badal sakta hai (default `claude-opus-5-5`; `claude-sonnet-5-5` / `claude-haiku-4-5` sasta).
- **Knowledge pack — ek school ki seekh doosre school mein:** Claude AI tab par **Export** (JSON: seekhe hue sawaal + synonyms, koi naam/data nahi) aur doosre school ke ERP mein **Import**. Is version mein jo jawab nahi hai wo skip. Do baar import karne se kuch dobara nahi judta.

## Claude answers every question (owner, 2026-10-23)

Super admin switches it on: System → Bot training → Claude AI → **Claude answers every question** (Claude provider only; needs *Use AI to learn* on and a key). A key not tied to a workspace also needs the **Workspace ID** (`wrkspc_…`).

- **Order:** (1) a kept 👍 reply for this role → answered without Claude; (2) Claude (`AiAnswerer`); (3) Claude off / failed / refused / daily limit → the rule engine as before.
- **Data by role:** Claude never touches the database. Its tools (`Ai\AnswerTools`) are the engine's own answers run as the asker — absentees, section attendance, student count, find student, student details, a student's attendance, attendance report, the parent's four answers, help search. A tool the role may not use is not offered and is refused if asked. Teacher → own classes, parent → own children.
- **Never Aadhaar:** `student_details` cannot ask for it.
- **Knowledge base (`chatbot_ai_answers`):** every Claude reply is kept `pending` against its chat log; the asker's 👍 approves it, 👎 drops it (👎 on a kept reply sends it back to pending). Per role. A data reply keeps only the tools + inputs (relative: `today`, `this_month`) and runs them again fresh; a reply that read no data keeps its text. A reply that only looked a student up is not kept.
- **Typing suggestions:** approved questions of the asker's role come first in type-ahead (a question naming one student is not offered); opening one replays it without Claude.
- **Cost:** model `claude-sonnet-5-5`, effort `low`, cached system block (instructions + class list) and tools, at most 6 rounds; one `chatbot_ai_calls` row per question (shape only, never the text).
