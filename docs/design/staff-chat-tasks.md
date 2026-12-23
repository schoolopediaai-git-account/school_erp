# Staff Chat — task list

> From [staff-chat-plan.md](staff-chat-plan.md). Made 2026-11-13.
> Progress: **62 of 62 tasks done** — Phase 1 done (2026-11-13); Phase 2 done (2026-11-13); Phase 3 done (2026-11-13); Phase 4 done (2026-11-13); Phase 5 done (2026-11-13); Phase 6 done (2026-11-13); Phase 7 done (2026-11-13); Phase 8 done (2026-11-13).
> Status: ⬜ not started · 🟨 in progress · ✅ done · ⏸ waiting for an owner answer

---

## Phase 0 — Owner answers (decided 2026-11-13: all suggestions, file limit 5 MB)

| ID | Task | Status |
|---|---|---|
| C0.1 | Q1 — which roles get `chat.use` ticked by default (decided: all staff roles) | ✅ |
| C0.2 | Q2 — `create_group`: super admin, principal, class teacher, teacher, accountant; `send_files`: everyone with chat | ✅ |
| C0.3 | Q3 — admin Chat log page yes/no (decided: yes, super admin + principal only) | ✅ |
| C0.4 | Q4 — how long to keep messages and files (decided: forever) | ✅ |
| C0.5 | Q5 — edit / delete for everyone time limits (decided: edit 15 min, delete 1 hour) | ✅ |
| C0.6 | Q6 — "only admins can send" groups (decided: yes, per group) | ✅ |
| C0.7 | Q7 — extras: typing, mark as unread, pin (yes); online / last seen (no) | ✅ |
| C0.8 | Q8 — own licence module `staff_chat` (decided: yes) | ✅ |
| C0.9 | Q9 — file size limit (decided: 5 MB) | ✅ |
| C0.10 | Q10 — auto class groups (decided: not now) | ✅ |

## Phase 1 — Base: chat database, tables, permissions, settings

| ID | Task | Plan § | Status |
|---|---|---|---|
| C1.1 | `chat` DB connection in `config/database.php`; `CHAT_DB_*` keys in `.env.example` (empty = same as main DB) | 4.1 | ✅ |
| C1.2 | `database/migrations/chat/` folder, run only on the chat connection; make `migrate` run it too | 4.1 | ✅ |
| C1.3 | Migrations: `chat_conversations`, `chat_members`, `chat_messages`, `chat_files`, `chat_read_marks`, `chat_events` (with indexes, unique `direct_key`, unique `client_uuid`) | 5 | ✅ |
| C1.4 | Models in `app/Models/Chat/` (Conversation, Member, Message, File, ReadMark, Event), `$connection = 'chat'` | 11 | ✅ |
| C1.5 | Tests use `school_erp_test` for the chat connection too | 11 | ✅ |
| C1.6 | Four abilities in `Abilities.php` with defaults + plain-English lines; hidden for parent/student | 3.2 | ✅ |
| C1.7 | Sidebar **Chat** item + **Chat log** under Settings in `Menu.php` | 3.2 | ✅ |
| C1.8 | Migration `grant_chat_abilities` — edited roles get default ticks; signed-in phone tokens get the new abilities | 3.2 | ✅ |
| C1.9 | Licence module `staff_chat` — Chat and its tick boxes show only when on (if Q8 = yes) | 3.2 | ✅ |
| C1.10 | Chat settings (file size, file types, group size) on Settings, with the real PHP upload limit shown | 2, 9 | ✅ |
| C1.11 | `ChatScope` — "is this user a member of this chat" (own class) | 11 | ✅ |
| C1.12 | Staff name/photo loader — one query per request for everyone on screen; "(left school)" / "(no chat access)" | 4.2 | ✅ |
| C1.13 | Tests: no `chat.use` → no menu + 403; per-user block; parent never sees chat | 3.2 | ✅ |

## Phase 2 — One-to-one chat on the web

| ID | Task | Plan § | Status |
|---|---|---|---|
| C2.1 | `ChatService`: open-or-create direct chat (one per pair), send text (4,000 chars, `client_uuid` no double save) | 5, 12 | ✅ |
| C2.2 | Chat page (Livewire, full page): chat list left, open chat right; search; All / Unread / Groups | 10.1 | ✅ |
| C2.3 | **+ New** drawer → staff picker (search, role filter, only active staff with `chat.use`) | 7, 10.1 | ✅ |
| C2.4 | Message list: day lines, load older (50 at a time), reply to a message | 10.1 | ✅ |
| C2.5 | `ChatFeed` + `GET /chat/poll` — new messages, tick changes, unread counts | 8.1 | ✅ |
| C2.6 | Page JS: poll 3 s (tab in front) / 15 s (tab behind), keep scroll, show 🕓 then ✓ on send | 8.1 | ✅ |
| C2.7 | Ticks: delivered / read pointers, ✓ / ✓✓ grey / ✓✓ blue | 6 | ✅ |
| C2.8 | Unread: bold + green count per chat; opening the chat marks it read | 6.3 | ✅ |
| C2.9 | Top bar chat icon with total unread (muted not counted); bell 60 s poll also returns it | 2, 8.1 | ✅ |
| C2.10 | Desktop popup for a new message on other pages (reuse bell popup) | 2 | ✅ |
| C2.11 | Message menu: Copy, Info (Read by / Delivered to with time), Delete for me, Delete for everyone (time limit) | 6.2, 10.1 | ✅ |
| C2.12 | Edit message within the time limit (if Q5 = yes); old text in the log | 5.6 | ✅ |
| C2.13 | Chat menu: Mute, Clear chat (for me), Pin, Mark as unread (per Q7) | 5.2, 6.3 | ✅ |
| C2.14 | Typing… (if Q7 = yes) | 8.1 | ✅ |
| C2.15 | Mobile width: list only, chat opens full screen with back arrow | 10.1 | ✅ |
| C2.16 | `hi.json` keys for every screen word | 3 | ✅ |
| C2.17 | Tests: send, no double send, ticks, unread, delete rules, non-member gets 403 | — | ✅ |

## Phase 3 — Groups on the web

| ID | Task | Plan § | Status |
|---|---|---|---|
| C3.1 | `GroupService`: create group (name, photo, members); creator = admin; size limit | 7 | ✅ |
| C3.2 | Group info drawer: members, add, remove, make admin, rename, photo, leave | 7, 10.1 | ✅ |
| C3.3 | Last admin leaves → oldest member becomes admin | 7 | ✅ |
| C3.4 | New members don't see older messages; left/removed members see up to leaving, can't send | 7 | ✅ |
| C3.5 | Grey system lines + `chat_events` row for every change | 5.6, 7 | ✅ |
| C3.6 | Group ticks: blue only when all current members have read | 6.2 | ✅ |
| C3.7 | "Only admins can send" switch (if Q6 = yes) | 7 | ✅ |
| C3.8 | Tests: create / add / remove / leave / admin hand-over, all logged; `chat.create_group` needed | — | ✅ |

## Phase 4 — Files on the web

| ID | Task | Plan § | Status |
|---|---|---|---|
| C4.1 | `ChatFiles`: save to `storage/app/private/chat/<year>/<month>/`, type + size check, blocked types always blocked | 9 | ✅ |
| C4.2 | Image thumbnails on upload; tap to see full size | 9 | ✅ |
| C4.3 | Attach button: up to 10 files, each its own message; `chat.send_files` needed | 9 | ✅ |
| C4.4 | `GET /chat/files/{id}` — only members (or past members) can download | 9 | ✅ |
| C4.5 | Delete for everyone hides the file; file stays on disk for the log | 9 | ✅ |
| C4.6 | Tests: size/type limits, access check, no `send_files` → text only | — | ✅ |

## Phase 5 — API + push (for the mobile app)

| ID | Task | Plan § | Status |
|---|---|---|---|
| C5.1 | `/api/v1/chat/*` — conversations, messages, send, files, read, delivered, poll, info, delete, members, staff picker | 12 | ✅ |
| C5.2 | Push on new message (existing `Push`); skip muted chats and people without `chat.use`; tap opens chat | 8.2 | ✅ |
| C5.3 | API tests for every endpoint | — | ✅ |
| C5.4 | Update `docs/api.md` and copy it to `school_mobile_app` | 3 | ✅ |

Fix 2026-11-13: chat staff photos via /chat/people/{user}/photo (web + API)

## Phase 6 — Mobile app Chat tab (`school_mobile_app`)

| ID | Task | Plan § | Status |
|---|---|---|---|
| C6.1 | Bottom tab **Chat** with unread badge (only with `chat.use`) | 10.2 | ✅ |
| C6.2 | Chat list screen + chat screen, 3 s poll, report "delivered" | 8.2, 10.2 | ✅ |
| C6.3 | New chat / new group / group info screens | 10.2 | ✅ |
| C6.4 | Long-press menu (reply, copy, info, delete) | 10.2 | ✅ |
| C6.5 | Attach: camera, gallery, document; file open / download | 10.2 | ✅ |
| C6.6 | Push tap opens that chat | 8.2 | ✅ |

## Phase 7 — Admin Chat log (if Q3 = yes)

| ID | Task | Plan § | Status |
|---|---|---|---|
| C7.1 | Settings → **Chat log** page: pick staff or group + dates; all messages incl. deleted/edited (marked), files, group changes; read-only | 10.3 | ✅ |
| C7.2 | Opening a chat here is written to `activity_log` | 10.3 | ✅ |
| C7.3 | Notice on the Chat page: "Chats are saved and may be checked by the school" | 14 Q3 | ✅ |
| C7.4 | Tests: only `chat.view_logs` can open it | — | ✅ |

## Phase 8 — Going live

| ID | Task | Plan § | Status |
|---|---|---|---|
| C8.1 | `docs/design/staff-chat-create.sql` — all chat tables for the chat DB | 13 | ✅ |
| C8.2 | Main DB update SQL — permission grants, settings row, licence module (`docs/design/staff-chat-main-update.sql`; licence module needs no SQL — it is in the licence file) | 3.2, 13 | ✅ |
| C8.3 | Update package folder in `deploy/` (no storage, no `.env`) + steps: make chat DB in cPanel, fill `CHAT_DB_*`, add chat DB to backup — steps written in `docs/design/staff-chat-golive.md`; package `deploy/school-erp-update-1.24.0-2026-11-13` (on top of 1.23.1, 129 files, both SQLs verified twice on scratch DBs) | 13 | ✅ |
| C8.4 | `new-school.bat` also makes the chat DB | — | ✅ |

---

## Who builds what (once Phase 1 is done)

Phase 1 first, by one builder. Then two builders in parallel on separate files:

- **Web builder:** Phases 2 → 3 → 4, then 7.
- **API/app builder:** Phase 5 → 6.

Phase 8 last. Each builder runs only its own chat tests, one after another, in `school_erp_test`.
