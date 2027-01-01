---
module: M01
title: School details and licence — what prints on every document
roles: [super_admin, admin, principal]
abilities: [settings.school]
screens:
  - /settings/school
  - /settings/licence
keywords:
  - school details
  - school name
  - school address
  - school profile
  - logo
  - change logo
  - remove logo
  - letterhead
  - print header
  - affiliation number
  - udise code
  - rte quota
  - rte percentage
  - rte 25
  - rte rate
  - government rate per child
  - rte ka rate kaise set kare
  - principal name
  - board
  - boards
  - multiple boards
  - more than one board
  - main board
  - boards this school offers
  - add a board
  - ek se zyada board
  - number prefix
  - admission number prefix
  - licence
  - license
  - licence expiry
  - renew licence
  - licence file
  - installation key
  - modules
  - check now
  - database backup
  - download backup
  - sql backup
  - backup kaise le
  - media server
  - cloudflare r2
  - cloudinary
  - gallery photo size
  - gallery video size
  - video upload limit
  - school ka naam badlo
  - logo kaise lagaye
  - logo badlo
  - letterhead kaise lagaye
  - licence kab khatam
  - licence renew kaise kare
audience: office, principal
---

# School details and licence

**System → School details** holds the school's name, board, numbers, address
and logo. They print on every marksheet, transfer certificate, receipt and ID
card, so a typo here is a typo on a legal document.

**System → Licence** shows what the installed licence allows. Whoever can open
School details can open it too.

Admin and principal have both by default.

## Change the school's details

<!-- ability: settings.school:edit -->

1. Go to **System → School details**.
2. Under **Identity**, fill in or correct:
   - **School name** — printed exactly as typed, capitals included.
   - **School code** — your own internal code, if you use one.
   - **Main board** — chosen from the school's list. It sets report cards,
     TCs and the board rules.
   - **Number prefix** — letters and digits only, at most 10. The helper under
     it shows what numbers will look like, for example admission number
     *SPH-00001*, staff code *SPH-MEM-00001*, Parent ID *SPH-PAR-00001*.
   - **Affiliation number** — the CBSE affiliation or ICSE school code.
   - **UDISE code** — 11 digits.
   - **Principal** — the name that signs the transfer certificate.
   - **Established** — the year.
3. Under **RTE**: **RTE quota (%)** and **Government rate per child** — see
   *Set the RTE quota and the government's rate* below.
4. Under **Contact**: **Phone**, **Email**, **Website** (with https://).
5. Under **Address**: **Street address**, **State**, **District**, **City /
   town**, **PIN code** (6 digits). It prints on the letterhead of every
   document.
6. Press **Save details** — at the top or the bottom of the page.

The **Number prefix** is used for numbers given from then on. Numbers already
given to students, staff and families keep the form they were given in.

## Set the RTE quota and the government's rate

<!-- ability: settings.school:edit -->

Which instalments the government pays is marked for each RTE student on the
rows of **Collect fees** (see *Mark what the government pays (RTE)* in the
Collect fees guide). Here you set the seats kept for RTE and how much the
government pays a child in a year.

1. Go to **System → School details**, card **RTE**.
2. Type the percentage in **RTE quota (%)** — the share of entry-class seats
   kept for RTE admissions: 25 under the RTE Act unless your state sets
   another figure (one decimal allowed, for example 12.5). The admission
   form's RTE tick box then reads, for example, *Admission under RTE 20%
   quota*.
3. Check the session named under **Government rate per child (₹ / year)** —
   the rate is for the session open in the header (for example *For
   2026-27*). Change the session in the header first to set another year's.
4. Type the **Government rate per child** in rupees a year. Leave it blank if
   the whole of the ticked instalments is claimed.
5. Press **Save details**.
6. Students already marked: ask for `fees:rte-sync` to be run to work their
   claims out again at the new rate (or save their RTE fees again on Collect
   fees).

When the government's rate is less than a child's ticked instalments, the
claim stops at the rate (spent in instalment order) and the rest is given up
by the school, shown as an *RTE: government rate below fee* concession —
never asked of the parent. The entries in Accounts follow.

## Choose the boards this school offers

<!-- ability: settings.school:edit -->

A school that teaches more than one board (say CBSE and ICSE) ticks each of
them here. A student's **Board** on the admission form then offers only these.

1. Go to **System → School details**, card **Identity**.
2. Under **Boards this school offers**, tick every board the school teaches.
   The **Main board** is always ticked and marked **Main** — it cannot be
   unticked, because it sets report cards, TCs and the board rules.
3. Press **Save details**.

Choosing a different **Main board** ticks it for you; the old one stays
ticked until you untick it.

A board cannot be unticked while students are still on it. The page says how
many, for example *12 students are on ICSE — move them first.* Change those
students' **Board** on **Students → Edit**, then untick it.

## Change the logo

<!-- ability: settings.school:edit -->

1. Go to **System → School details**, card **Logo**.
2. Choose the image file (JPG, PNG, WebP and the like, under 4 MB). A square or
   wide image works best.
3. A preview marked **After save** appears beside the current one. Press
   **Discard** if it is the wrong file.
4. Press **Save details**. The new logo is used at once — in the sidebar, on
   the sign-in screen and on documents made after this.

To take the logo off, press **Remove logo** and confirm with **Remove logo**.
The school's initial is shown in its place. <!-- step-ability: settings.school:delete -->

## Add a print header (letterhead)

<!-- ability: settings.school:edit -->

A print header is a wide image with your logo, name, address and contact laid
out the way you like. It goes at the top of everything the school downloads
or prints:

- exam papers — report cards, marks sheets, tabulation, admit cards
- the fee receipt (both copies on one sheet), the LWTC receipt and the
  instalment statement
- certificates — TC and character certificate — and the admission form
- reports — fee concession, TC fee adjustment, late library books, the visitor
  register, stock reports, Accounts reports, vouchers, the bank statement
  match (BRS) and donation receipts
- shop and store papers — purchase orders, stock slips and sale receipts
- payslips, and pages printed from the browser (fee chart, library reports,
  seat plan)

On a fee receipt the header is kept short, so two copies still fit on one A4
sheet. If your school's accounts have more than one company and a company has
its **own letterhead**, that company's papers print its own name and address
instead of this image.

Without a print header, the header is made from the details above —
**Printed now** shows what is used today. **See a sample** opens an example.

1. Go to **System → School details**, card **Print header (letterhead)**.
2. Choose the image (PNG or JPG, under 6 MB; best about 2000 × 300 pixels, on
   white).
3. Check the **After save** preview, or press **Discard**.
4. Press **Save details**.

To go back to the header made from the details, press **Remove print header**
and confirm. <!-- step-ability: settings.school:delete -->

## Set the Gallery's file sizes and media server

Super admin only.

1. Go to **System → School details**, card **Gallery files**.
2. Type **Biggest photo (MB)** and **Biggest video (MB)**. They start at 2 and
   5. The most is 10 and 50, or less if your web hosting allows less.
3. In **Keep new files on**, choose **This server**, **Cloudflare R2** or
   **Cloudinary**.
4. For a media server, fill in its details:
   - **Cloudflare R2** — Account ID, Bucket name, Access Key ID, Secret Access
     Key and the bucket's Public address. Public access must be on for the
     bucket, and the API token needs *Object Read & Write*.
   - **Cloudinary** — Cloud name, API key and API secret.
5. Press **Check and save**. The ERP sends a small test picture, opens it and
   deletes it. If something is wrong it says what, and saves nothing.

New Gallery photos and MP4 videos then go to the media server. Files already
in the Gallery stay where they are and keep working. A saved secret is never
shown again; leave its box empty to keep it.

## Save a backup of the database every day

Only the super admin sees this card.

1. Go to **System → School details**, card **Auto backup**.
2. Tick **Auto backup on**, choose the **Backup time** and how many days to
   **keep backups for**, and press **Save**.
3. Every day after that time the ERP saves all its data as a **.zip** file on
   the server. Files older than the days you chose are deleted; the newest one
   always stays.
4. To make one at once, press **Backup now** and wait for *Backup saved*.
5. Under **Backups on this server**, press **Download** to save a file on your
   computer, or **Delete** to remove it.

The backup starts with the first visit to the ERP after its time. If nobody
opens the ERP at night, it runs with the first visit in the morning; the cron
link under **Background work** makes it run on time.

Photos and uploaded documents are not in the backup. The files hold every
record of the school, so keep a downloaded copy in a safe place.

To put a backup back, open the .zip: each .sql file in it is imported into its
own database in phpMyAdmin. This replaces the data that is there now, so ask
Schoolopedia first.

## See the licence

1. Go to **System → Licence**.
2. The four figures on top show the **Status** (Active, or Not active with the
   reason; *Ending soon* when the end is near), **Valid until** with the days
   left, **Students** — active students against the licence limit — and how
   many **Modules** are on.
3. **Modules** lists each part of the ERP as **On** or **Off**. A module that
   is off disappears from the menu, its pages and the mobile app for everybody.
4. **Details** shows who it is licensed to, when it was issued, when it was
   last confirmed with Schoolopedia, the support contact and any message from
   Schoolopedia.
5. Press **Check now** to ask the licence server again straight away.

The licence itself cannot be changed by the school — only replaced with a new
file from Schoolopedia.

## Renew the licence or move to a new web address

1. Go to **System → Licence**, card **Licence file**.
2. Press **Copy** beside the **Installation key** and send the key to
   Schoolopedia. A new web address has a new key and needs a new file.
3. When the new licence file (ending in **.lic**) arrives, press **Choose
   file** and pick it.
4. Press **Upload licence file**. A message confirms it: *Licence activated for
   … until …*.

## Things that go wrong

- **"The RTE quota is between 1 and 100%."** — type a number from 1 to 100,
  with at most one decimal place.
- **"Type the government’s rate per child in rupees, or leave it blank for no
  limit."** — type digits only (commas are fine), or clear the box.
- **"That rate is more than any school fee. Check the figure."** — the rate is
  rupees a year per child; check for an extra zero.
- **"A UDISE code is 11 digits."** / a PIN code error — type the full number,
  digits only.
- **"Use letters and digits only — the hyphen is added for you."** — remove the
  hyphen or space from **Number prefix**.
- **"A school cannot have been established in the future."** — check the
  **Established** year.
- **"The logo must be under 4 MB."** / **"The print header must be under 6
  MB."** — use a smaller image.
- **"The backup stopped: …"** — the server stopped part way, often because its
  disk is full. Delete old backups, then press **Backup now** again.
- **The fields are greyed out and there is no Save button** — your role can
  only view School details. Ask the admin.
- **"12 students are on ICSE — move them first."** — those students are still
  on that board. Edit each student's **Board**, then untick it again.
- **The board or state I need is not in the list** — it is added on **System →
  Master lists** (see master-lists.md).
- **"This licence file was made for a different installation or web address."**
  — send the key shown on the Licence page to Schoolopedia for a new file.
- **"This licence file ended on …"** — the file is old. Ask Schoolopedia for a
  renewed one.
- **"This licence file was not issued by Schoolopedia or has been changed…"** —
  upload the file exactly as you received it; do not open and save it.
- **"Choose the licence file: its name ends in .lic."** — you picked another
  file.
- **"The licence server could not be reached. The last answer still stands."**
  — try **Check now** later; nothing changes meanwhile.
- **A menu entry has disappeared for everyone** — its module may be **Off** in
  the licence. Check **System → Licence → Modules** and contact Schoolopedia.
