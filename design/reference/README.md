# Design reference

Source: <https://insidedigit.com/schoolpedia-theme-3/> — the client's chosen reference (ADR-016). Colour **and** layout come from here.

Captured 2026-09-09. `css/` holds the reference's own stylesheets verbatim; `index.html` is the page markup.

> The site returns **403 to a plain curl**. Fetch it with full browser headers (`User-Agent`, `Accept`, `Sec-Fetch-*`), or it will look like the page does not exist.

**Read `css/tokens.css` before touching a colour.** It is the reference's own single source of truth and it is commented — it explains not just the values but why each one exists and what it may be used for.

---

## The system, in short

| | Value |
|---|---|
| **Type** | `Geist` (sans) and `Geist Mono`. **No serif anywhere.** Headings are sans, weight 500, tight tracking |
| **Page ground** | `#FAF9F5` paper — warm off-white, never pure white |
| **Sunk surfaces** | `#EFEEEA` sand · `#F7F6F2` paper-cool · `#F0E9DC` sand-warm · `#FFFFFF` the one pure white, for lifted cards |
| **Dark panels** | `#191918` — a warm **near-black**, not brown |
| **Action colour** | `#9F6104` copper (fill, white text 5.0:1) · `#7D4E03` copper-deep (hover, and copper text on paper) |
| **Amber** | `#F9A321` — decorative only. White on it is 1.94:1, so it never carries text |
| **Stone** | `#67665F` secondary text and hairlines |
| **Lines** | `#D3CEC6` line · `#E9E6DF` soft · `#BAB9AD` strong |
| **Radius** | **0.** Sharp rectangles only, everywhere |
| **Shadow** | **One** in the whole system — `--shadow-navbar`, for the sticky navbar. Nothing else casts one |
| **Gradients** | **They exist**, within the brand hue only — `--gradient-brand`, `--gradient-dark`, `--gradient-tint`, `--gradient-band`. On bars, rules and full panels; never behind body copy, never on a button |
| **Container** | `1280px`, gutter `24px`, navbar `64px` |
| **Buttons** | Mono uppercase 14px / `0.04em`, height 48px (36px small), copper fill + 1px copper border, icon pushed right by `space-between` |
| **Inputs** | Underlined — `border-bottom: 1px solid` line-strong, transparent background, **20px sans weight 500**. Focus turns the underline copper |
| **Field labels** | Mono **10px**, `0.1em` tracking, uppercase, stone |
| **Cards** | Sand fill, **`border-top: 3px`** in a brand colour, no other border. Hover lifts `translateY(-3px)` and warms the fill. Across a row of four the top border steps amber → copper → stone → ink, positionally |

## Where this repo diverged, and was corrected

The first build was made from `PROJECT_PLAN.md`'s written description of the reference rather than from the reference itself, and both were wrong in the same places:

| | Was built / written | Reference actually says |
|---|---|---|
| Dark panels | dark brown `#3a2614`, ramp `#4a3018 → #221507` | warm near-black `#191918`, `--gradient-dark` `#26241f → #100f0e` |
| Headings | serif display face | `Geist` sans, weight 500 |
| Gradients | "none anywhere" | four, within the brand hue |
| Copper | `#a3592a` | `#9F6104`, with `#7D4E03` for text and hover |
| Amber | absent | `#F9A321`, decorative only |
| Cards | 1px border all round | sand fill + 3px copper top border |

ADR-016 was corrected against this capture. **If the plan and this folder disagree, this folder wins** — it is the reference; the plan is a description of it.

---

## Deliberate overrides — do not "correct" these back

The reference is the default, not a contract. Where the client has asked for something different, it is recorded in `PROJECT_PLAN.md` → ADR-016 → **Deliberate overrides**, and the repo is right and this folder is not.

| Token | Reference says | The build uses | Why |
|---|---|---|---|
| `--color-surface-dark` | `#191918` warm near-black | **`#362419` dark coffee brown** | Client asked for it directly, 2026-09-09. Contrast holds: `ink-invert` 14.0:1, `ink-invert-muted` 7.5:1 |
| `--gradient-dark` | `#26241f → #100f0e` | **`#43301f → #1f1309`** | Coffee ramp to match the override above |

Anything diverging from this folder that is **not** in that ADR list is a bug. Anything in it is a decision.
