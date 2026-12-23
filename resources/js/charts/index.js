/*
 | <x-chart> - one Alpine component behind every chart (M10-50).
 |
 | Apache ECharts, imported piece by piece so the bundle carries only the bar,
 | line, scatter and pie charts and the grid, tooltip, legend, mark-line and
 | graphic parts.
 |
 | The page hands over a spec, never an ECharts option:
 |   { categories: [...], ids: [...], unit: 'money'|'percent'|'count',
 |     horizontal: bool, palette: 'categorical' (optional), clickable: bool,
 |     labels: bool (segment labels on stacked count bars, default on),
 |     series: [{ id, name, data, color: 'copper'|'amber'|'stone'|'ink'|...|'auto',
 |                muted, type: 'bar'|'line'|'marker', dashed, axis: 0|1, stack,
 |                area, signed }] }
 | and a builder key that says how to draw it: bars, hbars, lines, daily, donut.
 |
 |   unit 'count'   whole numbers (students): 1,23,456 on the axis, no rupee
 |                  sign; a stacked bar's tooltip ends with a Total row.
 |   palette        'categorical' - a series with no colour (or 'auto') takes
 |                  the next --color-chart-N slot; `muted: true` ("Not filled")
 |                  is drawn in stone. A named colour still wins.
 |   kind 'donut'   one series; categories are the slices, ids their ids:
 |                  { unit: 'count', categories, ids,
 |                    series: [{ name, data, colors?: [key|'auto'], muted?: [bool] }] }
 |                  Slice colours are categorical by default. The total sits
 |                  in the centre.
 |
 | Colours are read from the design tokens (CSS custom properties) at draw
 | time, so light, dark and the three brand themes all come out right, and the
 | chart redraws when the theme changes.
 |
 | A click on a bar, a point or a slice dispatches `chart-click` (bubbling)
 | with { chart, id, name, series, index, seriesId } - id is spec.ids[index],
 | seriesId is spec.series[n].id or null. The page turns that into a
 | cross-filter or a drill-down, e.g.
 |   <div x-on:chart-click="$wire.drill($event.detail.id, $event.detail.seriesId)">
 | `clickable: false` turns clicks (and the pointer cursor) off.
 */
// ECharts lives in its own chunk (./echarts.js), fetched the first time a
// page draws a chart - every other page stays as light as it was.
let loading = null;
const loadEcharts = () => (loading ??= import('./echarts').then((m) => m.default));

const TOKENS = {
    copper: '--color-copper',
    amber: '--color-amber',
    stone: '--color-stone',
    ink: '--color-ink',
    success: '--color-success',
    warning: '--color-warning',
    error: '--color-error',
};
// The categorical slots, in order (resources/css/app.css). Slot 1 is copper.
const CATEGORICAL = Array.from({ length: 10 }, (_, i) => `--color-chart-${i + 1}`);

const rupees = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 0 });

/** A whole number with Indian grouping (1,23,456). */
function count(value) {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return '—';
    }

    return rupees.format(Math.round(Number(value)));
}

/** ₹ with lakh grouping; short form (₹1.2L, ₹3.4Cr) for an axis. */
function money(value, short = false) {
    if (value === null || value === undefined || Number.isNaN(value)) {
        return '—';
    }
    const abs = Math.abs(value);
    const sign = value < 0 ? '-' : '';
    if (short && abs >= 10000000) return `${sign}₹${(abs / 10000000).toFixed(1)}Cr`;
    if (short && abs >= 100000) return `${sign}₹${(abs / 100000).toFixed(1)}L`;
    if (short && abs >= 1000) return `${sign}₹${(abs / 1000).toFixed(0)}k`;

    return `${sign}₹${rupees.format(abs)}`;
}

function palette(el) {
    const css = getComputedStyle(el);
    const read = (name, fallback = '') => css.getPropertyValue(name).trim() || fallback;
    const colours = {};
    for (const [key, token] of Object.entries(TOKENS)) {
        colours[key] = read(token);
    }
    // Slot 1 is read as copper on this element, so a theme set on a parent
    // (not only on <html>) still comes through.
    const categorical = CATEGORICAL.map((token, i) => (i === 0 ? colours.copper : read(token))).filter(Boolean);

    return {
        colours,
        categorical: categorical.length ? categorical : [colours.copper],
        invert: read('--color-ink-invert', '#ffffff'),
        text: read('--color-ink-muted'),
        ink: read('--color-ink'),
        line: read('--color-line'),
        lineSoft: read('--color-line-soft'),
        surface: read('--color-surface-raised'),
        font: read('--font-mono', 'monospace'),
    };
}

/** The ECharts option for a spec, drawn in the theme's colours. */
function build(kind, spec, p, narrow, size = { w: 0, h: 0 }) {
    if (kind === 'donut') {
        return buildDonut(spec, p, narrow);
    }
    const horizontal = !!spec.horizontal || kind === 'hbars';
    const twoAxes = spec.series.some((s) => s.axis === 1);
    const isCount = spec.unit === 'count';
    const percent = (v) => (v === null || v === undefined ? '—' : `${v}%`);
    const valueFmt = spec.unit === 'percent' ? percent : isCount ? count : (v) => money(v, true);
    const fullFmt = spec.unit === 'percent' ? percent : isCount ? count : (v) => money(v);
    const colourOf = seriesColours(spec, p);
    const hasStack = (s) => s.stack !== undefined && s.stack !== null;
    const stacked = spec.series.some(hasStack);
    const cursor = spec.clickable === false ? 'default' : 'pointer';

    // A segment label shows only where the segment is big enough to hold it:
    // a share of the tallest stack, and only when the bars are not too thin.
    let stackMax = 0;
    if (stacked) {
        spec.categories.forEach((_, idx) => {
            const totals = {};
            spec.series.forEach((s) => {
                if (!hasStack(s)) return;
                totals[s.stack] = (totals[s.stack] || 0) + Math.max(0, Number(s.data[idx]) || 0);
            });
            stackMax = Math.max(stackMax, ...Object.values(totals));
        });
    }
    // Room a category gets along the category axis, in px.
    const band = (horizontal ? size.h : size.w) / Math.max(1, spec.categories.length);
    const segmentLabels = stacked && isCount && spec.labels !== false && !narrow
        && band >= (horizontal ? 18 : 34);
    const labelMin = stackMax * (horizontal ? 0.07 : 0.09);

    const valueAxis = (i) => ({
        type: 'value',
        position: i === 1 ? (horizontal ? 'top' : 'right') : undefined,
        minInterval: i === 0 && isCount ? 1 : undefined,
        axisLabel: { color: p.text, fontFamily: p.font, fontSize: 11, formatter: i === 1 && spec.unit2 !== 'money' ? (v) => `${v}%` : valueFmt },
        splitLine: { show: i === 0, lineStyle: { color: p.lineSoft } },
        axisLine: { show: false },
    });
    // Students by class: every class is named, never hidden. The longest name
    // is measured (the axis font is monospace, ~6.7px a character at 11px):
    // when it does not fit its bar's room, all the names tilt, so a long one
    // like PLAYGROUP no longer pushes NURSERY off the axis.
    const longest = Math.max(0, ...spec.categories.map((c) => String(c ?? '').length));
    const tilt = !horizontal && isCount && longest * 6.7 > band - 8;
    const categoryAxis = {
        type: 'category',
        data: spec.categories,
        inverse: horizontal,
        axisLabel: {
            color: p.text,
            fontFamily: p.font,
            fontSize: 11,
            width: horizontal ? (narrow ? 90 : 140) : tilt ? 110 : undefined,
            overflow: 'truncate',
            interval: horizontal || isCount ? 0 : 'auto',
            rotate: tilt ? (band < 26 ? 60 : 35) : 0,
            hideOverlap: !isCount,
        },
        axisLine: { lineStyle: { color: p.line } },
        axisTick: { show: false },
    };

    const series = spec.series.map((s, i) => {
        const colour = colourOf[i];
        const type = s.type === 'line' || kind === 'lines' || kind === 'daily' ? 'line' : s.type === 'marker' ? 'scatter' : 'bar';
        const base = {
            name: s.name,
            type,
            data: s.data,
            stack: s.stack,
            yAxisIndex: !horizontal && s.axis === 1 ? 1 : 0,
            xAxisIndex: horizontal && s.axis === 1 ? 1 : 0,
            animationDelay: (idx) => idx * 40 + i * 120,
            emphasis: { focus: 'series' },
            cursor,
        };

        if (type === 'line') {
            return {
                ...base,
                smooth: false,
                showSymbol: kind !== 'daily',
                symbolSize: 6,
                lineStyle: { color: colour, width: 2, type: s.dashed ? 'dashed' : 'solid' },
                itemStyle: { color: colour },
                areaStyle: s.area ? { color: colour, opacity: 0.12 } : undefined,
                connectNulls: true,
            };
        }

        if (type === 'scatter') {
            return {
                ...base,
                symbol: 'rect',
                symbolSize: horizontal ? [3, 18] : [18, 3],
                itemStyle: { color: colour },
                z: 5,
            };
        }

        const inStack = hasStack(s);

        return {
            ...base,
            barMaxWidth: inStack ? 36 : 28,
            barCategoryGap: inStack ? '30%' : undefined,
            label: inStack && segmentLabels
                ? {
                    show: true,
                    position: 'inside',
                    color: p.invert,
                    fontFamily: p.font,
                    fontSize: 10,
                    formatter: (d) => (Number(d.value) > 0 && Number(d.value) >= labelMin ? count(d.value) : ''),
                }
                : undefined,
            itemStyle: s.signed
                ? { color: (d) => (d.value < 0 ? p.colours.error : colour) }
                : { color: colour, opacity: s.dashed ? 0.5 : 1 },
            markLine: s.signed ? { symbol: 'none', silent: true, lineStyle: { color: p.ink, width: 1 }, data: [{ yAxis: 0 }], label: { show: false } } : undefined,
        };
    });

    const axes = twoAxes ? [valueAxis(0), valueAxis(1)] : [valueAxis(0)];

    return {
        animationDuration: 900,
        animationEasing: 'cubicOut',
        textStyle: { fontFamily: p.font, color: p.text },
        // A tilted first name leans left past the axis: room for it.
        grid: { left: tilt ? Math.min(60, longest * 4) : 8, right: twoAxes && !horizontal ? 8 : 16, top: 36, bottom: 8, containLabel: true },
        legend: {
            top: 0,
            left: 0,
            type: 'scroll',
            icon: 'rect',
            itemWidth: 12,
            itemHeight: 4,
            textStyle: { color: p.text, fontFamily: p.font, fontSize: 11 },
            pageTextStyle: { color: p.text },
        },
        tooltip: {
            trigger: 'axis',
            axisPointer: { type: kind === 'daily' || kind === 'lines' ? 'line' : 'shadow' },
            backgroundColor: p.surface,
            borderColor: p.line,
            borderRadius: 0,
            textStyle: { color: p.ink, fontFamily: p.font, fontSize: 12 },
            valueFormatter: undefined,
            formatter: (items) => {
                const list = Array.isArray(items) ? items : [items];
                const rows = list.map((it) => {
                    const s = spec.series[it.seriesIndex];
                    const v = s && s.axis === 1 && spec.unit2 !== 'money' ? percent(it.value) : fullFmt(it.value);
                    return `${it.marker} ${it.seriesName}: <b>${v}</b>`;
                });
                // Students in a stacked bar: the whole bar's figure last.
                if (isCount && stacked) {
                    const total = list.reduce((sum, it) => {
                        const s = spec.series[it.seriesIndex];
                        return s && hasStack(s) ? sum + (Number(it.value) || 0) : sum;
                    }, 0);
                    rows.push(`<span style="display:inline-block;width:10px"></span> Total: <b>${count(total)}</b>`);
                }
                const head = Array.isArray(items) && items[0] ? items[0].axisValueLabel : '';
                return [head, ...rows].join('<br>');
            },
        },
        xAxis: horizontal ? axes : categoryAxis,
        yAxis: horizontal ? categoryAxis : axes,
        series,
    };
}

/**
 * One colour per series. A named colour wins; `muted` is stone; 'auto' (or no
 * colour on a categorical spec) takes the next categorical slot, counting only
 * the series that took one, so "Not filled" does not use up a hue.
 */
function seriesColours(spec, p) {
    let next = 0;

    return spec.series.map((s) => {
        if (s.muted) return p.colours.stone;
        if (s.color && s.color !== 'auto' && p.colours[s.color]) return p.colours[s.color];
        if (s.color === 'auto' || (!s.color && spec.palette === 'categorical')) {
            return p.categorical[next++ % p.categorical.length];
        }

        return p.colours.copper;
    });
}

/** A donut: one series, the categories are the slices, the total in the middle. */
function buildDonut(spec, p, narrow) {
    const s = spec.series[0];
    const isCount = spec.unit === 'count';
    const fmt = spec.unit === 'percent' ? (v) => `${v}%` : isCount ? count : (v) => money(v);
    const keys = s.colors || [];
    const muted = s.muted || [];
    let next = 0;
    const data = spec.categories.map((name, i) => {
        const key = keys[i];
        let colour;
        if (muted[i] === true) colour = p.colours.stone;
        else if (key && key !== 'auto' && p.colours[key]) colour = p.colours[key];
        else colour = p.categorical[next++ % p.categorical.length];

        return { name, value: Number(s.data[i]) || 0, itemStyle: { color: colour } };
    });
    const total = data.reduce((sum, d) => sum + d.value, 0);
    const share = (v) => (total > 0 ? Math.round((v / total) * 100) : 0);

    return {
        animationDuration: 900,
        animationEasing: 'cubicOut',
        textStyle: { fontFamily: p.font, color: p.text },
        legend: {
            top: 0,
            left: 0,
            type: 'scroll',
            icon: 'rect',
            itemWidth: 12,
            itemHeight: 4,
            textStyle: { color: p.text, fontFamily: p.font, fontSize: 11 },
            pageTextStyle: { color: p.text },
        },
        tooltip: {
            trigger: 'item',
            backgroundColor: p.surface,
            borderColor: p.line,
            borderRadius: 0,
            textStyle: { color: p.ink, fontFamily: p.font, fontSize: 12 },
            formatter: (it) => `${it.marker} ${it.name}: <b>${fmt(it.value)}</b> (${share(it.value)}%)`,
        },
        // The total in the hole. The pie is centred, so 'center'/'middle'
        // lands it in the middle of the ring at any size.
        graphic: [{
            type: 'text',
            left: 'center',
            top: 'middle',
            silent: true,
            style: {
                text: `{n|${fmt(total)}}\n{l|TOTAL}`,
                align: 'center',
                rich: {
                    n: { fontFamily: p.font, fontSize: narrow ? 18 : 22, fontWeight: 600, fill: p.ink, lineHeight: 28, align: 'center' },
                    l: { fontFamily: p.font, fontSize: 10, fill: p.text, lineHeight: 14, align: 'center' },
                },
            },
        }],
        series: [{
            name: s.name,
            type: 'pie',
            radius: narrow ? ['52%', '76%'] : ['46%', '68%'],
            center: ['50%', '50%'],
            avoidLabelOverlap: true,
            cursor: spec.clickable === false ? 'default' : 'pointer',
            itemStyle: { borderColor: p.surface, borderWidth: 2, borderRadius: 0 },
            label: narrow
                ? { show: false }
                : {
                    show: true,
                    color: p.text,
                    fontFamily: p.font,
                    fontSize: 11,
                    formatter: (it) => `${it.name} ${fmt(it.value)} (${share(it.value)}%)`,
                },
            labelLine: { show: !narrow, lineStyle: { color: p.line } },
            emphasis: { scale: true, scaleSize: 6, label: { fontWeight: 600 } },
            animationType: 'expansion',
            data,
        }],
    };
}

export default function chart({ key = 'chart', kind = 'bars', spec = null, title = 'chart' } = {}) {
    let instance = null;
    let observer = null;
    let themeWatch = null;
    let media = null;

    return {
        key,
        empty: !spec || !spec.series || spec.series.length === 0 || (spec.categories || []).length === 0,

        async init() {
            if (this.empty) return;
            const echarts = await loadEcharts();
            const el = this.$refs.canvas;
            if (!el || !el.isConnected) return;
            instance = echarts.init(el, null, { renderer: 'canvas' });
            this.draw();

            instance.on('click', (e) => {
                if (e.componentType !== 'series' || spec.clickable === false) return;
                const id = spec.ids ? (spec.ids[e.dataIndex] ?? null) : null;
                const s = spec.series[e.seriesIndex] || {};
                this.$el.dispatchEvent(new CustomEvent('chart-click', {
                    bubbles: true,
                    detail: { chart: key, id, name: e.name, series: e.seriesName, index: e.dataIndex, seriesId: s.id ?? null },
                }));
            });

            // A resize across the narrow line redraws (labels on or off);
            // any other resize just resizes.
            let wasNarrow = el.clientWidth < 480;
            observer = new ResizeObserver(() => {
                if (!instance) return;
                instance.resize();
                const isNarrow = el.clientWidth < 480;
                if (isNarrow !== wasNarrow) {
                    wasNarrow = isNarrow;
                    this.draw();
                }
            });
            observer.observe(el);

            // Light / dark / brand theme flips: redraw in the new colours.
            const redraw = () => this.draw();
            themeWatch = new MutationObserver(redraw);
            themeWatch.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-theme', 'data-brand', 'style'] });
            media = window.matchMedia('(prefers-color-scheme: dark)');
            media.addEventListener('change', redraw);
            this._redraw = redraw;
        },

        draw() {
            if (!instance) return;
            const el = this.$refs.canvas;
            const narrow = el.clientWidth < 480;
            instance.setOption(build(kind, spec, palette(this.$el), narrow, { w: el.clientWidth, h: el.clientHeight }), true);
        },

        /** The chart as a PNG, on the card's own background. */
        exportPng() {
            if (!instance) return;
            const url = instance.getDataURL({ type: 'png', pixelRatio: 2, backgroundColor: palette(this.$el).surface });
            const a = document.createElement('a');
            a.href = url;
            a.download = `${String(title).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/(^-|-$)/g, '') || 'chart'}.png`;
            document.body.appendChild(a);
            a.click();
            a.remove();
        },

        destroy() {
            observer && observer.disconnect();
            themeWatch && themeWatch.disconnect();
            media && this._redraw && media.removeEventListener('change', this._redraw);
            instance && instance.dispose();
            instance = null;
        },
    };
}
