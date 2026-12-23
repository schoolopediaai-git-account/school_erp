{{--
    Printable view (PrintablePdf::printView): the page size and margins the
    browser prints with, and on screen the report as a sheet of paper. The
    bar's script rewrites #pv-page when a choice changes.
    $paper, $orientation, $margin, $papers, $margins, $original.
--}}
@php
    if ($paper === 'original') {
        [$w, $h] = $original ?? [210, 297];
    } else {
        [, $w, $h] = $papers[$paper];
    }
    if (($orientation === 'landscape') !== ($w > $h)) {
        [$w, $h] = [$h, $w];
    }
    $mm = $margins[$margin][1];
    // On screen the sheet is padded as the paper's margin: the one picked, else the report's own.
    $pad = $mm ?? $own ?? 10;
@endphp
<style id="pv-page">
    @page { size: {{ $w }}mm {{ $h }}mm;{!! $mm !== null ? ' margin: '.$mm.'mm;' : '' !!} }
    @media screen {
        html { background: #e9e3d7 !important; }
        body { box-sizing: border-box !important; width: {{ $w }}mm !important; min-height: {{ $h }}mm;
               margin: 72px auto 24px !important; padding: {{ $pad }}mm !important;
               background: #fff !important; box-shadow: 0 1px 8px rgba(0, 0, 0, .25); }
    }
</style>
{{-- The ERP's own two fonts and colours, so the bar looks like every other page (app.css tokens). --}}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans:wght@400;500;600&family=Poppins:wght@500;600&display=swap" rel="stylesheet">
<style>
    /* A letterhead printed at the top of every page shows once on screen, as in the old ERP's print preview. */
    @media screen { .pv-print-only { display: none !important; } }
    @media print { .pv-bar { display: none !important; } {!! \App\Support\Printing\PrintablePdf::SCREEN_ONLY !!} }
    .pv-bar { --copper: #9f6104; --copper-deep: #7d4e03; --ink: #191918; --muted: #67665f; --line: #d3cec6; --line-strong: #bab9ad;
              --surface: #faf8f3; --tint: #f3e8d4;
              position: fixed; top: 0; left: 0; right: 0; z-index: 9999; display: flex; flex-wrap: wrap; align-items: flex-end;
              gap: 10px; padding: 12px 24px; background: var(--surface); color: var(--ink);
              border-bottom: 1px solid var(--line); box-shadow: 0 6px 16px -10px rgba(25, 25, 24, .35);
              font: 14px/1.4 'Noto Sans', Arial, sans-serif; text-align: left; }
    .pv-bar * { box-sizing: border-box; }
    .pv-bar .pv-head { flex-basis: 100%; display: flex; align-items: center; gap: 12px; }
    .pv-bar .pv-choices { flex-basis: 100%; display: flex; flex-wrap: wrap; align-items: flex-end; gap: 10px 16px;
                          padding-top: 10px; border-top: 1px solid var(--line); }
    .pv-bar .pv-toggle { margin-left: 4px; gap: 8px; }
    .pv-bar .pv-toggle:hover, .pv-bar .pv-toggle[aria-expanded="true"] { background: var(--tint); border-color: var(--copper); color: var(--copper-deep); }
    .pv-bar .pv-chevron { width: 7px; height: 7px; border-right: 1.5px solid currentColor; border-bottom: 1.5px solid currentColor;
                          transform: translateY(-2px) rotate(45deg); transition: transform .15s; }
    .pv-bar .pv-toggle[aria-expanded="true"] .pv-chevron { transform: translateY(2px) rotate(-135deg); }
    .pv-bar .pv-summary { margin-right: auto; color: var(--muted); font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
    .pv-bar .pv-more[hidden] { display: none; }
    .pv-bar .pv-more { flex-basis: 100%; }
    .pv-bar .pv-hint { display: block; margin-top: 8px; }
    .pv-bar .pv-title { min-width: 0; max-width: 40ch; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
                        font: 600 16px/1.3 'Poppins', 'Noto Sans', Arial, sans-serif; color: var(--ink); }
    /* Each choice: its name small above it, as the ERP's form fields. */
    .pv-bar label, .pv-bar .pv-field { display: flex; flex-direction: column; gap: 4px; font: 500 11px/1.2 'Poppins', 'Noto Sans', Arial, sans-serif;
                    letter-spacing: .06em; text-transform: uppercase; color: var(--muted); }
    .pv-bar select { font: 400 14px/1.2 'Noto Sans', Arial, sans-serif; letter-spacing: 0; text-transform: none; color: var(--ink);
                     background: #fff; border: 1px solid var(--line-strong); border-radius: 0; height: 36px; padding: 0 8px; min-width: 120px; }
    .pv-bar select:focus-visible, .pv-bar .pv-btn:focus-visible, .pv-bar .pv-zoom button:focus-visible { outline: 2px solid var(--copper); outline-offset: 2px; }
    .pv-bar .pv-btn { display: inline-flex; align-items: center; height: 36px; padding: 0 16px; border: 1px solid var(--line-strong); border-radius: 0;
                      font: 500 13px/1 'Poppins', 'Noto Sans', Arial, sans-serif; letter-spacing: .04em; text-transform: uppercase;
                      text-decoration: none; white-space: nowrap; cursor: pointer; background: transparent; color: var(--ink);
                      transition: background-color .15s, border-color .15s, color .15s; }
    .pv-bar .pv-print:hover { background: var(--tint); border-color: var(--copper); color: var(--copper-deep); }
    .pv-bar .pv-pdf { background: var(--copper); border-color: var(--copper); color: #faf9f5; }
    .pv-bar .pv-pdf:hover { background: var(--copper-deep); border-color: var(--copper-deep); }
    .pv-bar .pv-excel { border-color: var(--copper); color: var(--copper-deep); }
    .pv-bar .pv-excel:hover { background: var(--tint); border-color: var(--copper-deep); }
    .pv-bar .pv-actions { display: flex; gap: 8px; flex-shrink: 0; }
    .pv-bar .pv-zoom { display: flex; align-items: center; }
    .pv-bar .pv-zoom button { width: 36px; height: 36px; border: 1px solid var(--line-strong); border-radius: 0; background: #fff; color: var(--ink);
                              font: 500 18px/1 'Noto Sans', Arial, sans-serif; cursor: pointer; }
    .pv-bar .pv-zoom button:hover { background: var(--tint); border-color: var(--copper); color: var(--copper-deep); }
    .pv-bar .pv-zoom select { min-width: 0; width: 104px; border-left: 0; border-right: 0; }
    .pv-bar .pv-hint { flex-basis: 100%; color: var(--muted); font-size: 13px; }
    /* Text sizes: one chip per size the page uses. */
    .pv-bar .pv-sizes { margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--line); }
    .pv-bar .pv-sizes-head { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    .pv-bar .pv-sizes-note { color: var(--muted); font-size: 13px; margin-right: auto; }
    .pv-bar .pv-sizes-reset { height: 30px; padding: 0 12px; font-size: 12px; }
    .pv-bar .pv-sizes-reset:hover { background: var(--tint); border-color: var(--copper); color: var(--copper-deep); }
    .pv-bar .pv-sizes-list { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; max-height: 132px; overflow-y: auto; }
    .pv-bar .pv-size { display: inline-flex; align-items: center; gap: 8px; padding: 3px 8px 3px 10px; background: #fff; border: 1px solid var(--line-strong); }
    .pv-bar .pv-size:hover { border-color: var(--copper); }
    .pv-bar .pv-size.is-changed { background: var(--tint); border-color: var(--copper); }
    .pv-bar .pv-size-aa { width: 30px; text-align: center; line-height: 1; color: var(--ink); }
    .pv-bar .pv-size-from { font-weight: 600; font-size: 13px; white-space: nowrap; cursor: default; }
    .pv-bar .pv-size-to { min-width: 0; padding: 0 6px; font-size: 13px; color: var(--copper-deep); white-space: nowrap; }
    .pv-bar .pv-size-to { min-width: 56px; text-align: center; }
    .pv-bar .pv-size .pv-zoom button { width: 28px; height: 28px; font-size: 16px; }
    .pv-bar .pv-size-uses { color: var(--muted); font-size: 12px; white-space: nowrap; }
    .pv-bar .pv-bold { width: 30px; height: 28px; margin-left: 4px; border: 1px solid var(--line-strong); background: #fff; color: var(--ink);
                       font: 700 14px/1 'Noto Sans', Arial, sans-serif; cursor: pointer; }
    .pv-bar .pv-bold:hover { border-color: var(--copper); color: var(--copper-deep); }
    .pv-bar .pv-bold[aria-pressed="true"] { background: var(--copper); border-color: var(--copper); color: #faf9f5; }
    .pv-bar .pv-save-row { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-top: 10px; padding-top: 10px; border-top: 1px solid var(--line); }
    .pv-bar .pv-save { border-color: var(--copper); color: var(--copper-deep); }
    .pv-bar .pv-save:hover { background: var(--tint); }
    .pv-bar .pv-save:disabled { opacity: .6; cursor: wait; }
    .pv-bar .pv-save-note { color: var(--muted); font-size: 13px; }
    .pv-bar .pv-save-note.is-dirty { color: var(--copper-deep); }
    .pv-bar .pv-save-note.is-saved { color: #2f6b3a; }
    .pv-bar .pv-save-note.is-error { color: #a3341f; }
    /* Where a pointed-at size is used, on the sheet only. */
    @media screen { .pv-mark { outline: 2px solid #9f6104 !important; outline-offset: 1px; background-color: rgba(243, 232, 212, .7) !important; } }
</style>
