# Staff face attendance: desktop app (plan)

Status: **being built** (go-ahead 2026-12-15). API contract: `staff-face-desk-contract.md`. Owner, 2026-12-15:

> "A desktop application that connects to my live API. Only staff with the
> permission to take attendance install it on their desktop and stay logged in.
> A mobile or webcam stays connected. When a staff member shows their face, it
> is analysed properly and matched with the registered face data, and only that
> person's attendance is marked. Nobody can give anybody else's attendance."

## 1. Why a desktop app

The browser kiosk (1.44.x) runs Human's **faceres** model on the phone. faceres
is a mixed model (age, gender and a face print together), and its face print is
weak at telling people apart. Staff who look alike get each other's attendance,
even after 1.44.7 corrected the server's similarity measure.

The live server is shared hosting with a 30-second request limit and no Python,
so it cannot run a strong face model itself. The coordinator's desktop can.

## 2. The face engine: licence first

| Option | Accuracy (LFW) | Licence | Verdict |
|---|---|---|---|
| InsightFace buffalo_l (ArcFace) | 99.8% | Models: **non-commercial research only** | Not allowed in a sold ERP |
| Human insightface-* models | ArcFace family | Same InsightFace terms | Not allowed |
| dlib ResNet (face_recognition) | 99.38% | Boost / public domain | Possible; needs dlib build |
| **OpenCV YuNet + SFace** | **99.60%** | **MIT + Apache-2.0** | **Chosen** |

- **YuNet** finds the face and five points: eyes, nose and mouth corners.
- **SFace** turns the aligned face into 128 numbers. A cosine of about 0.36 or more means the
  same person (OpenCV's own figure).
- **Both models are small:** about 37 MB together.
- **They run in `opencv-python` alone**, with no GPU, at 15–30 frames a second on an ordinary
  laptop.

Live person check, so a photo or screen cannot be used:

- **Blink:** MediaPipe Face Landmarker (Apache-2.0). Eye openness comes from its eyelid points.
- **Photo / screen:** MiniFASNet anti-spoofing (Silent-Face-Anti-Spoofing, Apache-2.0), an
  ONNX model run by OpenCV DNN.

## 3. Python or Flutter

| | Python (PySide6 window) | Flutter Windows app |
|---|---|---|
| Face engine | opencv-python + mediapipe: mature on Windows | opencv_dart has YuNet + SFace; blink needs a separate landmark model through ONNX |
| Camera | OpenCV reads a USB webcam or a phone-as-webcam | camera_windows plugin |
| Installer | PyInstaller + Inno Setup, about 150 MB | Flutter build + MSIX/Inno, about 80 MB |
| Who maintains it | New stack for the team | The team already writes Flutter (mobile app) |

**Recommendation: Python.** Every piece of the face check (YuNet, SFace, MediaPipe blink,
anti-spoof) is first-class there. In Flutter on Windows the blink step needs extra native work.
The screens are few, so the window toolkit matters less than the engine.

## 4. How it works

```
Coordinator desktop (school)                 Live ERP (shared host)
-------------------------------              ---------------------------------
Face attendance app (Python)                 /api/v1/face-desk/*
 - login (Sanctum token, same as app)   -->  token with attendance.staff.face
 - camera: USB webcam or phone as webcam
 - YuNet: one face, centred, lit
 - MediaPipe: two blinks
 - MiniFASNet: real face, not a photo
 - SFace: 128-number face print
 - send print + small photo + checks    -->  match against registered prints
                                             (threshold, margin, 2-of-3 support)
                                        <--  "Asha Verma - In 08:02" or refused
```

- **The server still decides who it is.** The desktop never sends a staff id with a scan, only
  the face print, so a tampered desktop cannot pick a person.
- **Registered prints stay on the server** and are never downloaded.
- **Desktop approval:** the first login from a desktop creates a "desktop device" row. On Face
  attendance QR, a Desktops list shows it, and a person with the QR permission must approve it
  once.
  - Only approved desktops can mark attendance. Stop works as for phones.
  - A desktop has no GPS, so its approval stands in for the phone's location check.

### Camera choices

1. **USB webcam:** simplest and steadiest. Recommended for a fixed desk at the gate.
2. **Phone as webcam:** the free DroidCam or Iriun app, on USB or Wi-Fi, shows the phone to
   Windows as a normal webcam. The app treats it like any webcam.

### Screens of the app

1. **Sign in:** ERP address, email, password. The login needs Face attendance: staff.
2. **Waiting for approval:** until the desktop is approved on the QR page.
3. **Attendance:**
   - the camera, with the green ring and the progress bar
   - "Blink twice"
   - the result card: name, photo, In or Out time
   - "You are not registered" when the face matches nobody
   - "Too dark" when the light is poor
4. **Register faces:** only with Register staff faces.
   - Pick the staff member.
   - Three photos: straight + blink, left, right. Each photo is checked for one face, its pose,
     light and liveness.
   - Consent tick, then Save.
5. **Today:** the In / Out / Not yet in counts and names.
6. **Settings:** pick the camera, sign out.

## 4a. Face ID: one per registered person (owner, 2026-12-15)

> "Faces are registered with the same desktop app, because it is strong. Once a face is
> registered, every staff member gets an ID against their registered face, and attendance is
> marked only when the face matches that ID."

- **Registered only in the desktop app.** The phone kiosk is gone, so there is no weaker way to
  register a face.
- **A Face ID per staff member:** registering creates `staff_face_profiles`. It has one row per
  staff member, with a Face ID such as `FID-0042`. The ID is shown on the staff record, in the
  app and in the Face attendance log.
  - The three photo prints (straight, left, right) belong to that profile, not loosely to the
    staff member.
  - Registering again replaces the prints and keeps the same Face ID (version 2, 3 ...).
  - Removing the face retires the ID.
  - A face that matches another profile is refused at registration ("already registered as
    FID-0017, Asha Verma").
- **Only Active staff (owner, 2026-12-15).** The server checks the staff member's status
  (`staff.status = 'ACTIVE'`, the `Staff::active()` scope) every time, not the app:
  - **At registration:** the staff picker in the app lists only Active staff, and the server
    refuses a save for anyone else ("This staff member is not active (Resigned). Faces can be
    registered only for active staff.").
  - **At attendance:** a scan that matches the Face ID of a staff member who is no longer Active
    marks nothing. The scan is saved as refused with the reason "not active", and the app shows
    "Not active: attendance not marked".
  - **Status change:** when a staff member leaves (Resigned, Retired, Terminated or any status
    off the roll), their Face ID is retired at once. On leave (ON_LEAVE) keeps the face, but
    its scans are refused as not active. If a staff member who left comes back, the face is registered again and a new version of the same Face
    ID is made.
- **Attendance only through a Face ID:**
  1. The scan's print is matched against the profiles.
  2. The best profile must pass the threshold, the margin over the next profile, and the
     2-of-3 photo support.
  3. Attendance is then marked for that profile's staff member.
  - Every scan saves the Face ID it matched, or none for a refused scan. The log shows exactly
    which registered face marked each day.
- **The result card in the app** shows the name, photo and Face ID ("Asha Verma · FID-0042 ·
  In 08:02"). The staff member's push carries the same ID.

## 5. Server changes (ERP)

| Change | Where |
|---|---|
| `staff_face_profiles` (staff_id unique, face_id `FID-nnnn`, version, registered_by/at, retired_at); `staff_face_templates.face_profile_id`; `staff_face_scans.face_profile_id` | migrations and live SQL |
| New model version `opencv-sface-1`, 128 numbers; prints stored per model as today | `FaceMatcher` (DIMS per model), `staff_face_templates.model_version` |
| SFace measure: cosine of the 128 numbers (SFace prints are centred, so cosine is right for them, unlike faceres) | `FaceMatcher` |
| Defaults for SFace: threshold 0.45, margin 0.08, second photo of the same person at least 0.36 | settings, a migration and live SQL |
| `staff_face_devices.kind` (phone / desktop), `approved_at`, `approved_by` | migration and live SQL |
| `/api/v1/face-desk/device`, `/scan`, `/staff`, `/enrol`, `/today`, `/check` (token, ability, approved device) | new controller over `FaceKioskService` |
| Desktops list with Approve and Stop on Face attendance QR | Livewire page |
| Phone browser kiosk switched off (page, routes, menu entry), phone devices refused | kiosk routes, `Menu.php` |

The pushes (staff and principal), My attendance, the Face attendance log and the daily jobs stay
as they are. They read the same `staff_face_scans` and `staff_attendances` rows.

**Everybody's face is registered again** with the new model. faceres prints cannot be compared
with SFace prints. The page lists who still has no SFace face.

## 6. Build steps and time

| Step | Days |
|---|---|
| Server: model version, SFace matcher, device approval, API, tests | 1.5 |
| App: camera, YuNet, MediaPipe blink, anti-spoof, SFace, attendance screen | 2 |
| App: sign in, approval wait, Register faces, Today, settings | 1 |
| Installer (PyInstaller + Inno Setup), a check on a clean Windows PC | 0.5 |
| Real tests with staff (look-alikes, glasses, poor light, photo on a phone) and tuning the threshold | 1 |
| **Total** | **about 6** |

## 7. Owner's decisions (2026-12-15)

1. **Python** app (PySide6 window, Windows installer).
2. **Both cameras:** a USB webcam or a phone as webcam (DroidCam / Iriun). The camera is picked
   in the app's Settings.
3. **The phone browser kiosk is switched off** once the desktop app is in use. Attendance by
   face comes only from approved desktops, so the "Phone kiosk / Desktop / Both" setting is not
   needed. The kiosk page and its routes are removed when the app goes live.

4. **Installer:** a setup .exe that installs on any Windows PC.
5. **The ERP address is locked** in the app. Changing it needs a super admin's email and
   password (contract section 6).

Go-ahead given 2026-12-15.
