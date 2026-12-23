# Cron ke bina roz ke kaam (web scheduler) — plan

> Status: **built** (2026-11-10). Live: web-scheduler-update.sql. Owner: "jisme bhi cron job lagana hai lagado, but code base pe — mere pass only FTP hai".
> Saath mein: docs/design/appointments-plan.md §6.3 (appointment reminder) isi pe chalega.

---

## 1. Ek line mein

Live host pe sirf FTP hai — cron / SSH / worker nahi. Queue pehle se web requests se chalti hai (`WebQueueRunner`),
par `routes/console.php` ke **roz ke kaam** (`Schedule::...dailyAt`) live pe **kabhi nahi chalte**.
Ek **WebScheduleRunner** banega: koi bhi page / API request aaye, response jaane ke baad dekhe "aaj ka koi kaam
baaki hai jiska time nikal gaya?" → use queue pe daal de → queue wahi web runner chala dega.

---

## 2. Abhi kaun se kaam cron pe hain (aur live pe ruke hue hain)

| Kaam | Time | Kya karta hai | Live pe abhi |
|---|---|---|---|
| `fees:assign` | 01:00 | Aaj jude students ko fee lagana | **nahi chalta** |
| `fees:accrue` | 01:10 (assign ke baad) | Late fine, concession gap post | **nahi chalta** |
| `RefreshExamResults` | 02:00 | Exam summary dobara banana | **nahi chalta** |
| `ReportFileService::prune` | 01:30 | Hafte purani report files hatana | **nahi chalta** |
| `library:overdue-check` | 07:00 | Librarian ko late books | **nahi chalta** |
| `accounts:recurring-due` | 08:00 | Aaj ke monthly expense ka bell | **nahi chalta** |
| `enquiries:remind` | 08:00 | Aaj ke follow up ka bell | **nahi chalta** |
| `appointments:remind` (naya) | 07:00 | Aaj ki appointment ka parent ko push | — |
| queue `queue:work` | har minute | — | web se chal rahi (koi badlav nahi) |

Sab kaam pehle se **idempotent** hain (do baar chale to ek hi baar asar) — isliye "der se chalna" safe hai.

---

## 3. Kaise chalega

1. **Ek hi list:** sab roz ke kaam ek jagah (`App\Support\Schedule\DailyTasks`): naam, kab se (time, Asia/Kolkata),
   kya chalana hai (job), aur kis ke baad (fees:accrue → fees:assign ke baad). `routes/console.php` bhi isi list se
   bane — taaki cron wale server pe bhi same kaam, do jagah likha na ho.
2. **Har request ke baad** (`DrainQueueAfterResponse` jaisa middleware, web + API dono):
   - cache flag `web-schedule:checked` (5 min) — har request pe DB na chhuye;
   - har kaam: time nikal gaya + aaj nahi chala → **queue pe dispatch**, aur `scheduled_runs` mein `ran_on = aaj` likho;
   - cache lock — ek saath do request ek hi kaam do baar na daalein.
3. Queue ko pehle se `WebQueueRunner` chala raha hai — bhaari kaam (fees) usi ke 30-sec ke hisaab se chalega.
4. Raat ke kaam (01:00, 02:00) asal mein **subah pehle login** pe chalenge — theek hai, sab idempotent.
   Fees ke liye order pakka: `fees:accrue` tabhi jab aaj ka `fees:assign` ho chuka.
5. **Chhoota din:** agar school 3 din band raha → kaam sirf ek baar chalega (aaj ke liye); fees ke dono kaam pehle se
   "jo chhoota wo pakad lo" karte hain.
6. Cron wale server pe bhi kuch nahi tootega: `scheduled_runs` dono dekhte hain, jo pehle chale wahi.

---

## 4. Table

| Table | Columns |
|---|---|
| `scheduled_runs` | name, ran_on (date), started_at, finished_at, status (queued / done / failed), message — unique (name, ran_on) |

- Live ke liye: migration + update SQL (CREATE TABLE).

## 5. Dikhega kahan

- Settings → System (admin only): "Daily tasks" chhoti table — har kaam ki aakhri baar kab chala, done / failed.
  Failed pe laravel.log ki line. *(Sawaal W1)*

## 6. Tests

- Time se pehle nahi chalta, baad mein ek hi baar chalta (do request = ek dispatch).
- accrue, assign se pehle nahi.
- Cron (`schedule:run`) aur web dono → ek hi baar.
- API request se bhi trigger.

## 7. Sawaal

| # | Sawaal | Default |
|---|---|---|
| W1 | Settings mein "Daily tasks" status table chahiye? | Haan, admin only |
| W2 | Raat ke fee kaam subah pehle login pe chalein (pehla user thoda ruk sakta hai? — nahi, response ke baad chalta hai) theek hai? | Haan |
