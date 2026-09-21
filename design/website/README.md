# School website templates

Three static HTML design templates for the school's public website, made for client approval. Each template has the same **Home**, **About** and **Contact** pages, with **exactly the same content**. Only the design changes. The point is to show that whatever the office manages in the Website CMS (M26) will fit any template the school picks.

Open `index.html` in a browser. It shows all three templates side by side and links to every page. No server is needed. Fonts come from Google Fonts, so the pages look right only when you are online.

| | Template | Look |
|---|---|---|
| `template-1/` | **Heritage** | Copper and coffee brown, square corners, Geist + Geist Mono. Follows the ERP's own design (`design/reference/`) |
| `template-2/` | **Campus** | Navy, royal blue and sunshine yellow, rounded cards, pill buttons, Plus Jakarta Sans |
| `template-3/` | **Horizon** | Dark slate and emerald, Inter Tight + Inter, grid-line backgrounds, glass cards, tabbed academics, docs-style About page |

Heritage also has `credits.html`, which lists the photo licences. All three templates link to it.

## Heritage: the full website

`template-1/` has every page in `WEBSITE_PLAN.md` §2, not just Home, About and Contact. Open `template-1/sitemap.html` for a list of all of them. The files are flat, and each name follows its URL in the plan: `/about/history` is `about-history.html`, `/policies/privacy` is `policy-privacy.html`, and so on. A `{slug}` page has one sample: `news-article.html`, `event-detail.html`, `gallery-album.html` and `career-detail.html`.

| Group | Pages |
|---|---|
| About | `about`, `about-history`, `about-vision-mission`, `about-principal`, `about-management`, `mission` |
| Academics | `academics`, `academics-curriculum`, `academics-assessment`, `academics-calendar` |
| Admissions | `admissions`, `admissions-process`, `admissions-fees`, `admissions-faq`, `admissions-enquiry`, `apply`, `apply-status` |
| Student life | `student-life`, `facilities`, `faculty`, `achievements` |
| News & events | `news`, `news-article`, `events`, `event-detail`, `notices`, `gallery`, `gallery-album` |
| Records | `mandatory-disclosure`, `tc-verification`, `alumni`, `careers`, `career-detail` |
| Policies | `policies`, `policy-privacy`, `policy-terms`, `policy-refund`, `policy-child-safeguarding`, `policy-photo-consent`, `policy-cookies` |
| Utility | `contact`, `search`, `404`, `maintenance`, `sitemap`, `credits` |

Every page has the same header: the crest and school name on the left, and on the right a utility row (phone, email, contact, fees, login, search) over a menu row. The menu row has five groups, and each opens a full-width mega panel. To add a page, add it to its group in the panel. The menu row does not grow. The utility row folds away and the crest shrinks once the page scrolls. Below 1280 px the menu becomes a drawer. Every page also has the same footer. When you change the header, drawer or footer, change them on every page. A few pages have a small inline script at the bottom for widgets that only they use: the subject picker, the calendar filter, the age calculator, the application wizard, status and TC lookups, the notice search, the gallery lightbox and site search. Like the enquiry form, all of these are front-end mock-ups with no backend.

## Structure

| Path | What it is |
|---|---|
| `index.html` | The template chooser for the client review |
| `template-N/*.html` | The pages. Plain HTML: edit them directly |
| `src/template-N.css` | Tailwind 4 source for each template (theme colours, fonts, components) |
| `src/motion.css` | Scroll reveals and animations shared by templates 2 and 3. Template 1 has its own copy in its source |
| `assets/css/template-N.css` | Compiled, minified CSS. Do not edit |
| `assets/js/main.js` | Shared by all templates: menu, scroll reveal, split headings, counters, parallax, testimonial slider, tabs, FAQ, map loading and form validation |
| `assets/img/` | Photos in two widths (800 and 1600), as WebP and JPEG. `credits.json` lists each licence |
| `assets/previews/` | Screenshots used on the chooser page |

## Rebuild the CSS

Run this after changing a template's HTML or its CSS source:

```sh
cd design/website
npx @tailwindcss/cli@4 -i src/template-1.css -o assets/css/template-1.css --minify
npx @tailwindcss/cli@4 -i src/template-2.css -o assets/css/template-2.css --minify
npx @tailwindcss/cli@4 -i src/template-3.css -o assets/css/template-3.css --minify
```

The server caches CSS and JS for a year (root `.htaccess`, `mod_expires`). Heritage pages therefore link to `template-1.css?v=…` and `main.js?v=…`. After changing either file, bump that `v` value on every page, and in the chooser's `index.html`, before you upload. Otherwise visitors keep seeing the old file.

Tailwind only generates the classes it finds in that template's HTML and in `main.js`. A class that exists only in another template will not work.

## How a template plugs into `main.js`

`main.js` has no styling of its own. A template connects to it only through these attributes and state classes, so any new template that uses them gets the same behaviour:

- **Header and menu:** `[data-header]` gets `.is-scrolled` once the page scrolls. `[data-menu]` starts with `translate-x-full`, and `[data-menu-toggle]` opens and closes it.
- **Reveals:**
  - `.reveal`, `.curtain` and `[data-split]` get `.is-in` when they scroll into view.
  - `[data-stagger]` reveals its children one after another.
- **Counters and parallax:**
  - `[data-count]` and `[data-suffix]` count a figure up.
  - `[data-parallax]` moves a background photo with the scroll.
- **Slider:** `[data-slider]` contains `[data-slide]`, `[data-dot]`, `[data-prev]` and `[data-next]`. The active dot gets `aria-current="true"`.
- **Tabs, FAQ and map:**
  - `[data-tabs]` uses `role="tab"` and `role="tabpanel"`.
  - `[data-accordion]` wraps `<details>` elements.
  - `[data-map]` holds the map embed URL and loads it when its button is clicked.
- **Popup notice:** `[data-popup="notice-id"]` starts `hidden` and wraps a `role="dialog"`. It opens after `data-popup-delay` ms (default 800), once per browser session. `[data-popup-close]` closes it, and so do a click on the backdrop and Esc. If `[data-popup-never]` is ticked, that notice id never shows again in that browser. Give each new notice a new id so visitors see it. While open, the popup gets `.is-open`. Heritage shows it on every page except `apply`, `404` and `maintenance`.
- **Announcement bar:** `[data-announce]` is removed when its `[data-announce-close]` is clicked.
- **Form:** `[data-form="#success-id"]` with fields named `name`, `phone`, `email`, `subject`, `message` and `consent`. Each field has a matching `[data-error-for]` element.

## Placeholder content

Everything school-specific is a placeholder until the school sends the real details (`WEBSITE_PLAN.md` §9). This includes the name, history, people, phone numbers, emails, address, affiliation number and figures.

The photos are openly licensed images from Wikimedia Commons and should be replaced with the school's own. Photos of children need the school's photo-consent policy.

The enquiry form has no backend yet. It validates the fields and then shows the thank-you message.

## Motion and accessibility

- Every template respects the visitor's reduced-motion setting, and every element is shown when JavaScript is off.
- All three work at 360, 390, 768, 1024 and 1440 px without sideways scrolling.
- Phones get a fixed call / WhatsApp / apply bar.
