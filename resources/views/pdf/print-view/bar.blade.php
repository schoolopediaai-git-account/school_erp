{{--
    Printable view bar: paper, orientation and margins, then Print (the
    browser's own print, where "Save as PDF" works too) or Download PDF (the
    server's PDF on the same choices). Hidden when printing.
    Sections (each part of the report bigger, smaller or bold on its own -
    PrintLook, ?look=) and Table lines change the report itself - on
    screen, when printed and in the PDF. "Save for this report" keeps every
    choice for the school (PrintSettingController): everyone who opens the
    report starts from them.
    $title, $url, $query, $paper, $orientation, $margin, $papers, $margins, $original,
    $look, $lines, $lineWidths, $reportKey, $isSaved.
--}}
<div class="pv-bar" id="pv-bar">
    {{-- Row 1: the report's name, its three buttons on the right. Row 2: the
         choices, folded away until "Page settings" opens them, so the bar
         takes one line and the report is seen without scrolling. --}}
    <div class="pv-head">
        <span class="pv-title">{{ $title }}</span>
        <button type="button" class="pv-btn pv-toggle" id="pv-toggle" aria-expanded="false" aria-controls="pv-more">
            {{ __('Page settings') }} <span class="pv-chevron" aria-hidden="true"></span>
        </button>
        <span class="pv-summary" id="pv-summary"></span>
        <span class="pv-actions">
            {{-- Back to the page the report was opened from (owner, 2026-12-22). --}}
            <button type="button" class="pv-btn pv-close" id="pv-close" data-home="{{ url('/') }}">{{ __('Close') }}</button>
            <button type="button" class="pv-btn pv-print" onclick="window.print()">{{ __('Print') }}</button>
            <a class="pv-btn pv-excel" id="pv-excel" href="#">{{ __('Download Excel') }}</a>
            <a class="pv-btn pv-pdf" id="pv-pdf" href="#">{{ __('Download PDF') }}</a>
        </span>
    </div>

    <div class="pv-more" id="pv-more" hidden>
    <div class="pv-choices">

    <label>{{ __('Paper') }}
        <select id="pv-paper">
            @if ($paper === 'original' || $original !== null)
                <option value="original" @selected($paper === 'original')>
                    {{ $original ? __('As designed (:w × :h mm)', ['w' => $original[0], 'h' => $original[1]]) : __('As designed') }}
                </option>
            @endif
            @foreach ($papers as $key => [$label, $w, $h])
                <option value="{{ $key }}" data-w="{{ $w }}" data-h="{{ $h }}" @selected($paper === $key)>{{ __($label) }}</option>
            @endforeach
        </select>
    </label>

    <label>{{ __('Orientation') }}
        <select id="pv-orientation">
            <option value="portrait" @selected($orientation === 'portrait')>{{ __('Portrait') }}</option>
            <option value="landscape" @selected($orientation === 'landscape')>{{ __('Landscape') }}</option>
        </select>
    </label>

    <label>{{ __('Margins') }}
        <select id="pv-margin">
            @foreach ($margins as $key => [$label, $mm])
                <option value="{{ $key }}" data-mm="{{ $mm }}" @selected($margin === $key)>{{ __($label) }}{{ $mm ? ' ('.$mm.' mm)' : '' }}</option>
            @endforeach
        </select>
    </label>

    <label>{{ __('Fit') }}
        <select id="pv-fit">
            <option value="1" selected>{{ __('Shrink to page width') }}</option>
            <option value="0">{{ __('Actual size') }}</option>
        </select>
    </label>


    <label>{{ __('Table lines') }}
        <select id="pv-lines">
            @foreach ($lineWidths as $key => $label)
                <option value="{{ $key }}" @selected((string) $key === $lines)>{{ __($label) }}</option>
            @endforeach
        </select>
    </label>

    {{-- The page's own zoom, on screen only - it never changes what prints. --}}
    {{-- Not a <label>: a click on its name would press the zoom-out button. --}}
    <span class="pv-field">{{ __('Zoom') }}
    <span class="pv-zoom" role="group" aria-label="{{ __('Zoom') }}">
        <button type="button" id="pv-zoom-out" title="{{ __('Zoom out') }}">−</button>
        <select id="pv-zoom">
            @foreach ([50, 75, 90, 100, 110, 125, 150, 200] as $z)
                <option value="{{ $z }}" @selected($z === 100)>{{ $z }}%</option>
            @endforeach
            <option value="fit">{{ __('Fit window') }}</option>
        </select>
        <button type="button" id="pv-zoom-in" title="{{ __('Zoom in') }}">+</button>
    </span>
    </span>


    </div>

    {{-- Each section of the report, its text bigger or smaller and bold on its own. Filled in by the script. --}}
    <div class="pv-sizes">
        <div class="pv-sizes-head">
            <span class="pv-field">{{ __('Text by section') }}</span>
            <span class="pv-sizes-note">{{ __('Press − or + to make a part of the page smaller or bigger, B to make it bold. Point at one to see where it is.') }}</span>
            <button type="button" class="pv-btn pv-sizes-reset" id="pv-sizes-reset">{{ __('Reset sections') }}</button>
        </div>
        <div class="pv-sizes-list" id="pv-sections" role="list"></div>
    </div>

    <div class="pv-save-row">
        <button type="button" class="pv-btn pv-save" id="pv-save">{{ __('Save for this report') }}</button>
        <span class="pv-save-note" id="pv-saved" role="status">{{ $isSaved ? __('These are the settings saved for this report.') : __('Nothing saved for this report yet - it prints as designed.') }}</span>
    </div>
    <span class="pv-hint">{{ __('Pick the paper, orientation, margins, section text and table lines, then Print. Save for this report keeps them for everyone who opens it. In the print box you can also choose "Save as PDF". A sheet wider than the paper is shrunk to fit when printing; for a bigger print pick A3.') }}</span>
    </div>
</div>
@php
    // What the Sections list shows for each section key (the key stays English: it is saved in the look).
    $pvSectionNames = [
        \App\Support\Printing\PrintLook::HEADINGS => __('Headings'), \App\Support\Printing\PrintLook::TABLE_HEADINGS => __('Table headings'),
        \App\Support\Printing\PrintLook::TABLE_TEXT => __('Table text'), \App\Support\Printing\PrintLook::OTHER => __('Other text'),
        'Letterhead' => __('Letterhead'), 'Title' => __('Title'), 'Student details' => __('Student details'), 'Students' => __('Students'),
        'Subjects' => __('Subjects'), 'Instructions' => __('Instructions'), 'Signatures' => __('Signatures'), 'Marks' => __('Marks'),
        'Summary' => __('Summary'), 'Result' => __('Result'), 'Count tables' => __('Count tables'), 'Weak marks summary' => __('Weak marks summary'),
    ];
@endphp
<script>
    // Close: back to the page this report was opened from - the settings
    // above change the address in place, so one step back is that page. A
    // report opened in a tab of its own has nowhere to go back to: the tab
    // is closed, and if the browser will not, the ERP's home page opens.
    document.getElementById('pv-close').addEventListener('click', function () {
        var fromHere = false;
        try { fromHere = document.referrer !== '' && new URL(document.referrer).origin === location.origin; } catch (e) {}
        if (fromHere && history.length > 1) { history.back(); return; }
        window.close();
        var home = this.getAttribute('data-home');
        setTimeout(function () { location.href = fromHere ? document.referrer : home; }, 200);
    });

// Older browsers (owner, 2026-12-06: print and preview must work there too):
// the few newer calls this bar uses, made by hand where they are missing.
(function () {
    var E = window.Element && Element.prototype;
    if (E && !E.matches) { E.matches = E.msMatchesSelector || E.webkitMatchesSelector; }
    if (E && !E.closest) {
        E.closest = function (sel) {
            var el = this;
            while (el && el.nodeType === 1) { if (el.matches(sel)) { return el; } el = el.parentNode; }
            return null;
        };
    }
    if (!window.URLSearchParams) {
        window.URLSearchParams = function () { this.list = []; };
        window.URLSearchParams.prototype = {
            append: function (k, v) { this.list.push([String(k), String(v)]); },
            set: function (k, v) { this['delete'](k); this.append(k, v); },
            'delete': function (k) { this.list = this.list.filter(function (p) { return p[0] !== k; }); },
            toString: function () {
                return this.list.map(function (p) { return encodeURIComponent(p[0]) + '=' + encodeURIComponent(p[1]); }).join('&');
            }
        };
    }
})();
(function () {
    var base = @json($url), query = @json((object) $query), original = @json($original), own = @json($own ?? 10);
    var paper = document.getElementById('pv-paper'), orientation = document.getElementById('pv-orientation'),
        margin = document.getElementById('pv-margin'), pdf = document.getElementById('pv-pdf'),
        excel = document.getElementById('pv-excel'), fit = document.getElementById('pv-fit'),
        style = document.getElementById('pv-page'),
        lines = document.getElementById('pv-lines'), look = @json($look),
        reportKey = @json($reportKey), linesStyle = document.createElement('style');
    document.head.appendChild(linesStyle);

    function size() {
        var o = paper.options[paper.selectedIndex], w, h;
        if (paper.value === 'original') { w = original ? original[0] : 210; h = original ? original[1] : 297; }
        else { w = parseFloat(o.getAttribute('data-w')); h = parseFloat(o.getAttribute('data-h')); }
        if ((orientation.value === 'landscape') !== (w > h)) { var t = w; w = h; h = t; }
        return [w, h];
    }

    function apply() {
        var s = size(), mo = margin.options[margin.selectedIndex], mm = mo.getAttribute('data-mm') ? parseFloat(mo.getAttribute('data-mm')) : null;
        style.textContent =
            '@page { size: ' + s[0] + 'mm ' + s[1] + 'mm;' + (mm !== null ? ' margin: ' + mm + 'mm;' : '') + ' }\n' +
            '@media screen { html { background: #e7e5e4 !important; } body { box-sizing: border-box !important; width: ' + s[0] + 'mm !important;' +
            ' min-height: ' + s[1] + 'mm; margin: 72px auto 24px !important; padding: ' + (mm !== null ? mm : own) + 'mm !important;' +
            ' background: #fff !important; box-shadow: 0 1px 8px rgba(0, 0, 0, .25); } }';
        // The sheet's paper and margin, for a report that fits itself to the page (admit cards).
        document.body.setAttribute('data-pv-w', s[0]);
        document.body.setAttribute('data-pv-h', s[1]);
        document.body.setAttribute('data-pv-margin', mm !== null ? mm : '');

        var params = new URLSearchParams();
        Object.keys(query).forEach(function (k) { add(params, k, query[k]); });
        params.set('paper', paper.value);
        params.set('orientation', orientation.value);
        // Always sent, even as designed: a saved setting must not come back over the choice.
        params.set('margin', margin.value);
        params.set('lines', lines.value);
        params.set('look', JSON.stringify(look));
        params.set('pdf', '1');
        pdf.href = base + '?' + params.toString();
        params.delete('pdf');
        params.set('excel', '1');
        excel.href = base + '?' + params.toString();
        params.delete('excel');

        // The address keeps the choice, so a reload opens the same way.
        try { history.replaceState(null, '', base + '?' + params.toString()); } catch (e) {}
    }

    function add(params, key, value) {
        if (value === null || value === undefined) { return; }
        if (typeof value === 'object') {
            Object.keys(value).forEach(function (k) { add(params, key + '[' + k + ']', value[k]); });
        } else {
            params.append(key, value);
        }
    }

    // A sheet wider than the paper is shrunk to fit it (CSS zoom, which the
    // browser keeps when it prints); the server's PDF is not.
    function shrink() {
        var body = document.body, style = getComputedStyle(body),
            room = body.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        Array.prototype.forEach.call(body.children, function (el) {
            if (el.id === 'pv-bar' || /^(SCRIPT|STYLE)$/.test(el.tagName)) { return; }
            el.style.zoom = '';
            if (fit.value === '1' && el.scrollWidth > room + 1) {
                el.style.zoom = Math.max(0.3, room / el.scrollWidth).toFixed(3);
            }
        });
    }

    // Zoom: the sheet bigger or smaller on screen only (body zoom inside @media screen).
    var zoomSel = document.getElementById('pv-zoom'), zoomStyle = document.createElement('style'),
        steps = [50, 75, 90, 100, 110, 125, 150, 200];
    document.head.appendChild(zoomStyle);
    function zoom(value) {
        var z = value;
        if (value === 'fit') {
            var w = size()[0] * 96 / 25.4 + 48;
            z = Math.max(25, Math.min(200, Math.floor((window.innerWidth - 24) / w * 100)));
        }
        // The sheet zooms; the bar (inside body) is zoomed back, so it keeps its size.
        zoomStyle.textContent = '@media screen { body { zoom: ' + (z / 100) + '; } .pv-bar { zoom: ' + (100 / z) + '; } }';
        zoomSel.value = String(value);
        clear();
    }
    function step(dir) {
        var now = zoomSel.value === 'fit' ? 100 : parseInt(zoomSel.value, 10), i = steps.indexOf(now);
        i = Math.max(0, Math.min(steps.length - 1, (i < 0 ? 3 : i) + dir));
        zoom(steps[i]);
    }
    zoomSel.addEventListener('change', function () { zoom(zoomSel.value === 'fit' ? 'fit' : parseInt(zoomSel.value, 10)); });
    document.getElementById('pv-zoom-in').addEventListener('click', function () { step(1); });
    document.getElementById('pv-zoom-out').addEventListener('click', function () { step(-1); });
    document.addEventListener('keydown', function (e) {
        if (!(e.ctrlKey || e.metaKey)) { return; }
        if (e.key === '+' || e.key === '=') { e.preventDefault(); step(1); }
        else if (e.key === '-') { e.preventDefault(); step(-1); }
        else if (e.key === '0') { e.preventDefault(); zoom(100); }
    });

    // Sections: each part of the report - named by the report
    // (data-pv-section), else Headings, Table headings, Table text or Other
    // text (PrintLook) - half a point bigger or smaller at a time, and bold,
    // on its own. Each element's size is read once, as designed; the report's
    // own inline size and weight come back when a section is reset. The bar
    // keeps its own size.
    var bar = document.getElementById('pv-bar'), list = document.getElementById('pv-sections'),
        all = [], found = [], counts = {},
        AUTO = { th: @json(\App\Support\Printing\PrintLook::TABLE_HEADINGS), td: @json(\App\Support\Printing\PrintLook::TABLE_TEXT),
                 h: @json(\App\Support\Printing\PrintLook::HEADINGS), other: @json(\App\Support\Printing\PrintLook::OTHER) },
        // A section's name is its key in the saved look, so it stays English;
        // only what the list shows goes through __().
        NAMES = {!! json_encode($pvSectionNames, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!},
        MIN = @json(\App\Support\Printing\PrintLook::MIN_SIZE), MAX = @json(\App\Support\Printing\PrintLook::MAX_SIZE);
    bar.style.fontSize = getComputedStyle(bar).fontSize;
    function ownText(el) {
        return Array.prototype.some.call(el.childNodes, function (n) { return n.nodeType === 3 && n.textContent.trim() !== ''; });
    }
    function sectionOf(el) {
        var named = el.closest('[data-pv-section]');
        if (named) { return named.getAttribute('data-pv-section').trim(); }
        var cell = el.closest('th, td, h1, h2, h3, h4, h5, h6');
        if (!cell) { return AUTO.other; }
        return cell.tagName === 'TH' ? AUTO.th : (cell.tagName === 'TD' ? AUTO.td : AUTO.h);
    }
    function readLook() {
        all = [document.body].concat(Array.prototype.slice.call(document.body.querySelectorAll('*'))).filter(function (el) {
            return el !== bar && !bar.contains(el) && !/^(SCRIPT|STYLE)$/.test(el.tagName);
        });
        // Every size read before any is changed: a child never takes its parent's new size as its own.
        all.forEach(function (el) {
            if (el.pvFs === undefined) {
                el.pvFs = parseFloat(getComputedStyle(el).fontSize);
                el.pvSec = sectionOf(el);
                el.pvOwn = ['font-size', 'font-weight'].map(function (p) { return [p, el.style.getPropertyValue(p), el.style.getPropertyPriority(p)]; });
            }
            if (ownText(el)) {
                if (!counts[el.pvSec]) { counts[el.pvSec] = 0; found.push(el.pvSec); }
                counts[el.pvSec]++;
            }
        });
    }
    function setLook() {
        all.forEach(function (el) {
            var one = look[el.pvSec];
            el.pvOwn.forEach(function (o) { if (o[1]) { el.style.setProperty(o[0], o[1], o[2]); } else { el.style.removeProperty(o[0]); } });
            if (one && one.size) { el.style.setProperty('font-size', Math.max(4, el.pvFs + one.size * 4 / 3).toFixed(2) + 'px', 'important'); }
            if (one && one.bold) { el.style.setProperty('font-weight', 'bold', 'important'); }
        });
    }
    function signed(pt) { return (pt > 0 ? '+' : (pt < 0 ? '−' : '')) + Math.abs(pt) + ' pt'; }
    function drawList() {
        list.innerHTML = '';
        found.forEach(function (name) {
            var one = look[name] || { size: 0, bold: false }, row = document.createElement('div');
            row.className = 'pv-size' + (look[name] ? ' is-changed' : '');
            row.setAttribute('role', 'listitem');
            row.innerHTML = '<span class="pv-size-from"></span>' +
                '<span class="pv-zoom"><button type="button" data-by="-1"></button><span class="pv-size-to"></span><button type="button" data-by="1">+</button></span>' +
                '<button type="button" class="pv-bold" data-bold="1">B</button>';
            row.querySelector('.pv-size-from').textContent = NAMES[name] || name;
            row.querySelector('.pv-size-from').title = counts[name] + ' ' + @json(__('places on this page'));
            row.querySelector('.pv-size-to').textContent = signed(one.size);
            row.querySelector('[data-by="-1"]').textContent = '−';
            row.querySelector('[data-by="-1"]').title = @json(__('Smaller')) + ': ' + (NAMES[name] || name);
            row.querySelector('[data-by="1"]').title = @json(__('Bigger')) + ': ' + (NAMES[name] || name);
            row.querySelector('.pv-bold').title = @json(__('Bold')) + ': ' + (NAMES[name] || name);
            row.querySelector('.pv-bold').setAttribute('aria-pressed', one.bold ? 'true' : 'false');
            row.addEventListener('click', function (e) {
                var button = e.target.closest('button');
                if (!button) { return; }
                var next = { size: one.size, bold: one.bold };
                if (button.getAttribute('data-bold')) { next.bold = !one.bold; }
                else { next.size = Math.min(MAX, Math.max(MIN, one.size + parseInt(button.getAttribute('data-by'), 10) * 0.5)); }
                if (!next.size && !next.bold) { delete look[name]; } else { look[name] = next; }
                changed();
            });
            row.addEventListener('mouseenter', function () { mark(name, true); });
            row.addEventListener('mouseleave', function () { mark(name, false); });
            list.appendChild(row);
        });
    }
    // Where a section is, outlined on the sheet while its row is pointed at (screen only).
    function mark(name, on) {
        all.forEach(function (el) { if (el.pvSec === name && ownText(el)) { el.classList.toggle('pv-mark', on); } });
    }
    document.getElementById('pv-sizes-reset').addEventListener('click', function () { look = {}; changed(); });

    // Save for this report: every choice, for the school (PrintSettingController).
    var saveBtn = document.getElementById('pv-save'), savedNote = document.getElementById('pv-saved');
    // A report's own fitting (admit cards fill the sheet) runs after every change.
    function after() {
        var hooks = window.pvAfterChange || [];
        for (var i = 0; i < hooks.length; i++) { try { hooks[i](); } catch (e) {} }
    }
    function changed() {
        setLook(); drawList(); apply(); shrink(); sum(); clear(); after();
        savedNote.textContent = @json(__('Changed - press Save for this report to keep it for everyone.'));
        savedNote.className = 'pv-save-note is-dirty';
    }
    saveBtn.addEventListener('click', function () {
        saveBtn.disabled = true;
        // XMLHttpRequest rather than fetch, so an older browser saves too.
        var xhr = new XMLHttpRequest();
        xhr.open('POST', @json(route('print-settings.store')));
        xhr.setRequestHeader('Content-Type', 'application/json');
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-CSRF-TOKEN', @json(csrf_token()));
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) { return; }
            if (xhr.status >= 200 && xhr.status < 300) {
                savedNote.textContent = @json(__('Saved. Everyone who opens this report now gets these settings.'));
                savedNote.className = 'pv-save-note is-saved';
            } else {
                savedNote.textContent = @json(__('Could not save. Check you are still signed in, then try again.'));
                savedNote.className = 'pv-save-note is-error';
            }
            saveBtn.disabled = false;
        };
        xhr.send(JSON.stringify({ report_key: reportKey, paper: paper.value, orientation: orientation.value, margin: margin.value, lines: lines.value, look: look }));
    });

    // Table lines: every table, heading and cell line at the width picked.
    function setLines() {
        linesStyle.textContent = lines.value ? 'table, th, td { border-width: ' + lines.value + 'px !important; }' : '';
    }
    lines.addEventListener('change', function () { setLines(); changed(); });
    [paper, orientation, margin].forEach(function (el) { el.addEventListener('change', changed); });
    fit.addEventListener('change', shrink);

    // The sheet starts under the bar, however many lines the bar takes.
    // A style of its own rather than a CSS variable, which older browsers do not know.
    var topStyle = document.createElement('style');
    document.head.appendChild(topStyle);
    function clear() {
        var bar = document.getElementById('pv-bar'), z = parseFloat(getComputedStyle(document.body).zoom) || 1;
        // In the sheet's own (zoomed) pixels: under the bar at every zoom.
        topStyle.textContent = '@media screen { body { margin-top: ' + ((bar.getBoundingClientRect().height + 16) / z) + 'px !important; } }';
    }
    window.addEventListener('resize', clear);

    // Page settings open or folded, remembered on this browser.
    var toggle = document.getElementById('pv-toggle'), more = document.getElementById('pv-more'),
        summary = document.getElementById('pv-summary');
    function fold(open) {
        more.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        try { localStorage.setItem('pv-settings-open', open ? '1' : '0'); } catch (e) {}
        clear();
    }
    function sum() {
        summary.textContent = [paper.options[paper.selectedIndex].text.trim(), orientation.options[orientation.selectedIndex].text,
            margin.options[margin.selectedIndex].text,
            Object.keys(look).length ? Object.keys(look).length + ' ' + (Object.keys(look).length === 1 ? @json(__('section changed')) : @json(__('sections changed'))) : '', lines.value ? lines.value + ' px lines' : '', zoomSel.options[zoomSel.selectedIndex].text].filter(Boolean).join(' · ');
    }
    toggle.addEventListener('click', function () { fold(more.hidden); });
    [paper, orientation, margin, lines, zoomSel].forEach(function (el) { el.addEventListener('change', sum); });
    var was = null;
    try { was = localStorage.getItem('pv-settings-open'); } catch (e) {}
    fold(was === '1');
    setLines();
    sum();
    clear();
    apply();
    window.addEventListener('load', function () { readLook(); setLook(); drawList(); apply(); sum(); clear(); shrink(); after(); });
    shrink();
})();
</script>
