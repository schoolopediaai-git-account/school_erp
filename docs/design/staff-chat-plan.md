# Staff Chat — plan

> Status: **building** (started 2026-11-13). All §14 answers = my suggestion, except Q9 = **5 MB**. Progress: [staff-chat-tasks.md](staff-chat-tasks.md)
> Build starts only after the owner says "go" and the questions in §14 are answered.

---

## 1. In one line

A WhatsApp-like chat **for school staff only**, on the **web ERP and the mobile app**. Staff can talk one-to-one,
make groups, and send files. Ticks show when a message is sent, delivered and read. All chat data lives in a
**separate database**, so the main ERP database stays light.

---

## 2. What we will build

| # | Item | Where |
|---|---|---|
| 1 | Chat page: list of chats on the left, open chat on the right | ERP web (sidebar → **Chat**) |
| 2 | Chat icon in the top bar with the unread count | ERP web |
| 3 | Chat tab: chat list + chat screen | Staff mobile app |
| 4 | One-to-one chat between two staff | Web + app |
| 5 | Groups: any staff (with permission) can make a group and add other staff | Web + app |
| 6 | Send files: photos, PDF, Word, Excel, etc. | Web + app |
| 7 | Ticks: sent ✓, delivered ✓✓, read ✓✓ (blue) | Web + app |
| 8 | Unread count on each chat until the other person opens it | Web + app |
| 9 | Phone push for a new message | Mobile app |
| 10 | Desktop popup for a new message | ERP web (reuses the bell popup) |
| 11 | Chat log: every message and every group change is saved in the chat database | Chat DB |
| 12 | Chat log page for the admin (see Q3) | ERP web |
| 13 | Chat settings: file size limit, allowed file types, group size limit | ERP → Settings |

**Not in this plan:** parents or students in chat, voice/video calls, voice notes, status/stories,
end-to-end encryption. (We can add some later.)

---

## 3. Project rules that apply (already decided)

- **Staff only.** Parent and student logins never see Chat. A staff member must be allowed to use the web or the app.
- **Who can chat is set by role permission** (decided 2026-11-12) — see §3.1. Nothing is hard-coded to a role.
- Chat page is a **full page**, not a drawer. Small panels inside it (group info, add members) use `<x-drawer>`.
- No native `alert/confirm/prompt` — the app's own modal. Close buttons say **"Cancel"**.
- Screen words in easy English; text keys in `hi.json` too.
- Live server is **FTP-only**: no queue worker, no cron, no WebSocket server. So "live" updates use
  **short polling** (see §8). Push is sent straight away, like today.
- Live DB: ship **update SQL** for the chat DB, never replace a database, never touch storage or the licence.
- API changes → update `docs/api.md` and copy it to `E:\others\sbm\school_mobile_app`.
- Tests run in the **one test database** `school_erp_test` (see §11). No new test database.

### 3.1 Who can chat — role permissions

Managed from **Settings → Permissions**, same as every other page: tick per role, and the per-user
override still works (one person can be allowed or blocked apart from their role).

| Permission | What it allows |
|---|---|
| `chat.use` | See the Chat page / app tab, chat one-to-one, be added to groups, send files |
| `chat.create_group` | Make new groups (needs `chat.use` too) |
| `chat.send_files` | Send files and photos (without it: text only) |
| `chat.view_logs` | Open the admin Chat log page (§10.3) — read-only |
| `chat.settings` | Open **Chat settings**: file size, file types, group size, and how long a message can be edited or deleted for everyone (0 = not allowed). Its own menu item and tick, apart from Chat log (owner 2026-11-13) |

Rules:
- A staff member **without `chat.use`** does not see Chat anywhere: no sidebar item, no top bar icon, no app tab,
  and the API answers 403.
- The **staff picker** (new chat, add to group) shows only active staff who have `chat.use`. You cannot start a
  chat with, or add to a group, someone who is not allowed.
- If `chat.use` is **taken away** later (role changed, or per-user block): they lose access at once. Their old
  messages stay in chats and in the log. In groups they show as "(no chat access)" and they get no push.
  If it is given back, they see their old chats again.
- Group admins can only add people who have `chat.use`. Being a group admin is a **group setting**, not a role
  permission.
- Parent and student logins can never be given `chat.*`, even by mistake — the permission screen hides these
  for them.
- Default ticks on the first install / update: see Q1 and Q2.

### 3.2 Adding them to Role permissions (decided 2026-11-12)

All four permissions are added to **Settings → Permissions** as tick boxes, in their own **Chat** group, and to
each person's **Login access** page (per-user override). Same way as every other page in the ERP:

| Step | Where | What |
|---|---|---|
| 1 | `app/Support/Access/Abilities.php` | Add `chat.use`, `chat.create_group`, `chat.send_files`, `chat.view_logs` — the shipped defaults per role, and a plain-English line for each tick box (what it allows, what happens without it) |
| 2 | `app/Support/Navigation/Menu.php` | Sidebar item **Chat** with `ability => 'chat.use'`; **Chat log** under Settings with `chat.view_logs` |
| 3 | Routes | `can:chat.use` on every chat web route and `/api/v1/chat/*`; `can:chat.view_logs` on the log page |
| 4 | Migration `grant_chat_abilities` (main DB) | Roles still on the shipped defaults get them automatically. Roles the school **already edited** on Settings → Permissions get the default ticks written into `role_abilities` (insertOrIgnore — safe to run twice) |
| 5 | Same migration | Phones already signed in get the new abilities added to their tokens, so the app does not answer 403 until they sign in again |
| 6 | Licence | Tick boxes show only when the chat licence module is on (Q8) |
| 7 | Live update SQL | The same grants as step 4–5, in the update SQL for the main DB |
| 8 | Tests | Role without `chat.use` → no menu, 403 on web and API; per-user block works; picker hides staff without `chat.use` |

The parent role never gets any `chat.*` tick box (hidden on its permission screen).

---

## 4. Separate database

### 4.1 How it works

- A second database connection called **`chat`** in `config/database.php`.
- New `.env` keys:

  ```
  CHAT_DB_DATABASE=school_erp_chat
  CHAT_DB_HOST=        (empty = same as DB_HOST)
  CHAT_DB_PORT=        (empty = same as DB_PORT)
  CHAT_DB_USERNAME=    (empty = same as DB_USERNAME)
  CHAT_DB_PASSWORD=    (empty = same as DB_PASSWORD)
  ```

- All chat models (`app/Models/Chat/*`) use `protected $connection = 'chat'`.
- Chat migrations live in their own folder `database/migrations/chat/`, so they only run on the chat DB.
- If a hosting plan allows only **one** database, we set `CHAT_DB_DATABASE` to the main DB name. Chat tables all
  start with `chat_`, so they still sit apart. (Fallback only — the normal setup is two databases.)

### 4.2 Rules because the DBs are separate

- **Login stays in the main DB.** Staff log in as today (web session or app token). The chat DB has **no users
  table and no passwords**.
- Every chat row — member, message, file, read mark, group admin, log entry — uses the main DB's
  **`users.id`** to say who it is. Chats, groups and everything else hang on that one id.
- **No foreign keys across the two databases.** A chat row stores `user_id` as a plain number.
- Names and photos of staff come from the main DB (`users` + `staff`), loaded **once per request** for all
  people on screen (one query, not one per message).
- If a staff member is removed (soft delete) or blocked, their old messages stay. They show the name with
  "(left school)". They can no longer log in, so they cannot chat.
- No transaction can cover both databases. So every chat action writes **only** to the chat DB.

### 4.3 What stays in the main DB

Only small things: the permissions (`chat.*`), the chat settings row, and the phone tokens (`devices` table that
push already uses). Messages, files list, read marks and logs — all in the chat DB.

---

## 5. Tables (chat DB)

### 5.1 `chat_conversations` — one row per chat

| Column | Meaning |
|---|---|
| id | |
| type | `direct` (two people) or `group` |
| title | Group name (empty for direct) |
| photo_path | Group photo (optional) |
| direct_key | For direct chats: `"smallerUserId-biggerUserId"`, unique — stops two direct chats between the same two people |
| created_by | user_id |
| last_message_id, last_message_at | For sorting the chat list fast |
| created_at, updated_at | |

### 5.2 `chat_members` — who is in which chat

| Column | Meaning |
|---|---|
| conversation_id, user_id | Unique pair |
| role | `admin` or `member` (groups only) |
| joined_at, left_at | `left_at` set when someone leaves or is removed. The row is kept for the log. |
| last_delivered_message_id | Highest message this person's web/app has received |
| last_read_message_id | Highest message this person has seen on screen |
| muted_until | Mute push for this chat |
| cleared_up_to_message_id | "Clear chat" for me only — hides older messages for me, keeps them in the log |
| pinned_at, archived_at | Optional, for the chat list |

### 5.3 `chat_messages` — every message

| Column | Meaning |
|---|---|
| id | Always growing — used for ticks and unread count |
| conversation_id, sender_id | |
| type | `text`, `file`, `image`, `system` (system = "Ravi added Meena" lines) |
| body | Message text (up to 4,000 characters) |
| file_id | Link to `chat_files` (for file/image) |
| reply_to_id | When replying to a message |
| client_uuid | Sent by web/app; unique — if the network repeats a send, we don't save it twice |
| edited_at | If edit is allowed (Q5) |
| deleted_at, deleted_by | "Delete for everyone" — screen shows "This message was deleted", **the row and text stay for the log** |
| created_at | |

Index: `(conversation_id, id)` — every screen query uses it.

### 5.4 `chat_files` — every file sent

| Column | Meaning |
|---|---|
| id, uploaded_by | |
| disk_path | Where the file is on disk (not in the DB) |
| original_name, mime, size_bytes | |
| width, height, thumb_path | For images only |
| sha256 | To spot the same file sent again |

### 5.5 `chat_read_marks` — when someone read up to where

One row each time a person opens a chat and reads new messages: `conversation_id, user_id,
up_to_message_id, read_at`.
This gives the exact **"Read at 10:42"** time in Message info, without one row per message per person
(that would be heavy in big groups).

### 5.6 `chat_events` — the log of changes

`conversation_id, actor_id, event, target_user_id, details (JSON), created_at`.
Events: group created, renamed, photo changed, member added, member removed, member left, made admin,
removed as admin, message edited (old text in details), message deleted, file downloaded (optional, Q3).

### 5.7 Added in Phase 2 (2026-11-13)

Two small tables the list above had no place for:

- `chat_hidden_messages` — "Delete for me": `conversation_id, user_id, message_id, created_at`, unique
  `(user_id, message_id)`. The message itself is untouched; only that person stops seeing it.
- `chat_delivery_marks` — the twin of `chat_read_marks`: `conversation_id, user_id, up_to_message_id,
  delivered_at`. Message info's "Delivered to … at 10:41" time comes from here; the member's
  `last_delivered_message_id` still says *whether*.

"Typing…" is not a table: it is kept for 6 seconds in the **file** cache (`ChatTyping`), so a keystroke
never writes to either database. For Phase 3: when someone is added to a group, set their
`last_read_message_id` to the group's last message, so older messages they cannot see never count as unread.
Both tables go into `staff-chat-create.sql` (C8.1).

### 5.8 Added in Phase 3–4 (2026-11-13)

No new tables or columns. Two rules the list above did not spell out:

- Every group change is a `system` message (the grey line) **and** a `chat_events` row; for these events
  `chat_events.message_id` points at that grey line (for `message_edited` / `message_deleted` it points at the
  message changed). One more event: `send_rule_changed` ("only admins can send" on/off, details `{on}`). The
  line's `body` keeps the English sentence with both names for the log; each reader sees it in their own words
  ("You added Ravi", "Meena added you") from `ChatSystemText`.
- Group photos are kept at `storage/app/private/chat/groups/<year>/<month>/<random>.webp` (320 px square) and
  shown only through `GET /chat/groups/{id}/photo`. Chat files have no extension on disk; the same bytes
  (sha256 + size) sent again share one copy on disk, each send with its own `chat_files` row.

---

## 6. Ticks and unread (the WhatsApp part)

### 6.1 What each tick means

| Tick | Meaning | When it changes |
|---|---|---|
| 🕓 clock | Not yet saved on the server (no network) | Shown only on the sender's screen |
| ✓ grey | **Sent** — saved on the server | Server saves the message |
| ✓✓ grey | **Delivered** — the other person's web or app has received it | Their next poll / push fetch |
| ✓✓ blue | **Read** — the other person opened the chat and saw it | They open the chat and it is on screen |

### 6.2 How it is worked out (light on the DB)

- A message is **delivered to** a member when `member.last_delivered_message_id >= message.id`.
- A message is **read by** a member when `member.last_read_message_id >= message.id`.
- Direct chat: ticks follow the one other person.
- Group: **blue only when all current members have read it**; ✓✓ grey when all have received it.
- **Message info** (long-press / right-click → Info): list of "Read by" with time and "Delivered to" with time,
  from `chat_read_marks` and the member pointers.
- My own messages never count as unread for me.

### 6.3 Unread count

- Per chat: number of messages after my `last_read_message_id` that are not mine and not deleted.
- The chat stays **bold with a green count** until I open it. Opening the chat (and the window being in front)
  moves my pointer to the newest message I can see.
- Top bar icon / app tab badge: total unread across all chats (muted chats not counted in the badge, but still
  bold in the list).
- "Mark as unread" on a chat — optional (Q7).

---

## 7. Groups

- Anyone with `chat.create_group` can make a group: name (required), photo (optional), pick staff.
- Creator becomes **admin**. An admin can: add or remove members, make another member admin, rename, change photo.
- Any member can **leave**. If the last admin leaves, the oldest member becomes admin.
- New members **do not** see messages sent before they joined (like WhatsApp).
- Removed or left members keep seeing the old messages up to the time they left, but cannot send.
- Each change makes a grey system line in the chat ("Meena added Ravi") and a `chat_events` row.
- Max members per group: setting, default **100**.
- Staff picker: search by name, filter by role / department. Shows only active staff with `chat.use`.
- Option "Only admins can send messages" (for notice-type groups) — Q6.

---

## 8. How messages arrive without a WebSocket server

The live server is FTP-only, so we cannot run a WebSocket server. We use **polling** with a very small endpoint.

### 8.1 Web

- One light URL: `GET /chat/poll?after=<last message id>&since=<last change time>`.
  It answers only "what is new for me": new messages, tick changes, typing (optional), unread counts.
  One or two indexed queries on the chat DB. Not a full Livewire page refresh.
- Speed:
  - Chat page open and the tab in front: every **3 seconds**.
  - Chat page open but tab in the background: every **15 seconds**.
  - Any other ERP page: the bell's existing **60-second** poll also returns the chat unread count.
- New message while on another page → the existing **desktop popup** (bottom-right card) + top bar count.
- Sending: normal POST; the message shows at once with the 🕓 clock, then ✓ when the server answers.

### 8.2 Mobile app

- Chat screen open: poll every **3 seconds**.
- App in background / closed: **push notification** (Firebase, already working on live). Tap opens that chat.
- When the app gets a push or a poll answer, it reports "delivered" → the sender sees ✓✓.

### 8.3 Later, if the school moves to a VPS

The poll layer sits behind one class (`ChatFeed`). If a WebSocket server becomes possible (Laravel Reverb),
we swap it in without changing screens or tables.

---

## 9. Files

- Stored on disk at `storage/app/private/chat/<year>/<month>/<random name>` — **never** in `public/`.
- Download only through the ERP: `GET /chat/files/{id}` checks that the person is (or was) a member of that chat.
- Default size limit **5 MB** per file (setting). Also limited by the server's PHP upload limit — the setting
  page shows the real limit.
- Allowed types (setting): jpg, png, webp, pdf, doc/docx, xls/xlsx, ppt/pptx, txt, zip.
  `.exe`, `.bat`, `.php`, `.js` etc. are always blocked.
- Images: small preview (thumbnail) made on upload; tap to see full size.
- Up to 10 files in one send; each becomes its own message.
- Phone camera / gallery / file picker in the app.
- Delete for everyone hides the file from the chat; the file stays on disk for the log (Q4 = how long).

---

## 10. Screens

### 10.1 Web — Chat page

```
┌──────────────────────────┬───────────────────────────────────────────┐
│ Chat            [+ New]  │  Class 6 Teachers            👥 Info      │
│ [ Search chats      ]    │  Meena, Ravi, Anil +5                     │
│ All | Unread | Groups    │───────────────────────────────────────────│
│──────────────────────────│        ── Today ──                        │
│ ● Class 6 Teachers   2   │  Ravi: PT marks sheet attached            │
│   Ravi: PT marks…  10:41 │  📄 PT-marks-6A.xlsx  (48 KB)   10:40     │
│ ● Meena Sharma       1   │                                           │
│   Can you send the… 9:15 │           Sure, will check today  10:42 ✓✓│
│   Accounts team          │───────────────────────────────────────────│
│   You: Done ✓✓     Mon   │ 📎  [ Type a message…            ]  Send  │
└──────────────────────────┴───────────────────────────────────────────┘
```

- **+ New** → drawer: "New chat" (pick one staff) or "New group".
- Message menu: Reply, Copy, Info, Download (file), Delete for me, Delete for everyone (own messages, within
  a time limit — Q5).
- Chat menu: Mute, Clear chat, Leave group, Group info.
- Mobile width: only the list shows; tapping a chat opens it full screen with a back arrow.

### 10.2 Mobile app

- New bottom tab **Chat** with the unread badge.
- Same list → chat screen. Long-press for the message menu. Attach button: Camera, Gallery, Document.

### 10.3 Admin — Chat log (Q3)

ERP → Settings → **Chat log** (`chat.view_logs`): pick a staff member or a group, a date range, see all messages
including deleted and edited ones (marked), files, and group changes. Read-only. Opening a chat here is itself
logged in the main `activity_log`.

---

## 11. Code layout (for the builders)

| Part | Where |
|---|---|
| DB connection + env | `config/database.php` (`chat`), `.env.example` |
| Migrations | `database/migrations/chat/` |
| Models | `app/Models/Chat/` — Conversation, Member, Message, File, ReadMark, Event |
| Logic | `app/Services/Chat/` — ChatService (send, read, deliver), GroupService, ChatFeed (poll), ChatFiles |
| Access | `app/Support/Chat/ChatScope` — "is this user a member of this chat" (its own class, like ParentScope) |
| Web | Livewire `app/Livewire/Chat/ChatPage.php` + small JS for poll/scroll; `ChatController` for poll + files |
| API | `/api/v1/chat/...` (§12) |
| Push | existing `App\Support\Push\Push` |
| Tests | `tests/Feature/Chat/*`; chat connection points at `school_erp_test` in tests (tables prefixed `chat_`, so they don't clash) |

---

## 12. API for the mobile app (`/api/v1/chat`)

| Method + path | What it does |
|---|---|
| GET `/conversations` | My chat list with last message + unread count |
| POST `/conversations/direct` | Open (or create) a direct chat with a user |
| POST `/conversations/group` | Create a group |
| GET `/conversations/{id}/messages?before=&after=` | Load messages (pages of 50) |
| POST `/conversations/{id}/messages` | Send text (with `client_uuid`) |
| POST `/conversations/{id}/files` | Send files (multipart) |
| POST `/conversations/{id}/read` | "I have read up to message X" |
| POST `/delivered` | "I have received up to these messages" |
| GET `/poll?after=&since=` | What's new for me |
| GET `/messages/{id}/info` | Read by / Delivered to |
| DELETE `/messages/{id}` | Delete for me / for everyone |
| PATCH/POST `/conversations/{id}/members` … | Add, remove, make admin, leave |
| GET `/files/{id}` | Download a file |
| GET `/staff?search=` | Staff picker |

All need a staff login with `chat.use`. Then copy `docs/api.md` to the mobile app repo.

---

## 13. Build order

| Phase | Work | Done when |
|---|---|---|
| 1 | Chat DB connection, migrations, models, settings, role permissions (§3.2) | Tables made in both DBs' setups; tests pass |
| 2 | Direct chat on web: send, poll, ticks, unread | Two staff chat in two browsers with blue ticks |
| 3 | Groups on web + system lines + event log | Create, add, remove, leave all logged |
| 4 | Files on web | Upload, preview, download with access check |
| 5 | API + push | Endpoints tested; push arrives |
| 6 | Mobile app Chat tab | Same flow on the phone |
| 7 | Admin chat log page (if Q3 = yes) | Read-only log view |
| 8 | Live: chat DB create SQL + update package | Runs on live after the chat DB is made in cPanel |

Phases 2–4 (web) and 5–6 (API + app) can run in parallel once Phase 1 is done.

### Going live (FTP-only host)

1. In cPanel, make a new database + user for chat (or use the main one — §4.1 fallback).
2. Fill `CHAT_DB_*` in the live `.env`.
3. Run `docs/design/staff-chat-create.sql` on the chat DB, and the small permission/settings update SQL on the
   main DB.
4. Make sure the chat DB is in the school's **backup** too.

---

## 14. Questions for the owner

| # | Question | My suggestion |
|---|---|---|
| Q1 | Decided: role permission `chat.use` (§3.1). Which roles get it **ticked by default** on install? | All staff roles ticked; the school unticks any role it wants |
| Q2 | Which roles get `chat.create_group` and `chat.send_files` ticked by default? | `create_group`: super admin, principal, class teacher, teacher, accountant. `send_files`: everyone with chat |
| Q3 | Can the principal / admin **read any staff chat** in a Chat log page? (Staff should be told if yes.) | Yes, only `chat.view_logs` (super admin + principal), and the screen says "Chats are saved and may be checked by the school" |
| Q4 | How long to keep messages and files? | Messages forever; files forever too, unless disk gets full — then a setting like "delete files older than 2 years" |
| Q5 | Edit / delete for everyone — allowed? Time limit? | Delete for everyone within **1 hour**; edit within **15 minutes**; both kept in the log |
| Q6 | Groups where only admins can send (notice groups)? | Yes, as an on/off per group |
| Q7 | Extras: "online / last seen", "typing…", "mark as unread", pin chat? | Typing + mark as unread + pin: yes. Online/last seen: no (privacy, and more polling) |
| Q8 | Does Chat need its own **licence module** (sold separately), or is it part of the base ERP? | Its own module `staff_chat`, so it can be switched on per school |
| Q9 | File size limit? | **5 MB** (decided) |
| Q10 | Should the **class teacher groups** be made automatically (e.g., one group per class with its subject teachers)? | Not now — staff make their own groups |

---

## 15. Owner decisions after the build (2026-11-13)

- **Mobile app:** no Chat tab in the bottom bar. **Chat** is an item in the **More** screen, with its unread count. The bottom bar stays as it was.
- **Read ticks colour:** not blue — the theme's **dark brown** (web and app follow the theme colour). Delivered stays grey.
- **License Admin:** gets the `staff_chat` module ("Staff chat"), so chat can be switched on/off per school licence.
- **Photos:** only a **group** has its own chat photo (uploaded in group info). A person's photo always comes from their **staff profile**, served to chat users through `/chat/people/{user}/photo` (web) and `/api/v1/chat/people/{user}/photo` (app). No per-person photo upload in chat.
- **Chat DB name:** `<main DB>_chat` (dev `school_erp_barage_chat`, Dusk `school_erp_chat`). Never share one chat DB between two main DBs.
- From a group, Message (group info) and Message privately (message menu) open a one-to-one chat with that member (owner 2026-11-13).
- Chat settings has its own menu item and permission `chat.settings`, apart from Chat log (`chat.view_logs`); the edit and delete-for-everyone windows are set only on Chat settings (owner 2026-11-13).
