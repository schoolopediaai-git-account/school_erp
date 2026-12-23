---
module: SmartClass
title: Smart class — the E-library, its classes, books, chapters, topics and PDFs, flip books, games, settings and the report
roles: [super_admin, admin, principal, vice_principal, teacher, class_teacher, librarian]
abilities: [elibrary.view, elibrary.manage, elibrary.general, elibrary.reports, elibrary.settings, smartclass.subjects, games.view, games.manage, games.general, quiz.view]
screens:
  - /smart-class/elibrary
  - /smart-class/elibrary/manage
  - /smart-class/games
  - /smart-class/games/manage
  - /smart-class/quiz
  - /settings/elibrary
  - /reports/elibrary
keywords:
  - smart class
  - e-library
  - elibrary
  - e library
  - ebook
  - e-book
  - pdf
  - pdfs
  - upload pdf
  - chapter pdf
  - whole chapter
  - topic pdf
  - class books
  - class book
  - general books
  - general book
  - new book
  - add book
  - book logo
  - class subject
  - e-library class
  - general subject
  - e-library subject
  - novel
  - story book
  - who can read
  - pdf size
  - download pdf
  - print pdf
  - e-library report
  - games
  - game
  - manage games
  - upload game
  - game zip
  - preview game
  - claude.ai
  - quiz
  - coming soon
  - flip book
  - flip books
  - flip book zip
  - upload flip book zip
  - book zip
  - upload book zip
  - scanned book
  - check contents
  - add pages
audience: principal, office, teacher, library
---

# Smart class

**Smart class** is a group in the side menu for learning on a screen. It has
the **E-library** and **Games**. **Quiz** is shown too, marked **Coming soon**.

The **E-library** is a shelf of PDFs put up by the school: chapter notes,
worksheets, books, novels and story books. Teachers, students and parents open
them on the website or on the mobile app. Nothing is printed or handed out.

In the E-library everything is kept as **Book → Chapter → Topic**. A **book**
is a folder like *Mathematics* of *Class V*, or *Novel*. (Older help called it
a *subject*; it is the same thing.)

The pages are:

- **Smart class → E-library** — read the PDFs. Everybody with the E-library
  has it.
- **Smart class → Manage E-library** — add the E-library classes and their
  books, chapters and topics, and upload PDFs and flip books. The books are
  made here too; there is no separate page for them.
- **Smart class → Games** — the games students and parents play in the mobile
  app (it says **Coming soon** until the first game is there for you).
- **Smart class → Manage Games** — upload game zips made on claude.ai, check
  them with **Preview**, and switch them on or off.
- **Smart class → Quiz** — coming soon.
- **Settings → E-library settings** — how big a PDF or flip book can be, and
  download.
- **Reports → E-library report** — which PDFs were opened, and by whom.

Do things step by step: **add a class → add its books → add chapters and
topics → upload PDFs**.

## How Manage E-library is laid out

<!-- ability: smartclass.subjects -->

**Manage E-library** works like the folders on a computer. Every class,
book, chapter and topic is a **folder**; the PDFs are the **files** inside.

- **On a computer (a wide screen):** the folder tree is on the left. Press the
  small arrow beside a folder to open or close it; press the folder's name to
  see what is inside it on the right. Above the list are the **address bar**
  (*E-library › Class V › English › Ch 1 Grammar*; press any part to go back
  to it), the **↑** button (one folder up) and **Search folders**, which keeps
  only the folders whose name has the words you type. The buttons above the
  list change with the open folder: **New class**, **New book**, **New
  chapter**, **New topic**, **Upload PDF**, **Upload flip book zip**, **Edit**
  and **Remove**.
- **Keys in the tree:** **↑** and **↓** move, **→** opens a folder (or goes
  into it), **←** closes it (or goes to the folder above), **Enter** shows it.
- **On a phone or tablet:** the open folder's contents fill the screen. The
  **←** arrow goes one folder up; **Folders** brings up the whole tree to jump
  anywhere. The main button (**Upload PDF**, **New book** …) stays at the
  bottom of the screen.
- **The list:** folders first, then the PDFs and flip books. Each row has a
  **⋯** button with **Open**, **Edit**, **Move up**, **Move down**, **Hide
  from readers** (or **Show to readers**) and **Remove** — and **Replace
  file** on a PDF. **Hidden** beside a name means readers do not see it now.

The open folder is kept in the page's address, so a bookmark or the browser's
Back button brings you back to the same folder.

## What the E-library is

<!-- ability: elibrary.view -->

The E-library is the school's own shelf of PDFs. It has two tabs:

- **Class books:** Class → Book → Chapter → Topic → PDFs. A PDF sits on
  one **topic**, or on the **whole chapter**.
- **General books:** Book → (Chapter) → (Topic) → PDFs. Chapters and
  topics are optional here: a PDF can sit on the book itself, on a chapter or
  on a topic.

The E-library has **its own list of classes**, typed in on **Manage
E-library**. They are not the classes of Academics, and are not linked to
them. Everybody who can open the E-library — staff, parents and students —
sees **every** E-library class and picks one. What each person sees inside is
decided by the PDF's **Who can read it** ticks.

## E-library classes

<!-- ability: smartclass.subjects -->

1. Go to **Smart class → Manage E-library** and keep **Class books**.
2. Press **E-library** at the top of the tree, then **New class**. Type the
   class name — like *Class V* or *Nursery* — and save it.
3. **Move up** and **Move down** in a class's **⋯** menu change the order
   everybody sees the classes in.
4. **Edit** (in the **⋯** menu, or above the list when the class is open)
   changes its name. **Hide from readers** hides the class and everything in
   it for now; **Show to readers** shows it again.
5. **Remove** takes a class away. A class can be removed only when no book
   is left in it — till then you are told how many books to remove first.

The names are typed by hand, so they can be anything the school uses. Two
classes cannot have the same name.

## Class books and general books

<!-- ability: elibrary.view -->

There are two kinds of E-library book:

- A **class book** belongs to **one** E-library class and has chapters,
  like *Mathematics* of *Class V*. Mathematics of Class V and Mathematics of
  Class VI are two separate books, each with its own chapters.
- A **general book** has no class, like *Novel* or *Story book*. It may
  have chapters and topics, or none at all.

## Add a book to an E-library class

<!-- ability: smartclass.subjects -->

1. Go to **Smart class → Manage E-library**, keep **Class books**, and
   open the class (press its folder).
2. Press **New book**.
3. Type the **Book name**, like *Mathematics*. If you like, type a **Short
   name** (shown on small screens) and pick a **Colour** for its card.
   You can also choose a **Book logo** (JPG, PNG or WebP, up to 1 MB);
   without one, a book picture in the book's colour is shown. **Remove logo**
   in the **Edit** panel takes it off.
4. Keep **Show to readers** ticked. Untick it to hide the book for now.
5. Press **Add book**.

General books are added the same way on the **General books** tab — they
have no class.

**Edit** in a book's **⋯** menu changes it; **Move up** / **Move down**
move it. A book can be removed only when nothing is under it. Remove its
PDFs, flip books, topics and chapters first.

If you can change classes and books but not chapters, the tree stops at
the books and says so: chapters, topics and PDFs need *Manage E-library:
class books* (or *general books*).

## Add a chapter and its topics in the E-library

<!-- ability: elibrary.manage -->

1. Go to **Smart class → Manage E-library** and keep **Class books**.
2. Open the class, then the book (press their folders in the tree, or in
   the list).
3. Press **New chapter**. Type the **Chapter name** and, if you like, its
   **Number** (shown as "Ch 3"). Press **Save chapter**. The new chapter shows
   in the open book.
4. Open the chapter and press **New topic**. Type the **Topic name** and press
   **Save topic**. Add as many topics as the chapter needs.

Anyone with *Manage E-library: class books* manages **every** E-library
class — there is no "own classes" limit for teachers.

**Move up** and **Move down** in the **⋯** menu change the order readers
see. **Edit** changes a chapter or topic, and **Hide from readers** hides it
for now. A chapter or a topic can be removed only when nothing is left under
it.

## Upload PDFs to the E-library

<!-- ability: elibrary.manage -->

1. On **Smart class → Manage E-library**, open the folder the PDFs go in:
   a **topic**, or the **chapter** itself for a PDF of the full chapter.
   Readers see whole-chapter PDFs above the topics. The list shows what is
   already there — a chapter shows its topics first, then its own PDFs.
2. Press **Upload PDF**.
3. Choose the **PDF files**. You can choose several at once (up to 10). Each
   one can be as big as **Settings → E-library settings** allows.
4. Check the **Title** of each file. It starts as the file's name. **Take
   out** drops a file you chose by mistake.
5. If you like, type the **Author** and the **Language**, and add a **Cover
   photo** (JPG, PNG or WebP, up to 2 MB).
6. Tick **Who can read it**: **Staff**, **Parents** and **Students**. At least
   one.
7. Keep **Show to readers now** ticked, and press **Upload**.

Everybody who may read the new PDFs is told on the bell and on their phone —
by the **Who can read it** ticks, whatever class their own children are in.
Several PDFs uploaded together to one place send one message ("5 new PDFs
in …"). The person who uploaded is not told. A PDF uploaded with **Show to
readers now** unticked stays hidden, and nobody is told until it is switched
on.

## Upload a scanned book as a flip book (flip book zip)

<!-- ability: elibrary.manage -->

A scanned book (photos or scans of the pages) goes in as a **flip book zip**.
On the mobile app it reads as a **flip book** — the pages turn like a real
book, and its Contents page lets readers tap a chapter to jump to it. A flip
book does **not** open on the website; it shows there with a **Flip book**
mark and an **App only** badge.

1. On **Smart class → Manage E-library**, open the place the flip book goes:
   the **book** itself (a whole textbook), a **chapter**, or a **topic**.
2. Press **Upload flip book zip**.
3. Make the zip on claude.ai: press **Copy prompt**, paste it in a new chat,
   attach the scanned book, and download the zip Claude gives back. (Turn on
   code execution and file creation in claude.ai's settings first.)
4. Check the **Title**, **Author** and **Language** (filled from the zip),
   tick **Who can read it**, add a **Cover photo** if you like.
5. Choose the zip. It is checked first. If anything is wrong — for example a
   PDF inside the zip — a box in the middle of the screen says what, and
   nothing is uploaded.
6. The pages go up in small groups ("Page 40 / 150 uploaded"). If the
   internet stops, use **Continue upload** on the flip book and choose the
   same zip again — only the missing pages are sent.
7. **Check contents** opens: each line shows the page it opens and the
   chapter or topic it is linked to. Lines marked *Needs a look* must be
   fixed or ticked. If the book has no chapters yet, **Make chapters from
   contents** makes them from the flip book's contents.
8. Press **Save**. The flip book is shown in the app and readers are told
   ("New flip book in …").

Most pages in a flip book and the biggest page are set on **Settings →
E-library settings**. A flip book too big for one zip: upload part 1, then
**Add pages** on the flip book for part 2.

## Upload PDFs of a general book

<!-- ability: elibrary.general -->

1. Go to **Smart class → Manage E-library** and choose **General books**.
2. Open the book, like *Novel*. If you like, add **chapters** and
   **topics** under it with **New chapter** and **New topic** — they are
   optional.
3. Open the folder the PDFs go in: the **book** itself (its own PDFs are
   listed under its chapters), a **chapter**, or a **topic**. Press **Upload
   PDF** and follow the same steps as for a class book: the files, a title
   for each, who can read it, and **Upload**.

General books have no class, so everybody with the E-library sees them.
If **General books** is missing, your role does not have *Manage
E-library: general books* — usually the librarian and the principal do.

## Choose who can read a PDF

<!-- ability: elibrary.manage -->

Every PDF has three ticks under **Who can read it**:

- **Staff** — teachers and other staff who can open the E-library;
- **Parents** — on the mobile app;
- **Students** — on their own login.

Untick **Parents** and **Students** for a teacher's answer key: staff still
see it, nobody else does. To change the ticks later, press **Edit** on the
PDF and press **Save PDF**.

## Change, hide or replace an E-library PDF

<!-- ability: elibrary.manage -->

Each PDF on **Manage E-library** has a **⋯** button with:

- **Open** — the PDF, in a new tab (pressing its title does the same).
- **Edit** — change the title, author, language, cover photo and who can read
  it.
- **Replace file** — put up a corrected PDF. The title, cover and ticks stay
  the same, and nobody gets a message about it.
- **Hide from readers** — hide it without removing it. **Show to readers**
  shows it again.
- **Move up** / **Move down** — the order readers see.
- **Remove** — readers no longer see it. You are asked first.

## Read the E-library

<!-- ability: elibrary.view -->

1. Go to **Smart class → E-library**.
2. Choose **Class books** or **General books**.
3. For class books, choose a **Class** — every E-library class is in the
   list for everybody — then a book, a chapter and a topic. Whole-chapter
   PDFs come first, then each topic with its PDFs.
4. For general books, choose a book; if it has chapters and topics,
   choose them too.
5. Press **Read** to open a PDF. Use the page number and the zoom buttons to
   move around.

The **Search** box finds a PDF by a few letters of its title. **Download** and
**Print** show only when the school allows them. A flip book shows **App
only** — open it in the mobile app.

## E-library settings: PDF size and download

<!-- ability: elibrary.settings -->

1. Go to **Settings → E-library settings**.
2. **Biggest PDF (MB)** — how big one PDF can be. It starts at 20 MB. It can
   never be more than this website takes; the page says how much that is.
3. **Readers can download and print PDFs** — off at the start. When off, the
   **Download** and **Print** buttons are hidden.
4. Under **Uploading flip book zips**, **Biggest flip book page (KB)** and
   **Most pages in a flip book** set how big a flip book zip can be.
5. Press **Save settings**.

## E-library report: which PDFs were opened

<!-- ability: elibrary.reports -->

1. Go to **Reports → E-library report**.
2. Pick the **From** and **To** dates. You can also pick the **Kind of book**
   (class books or general books), an E-library class and a **Book**.
3. The top shows **PDFs opened**, **Times opened** and **People who opened**.
   The list shows each PDF, most opened first.
4. Click a PDF to see **who opened it**, how many times, when last, and
   whether on the **Web** or the **App**.

A person opening the same PDF again within 30 minutes is counted once.

## Games in Smart class

<!-- ability: games.view -->

**Games** are small learning games, one or more for a chapter or a topic, the
same way PDFs sit in the E-library. A game has three parts: **Learn**, then
the **Game**, then a short **Quiz**, with a score and stars at the end.

**Games play in the phone app only.** On the website, **Smart class → Games**
says so and lists the games you can play; it never plays them. It shows
**Coming soon** until the first game is there for you.

In the app: **Smart class → Games**, pick the class (or **General books**) and
the book, then tap a game. It fills the screen; **✕** closes it. The phone
needs the internet to play.

When a student finishes a game, the app sends the score and stars to the
school, so teachers can see them on **Reports → Game report**. Only a parent
playing for their child sends a score; staff scores are not kept.

## Upload a game zip

<!-- ability: games.manage -->

Games are made on **claude.ai** and uploaded on **Smart class → Manage
Games**. You need *Manage Games: class books* (games on class books) or
*Manage Games: general books* (games on general books), given on **Settings →
Permissions**.

1. Open **Smart class → Manage Games**. Pick **Class books** or **General
   books**, then the **Class** and the **Book**.
2. Press a chapter to open it. Under it you see **Whole chapter** and each
   topic, each with its games and an **Upload game** button. A general book
   also has **On the book itself**.
3. Press **Upload game** where the game should go. The **Upload games** panel
   opens.
4. Press **Copy prompt**. On claude.ai, start a new chat, paste the prompt and
   send it. The prompt already has the class, book, chapter and topic in it.
   Play the game there and ask Claude to change what you do not like.
5. Download the game as an **HTML file**. Put it in a **zip file** (on
   Windows: right-click the file → *Send to* → *Compressed (zipped) folder*),
   with any pictures or sounds it uses.
6. Back on the panel, choose the zip (up to **10 zips** at once). Each zip
   gets a **Name**, filled from the game's own title; change it if you like.
7. Optional: a **Cover picture** (JPG, PNG or WebP, up to 2 MB). Without one, a
   coloured tile with the name's first letters is shown.
8. Tick **Who can play it**: **Staff**, **Parents**, **Students**.
9. Press **Upload**. The ticked people of that class get a message in the app
   that a new game is there.

The biggest zip is shown on the page (**Biggest game zip**). The admin
changes it on **Settings → Games settings** (**Biggest game file (MB)**).

## What gets a game zip refused, and why

<!-- ability: games.manage -->

A game is a small program from outside the school, so every zip is checked
before it is kept: first in your browser as soon as you choose it, then again
on the server. If anything is wrong, **nothing is uploaded** and a box in the
middle of the screen names the file and the reason. Ask claude.ai to make the
game again without it (paste the reason into the chat).

A zip is refused when:

- it is not a zip, or is bigger than the limit;
- it does not have **exactly one HTML file** (none, or two or more);
- it has a file that is not a picture (PNG, JPG, WebP, GIF, SVG), a sound
  (MP3, OGG, WAV, M4A), CSS, JS, JSON or a font (WOFF, WOFF2) — for example a
  PDF, a second zip, or a program file such as `.php` or `.exe`;
- it has a hidden file (a name starting with a dot) or a strange folder name;
- it grows far too big when unzipped;
- the game tries to: talk to the internet, open other websites or windows,
  read or save data on the phone (cookies, saved logins, storage), use the
  camera, microphone, location or clipboard, ask for a password or have a
  form, open another page inside it, run hidden code, or load scripts from a
  site other than cdnjs, jsdelivr, unpkg or Google Fonts.

Junk that a Mac or Windows adds to a zip (`__MACOSX`, `.DS_Store`,
`Thumbs.db`) is skipped, not refused.

## Check a game with Preview

<!-- ability: games.manage -->

Press **Preview** on a game to play it in a panel on the website before
students see it. Only people who may manage the game have **Preview**. The
game runs in a closed box: it cannot see the website, your login or any
school data. When the game ends, the panel shows **Score: x / y, stars n**,
so you can check that the game reports its score. If nothing shows at the end,
the game does not report a score, and the Game report will say "No score from
this game" for it — ask claude.ai to add the `SchoolGame.finish` call from the
prompt.

## Change, switch off, move or remove a game

<!-- ability: games.manage -->

Each game in **Manage Games** has:

- **On / Off** — Off hides the game from players at once, without removing it.
  Switching a game on for the first time sends the "new game" message.
- **Preview** — play it here (see above).
- **⋯ menu** — **Edit** (name, who can play it, cover), **Replace file**
  (upload a new zip; the name and ticks stay, nobody gets a message), **Move
  up**, **Move down**.
- **Remove** (red) — asks first. Players no longer see the game; its scores
  stay in the **Game report** with the game named "(removed)".

## Quiz in Smart class

<!-- ability: quiz.view -->

**Quiz** is in the Smart class menu with a **Coming soon** mark. It will be a
separate quiz made in the ERP. Nothing needs to be set up for it today.

## The E-library on the mobile app

<!-- ability: elibrary.view -->

The mobile app has an **E-library** tab with the same PDFs as the website.
Staff, parents and students all choose from the same list of E-library
classes, or open **General books**.

In the app, PDFs and flip books turn page by page like a real book. A flip
book has a **Contents** page: tap a chapter to jump to it. A chapter or topic
linked to a flip book shows **Open in flip book**.

A new PDF comes as a phone message; tapping it opens that topic, chapter or
book. The app shows a PDF only to people its **Who can read it** ticks
allow.

## When something does not work

| What you see | Why, and what to do |
|---|---|
| "This game cannot be uploaded" | The box says which file and why. Ask claude.ai to make the game again without it, zip it again and upload. |
| No **Manage Games** in the menu | Your role does not have *Manage Games*. Ask the admin to tick it on **Settings → Permissions**. |
| No classes in the tree | No E-library class has been added yet. Add one on **Manage E-library → Class books** with **New class**. |
| "No book in this class yet" | No book has been added to this E-library class. Add it on **Manage E-library** with **New book**. |
| No **New class** or **New book** button | Your role does not have *Manage E-library: classes and books*. Ask the admin. |
| No **Remove** button in an **Edit** panel | Something is still under it — the panel says what. Remove that first. |
| "… is not a PDF. Only PDF files can be uploaded." | Save the file as PDF first, then upload it. |
| "… is 25 MB. A PDF can be at most 20 MB." | Make the PDF smaller, or ask the admin to raise **Biggest PDF (MB)** on **Settings → E-library settings**. |
| "… did not upload. It may be too big for this website." | The file is above what the website takes. Choose a smaller file. |
| "This chapter still has … Remove them first." | Remove the chapter's PDFs, flip books and topics first, then the chapter. |
| A parent cannot see a PDF | Check that **Parents** is ticked under **Who can read it**, and that the PDF, its book and its class are switched on. |
| No **Download** button | The school has turned it off on **Settings → E-library settings**. |
| A flip book does not open on the website | Flip books are read in the mobile app only (**App only**). |
