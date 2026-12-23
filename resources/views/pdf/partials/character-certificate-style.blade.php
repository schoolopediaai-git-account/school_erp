{{--
    The look of a character certificate (M14-04), shared by the PDF and the
    on-screen preview so the two cannot drift. Print units only (mm, pt): the
    preview draws the same A4 page and scales it to fit its box.
--}}
<style>
    .ccx { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; color: #1f2328; background: #ffffff; line-height: 1.35; text-align: left; font-variant-numeric: lining-nums; }
    .ccx table { width: 100%; border-collapse: collapse; }
    .ccx td { vertical-align: top; }

    /* A sheet of A4 on screen, margins and all - paper is white in a dark theme too. */
    .ccx-paper { box-sizing: border-box; width: 210mm; padding: 10mm; background: #ffffff; }

    /* The page inside the A4 margins, 190 x 277 mm: content box, so the PDF
       renderer (which reads box-sizing its own way) and the browser agree -
       256 mm tall plus 16 mm of padding and the border leaves room to spare. */
    .ccx-frame { box-sizing: content-box; min-height: 256mm; padding: 8mm 11mm; }
    .ccx-border-single { border: 1pt solid #1f2328; }
    .ccx-border-double { border: 3.5pt double #1f2328; }
    .ccx-border-thick { border: 3pt solid #1f2328; }

    /* Paper with the letterhead already printed on it: leave its room. */
    .ccx-blank-head { height: 34mm; }

    .ccx-meta { margin-top: 3mm; font-size: 9.5pt; color: #3a4048; }
    .ccx-meta b { color: #1f2328; }

    .ccx-title { margin: 7mm 0 8mm; text-align: center; font-weight: bold; letter-spacing: .12em; text-decoration: underline; }

    .ccx-photo { float: right; width: 28mm; height: 34mm; margin: 0 0 4mm 6mm; border: .75pt solid #5f6770; text-align: center; font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 7pt; color: #8a9097; }
    .ccx-photo img { width: 100%; height: 100%; }
    .ccx-photo span { display: block; padding-top: 14mm; }

    .ccx-text p { margin: 0 0 5mm; text-align: justify; line-height: 1.75; }
    .ccx-text b { font-weight: bold; }

    .ccx-place { margin-top: 12mm; font-size: 10.5pt; line-height: 1.7; }

    .ccx-sign { margin-top: 16mm; }
    .ccx-sign td { width: 50%; font-size: 10pt; }
    .ccx-sign .ccx-sig { display: inline-block; min-width: 52mm; text-align: center; }
    .ccx-sign .ccx-sig-image { height: 16mm; }
    .ccx-sign .ccx-sig-image img { max-height: 16mm; max-width: 52mm; }
    .ccx-sign .ccx-rule { border-top: .75pt solid #1f2328; padding-top: 1.5mm; }

    .ccx-small { font-size: 11pt; }
    .ccx-small .ccx-title { font-size: 15pt; }
    .ccx-normal { font-size: 12.5pt; }
    .ccx-normal .ccx-title { font-size: 17pt; }
    .ccx-large { font-size: 14pt; }
    .ccx-large .ccx-title { font-size: 19pt; }
</style>
