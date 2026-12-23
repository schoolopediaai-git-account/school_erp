---
module: M22
title: Content — changing the words on the screens
roles: [super_admin]
abilities: [settings.content]
screens:
  - /settings/content
keywords:
  - content
  - wording
  - reword
  - change label
  - rename label
  - change heading
  - change button text
  - words on screen
  - text on screen
  - spelling mistake
  - pencil
  - edit wording
  - use the original
  - shabd badalna
  - label badalna
  - naam badalna screen par
  - heading kaise badlein
  - spelling theek karni hai
audience: super admin
---

# Content — the words on the screens

Every heading, sentence, field label and button in the application can be
reworded by the **super admin**, without a programmer. A change reaches every
screen that says the same words — the same words on two screens are one entry.

Only the super admin can do this. The page and the pencil are not there for
anybody else, even if *Content* is ticked for their role on Permissions.

## Reword from the list

1. Go to **System → Content**. The three figures on top are **Strings** (every
   piece of text the application has), **In your words** (what the school has
   changed) and **Showing** (how many match your filters).
2. Find the words:
   - **Search** — type any word from the sentence; it searches inside the
     sentence, in the original words and in yours.
   - **Screen** — only the text found on one screen; *Every screen* for all.
   - Tick **Only what I have changed** to see the school's own wording
     (pressing **In your words** does the same).
3. Each row shows **What it says**, **Where** it appears (the first two screens,
   then *and n more screens*) and who changed it (**Changed by**). A reworded row
   also shows *Originally: …*.
4. Press **Reword** on the row. A box opens under it: **What this should say**.
5. Type the new words and press **Save**. **Never mind** closes the box without
   saving.

The message *Saved. Every screen that says this now says it your way.*
confirms it.

## Reword on the screen itself

1. Open the screen whose words you want to change.
2. Press the **pencil** in the top bar (*Edit the wording on this screen*). The
   page reloads, and a bar at the bottom says *Editing the wording. Click any
   heading, label or sentence to change it.*
3. Click the words. A small panel opens: **Reword this**, with the original
   words above the box.
4. Type the new words and press **Save** — the words change on the page at
   once. **Never mind** (or the Esc key) closes the panel.
5. Press the pencil again to stop editing. While it is on, clicking marked
   words opens the panel instead of doing what they normally do.

**See every string** in the bottom bar opens System → Content.

## Put the original words back

- On **System → Content**, press **Undo** on the row, or
- with the pencil on, click the words and press **Use the original**.

Saving words exactly the same as the original also counts as going back to
the original.

## Things that go wrong

- **"Has a filled-in part — keep the :word bits"** — the text has blanks the
  application fills in, such as *:name* or *:count*. Keep every *:word* exactly
  as it is, or the name or number will not appear. These texts cannot be
  clicked on the screen with the pencil; reword them from System → Content.
- **The words you want are not in the list** — the list is filled in from the
  application's screens and may not yet have a newly built screen. Open that
  screen, turn the pencil on and click the words: they are taken anyway.
- **Clicking the words does nothing with the pencil on** — the words may carry a
  filled-in part (see above), or the page was opened before the pencil was
  turned on; reload it.
- **"Only the super admin may change the wording."** — you are not signed in as
  the super admin.
- **"That could not be saved."** — the connection dropped or the server refused;
  try again.
- **The box says the wording is required** — an empty box cannot be saved. To
  go back to the original, use **Undo** instead. At most 2,000 characters.
- **The change shows everywhere, not just on one screen** — that is how it works:
  the same words are one entry. If one screen needs different words, ask for the
  screen itself to be changed.
- Every rewording is recorded on **System → Activity log** (search *Content* or
  the words).
