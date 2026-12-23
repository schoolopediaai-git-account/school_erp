# Gallery (Instagram-style feed) — plan

Status: **built 2026-11-26 (not committed).** Section 7 answered by the owner on 2026-11-26.

The school posts photos and YouTube videos. Every mobile app user sees them in an
Instagram-style feed, can save posts, and can filter by date. The module has its own
database (like staff chat) and is switched on/off from License Admin.

---

## 1. Module and licence

1. New module code **`gallery`**, screen name "Gallery".
2. Switched on/off from License Admin, like the other modules:
   - ERP: add `'gallery' => ['gallery.*']` to `app/Support/License/LicenseModules.php`,
     and its name to `app/Livewire/Settings/Licence.php`.
   - `license_admin` repo: add "Gallery" to the module list so the server can switch it.
   - Module off → web menu, every API route and the app's Gallery tab are all closed
     (API answers 403, the app hides the tab).
3. Permissions:
   - **`gallery.view`**: see the feed, save posts.
   - **`gallery.manage`**: create, edit and remove posts.

## 2. Separate database (same pattern as the chat DB)

4. New connection **`gallery`** in `config/database.php`. Any `GALLERY_DB_*` key left
   empty takes the main database's value (same as `CHAT_DB_*`).
   - Dev: `<main>_gallery` (for example `school_erp_barage_gallery`).
   - Tests: the one test database, like every other connection.
5. Tables:
   - **`gallery_posts`**: `id`, `kind` (photos / video), `caption`, `posted_by` (user id),
     `posted_at`, timestamps, `deleted_at` (soft delete).
   - **`gallery_media`**: `post_id`, `sort`, `type` (image / youtube), `path`, `thumb_path`,
     `width`, `height`, `youtube_id`, `youtube_url`.
   - **`gallery_saves`**: `post_id`, `user_id`, `saved_at`; unique on `(post_id, user_id)`.
6. Live: ship an incremental update SQL for the gallery tables; never replace a database.
   `new-school.bat` also creates the gallery database.

## 3. Website (admin side)

7. Menu: **Communication → Gallery**.
8. Page shows an Instagram-style grid: each tile shows the first photo or the video
   thumbnail; group posts carry a "multiple" icon. Compact filter row on top: date range
   and search.
9. **+ New post** opens an `<x-drawer>`:
   - Choose type: **Photos** or **YouTube video**.
   - Photos: 1–10 images, drag to reorder, preview. One image = single post; more = slider
     (group) post.
   - Video: paste a YouTube link. The server checks it (watch, youtu.be, shorts and embed
     links) and extracts the video ID. Thumbnail preview is shown.
   - **Description** box (optional, up to ~2,000 characters).
   - Post date defaults to today and can be changed.
10. Open a post to **Edit** or **Remove**. Remove is a soft delete with a red, separate
    button and the app's own confirm modal.
11. On upload each photo is resized (longest side 1600px), compressed and given a
    thumbnail, all in the same request (no queue; live hosting is FTP-only).

## 4. API (`/api/v1/gallery`)

12. `GET /gallery?from=&to=&page=`: feed, newest first, paginated for infinite scroll.
    Each post includes its media list (image URL or `youtube_id`), caption, date and
    `is_saved`.
13. `GET /gallery/saved`: only the current user's saved posts.
14. `POST /gallery/{id}/save` and `DELETE /gallery/{id}/save`: add and remove the save mark.
15. Every app user (parent, student, staff) can see the feed. Saves are private to each
    user.
16. Update `docs/api.md` and copy it to the mobile app repo.

## 5. Mobile app (Flutter)

17. New **Gallery** menu/tab, hidden when the module is off.
18. Instagram-style feed card:
    - Header: school logo, school name, post date.
    - **Photos**: swipeable slider (PageView) with dots and a "2/5" counter. Tap opens
      full screen with pinch-zoom.
    - **Video**: YouTube player plays **inside the app** (`youtube_player_iframe`). No
      redirect to the YouTube app.
    - **Save (bookmark)** icon below. It fills at once and the server call follows; if the
      call fails it reverts.
    - Description, with "more" when long.
19. **Date range filter at the top**: date picker for From–To. When a filter is on, a chip
    shows it, with ✕ to clear.
20. Two tabs on top: **All** and **Saved** (only the user's saved posts).
21. Pull to refresh, infinite scroll, cached images. Follows the app's rounded look.

## 6. Other required work

22. Chatbot topic `app/Services/Chatbot/Data/Topics/Gallery.php`.
23. Tests: licence on/off, permissions, creating posts (photos / video), YouTube link
    check, save/unsave, date filter, data written to the gallery connection.
24. Work split across agents on separate files:
    - (a) database + backend + web screens
    - (b) API + `docs/api.md`
    - (c) Flutter app
    - (d) License Admin module

## 7. Decisions (owner, 2026-11-26)

1. **Who can post:** anyone given `gallery.manage` (teachers too). Admin has it by default.
2. **Likes / comments:** none. Only Save.
3. **Audience:** every post goes to everyone. No class/section limit.
4. **Push notification:** yes. A new post sends "New in Gallery" to every app user
   through the existing push setup.
5. **Licence:** paid add-on, like Smart class. On only when the licence names `gallery`;
   an older licence file leaves it off.
6. **Photos per post:** up to 10.
7. **Website:** staff with `gallery.view` see the feed and can save posts on the web too;
   `gallery.manage` adds create/edit/remove.
