# Staff face attendance desktop app: API contract

The plan is in `staff-face-desktop-plan.md`. This page is the contract between the ERP server
(`/api/v1/face-desk/*`) and the Python desktop app ("Face Desk"). Both sides follow it exactly.

## 1. Words

- **Face Desk:** the Windows desktop app (Python, PySide6). It runs at the school on a
  coordinator's computer, with a USB webcam or a phone used as a webcam.
- **Desk:** one installation, a row in `staff_face_devices` with `kind = 'desktop'`. It is
  known by a random `desk_key` (UUID v4) that the app makes on first run and keeps in its
  settings file.
- **Face print:** 128 floats from OpenCV SFace (`face_recognition_sface_2021dec.onnx`), taken
  from a face aligned with `FaceRecognizerSF.alignCrop` on the 5 points from YuNet
  (`face_detection_yunet_2023mar.onnx`). The values are raw `feature()` output, not normalised.
- **Model version:** `opencv-sface-1`. Every print sent carries it.
- **Face ID:** `FID-0001` and so on, one per staff member with a registered face
  (`staff_face_profiles`).

## 2. Sign in

The app uses the mobile app's login:

- `POST /api/v1/auth/login` with JSON `{email, password, device_name: "Face Desk <computer name>"}`.
- The answer is 201 `{data: {token, user: {id, name, abilities: [...], must_change_password, ...}}}`.
- After that, every request sends `Authorization: Bearer <token>`, `Accept: application/json`
  and `X-Face-Desk: <desk_key>`.
- The app needs `attendance.staff.face` in `abilities`. Without it, it shows "This login cannot
  take face attendance." and signs out.
- `attendance.face.enrol` shows the Register faces screen.
- If `must_change_password` is true, the app shows "Change your password in the ERP or the
  mobile app first." and signs out.
- `POST /api/v1/auth/logout` signs out.

## 3. Errors (all endpoints)

- 401: the token has expired or been revoked. The app goes back to Sign in.
- 403 with `{message, code}`. `code` is one of:
  - `forbidden`: no permission. Show the message.
  - `desk_pending`: the desk is not approved yet. Show the Waiting for approval screen.
  - `desk_stopped`: the desk was stopped. Show the message and a Request again button, which
    calls `POST /face-desk/device`.
- 422 `{message, errors}`: a validation error. Show `message`.
- 423 `{message, code: "face_off"}`: face attendance is switched off in Staff attendance
  settings.
- Any other status: show "Could not reach the ERP. Check the internet." and retry with
  backoff.

## 4. Endpoints

All of these are under `auth:sanctum` and the Attendance licence module (`attendance`), like the
other face routes. The ERP finds the desk by the `X-Face-Desk` header and the token's user. A desk is
**owned by the user who registered it**: another login on the same computer registers its own
desk row.

### 4.1 `POST /api/v1/face-desk/device`: register or refresh this desk

Request: `{desk_key, name, app_version}`. `name` is the computer name; `desk_key` must equal
the header.

- Makes the desk (status pending), or refreshes `name`, `app_version`, `last_seen_at` and the
  IP.
- A stopped desk becomes pending again ("Request again").

Answer 200:

```json
{
  "desk": {"id": 7, "name": "OFFICE-PC", "status": "pending|approved|stopped",
           "approved_by": "Asha Verma", "approved_at": "15/12/2026 09:10"},
  "settings": {"model_version": "opencv-sface-1", "dims": 128, "live_check": true,
               "blinks": 2, "school": "Sunrise Public School",
               "school_logo_url": "https://.../api/v1/sign-in/logo?v=1734300000"},
  "can_enrol": true
}
```

### 4.2 `GET /api/v1/face-desk/device`

The same answer as 4.1, without changing anything except `last_seen_at`. The Waiting screen
polls it every 5 seconds.

### 4.3 `POST /api/v1/face-desk/scan`: one face (approved desk only)

Request:

```json
{
  "embedding": [128 floats],
  "model_version": "opencv-sface-1",
  "photo": "data:image/jpeg;base64,...",
  "live_check": true,
  "blinks": 2,
  "spoof_score": 0.93,
  "nonce": "uuid4"
}
```

- `photo` is a JPEG of the face area, at most 360 px wide and 200 000 characters.
- `spoof_score` (0..1, 1 = real) is saved for the office; the server does not decide on it.
- **The app never sends a staff id with a scan.**

Answer 200, the same shape as the kiosk card today, plus the Face ID:

```json
{
  "ok": true, "result": "accepted|ignored|refused", "reason": null, "kind": "in|out|null",
  "time": "08:02",
  "staff": {"id": 12, "name": "Asha Verma", "designation": "PGT", "face_id": "FID-0012"},
  "status_label": "Present", "badges": {"early_in": false, "early_out": false, "late_out": false},
  "message": "Check-in 08:02"
}
```

- `staff` is null on `refused`. The same `nonce` sent again gets the same answer.
- The server refuses, with the scan saved as refused:
  - the wrong model version or dims ("This app is out of date. Update Face Desk.")
  - no live check when the settings need it
  - no match: threshold, margin and 2-of-3 support with SFace cosine
  - a match whose staff member is not `ACTIVE`: "Not active: attendance not marked." The
    scan's `staff_id` and `face_profile_id` are kept for the office; the card shows no staff.

### 4.4 `POST /api/v1/face-desk/check`: is this face registered? (approved desk only)

Request `{embedding, model_version}`. Answer `{ok: true, registered: bool}`. The app calls it
as soon as a face is steady, before the blinks, so a stranger sees "You are not registered" at
once.

### 4.5 `GET /api/v1/face-desk/today` (approved desk only)

The kiosk's today answer: `{counts: {in, out, not_in}, lists: {in: [...], out: [...], not_in:
[...]}}`. Each entry has `name`, `designation`, `time`, `face_id`.

### 4.6 `GET /api/v1/face-desk/staff` (approved desk + `attendance.face.enrol`)

Only `ACTIVE` staff, in the school's staff order:

```json
{"data": [{"id": 12, "name": "Asha Verma", "designation": "PGT", "department": "Science",
           "employee_code": "E012", "face_id": "FID-0012", "face_registered": true,
           "registered_on": "15/12/2026", "version": 2}]}
```

`face_registered` is true only for an SFace (`opencv-sface-1`) face on a live profile.

### 4.7 `POST /api/v1/face-desk/enrol` (approved desk + `attendance.face.enrol`)

Request:

```json
{"staff_id": 12, "embeddings": [[128], [128], [128]], "model_version": "opencv-sface-1",
 "photo": "data:image/jpeg;base64,...", "live_check": true, "consent": true}
```

- The three prints are straight (taken after a blink), a little left and a little right.

Refused (422 `{message}`, nothing saved):

- the staff member is not ACTIVE ("This staff member is not active (Resigned). Faces can be
  registered only for active staff.")
- the prints are not one person
- the face matches another live profile ("This face is already registered as FID-0017, Ravi
  Kumar.")

Answer 200:

```json
{"ok": true, "message": "Face registered for Asha Verma (FID-0012).", "face_id": "FID-0012",
 "version": 2}
```

### 4.8 `DELETE /api/v1/face-desk/enrol/{staff}` (approved desk + `attendance.face.enrol`)

Removes the prints and retires the Face ID. Answer `{ok: true, message}`.

## 5. Server rules

- **Matching:** SFace cosine (dot product of L2-normalised vectors).
  - Defaults: threshold 0.45, margin 0.08, support 0.36. They come from new settings columns
    `face_desk_threshold`, `face_desk_margin` and `face_desk_support` in
    `staff_location_settings`, so the old faceres columns stay untouched.
  - The best profile must beat the next **profile** by the margin, and a second photo of the
    same profile must reach the support.
- **Enrol checks:**
  - each pair of prints is at least 0.30 cosine (one person)
  - no print reaches the threshold against another live profile
- **Old faceres prints** (`human-faceres-1`) are never matched by Face Desk. The staff list
  shows them as not registered.
- **Status:** when a staff member's status leaves the roll (Resigned, Retired, Terminated or
  any status not ACTIVE / ON_LEAVE), their profile is retired and their prints deleted
  (`removeFace`). ON_LEAVE keeps the face, but its scans are refused as "not active".
- **The phone browser kiosk is switched off:**
  - `/face-kiosk/*` answers 410, and its page says "Face attendance now uses the Face Desk app
    on the office computer."
  - The Face attendance QR page becomes **Face attendance desks**: a list of desks (name, login,
    status, last seen, app version) with Approve and Stop, under `attendance.face.qr`.
- Pushes, My attendance, the Face attendance log and the daily jobs stay as they are.

## 6. ERP address (API link) is locked (owner, 2026-12-15)

The ERP address (for example `https://school.example.in`) is typed **once** on the first run,
on the Sign in screen.

- After that it appears in Settings as a read-only field with a **Change** button, and Sign in
  shows it as text, not as a box.
- **Change** opens a dialog with three boxes: the new address, and the email and password of a
  **super admin**. Nothing is saved until all of these pass:
  1. The app calls `POST <new address>/api/v1/auth/login` with that email and password
     (`device_name: "Face Desk address change"`).
  2. The answer must be 201 with `data.user.role == "super_admin"`.
  3. The app at once calls `POST /api/v1/auth/logout` with that token, so no super admin token
     is kept.
- When the checks pass, the address is saved, the current desk login is signed out and the app
  goes back to Sign in.
- When they fail, the dialog shows one of these:
  - "Only a super admin can change the ERP address."
  - "Those details do not match any account."
  - "Could not reach that address."
- The super admin's password is never written to disk or to the log.
- In the settings file, the address is stored with an HMAC (key built into the app), so editing
  the file by hand is detected. The app then refuses to start until the address is set again
  through the Change dialog.

No server change is needed for this: it uses the existing login, where `role` is the role code.

## 7. Server clarifications (ERP side, 2026-12-15)

Added while building the server; nothing above changes.

- A missing or malformed `X-Face-Desk` header (not 8-64 letters, digits or dashes) is a 422.
- `GET /face-desk/device` for a desk key this login never registered answers 403 `desk_stopped`
  ("This computer is not set up as a Face Desk yet. Press Request again."), so the app shows
  Request again, which calls `POST /face-desk/device`.
- 423 `face_off` is answered by scan, check, today, staff and enrol (POST and DELETE). The two
  device calls still answer, so the app can show the desk's state.
- `POST /api/v1/auth/logout` exists beside the mobile app's `DELETE /api/v1/auth/logout`.
- A scan's `embedding` may be any length up to 1024: a wrong length or model is saved as a
  refused scan with "This app is out of date. Update Face Desk." (4.3). `check` and `enrol`
  answer 422 with the same message instead.
- The scan card's `staff` has `id`, `name`, `designation` and `face_id` only (no photo URL).

## 8. School logo (2026-12-16)
`settings.school_logo_url` in the 4.1 and 4.2 answers is the school's logo:
- a public address, the same as the sign-in screen's (GET, no token needed), versioned so a
  new logo shows at once
- null when the school has no logo; the app then shows the name only

Apps never ship a school name or logo of their own.

## 9. School area check for the phone app with "Both" (2026-12-16, ERP 1.45.4)

Owner: with **Both**, the Face Attendance phone app takes a scan only inside the school area.
The office computer's Face Desk has no location and is never checked.

- The device answer (4.1, 4.2) adds to `settings`:
  `location_check` (true with Both and the school's point saved on School details),
  `school_latitude`, `school_longitude` (null when off), `allowed_distance_m` (Staff attendance
  settings), `max_accuracy_m` (100) and `method` (`location|face|both`).
- On start (after sign in), with `method: both` the phone app shows **Turn on location** and
  goes no further until the location permission is given and GPS is on: no Skip. With `face`
  the same screen has **Skip** (remembered on the phone).
- The phone app reads its location before it opens the camera and every 60 s. Outside the area,
  with location off or with a weak reading, the camera stays off and the screen says why, with
  **Check again**. Every scan carries a location no older than 30 s.
- `POST scan` (4.3) takes `latitude`, `longitude` and `accuracy_m` (all optional). When the
  request's User-Agent starts with `FaceAttendanceAndroid/` and `location_check` is on, the
  server refuses (`result: refused`, logged) a scan with no location, with accuracy worse than
  100 m, or further than `allowed_distance_m` from the school's point:
  "You are outside the school area (N m away). Face attendance works only within A m of the
  school."
