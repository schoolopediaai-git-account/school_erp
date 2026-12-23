# Gallery module — plan (Photos + YouTube videos)

> Status: **PLAN only** — code tabhi shuru hoga jab owner bolega.
> Date: 2026-11-09

---

## 1. Module kya karega

- School ke **posts** — photos aur YouTube videos — jaise Annual Day, Sports Day, Science Exhibition.
- Ek post = **title + description** (dono optional, §4.1) + **kai photos** aur/ya **YouTube video**.
- **ERP (backend)**: sab posts thumbnail grid mein — photo ka chhota preview, video par ▶ icon — ek nazar mein pehchaan.
- **Mobile app**: Instagram jaisa feed — scroll down, photos swipe left-right, video tap karte hi chale.

**Naam:** sidebar mein **Gallery** (Communication ke andar, Notices ke paas). App mein bhi **Gallery** tab.

---

## 2. Photos — upload hote hi WebP

**Upload ke time:**
1. User JPG / PNG / WebP / HEIC (iPhone) choose karega — max **10 MB** per photo.
2. Server photo ko seedha karega (EXIF rotation) aur **EXIF data hata dega** (location, phone model) — bachchon ki privacy.
3. Har photo **WebP** mein convert hogi, **2 size**:

   | Size | Width | Quality | Kahan use |
   |---|---|---|---|
   | Thumbnail | ~400px | 75 | ERP grid, app grid |
   | Display | ~1600px | 80 | App feed, full screen |

4. **Original save nahi hogi** — sirf WebP. (4 MB photo ≈ 200–300 KB.)
5. Resize/convert **upload ke time hi** (live server par queue nahi hai).
6. Koi photo convert na ho to sirf usi par message: *"Ye photo nahi khul rahi, dusri try karein"* — baaki photos upload ho jaayengi.
7. Files **private disk** par (jaise student photos) — sirf login user dekh sake.

**Library:** `intervention/image` ^3.11 pehle se composer mein hai. Local PHP mein GD WebP support on hai (`imagewebp` ✔).
**Live check:** Phase 1 mein ek check — live server par WebP support na ho to Admin ko saaf message, chupchap fail nahi.

---

## 3. Video — sirf YouTube link

- Video file upload ka option **hoga hi nahi** — sirf *"YouTube link paste karein"* box.
- Ye sab link chalenge: `youtube.com/watch?v=`, `youtu.be/`, `/shorts/`, `/live/`.
- Paste karte hi:
  - link check
  - thumbnail turant drawer mein dikhe (galat link pakda jaaye)
  - galat / non-YouTube link → *"Ye YouTube link nahi hai"*
- DB mein sirf **video ID**. Thumbnail YouTube se: `https://img.youtube.com/vi/<ID>/hqdefault.jpg` — server par kuch store nahi.
- School video YouTube par **Unlisted** rakh sakta hai — search mein nahi aayega.
- App mein video app ke andar hi chalega (YouTube player). Shorts full-height, reel jaisa.

---

## 4. Ek post mein kya ho sakta hai

- Sirf photos (1–15), **ya**
- Sirf YouTube video, **ya**
- **Mix** — app carousel mein photo → photo → video swipe.

### 4.1 Title aur Description — har upload mein, optional (owner, 2026-11-09)

Teeno tarah ke upload mein **Title** aur **Description** ka box hoga — dono **optional**, khaali chhod ke bhi Publish ho jaayega:

| Upload | Title / Description kahan |
|---|---|
| **Ek photo** | Post ka Title + Description (wahi us photo ka) |
| **Group of photos** (2–15) | Post ka Title + Description **+** har photo ka apna Title + Description (photo par ✎ se, optional) |
| **Video** (YouTube link) | Post ka Title + Description **+** video item ka apna Title + Description (✎ se, optional) |

- **Title**: ek line, max **150** characters. **Description**: kai line, max **2000** characters (plain text, link clickable — HTML nahi).
- Item ka title/description khaali → app mein post wala hi dikhega. Post ka title bhi khaali → card par **Category · Event date** (jaise *"Sports Day · 9 Nov 2026"*), category bhi nahi to sirf date.
- Activity log aur push notification mein bhi yahi fallback — title khaali ho to *"New photos in the gallery"*.
- Search (ERP list) title **aur** description dono mein dhoondhega.

---

## 5. Database

| Table | Kya rakhega |
|---|---|
| `gallery_categories` | `school_id`, naam — lookup table, dropdown yahin se (hard-coded nahi) |
| `gallery_posts` | `school_id`, `academic_session_id`, title (nullable, 150), description (nullable, text), `gallery_category_id`, event_date, audience (`EVERYONE` / `CHOSEN`), status (draft / published), is_pinned, published_at, `created_by`, `updated_by`, `deleted_by`, created_at, updated_at, soft delete |
| `gallery_post_recipients` | `school_id`, post_id, recipient_type (`ROLE` / `USER` / `CLASS` / `STUDENT`), role_id, user_id, class_id, section_id (nullable), student_id — jab audience `CHOSEN` ho (Notices ke `NoticeRecipient` jaisa, §6.1) |
| `gallery_items` | `school_id`, `academic_session_id`, post_id, type (`image` / `youtube`), title (nullable, 150), description (nullable, text), thumb_path, display_path, width, height, youtube_id, sort_order, `created_by`, `updated_by`, created_at, updated_at |
| `gallery_likes` *(phase 4)* | `school_id`, post_id, user_id, created_at |

- Live site par **incremental update SQL** — DB replace nahi.
- Sab relations **id se** (FK), naam se nahi.

### 5.1 School aur Session ke hisaab se

- Har table mein **`school_id`** — `BelongsToSchool` trait se apne aap bharega aur har query usi school par filter hogi. Ek school ki photo dusre school ko kabhi nahi dikhegi.
- `gallery_posts` aur `gallery_items` mein **`academic_session_id`** — post jis session mein bana, usi session ka. List page by default **current session** ke posts dikhayega; Session dropdown se purane session dekh sakte hain.
- Photo files bhi isi hisaab se folder mein:
  `storage/app/private/gallery/{school_id}/{session_id}/{post_id}/{item_id}_thumb.webp` (aur `_display.webp`)
  — school / session ka backup ya safai alag-alag ho sake.

### 5.2 Kisne kiya, kab kiya

- Post aur har photo/video par **`created_by` + created_at** (kisne upload kiya, kab) aur **`updated_by` + updated_at** (kisne aakhri baar edit kiya, kab). Remove par **`deleted_by` + deleted_at**.
- Ye apne aap bharega (model events se) — form se nahi aayega, koi badal nahi sakta.
- **ERP par dikhega:**
  - Gallery card ke neeche chhota: *"Uploaded by Ramesh Kumar · 9 Nov 2026, 10:32 AM"*
  - Edit drawer mein upar: *"Added by … on …"* aur *"Last changed by … on …"*
  - Har photo par hover → kisne add ki, kab.
- **App par** ye naam **nahi** dikhega (parents ko staff ka naam zaroori nahi) — sirf post ki date.

### 5.3 Activity log

- `GalleryPost` par **`RecordsActivity`** trait — post banana, edit, publish, draft, pin/unpin, remove — sab **Settings → Activity log** mein, `school_id` + `academic_session_id` ke saath (ActivityLogger already dono bharta hai).
- Photos ka log **post ki ek hi line** mein — 15 photos = 15 line nahi. Jaise:
  - *"Added gallery post 'Annual Day 2026' with 12 photos and 1 video"*
  - *"Changed gallery post 'Annual Day 2026': title, description; added 3 photos, removed 1 photo"*
  - *"Removed gallery post 'Annual Day 2026'"*
- Log mein user, date-time, screen — jaise baaki modules mein hota hai.
- Activity log page ke module filter mein **Gallery** bhi aayega.

---

## 6. ERP (backend) screens

### Gallery list page
- Cards ka grid — pehli photo ka thumbnail ya video thumbnail (▶ icon).
- Badge: **📷 8** (8 photos) / **▶ Video**. Tags: **Draft**, **Pinned**.
- Har card par: *"Uploaded by … · date, time"* (5.2).
- Filters: **Session** (default current), Category, Class, Section (do alag dropdown — `ClassSectionOptions`), Type (Photo / Video), Date, **Uploaded by**. Search — title + description dono mein.

### Add / Edit post — `<x-drawer>`
- **Title** *(optional)*, **Description** *(optional)*, Category, Event date
- **Kisko dikhe** (§6.1): *Everyone* / *Chosen people* — Roles, Users, Class + Section, Students
- **Photos**: ek ya multiple select, turant preview, drag se order, ✕ se hatao, **✎ se us photo ka Title + Description** (optional, §4.1)
- **YouTube link**: paste → thumbnail preview, **✎ se video ka Title + Description** (optional)
- Buttons: **Publish**, **Save as draft**, **Cancel**
- **Remove**: laal, alag button, app ka apna confirm modal (native confirm nahi), soft delete

### Permissions — Role permission se (owner, 2026-11-09)

Gallery ka menu aur app ka tab **hard-coded kisi role ko nahi** — sab **Settings → Roles & permissions** se tick karke. Admin jis role ko tick karega, usi ko milega.

**Do abilities** (`Abilities.php` mein, label + help text ke saath, Easy English):

| Ability | Screen par naam | Kya milega |
|---|---|---|
| `gallery.view` | *See the gallery* | ERP sidebar mein **Gallery** menu (sirf dekhna) **+** mobile app mein **Gallery** tab |
| `gallery.manage` | *Add and change gallery posts* | Add / Edit / Publish / Draft / Pin / Remove. Bina `gallery.view` ke tick nahi hoga (Roles screen apne aap saath tick kare) |

- **Menu**: `Menu.php` mein Communication ke andar Gallery item, `'ability' => 'gallery.view'`, actions `add/edit/delete` → `gallery.manage`. Ability nahi = menu hi nahi dikhega, route `can:` middleware se band (403).
- **App tab**: app login par `/permissions` se abilities leta hai — `gallery.view` nahi to **Gallery tab hi nahi dikhega**. API routes `ability:gallery.view` / `ability:gallery.manage` se band.
- **Default ticks** (naye school / update SQL mein — baad mein Admin badal sakta hai):

  | Role | `gallery.view` | `gallery.manage` |
  |---|---|---|
  | Admin / Principal | ✔ | ✔ |
  | Teacher, Class teacher | ✔ | — (Admin chahe to tick kare) |
  | Office roles (Accountant, Clerk, …) | ✔ | — |
  | Parent | ✔ | — |

- **Teacher / class_teacher** ke paas `gallery.manage` ho to sirf **apni classes** ke liye post bana / badal sakte hain (class-limited rule). Baaki roles → sab.
- Update SQL mein dono abilities + default ticks — live par koi role ka existing tick nahi badlega.

### 6.1 Har post kisko dikhe — role ya user chunke

Role permission batata hai **Gallery khulegi ya nahi**. Har post par alag se chuno **ye post kaun dekhe**:

- **Everyone** — jin bhi users ke role mein `gallery.view` hai, sab dekhenge (default).
- **Chosen people** — inmein se koi bhi mix:
  - **Roles** — multi-select, `roles` table se (hard-coded list nahi). Jaise sirf *Teacher* + *Parent*.
  - **Users** — naam search karke specific staff member / user (jaise sirf Sports teacher aur Principal).
  - **Class + Section** — do alag dropdown (`ClassSectionOptions`), section khaali = poori class. Us class ke **parents** + us class ko padhane wale **teachers**.
  - **Students** — specific bachche; unke **parents** dekhenge (students login nahi karte). Ek parent ko dusre bachchon ke naam nahi dikhte — sirf ginti.
- Drawer mein neeche live line: *"About 214 people can see this post"* — galti se sabko na chala jaaye.
- List card par chhota label: *"Everyone"* / *"Teacher, Parent · 2 users · Class 5-A"* (Notices ke `audienceLabel()` jaisa).
- **Rule (ERP + app dono par same, ek hi `GalleryAudience` query)**: user ko post tabhi dikhega jab
  1. uske role mein `gallery.view` ho, **aur**
  2. post `Everyone` ho, ya user ka role / user id / bachche ki class-section / bachcha recipients mein ho.
- `gallery.manage` wale apne banaye / sab posts list mein dekhenge (audience se bandhe nahi) — warna edit kaise karein.
- Push notification bhi sirf unhi ko jo ye post dekh sakte hain.

### Screen text
- Easy English (class-10 student samjhe), `hi.json` keys bhi.

---

## 7. Mobile app (Instagram jaisa)

Repo: `E:\others\sbm\school_mobile_app` → `lib/features/gallery/`

### Feed
- Card: school logo + naam, date, category → **swipe carousel** (neeche dots) → title (bold) + description (2 line, *"more"* se poora) → ❤️ *(phase 4)*
- Swipe par jis photo/video ka apna title/description hai, neeche wahi badal ke dikhe; nahi hai to post wala (§4.1)
- Video item: thumbnail + bada ▶ → tap par app ke andar YouTube player
- Pull-to-refresh, infinite scroll (cursor pagination)
- Image cache — dobara khulne par turant

### Grid view
- Toggle se 3-column grid (Instagram profile jaisa) → tap = post khule

### Full screen viewer
- Pinch-zoom, swipe, *"Save to phone"* (agar allowed — sawaal 4)

### Kaun kya dekhega (§6 + §6.1)
- **Tab dikhe ya nahi** — role mein `gallery.view` tick hai to hi Gallery tab. Admin ne Parent role se untick kiya → sab parents ke app se tab gayab (agle login / app refresh par).
- **Feed mein kaunse post** — sirf wahi jinki audience mein ye user aata hai (§6.1). Server hi filter karega — app ko doosre posts aate hi nahi.
  - **Parent**: *Everyone* posts + jahan Parent role, uska user, uske bachche ki class/section ya uska bachcha chuna gaya (`ParentScope`).
  - **Staff**: *Everyone* posts + jahan unka role ya woh khud chune gaye; teacher ke liye apni classes ke class posts bhi (`TeachingScope`).
- `gallery.manage` wale staff app mein bhi post bana sakte hain? — **Phase 3 mein nahi**, sirf dekhna. Posting ERP se (sawaal 6).

### Notification
- Post publish → push sirf post ki audience ko: *"Annual Day ki photos aa gayi"* (push live par chal raha hai)

---

## 8. API (`/api/v1`)

| Method | Path | Kaam |
|---|---|---|
| GET | `/gallery?cursor=&category=` | Feed, page-by-page — `ability:gallery.view`, sirf user ki audience ke posts |
| GET | `/gallery/{post}` | Ek post |
| GET | `/gallery/media/{item}/{size}` | Photo (`thumb` / `display`), auth ke saath, `Cache-Control` header |
| POST | `/gallery/{post}/like` | *(phase 4)* |

- `/gallery/{post}` aur `/gallery/media/...` bhi audience check karenge — link guess karke doosra post / photo nahi khulega (404).
- `/permissions` response mein `gallery.view` / `gallery.manage` — app isi se tab dikhaye/chhupaye.
- `docs/api.md` update → mobile repo mein copy.

---

## 9. Phases

1. **Backend** — tables + update SQL (school_id, session, created_by/updated_by), upload → WebP, YouTube link parse, ERP list + drawer, **role permissions (menu) + post audience (roles / users / class / students)**, activity log, tests (school scoping test bhi — dusre school ka post na dikhe; role untick = menu + route band; chosen-audience post doosre user ko na dikhe)
2. **API** — feed + media endpoints, audience filter, push notification, `api.md`
3. **Mobile app** — feed, carousel, YouTube player, grid view, full screen viewer
4. **Extra** — likes, pinned posts, *Save to phone*, chatbot topic (`Data/Topics/Gallery.php`)

Har phase ke baad sirf uske apne + related tests (`school_erp_test` DB).

---

## 10. Owner se faisle — abhi baaki

1. ~~**Kaun post karega?**~~ — **Tay (2026-11-09):** jis role mein `gallery.manage` tick hai (Roles & permissions se). Baaki: teacher ka post Admin approve kare ya seedha publish? (abhi plan: seedha publish)
2. **Likes / Comments?** Suggestion: sirf Likes, comments nahi (moderation mushkil).
3. ~~**Class-wise posts?**~~ — **Tay (2026-11-09):** har post par *Everyone* ya chosen Roles / Users / Class / Students (§6.1).
4. **Parent download** kar sake ya sirf dekh sake?
5. **Purana session** — posts dikhte rahein ya chhup jaayein?
6. **App se posting** — `gallery.manage` wale teacher mobile app se bhi photo daal sakein, ya sirf ERP se?
7. **Default ticks** (§6 table) theek hain? Khaas kar Office roles ko `gallery.view` dena hai ya nahi?
