Please turn the scanned book I have attached into one zip file for my school's E-library.
Use code execution to do the work, and give me the zip as a file to download.

## What the zip must hold — nothing else

```
book.zip
├── book.json
├── cover.webp          (optional: the front cover)
└── pages/
    ├── 0001.webp
    ├── 0002.webp
    └── …
```

- No other file and no other folder. No PDF, no text file, no "__MACOSX" folder, no hidden files.
- Every page of the book is one WebP image in `pages/`, in reading order, starting at the very first page
  of the attachment (the cover counts as page 1 if it is in the attachment).
- Names are four digits: `0001.webp`, `0002.webp`, `0003.webp` … with no number missing and no number twice.
- Each image is at most **1600 px wide** (keep the shape; never make a small page bigger), WebP **quality 80**.
  Each image must be a real WebP file, not a PNG or JPEG renamed to `.webp`.
- Each image should stay under 1 MB. If one is bigger, lower its quality a little until it fits.
- `cover.webp` (optional): the front cover, made the same way.

## book.json

```json
{
  "format": "school-erp-book",
  "version": 1,
  "title": "Maths — Class 5",
  "author": "",
  "language": "English",
  "contents_pages": [3, 4],
  "contents": [
    { "title": "Chapter 1 — Numbers", "printed_page": "1", "page": 7, "level": 1 },
    { "title": "1.1 Place value", "printed_page": "2", "page": 8, "level": 2 }
  ]
}
```

- `format` is exactly `"school-erp-book"` and `version` is exactly `1` (a number).
- `title`, `author`, `language`: from the book's cover or first pages. Leave `author` as `""` if it is not printed.
- `contents_pages`: the image numbers (the `NNNN` of `pages/NNNN.webp`) of the book's own contents page(s)
  ("Contents", "Index", "विषय सूची" …). Use `[]` if the book has no contents page.
- `contents`: every line of the contents page(s), in the same order, with:
  - `title` — the line exactly as printed (keep the chapter number in it, like "Chapter 3 — Fractions" or "3.2 Adding fractions");
  - `printed_page` — the page number printed beside the line in the book, as text (`"12"`, `"iv"`);
  - `page` — the **image number** where that page really is. This is usually NOT the same as the printed
    number, because the cover and first pages are not numbered. Work it out by **reading the page numbers
    printed on the page images** (top or bottom corner) and finding the image that shows that printed number.
    Check a few lines at the start, the middle and the end.
  - `level` — `1` for a chapter (or unit / lesson), `2` for a part under it.
- Every `page` must be between 1 and the last image number.

## Before you give me the zip

1. List the zip and confirm it holds only `book.json`, the optional `cover.webp` and `pages/0001.webp` … with no gaps.
2. Open `book.json` again and confirm it is valid JSON with the fields above.
3. Tell me how many pages there are and how many contents lines you found.

---

## Help for the teacher (do not paste this part)

- On claude.ai open **Settings → Capabilities** and turn on **Code execution and file creation**. Without it
  Claude cannot make the zip.
- Attach the scanned book (a PDF or the photos of the pages), paste everything above the line, and send.
- Download the zip Claude makes, then use **Upload book zip** in Manage E-library and pick that zip.
- A very big book may not fit in one chat. Then ask Claude for **part 1** (for example pages 1 to 150) in one
  chat and **part 2** in a new chat — each part numbered from `0001.webp` again, with only its own contents
  lines. Upload part 1 with **Upload book zip**, then use **Add pages** on the book for part 2.
