# Hinglish help docs — how to write them

The chatbot answers in two languages: **English** and **Hinglish** (Hindi written in
Roman letters, simple, class-10 level). Its "how do I" answers are read straight from
the help docs: `docs/help/<name>.md` in English, and `docs/help/hinglish/<name>.md` in
Hinglish. This folder holds the Hinglish ones.

**The engine pairs the two files by position**, not by meaning: the first `##` section of
the Hinglish file is taken as the translation of the first `##` section of the English
file, the third numbered step as the translation of the third step, and so on. So the
structure must match exactly. When it does not, the engine does not guess — it answers
that article (or the whole file) in English. A broken structure never shows a wrong step;
it silently shows English instead, so check your file against the rules below.

## Rules

1. **Same file name** as the English doc: `docs/help/attendance.md` →
   `docs/help/hinglish/attendance.md`.
2. **Front matter unchanged.** Copy the block between the first two `---` lines exactly as it
   is — do not translate `title`, `keywords`, `abilities`, `screens` or `audience`. Keys,
   abilities and links are always read from the English doc.
3. **Same headings, same count, same order.** Every `#` and `##` heading of the English doc
   is there, in the same order, with its text translated. Do not add, merge, split or drop a
   `##` section.
4. **HTML comments stay exactly as they are**, in the same place: `<!-- ability: x -->`,
   `<!-- step-ability: x -->` and any other `<!-- ... -->`.
5. **Same numbered steps.** Inside each `##` section, the same number of numbered steps
   (`1.` `2.` …) in the same order, each translated. Sub-bullets under a step stay
   sub-bullets under that step (indented). If one step has a different count, that whole
   article falls back to English.
6. **Do not translate** (keep exactly as written): bold menu paths like
   **Academics → Students**, screen names, button and field names as they appear on screen
   (keep them in **bold** where the English has them), role names, codes, numbers, file
   names, URLs, and anything in `code`.
7. **Translate everything else** — paragraphs, bullets, table text cells, the
   "Things that go wrong" bullets — into simple Hinglish, polite form: *kholein*,
   *dabayein*, *bharein*, *chunein*, *dekhein*. Short sentences. **No Devanagari at all**,
   and no English sentence left untranslated.
8. **"Things that go wrong"** becomes **"Kya galat ho sakta hai"** — still a `##` heading, in
   the same position. Keep the same number of bullets (and table rows) in it: the tips are
   paired by position too.
9. **Tables**: keep the same rows and columns; translate the text cells, including the header
   row.

## Example

English (`docs/help/students.md`):

```markdown
## Add a new student

1. Open **Academics → Students** and press **Add student**.
2. Fill in the name and the class, then press **Save**. <!-- step-ability: students.view:add -->
```

Hinglish (`docs/help/hinglish/students.md`):

```markdown
## Naya student jodein

1. **Academics → Students** kholein aur **Add student** dabayein.
2. Naam aur class bharein, phir **Save** dabayein. <!-- step-ability: students.view:add -->
```

## Who reads which doc

A doc whose front matter says `audience: parent` (and nothing else) is a **parent** doc: a
parent's login sees only parent articles, and staff see only staff articles. Every other
doc is a staff doc. The Hinglish file copies the front matter, so it follows the English
doc's audience automatically.

## Checking your file

After saving, ask the chatbot (in the app, reply language Hinglish) the article's question.
If the steps come back in English, the structure does not match — compare the `##` count
and each section's numbered-step count with the English file.
