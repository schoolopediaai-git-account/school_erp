---
module: M18
title: Library — setting it up, books, members, giving and taking back books, late books, fines and counting the books
roles: [super_admin, admin, principal, librarian, teacher, class_teacher]
abilities: [library.counter, library.books, library.members, library.overdue, library.reports, library.setup, library.class-late, library.own]
screens:
  - /library/counter
  - /library/books
  - /library/books/import
  - /library/members
  - /library/overdue
  - /library/overdue/my-class
  - /library/mine
  - /library/reports
  - /library/setup
keywords:
  - library
  - librarian
  - book
  - books
  - give book
  - issue book
  - lend book
  - return book
  - take back book
  - give more days
  - renew book
  - book number
  - accession number
  - barcode sticker
  - book sticker
  - import books
  - books from excel
  - library member
  - library card
  - stop from taking books
  - block member
  - late books
  - overdue books
  - remind the parent
  - library reminder
  - library fine
  - late fine
  - remove fine
  - waive library fine
  - lost book
  - damaged book
  - count the books
  - stock check
  - library report
  - who took which book
  - issue register
  - book dena
  - book wapas lena
  - kitab issue kaise kare
  - kitab wapas kaise le
  - library kaise banaye
  - book kaise jode
  - late book list
  - library fine maaf
audience: library
---

# Library

The library has its own group in the side menu:

- **Library → Give / take back books** — give a book to a student or staff
  member, and take it back. This is the page you use all day.
- **Library → Books** — every book, its copies, book numbers and stickers.
- **Library → Members** — who can take books, and stopping someone from taking
  books.
- **Library → Late books** — books that did not come back on time, and
  reminders to parents.
- **Library → Reports** — the book list, who took which book, lost and damaged
  books, fines, and counting the books.
- **Library → Library setup** — the libraries themselves (for the admin and the
  principal).

A school can have one library or two (for example *Primary Library* and
*Senior Library*). A librarian sees only the libraries they are added to. If
you work in two, a **Library: …** button at the top of every library page lets
you change between them. With one library, the button does not show.

There is no separate library card. A student's **admission number** is their
library number, and a staff member's **employee code** is theirs. The barcode
on the school **ID card** works as the library card — scan it on the Give /
take back books page.

Do things in this order: **add the library → add the books → make the students
members** (often this happens by itself) → **give books**.

## Set up a library

<!-- ability: library.setup -->

1. Go to **Library → Library setup** and press **Add library**.
2. Type the **Library name** — any name the school uses, like *Main Library*.
3. Type the **Short code** — a letter or two. *P* gives book numbers P-0001,
   P-0002 and so on. Two libraries need two different codes.
4. Tick the **Classes** this library is for. A class can be in one library
   only. A class that is already in the other library shows *In …*. **Tick all
   classes not in a library** ticks every free class.
5. Tick the **Librarians**. They see only this library. If one person looks
   after both libraries, tick them in both.
6. Fill in the **Rules for taking books**: how many days a book can be kept,
   how many books a student and a staff member can take, after how many days a
   late book turns red (**Mark a book very late after (days)**), and how many
   times a book can be given more days (type 0 for never).
7. Choose **Who can take books**:
   - **Every student of these classes can take books** — when ticked, nobody
     has to sign up, new admissions too. When unticked, you add students and
     staff on the Members page.
   - **Staff can take books too** — all staff when the box above is ticked,
     otherwise only the staff you add on the Members page.
   - **Don't give a new book while one is late** — when unticked, the page only
     shows a warning.
8. Tick **Charge a fine when a book is late** only if the school charges fines
   (see *Late fines* below).
9. Press **Save library**.

A class that is not in any library shows under **Not in any library** on the
setup page. Unticking **In use** stops the library from being used, but keeps
its books and records. A library that still has books cannot be removed —
untick **In use** instead.

## Add a book

<!-- ability: library.books:add -->

1. Go to **Library → Books** and press **Add book**.
2. Only the **Title** is needed. You can add the author, publisher, category,
   language, ISBN, **Shelf** (*Shelf 2* or *R-3*) and **Price** (used if the
   book is lost) when you have them.
3. Type **How many copies**. Each copy gets its own book number for its
   sticker. To keep the numbers from your old register, type them in **Your
   own book numbers**, with commas between them. If you leave it empty, the
   copies are numbered for you from the next free number.
4. Press **Add book** at the bottom. The book opens, with its copies listed.

To add more copies later, open the book and press **Add copies**. A book number
is never used twice — not even after its copy is removed.

## Add books from Excel

<!-- ability: library.books:add -->

1. Go to **Library → Books** and press **Add books from Excel**.
2. Press **Download the sample file**. Its columns are Title, Author, Publisher,
   Edition, Year, Category, Language, ISBN, Copies, Shelf, Price and Book
   number. Only Title is needed. If Copies is empty, it means 1. If Book number
   is empty, the numbers are given for you.
3. Type in your books (or paste your old list into it) and save the file.
4. Choose **Which library the books go into** (only if you work in two), choose
   the file and press **Check the file**.
5. Every line is checked first — nothing is saved yet. You see how many lines
   are fine, how many books are new, how many copies there are in all, and the
   **Lines with mistakes**. Each mistake is told in plain words, with its line
   number.
6. A category or language that is not on your lists shows **Add “…” to the
   list** (and *Did you mean …?* when it looks like a spelling mistake).
7. Press **Save**, and say yes. The books are saved in the background, a
   hundred lines at a time — you can leave the page. The list of files added
   before shows how far it has got.
8. **Download rows not imported (Excel)** gives you the lines with mistakes
   as an Excel file, with the same columns as your sheet and one more at the
   end, **Why not imported**. Fix the lines in that file and upload it here
   again — the last column is not read.

If a book is already in the library — same ISBN, or same title and author — the
new copies are added to it. You do not get the same book twice.

## Print book-number stickers

<!-- ability: library.books -->

1. Go to **Library → Books** and press **Print stickers**.
2. Choose which copies: **Copies added today**, **A range of book numbers**
   (for example P-0010 to P-0050), or the books you ticked on the list.
3. **Start at sticker number** — 1 for a new sheet. If 5 stickers on the sheet
   are already used, start at 6.
4. Press the button to open the sheet, and print it at actual size on an A4
   sheet of 24 labels (3 across, 8 down, 70 × 37 mm). Plain paper works too:
   cut along the dotted lines.

Each sticker has the book number as a barcode, the title and the library's
name. A barcode scanner types the number in for you. Without a scanner, type
the number yourself.

## Mark a copy lost, damaged or removed from library

<!-- ability: library.books:edit -->

1. Go to **Library → Books** and open the book (**Edit**).
2. Under the copies, press **Mark** on the copy and choose **Mark as lost**,
   **Mark as damaged**, **Remove from library (keep record)** (old, not used
   any more) or **Put back on the shelf** (found or repaired).

If the copy is given out to someone, take it back first on **Give / take back
books**. **Remove** deletes a copy for good. To keep it on record but not use
it, choose **Remove from library (keep record)** instead.

## Make students and staff members

<!-- ability: library.members:add -->

If **Every student of these classes can take books** is ticked in Library setup
(the usual choice), there is nothing to do. Every student of the library's
classes can take books, new admissions too. So can every working staff member,
when **Staff can take books too** is ticked.

When it is not ticked, **Library → Members** lists the members only. To add
more:

1. Go to **Library → Members**, choose **Students** or **Staff**, and press
   **Add member**. Those who are not members yet show: students with their
   class, roll number and father's name, staff with their code and post.
2. Search a name or number. For students you can also pick a **Class** and
   **Section**.
3. Press **Add** on one person. Or select several (**Select all** takes the
   whole filtered list) and press the button at the bottom, which says how
   many.

You can also make one person a member on the Give / take back books page. When
you find them, the page asks *… is not a member yet. Make them a member now?*
Press **Yes, make a member**.

When a student moves up to a class in the other library, they become a member
of that library by themselves. A book they still have from the old library
stays on the old library's list until it comes back.

## Stop someone from taking books

<!-- ability: library.members:edit -->

1. Go to **Library → Members** and find the student or staff member.
2. Press **Stop from taking books**, type why (it shows on the Give / take back
   books page, for example *Tore two books*) and press **Yes, stop**.
3. To let them take books again, press the button to allow them again.

Someone who is **Stopped from taking books** cannot be given any book. Books
they already have can still be taken back.

## Give a book

<!-- ability: library.counter:add -->

Students and staff are kept separate, each on its own tab at the top of the
page: **Students** and **Staff**. Under the giving part, each side has its own
list of the books that are given out now.

1. Go to **Library → Give / take back books** and choose **Students** or
   **Staff**.
2. **Step 1.** Scan the ID card, or type part of the name. The admission number
   works for a student, the employee code for staff. After two letters the
   matching names drop down under the box; pick one. Or pick a student from a
   **Class** and **Section**, or a staff member by
   **Department**, **Designation** or **Role**. **Clear** empties the choice. Their
   photo and the books they have now appear.
3. **Step 2 — add the books.** Scan the book's sticker, or type the book number
   or part of the book name, and press **Add**. To give several books, add them
   one after another.
4. Check **Return by** — it is filled in from the library's rules. You can
   change it.
5. Press the give button. It counts the books for you (*Give 1 book*, *Give 3
   books*).

The page stops you, in plain words, when the copy is already given out to
someone, when it belongs to the other library, or when the person is stopped
from taking books. If the person already has as many books as allowed, it asks
**Why give more books than allowed?** — type the reason and give the book. A
late book shows a warning. The page refuses only if the library is set to give
no new book while one is late.

## Take a book back

<!-- ability: library.counter:edit -->

1. Go to **Library → Give / take back books** and choose **Students** or
   **Staff**. The list **Books given to students** (or **Books given to
   staff**) shows every book that is out, the last one given on top.
2. Find the book. Type the book number, the book name, or the person's name or
   number in **Find a book to take back**, and the list gets shorter. A scanned
   book number opens the book at once.
3. Press **Take back** on its row. A pop-up shows who has the book, since when,
   and how many days late it is.
4. **Returned on** is today. If the book came back on an earlier day, pick that
   day; the late days and the fine are counted up to it.
5. You can type a **Note**, such as *Page 12 is torn*. It is optional, and shows
   with the book in **Library → Reports**. If the book is late, write the reason
   here.
6. Press **Take back** in the pop-up (or press Enter), then scan the next book.
   **Cancel** closes it and changes nothing.

If the book is late and the library charges fines, the fine shows in the pop-up
before you take the book back, and it is added when you do.

## Give more days

<!-- ability: library.counter:renew -->

1. On **Library → Give / take back books**, find the book in the list of books
   given out.
2. On its row, press **More** and choose **Give more days**. The same button is
   under **Books they have now** when you have picked the student or staff
   member.

The new return date is today plus the library's days. A book can be given more
days only as many times as Library setup allows.

## A book came back damaged, or was lost

<!-- ability: library.counter:edit -->

1. On **Library → Give / take back books**, press **Take back** on the book's
   row.
2. Under **How is the book?**, choose **Damaged** or **Lost**.
3. If the library charges fines, the charge is filled in from the book's
   price. Change it, or type 0 to charge nothing.
4. Press **Mark damaged** or **Mark lost**.

A damaged book stays off the shelf until it is repaired and put back on the
shelf from **Library → Books**. A lost book cannot be given to anyone until it
is found and put back on the shelf.

## Delete a wrong entry

<!-- ability: library.counter:delete -->

Gave the book to the wrong student, or scanned the wrong book?

1. On **Library → Give / take back books**, find the book in the list of books
   given out.
2. On its row, press **More** and choose **Wrong entry — delete**. Type **What
   was wrong?** (*Wrong student*) and say yes.

The entry is kept, marked as a mistake, and the book goes back on the shelf.
The librarian can do this within 24 hours. After that, only the admin can.

## Late books and reminding the parent

<!-- ability: library.overdue -->

1. Go to **Library → Late books**. Every book that did not come back by its
   return date is listed: the student or staff member, the phone number to
   ring, the class, the book and how many days late it is. **Yellow** means
   late. **Red** means very late — 30 days or more (the library can change
   this number). The colour always comes with words, so you never have to
   guess from the colour.
2. Make the list shorter with **Class**, then **Section**, **Search**, and
   **Show** (all late books, or only the very late ones).
3. **Excel** downloads the list. **Print** gives a PDF you can hand to the
   class teacher.

To remind the parents: <!-- step-ability: library.overdue:edit -->

1. Press **Remind the parent** on one book. Or tick several books and press
   **Remind parents of selected books**. Or press **Remind parents of all**.
2. Press **Yes, remind**. The parent gets a message in the app and in the bell.
   If a staff member has the book, they get the message themselves.

Nobody is reminded twice for the same book on the same day. A parent who has
no app login cannot get the message — the page tells you, so you can phone
them instead.

Every morning the librarian also gets one message (in the bell) saying how many
of the library's books are very late.

## Late books of my class (class teachers)

<!-- ability: library.class-late -->

A class teacher can see the late library books of their own class. They can
only look; they cannot change anything.

1. Go to **Library → Late books of my class**.
2. The list shows only the students of the sections you are class teacher of
   this year. If your classes are in two libraries, choose the **Library** at
   the top.
3. **Excel** and **Print** give you the list. The librarian reminds the
   parents, not this page.

Class teachers are set on **Academics → Class teachers**. A teacher who is not
the class teacher of any section sees *No class of your own*.

## My library books (staff)

<!-- ability: library.own -->

A member of staff who is a library member can see the books they have taken.

1. Go to **Library → My library books**. On the mobile app, tap **Library
   Books**.
2. Each book shows the day it was given and the day to return it. A late book
   says how many days late it is.
3. This page is only to look at. To return a book or get more days, go to the
   library.

The page and the app button show only to library members. The librarian adds
members on **Library → Members**. Parents see the button on the app only for a
child who is a library member.

To switch it off for a role, go to **Settings → Permissions** and take off **My
library books** (staff) or **Library books** (parents, on the **Mobile app**
tab).

## The library on the dashboard

<!-- ability: dashboard.library -->

The librarian's dashboard has a **Library** box for their library:

- Books given today, books returned today, and books given out right now.
- **Late** (red means very late) — press **Remind the parents** to open the
  late books list.
- **Books** and **Members** — copies in the library, and how many students and
  staff can take books.
- A chart of books given and returned this month, day by day (**Show as
  table** for the numbers).
- Books to come back today, the most read books, and the classes that read
  most this year.

## Library reports

<!-- ability: library.reports -->

1. Go to **Library → Reports** and choose a report:
   - **Book list** — every book with its category, shelf, copies and where
     they are (on the shelf, given out, lost, damaged)
   - **Who took which book** — books given and returned between two dates, by
     class or by student
   - **One student's books** — every book one student (or staff member) has
     taken
   - **Who had this book** — everyone who has had one book
   - **Lost and damaged books** — with the price of each book
   - **Fines** — fine amount, paid, fine removed and still to pay
   - **Count the books (stock check)** — see below
2. Pick the filters and dates, then press **Excel** or **Print**.

## Late fines

<!-- ability: library.setup -->

Fines are **off** unless the school turns them on.

1. On **Library → Library setup**, open the library (**Edit**).
2. Tick **Charge a fine when a book is late**, and fill in **Late fine per day
   (₹)** and **Most late fine for one book (₹)** (leave it empty for no limit).
3. Press **Save changes**.

How a fine works:

- A late fine is worked out when the book is taken back: days late × fine per
  day, never more than the most fine for one book.
- A lost or damaged book can have a fine too — the book's price, or what you
  type on the Give / take back books page.
- A **student's** fine is added to their **fee bill** as a *Library fine* line.
  The parent pays it with the fees on **Student fees → Collect fees**. The
  librarian keeps no cash. <!-- step-ability: fees.collect -->
- **Staff** do not have a fee bill, so they pay their fines in cash at the
  library. Mark it **Paid in cash** on the Give / take back books page.

To remove a fine: <!-- step-ability: library.counter:fine -->

1. On **Library → Give / take back books**, find the student or staff member.
   Their unpaid fines show under **Fines to pay**.
2. Press **Remove fine**, type why, and say yes.

A removed student fine comes off the fee bill, and the reason is kept with it.
The **Fines** report shows each fine, what was paid, what was removed and what
is still to pay.

## Count the books (stock check, end of the year)

<!-- ability: library.books:edit -->

Counting the books finds the books that should be on the shelves but are not.

1. Go to **Library → Reports** and choose **Count the books (stock check)**.
2. Press **Start counting the books**.
3. Scan every book on the shelves, one after another (or type the book number
   and press **Add**). The box clears itself after each scan.
4. You can stop any time and carry on tomorrow from where you left off. Every
   scan is saved.
5. **Not found on the shelf** lists the books that should be on the shelf but
   have not been scanned yet. Books given out are not counted.
6. When you are done, press **Finish the count**. You can mark the books not
   found as lost (**Mark lost and finish**), or choose **Finish, do not mark
   them lost**.

## Things that go wrong

- **"There is no library for you yet."** — you are not added to any library.
  Ask the admin to tick you as a librarian on **Library → Library setup**.
- **No Library group in the menu** — your role has no library page, or the
  school's licence does not include the library. Ask the admin
  (**Settings → Permissions**).
- **"… is already in … A class can be in one library only."** when saving a
  library — untick that class in the other library first.
- **"Another library already uses this code."** — each library needs its own
  short code for book numbers (*P* and *S*, for example).
- **"Nobody found for …"** — try part of the name, or the admission number or
  employee code.
- **"… is not a member yet."** — press **Yes, make a member**, or make the
  whole class members on **Library → Members**.
- **"… is stopped from taking books: …"** — someone stopped this person on the
  Members page, for the reason shown. Allow them again there if they may take
  books.
- **"Book … is with … since …"** — that copy is already given out. Take it back
  first, or give another copy.
- **"Book … belongs to … Library."** — the book is from the other library.
  Change the library at the top of the page (if you look after both), or send
  the book there.
- **"Book … is marked lost / damaged / removed from library."** — if it is
  back, put it back on the shelf from **Library → Books** first.
- **"… can take … books at a time."** — the person already has as many books
  as allowed. Type a reason to give one more.
- **"No new book is given while one is late."** — the person has a late book,
  and the library is set to stop giving books. Take the late book back first.
- **"Already given more days … times."** — the book must come back to the
  library. It cannot get more days again.
- **"This entry is more than a day old. Ask the admin to delete it."** — after
  24 hours, only the admin can delete a wrong entry.
- **"No book with number … is given out."** — the book is not given out (it
  may already be back), or the number is typed wrong.
- **"Book number … is already used for …"** — every copy needs its own number.
  Choose another number, or leave it empty to get one given for you.
- **An Excel line says a category is not on the list** — press **Add “…” to the
  list**, or fix the spelling in the file and upload it again.
- **"Only the librarian can count the books."** — ask the admin to give you
  Edit on Books (**Settings → Permissions**).
- **The scanner does not read an ID card or sticker** — print at actual size
  (100 %) on a good printer. You can always type the number printed under the
  barcode.
