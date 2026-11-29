/*
 * research-charts.js: draws the charts on the researcher pages.
 *
 * Every chart on those pages follows one convention (see researcher-dashboard.php):
 *   <div id="chart-x" class="chart-slot" role="img" aria-label="...">  HTML fallback (a table or bars)
 *   <script type="application/json" id="chart-x-data">                 the chart's data
 *
 * For each slot that has a drawing function below, this script:
 *   1. moves the HTML fallback into a "Show as table" disclosure under the chart, so the exact
 *      numbers (and any links in them) are still one click away for everyone, screen readers too;
 *   2. draws an SVG chart in the slot from the JSON, with a tooltip on every mark;
 *   3. redraws when the slot changes width (window resize, side nav, etc.).
 * Without JavaScript the page shows the fallback exactly as before.
 *
 * No libraries: plain SVG, so it works offline on XAMPP. Colours come from the CSS tokens in
 * app.css (--group-*, --rating-*, --impact-*, --status-*), so a chart and the chips beside it
 * always agree.
 */
(function () {
    'use strict';

    const SVG_NS = 'http://www.w3.org/2000/svg';
    const css = getComputedStyle(document.documentElement);
    const token = (name, fallback) => (css.getPropertyValue(name).trim() || fallback);

    const C = {
        text: token('--text-heading', '#0F1B2A'),
        body: token('--text-body', '#2B3A4A'),
        muted: token('--text-muted', '#5E6E7E'),
        grid: token('--grid', '#E4E9EE'),
        axis: token('--border', '#D5DDE5'),
        surface: token('--surface', '#FFFFFF'),
        primary: token('--primary', '#0E6E8C'),
        series1: '#2a78d6',
        series2: '#eb6834',
        success: token('--success', '#1E8A5A'),
    };
    const groupColour = (g) => token('--group-' + g, token('--group-other', '#5e6e7e'));
    const ratingColour = (r) => token('--rating-' + Math.max(0, Math.min(5, Math.round(r))), C.muted);

    // Sequential blue ramp (dataviz reference, steps 100 -> 700) for heatmaps
    const BLUES = ['#cde2fb', '#b7d3f6', '#9ec5f4', '#86b6ef', '#6da7ec', '#5598e7', '#3987e5',
                   '#2a78d6', '#256abf', '#1c5cab', '#184f95', '#104281', '#0d366b'];
    const blue = (t) => BLUES[Math.max(0, Math.min(BLUES.length - 1, Math.round(t * (BLUES.length - 1))))];

    const fmt = new Intl.NumberFormat('en-AU');
    const num = (n) => fmt.format(n);
    const pct = (v, d = 1) => (v === null || v === undefined ? '—' : Number(v).toFixed(d).replace(/\.0$/, '') + '%');

    // ---------------------------------------------------------------------
    // Small SVG helpers
    // ---------------------------------------------------------------------
    function el(name, attrs, parent) {
        const node = document.createElementNS(SVG_NS, name);
        for (const k in attrs || {}) {
            if (attrs[k] !== null && attrs[k] !== undefined) node.setAttribute(k, attrs[k]);
        }
        if (parent) parent.appendChild(node);
        return node;
    }

    function text(parent, x, y, str, attrs) {
        const t = el('text', Object.assign({ x, y, fill: C.body, 'font-size': 12 }, attrs), parent);
        t.textContent = str;
        return t;
    }

    const measureCtx = document.createElement('canvas').getContext('2d');
    function textWidth(str, size = 12, weight = 400) {
        measureCtx.font = weight + ' ' + size + 'px Inter, system-ui, sans-serif';
        return measureCtx.measureText(str).width;
    }

    // Bar with a 4px rounded data end and a square baseline end (horizontal)
    function hbarPath(x, y, w, h, r = 4) {
        if (w <= 0) return '';
        r = Math.min(r, w, h / 2);
        return `M${x},${y}H${x + w - r}Q${x + w},${y} ${x + w},${y + r}V${y + h - r}Q${x + w},${y + h} ${x + w - r},${y + h}H${x}Z`;
    }
    // ... and vertical, rounded at the top
    function vbarPath(x, y, w, h, r = 4) {
        if (h <= 0) return '';
        r = Math.min(r, h, w / 2);
        return `M${x},${y + h}V${y + r}Q${x},${y} ${x + r},${y}H${x + w - r}Q${x + w},${y} ${x + w},${y + r}V${y + h}Z`;
    }

    function newSvg(slot, width, height, label) {
        const svg = el('svg', {
            width, height, viewBox: `0 0 ${width} ${height}`, class: 'viz-svg',
            role: 'img', 'aria-label': label || '', 'font-family': 'Inter, system-ui, sans-serif',
        });
        slot.appendChild(svg);
        return svg;
    }

    // Diagonal "few cases" hatching in a mark's own colour (one pattern per colour)
    function hatch(svg, colour) {
        let defs = svg.querySelector('defs') || el('defs', {}, svg);
        const id = 'hatch-' + colour.replace(/[^a-z0-9]/gi, '');
        if (!svg.querySelector('#' + id)) {
            const p = el('pattern', { id, width: 6, height: 6, patternUnits: 'userSpaceOnUse', patternTransform: 'rotate(45)' }, defs);
            el('rect', { width: 6, height: 6, fill: colour, 'fill-opacity': 0.22 }, p);
            el('line', { x1: 0, y1: 0, x2: 0, y2: 6, stroke: colour, 'stroke-width': 2.5 }, p);
        }
        return `url(#${id})`;
    }

    function niceTicks(max, count = 5) {
        const raw = max / count;
        const mag = Math.pow(10, Math.floor(Math.log10(raw || 1)));
        const step = [1, 2, 2.5, 5, 10].map(m => m * mag).find(s => s >= raw) || mag * 10;
        const ticks = [];
        for (let v = 0; v <= max + 1e-9; v += step) ticks.push(Math.round(v * 1000) / 1000);
        if (ticks[ticks.length - 1] < max) ticks.push(ticks[ticks.length - 1] + step);
        return ticks;
    }

    // ---------------------------------------------------------------------
    // Tooltip: one shared box. Marks carry data-tip ("Title\nline\nline").
    // Shown on hover and on keyboard focus (marks with links are focusable).
    // ---------------------------------------------------------------------
    const tip = document.createElement('div');
    tip.className = 'viz-tip';
    tip.setAttribute('role', 'tooltip');
    tip.hidden = true;
    document.body.appendChild(tip);

    function showTip(target, x, y) {
        const lines = (target.getAttribute('data-tip') || '').split('\n');
        tip.replaceChildren();
        lines.forEach((line, i) => {
            const div = document.createElement('div');
            if (i === 0) div.className = 'viz-tip-title';
            div.textContent = line;
            tip.appendChild(div);
        });
        tip.hidden = false;
        const box = tip.getBoundingClientRect();
        let left = x + 14, top = y + 14;
        if (left + box.width > window.innerWidth - 8) left = x - box.width - 14;
        if (top + box.height > window.innerHeight - 8) top = y - box.height - 14;
        tip.style.left = Math.max(8, left) + 'px';
        tip.style.top = Math.max(8, top) + 'px';
    }

    function bindTips(svg) {
        svg.addEventListener('pointermove', (e) => {
            const t = e.target.closest('[data-tip]');
            if (t) showTip(t, e.clientX, e.clientY); else tip.hidden = true;
        });
        svg.addEventListener('pointerleave', () => { tip.hidden = true; });
        svg.addEventListener('focusin', (e) => {
            const t = e.target.closest('[data-tip]');
            if (!t) return;
            const r = t.getBoundingClientRect();
            showTip(t, r.right, r.top);
        });
        svg.addEventListener('focusout', () => { tip.hidden = true; });
    }

    // A transparent hit area bigger than the mark, carrying the tooltip (and link, if any)
    function hit(parent, x, y, w, h, tipText, href) {
        const host = href ? el('a', { href, class: 'viz-link' }, parent) : parent;
        el('rect', { x, y, width: Math.max(0, w), height: Math.max(0, h), fill: 'transparent', class: 'viz-hit', 'data-tip': tipText }, host);
        return host;
    }

    // ---------------------------------------------------------------------
    // Segmented toggle above a chart (e.g. "Patients | % of organ group")
    // ---------------------------------------------------------------------
    function toggle(slot, options, current, onChange, label) {
        const bar = document.createElement('div');
        bar.className = 'viz-toggle';
        bar.setAttribute('role', 'group');
        bar.setAttribute('aria-label', label);
        options.forEach(([value, text]) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.textContent = text;
            b.setAttribute('aria-pressed', String(value === current));
            b.addEventListener('click', () => onChange(value));
            bar.appendChild(b);
        });
        slot.appendChild(bar);
    }

    function legend(slot, items) {
        const ul = document.createElement('ul');
        ul.className = 'viz-legend';
        items.forEach(([colour, label, kind]) => {
            const li = document.createElement('li');
            const sw = document.createElement('span');
            sw.className = 'viz-swatch' + (kind ? ' viz-swatch-' + kind : '');
            sw.style.setProperty('--sw', colour);
            li.append(sw, document.createTextNode(label));
            ul.appendChild(li);
        });
        slot.appendChild(ul);
    }

    function note(slot, str) {
        const p = document.createElement('p');
        p.className = 'viz-note';
        p.textContent = str;
        slot.appendChild(p);
    }

    // ---------------------------------------------------------------------
    // Generic horizontal bar chart
    //   rows: [{label, dot, value, colour, valueText, tip, href, hatched, tag, bold}]
    //   opts: {max, ticks, tickFmt, ref: {value, label}, rowH, barH, axisLabel}
    // ---------------------------------------------------------------------
    function hbars(slot, rows, opts) {
        const width = slot.clientWidth;
        const rowH = opts.rowH || 28, barH = opts.barH || 14;
        const dotW = rows.some(r => r.dot) ? 14 : 0;
        const labelW = Math.min(width * 0.42, Math.max(...rows.map(r => textWidth(r.label, 12, r.bold ? 600 : 400) + (r.tag ? textWidth(r.tag, 10, 600) + 16 : 0))) + dotW + 12);
        const valueW = Math.max(...rows.map(r => textWidth(r.valueText || '', 12))) + (opts.ref ? 16 : 10);
        const plotX = labelW, plotW = Math.max(60, width - labelW - valueW);
        const top = opts.ref ? 20 : 4;
        const height = top + rows.length * rowH + 26;
        const max = opts.max || Math.max(...rows.map(r => r.value), 1);
        const ticks = opts.ticks || niceTicks(max);
        const scaleMax = Math.max(max, ticks[ticks.length - 1]);
        const x = (v) => plotX + (v / scaleMax) * plotW;
        const svg = newSvg(slot, width, height, opts.label);

        // gridlines + ticks
        const g = el('g', {}, svg);
        ticks.forEach(t => {
            el('line', { x1: x(t), x2: x(t), y1: top, y2: top + rows.length * rowH, stroke: t === 0 ? C.axis : C.grid, 'stroke-width': 1 }, g);
            text(g, x(t), top + rows.length * rowH + 16, (opts.tickFmt || String)(t), { 'text-anchor': 'middle', fill: C.muted, 'font-size': 11 });
        });

        rows.forEach((r, i) => {
            const y = top + i * rowH;
            const by = y + (rowH - barH) / 2;
            const row = el('g', {}, svg);
            let lx = 0;
            if (r.dot) {
                el('circle', { cx: 5, cy: y + rowH / 2, r: 4.5, fill: r.dot }, row);
                lx = dotW;
            }
            const lab = text(row, lx, y + rowH / 2 + 4, r.label, { fill: C.text, 'font-weight': r.bold ? 600 : 400 });
            if (r.italic) lab.setAttribute('font-style', 'italic');
            if (r.tag) {
                const tx = lx + textWidth(r.label, 12, r.bold ? 600 : 400) + 6;
                const tw = textWidth(r.tag, 10, 600) + 10;
                el('rect', { x: tx, y: y + rowH / 2 - 8, width: tw, height: 16, rx: 8, fill: r.tagBg || '#E4F4EC' }, row);
                text(row, tx + tw / 2, y + rowH / 2 + 3.5, r.tag, { 'text-anchor': 'middle', 'font-size': 10, 'font-weight': 600, fill: r.tagColour || C.success });
            }
            const w = x(r.value) - plotX;
            const fill = r.hatched ? hatch(svg, r.colour) : r.colour;
            el('path', { d: hbarPath(plotX, by, w, barH), fill, stroke: r.hatched ? r.colour : null, 'stroke-width': r.hatched ? 1 : null }, row);
            if (r.outline) el('path', { d: hbarPath(plotX, by, w, barH), fill: 'none', stroke: r.outline, 'stroke-width': 1.5 }, row);
            // values sit in their own column when a reference line crosses the bars, so they never collide
            const vx = opts.ref ? plotX + plotW + 10 : plotX + w + 6;
            text(row, vx, y + rowH / 2 + 4, r.valueText || '', { fill: C.body });
            hit(row, 0, y, width, rowH, r.tip, r.href);
        });

        if (opts.ref) {
            const rx = x(opts.ref.value);
            el('line', { x1: rx, x2: rx, y1: top - 4, y2: top + rows.length * rowH, stroke: C.text, 'stroke-width': 1.25, 'stroke-dasharray': '4 3' }, svg);
            const anchor = rx > plotX + plotW - 80 ? 'end' : 'middle';
            text(svg, rx, 12, opts.ref.label, { 'text-anchor': anchor, 'font-size': 11, fill: C.text, 'font-weight': 600 });
        }
        if (opts.axisLabel) {
            // under the ticks, right-aligned to the plot
            svg.setAttribute('height', height + 14);
            svg.setAttribute('viewBox', `0 0 ${width} ${height + 14}`);
            text(svg, plotX + plotW, height + 10, opts.axisLabel, { 'text-anchor': 'end', fill: C.muted, 'font-size': 11 });
        }
        bindTips(svg);
        return svg;
    }

    // ---------------------------------------------------------------------
    // Horizontal stacked bars: rows [{label, href, segments:[{value, colour, tip}], valueText}]
    // ---------------------------------------------------------------------
    function stacked(slot, rows, opts) {
        const width = slot.clientWidth;
        const rowH = opts.rowH || 30, barH = opts.barH || 16;
        const labelW = Math.max(...rows.map(r => textWidth(r.label, 12, 600))) + 14;
        const valueW = Math.max(...rows.map(r => textWidth(r.valueText || '', 12))) + 10;
        const plotX = labelW, plotW = Math.max(60, width - labelW - valueW);
        const max = opts.max || Math.max(...rows.map(r => r.segments.reduce((s, x) => s + x.value, 0)), 1);
        const ticks = opts.ticks || niceTicks(max);
        const scaleMax = Math.max(max, ticks[ticks.length - 1]);
        const x = (v) => (v / scaleMax) * plotW;
        const height = rows.length * rowH + (opts.noAxis ? 4 : 26);
        const svg = newSvg(slot, width, height, opts.label);

        if (!opts.noAxis) {
            ticks.forEach(t => {
                el('line', { x1: plotX + x(t), x2: plotX + x(t), y1: 0, y2: rows.length * rowH, stroke: t === 0 ? C.axis : C.grid }, svg);
                text(svg, plotX + x(t), rows.length * rowH + 16, (opts.tickFmt || num)(t), { 'text-anchor': 'middle', fill: C.muted, 'font-size': 11 });
            });
        }
        rows.forEach((r, i) => {
            const y = i * rowH, by = y + (rowH - barH) / 2;
            const row = el('g', {}, svg);
            const lab = text(row, 0, y + rowH / 2 + 4, r.label, { fill: C.text, 'font-weight': 600 });
            if (r.italic) lab.setAttribute('font-style', 'italic');
            let cx = plotX;
            const segs = r.segments.filter(s => s.value > 0);
            segs.forEach((s, j) => {
                const w = x(s.value);
                const last = j === segs.length - 1;
                const drawW = Math.max(0, w - (last ? 0 : 2));       // 2px surface gap between segments
                if (last) el('path', { d: hbarPath(cx, by, drawW, barH), fill: s.colour }, row);
                else el('rect', { x: cx, y: by, width: drawW, height: barH, fill: s.colour }, row);
                if (s.inside && drawW > textWidth(s.inside, 11, 600) + 10) {
                    text(row, cx + drawW / 2, by + barH / 2 + 4, s.inside, { 'text-anchor': 'middle', 'font-size': 11, 'font-weight': 600, fill: s.insideColour || '#fff' });
                }
                hit(row, cx, y + 2, w, rowH - 4, s.tip, s.href);
                cx += w;
            });
            text(row, cx + 6, y + rowH / 2 + 4, r.valueText || '', { fill: C.body });
        });
        bindTips(svg);
        return svg;
    }

    // ---------------------------------------------------------------------
    // Vertical columns: cols [{label, value, colour, valueText, tip, hatched, marker}]
    //   marker: a value drawn as a short dark tick across the column (e.g. "expected")
    // ---------------------------------------------------------------------
    function columns(slot, cols, opts) {
        const width = slot.clientWidth;
        const height = opts.height || 200;
        const left = 40, bottom = opts.sublabels ? 40 : 26, top = 18;
        const plotW = width - left - 4, plotH = height - top - bottom;
        const max = opts.max || Math.max(...cols.map(c => c.value || 0), 1);
        const ticks = opts.ticks || niceTicks(max, 4);
        const scaleMax = Math.max(max, ticks[ticks.length - 1]);
        const y = (v) => top + plotH - (v / scaleMax) * plotH;
        const slotW = plotW / cols.length;
        const barW = Math.min(opts.barW || 56, slotW * 0.62);
        const svg = newSvg(slot, width, height, opts.label);

        ticks.forEach(t => {
            el('line', { x1: left, x2: width - 4, y1: y(t), y2: y(t), stroke: t === 0 ? C.axis : C.grid }, svg);
            text(svg, left - 6, y(t) + 4, (opts.tickFmt || String)(t), { 'text-anchor': 'end', fill: C.muted, 'font-size': 11 });
        });
        cols.forEach((c, i) => {
            const cx = left + slotW * i + slotW / 2;
            const g = el('g', {}, svg);
            if (c.value !== null && c.value !== undefined) {
                const fill = c.hatched ? hatch(svg, c.colour) : c.colour;
                el('path', { d: vbarPath(cx - barW / 2, y(c.value), barW, y(0) - y(c.value)), fill, stroke: c.hatched ? c.colour : null }, g);
                text(g, cx, y(c.value) - 6, c.valueText || '', { 'text-anchor': 'middle', fill: C.text, 'font-size': 12, 'font-weight': 600 });
            }
            if (c.marker !== undefined && c.marker !== null) {
                el('line', { x1: cx - barW / 2 - 5, x2: cx + barW / 2 + 5, y1: y(c.marker), y2: y(c.marker), stroke: C.text, 'stroke-width': 2, 'stroke-dasharray': '3 2' }, g);
            }
            text(g, cx, height - bottom + 16, c.label, { 'text-anchor': 'middle', fill: C.body, 'font-size': 12 });
            if (opts.sublabels) text(g, cx, height - bottom + 31, c.sublabel || '', { 'text-anchor': 'middle', fill: C.muted, 'font-size': 11 });
            hit(g, left + slotW * i, top, slotW, plotH + bottom, c.tip);
        });
        bindTips(svg);
        return svg;
    }

    // ---------------------------------------------------------------------
    // Heatmap: rows/cols [{label, dot}], cells[r][c] = {shade 0..1, text, tip, outline}
    // ---------------------------------------------------------------------
    function heatmap(slot, rowsH, colsH, cells, opts) {
        const width = slot.clientWidth;
        const small = opts.small;
        const fontSize = small ? 10 : 12;
        const labelW = Math.max(...rowsH.map(r => textWidth(r.label, fontSize, 500))) + (rowsH.some(r => r.dot) ? 16 : 6) + 8;
        let cellW = Math.max(small ? 14 : 34, Math.min(opts.maxCell || 90, (width - labelW - 4) / colsH.length));
        // column labels that don't fit their cell are turned on their side
        const rotate = opts.rotateHeads || colsH.some(c => textWidth(c.label, fontSize, 500) + 8 > cellW);
        if (rotate) cellW = Math.max(small ? 14 : 34, Math.min(opts.maxCell || 90, (width - labelW - 30) / colsH.length));
        opts = Object.assign({}, opts, { rotateHeads: rotate });
        const cellH = small ? Math.max(14, Math.min(20, cellW)) : 34;
        const headH = rotate ? Math.max(...colsH.map(c => textWidth(c.label, fontSize, 500))) * 0.82 + 22
                             : (colsH.some(c => c.dot) ? 34 : 24);
        const height = headH + rowsH.length * cellH + 4;
        const svgW = Math.min(width, labelW + cellW * colsH.length + (opts.rotateHeads ? 30 : 4));
        const svg = newSvg(slot, svgW, height, opts.label);

        colsH.forEach((c, j) => {
            const cx = labelW + j * cellW + cellW / 2;
            const g = el('g', {}, svg);
            if (opts.rotateHeads) {
                const t = text(g, 0, 0, c.label, { 'font-size': fontSize, fill: C.body, 'font-weight': 500 });
                t.setAttribute('transform', `translate(${cx + 2},${headH - 12}) rotate(-55)`);
                if (c.dot) el('circle', { cx: cx, cy: headH - 5, r: 2.5, fill: c.dot }, g);
            } else {
                if (c.dot) el('circle', { cx, cy: 5, r: 4, fill: c.dot }, g);
                text(g, cx, headH - 6, c.label, { 'text-anchor': 'middle', 'font-size': fontSize, fill: C.body, 'font-weight': 500 });
            }
        });
        rowsH.forEach((r, i) => {
            const y = headH + i * cellH;
            const g = el('g', {}, svg);
            let lx = 0;
            if (r.dot) { el('circle', { cx: 5, cy: y + cellH / 2, r: small ? 3 : 4.5, fill: r.dot }, g); lx = 16; }
            const lab = text(g, lx, y + cellH / 2 + fontSize / 3, r.label, { 'font-size': fontSize, fill: C.text, 'font-weight': 500 });
            if (r.italic) lab.setAttribute('font-style', 'italic');
            if (r.href) { /* row labels as links are handled by the table view */ }
            colsH.forEach((c, j) => {
                const cell = cells[i][j];
                const cx = labelW + j * cellW;
                const fill = cell.shade > 0 ? blue(0.1 + cell.shade * 0.9) : '#F4F6F8';
                const host = cell.href ? el('a', { href: cell.href, class: 'viz-link' }, g) : g;
                el('rect', { x: cx + 1, y: y + 1, width: cellW - 2, height: cellH - 2, rx: small ? 2 : 4, fill, class: 'viz-cell', 'data-tip': cell.tip }, host);
                if (cell.outline) el('rect', { x: cx + 1.5, y: y + 1.5, width: cellW - 3, height: cellH - 3, rx: small ? 2 : 4, fill: 'none', stroke: C.text, 'stroke-width': 1.5, 'pointer-events': 'none' }, host);
                if (cell.text && (!small || cellW >= 18)) {
                    text(host, cx + cellW / 2, y + cellH / 2 + fontSize / 3, cell.text, {
                        'text-anchor': 'middle', 'font-size': small ? 9 : 12, 'font-weight': cell.outline ? 700 : 500,
                        fill: cell.shade > 0.5 ? '#fff' : C.text, 'pointer-events': 'none',
                    });
                }
            });
        });
        bindTips(svg);
        return svg;
    }

    // Ramp legend for heatmaps: light -> dark with end labels
    function rampLegend(slot, lowLabel, highLabel) {
        const div = document.createElement('div');
        div.className = 'viz-ramp';
        const lo = document.createElement('span'); lo.textContent = lowLabel;
        const bar = document.createElement('span'); bar.className = 'viz-ramp-bar';
        bar.style.background = `linear-gradient(to right, ${blue(0.1)}, ${blue(0.55)}, ${blue(1)})`;
        const hi = document.createElement('span'); hi.textContent = highLabel;
        div.append(lo, bar, hi);
        slot.appendChild(div);
    }

    // 95% Wilson score interval for k successes out of n (as fractions)
    function wilson(k, n) {
        if (!n) return [0, 1];
        const z = 1.96, p = k / n, z2 = z * z;
        const centre = (p + z2 / (2 * n)) / (1 + z2 / n);
        const half = (z * Math.sqrt(p * (1 - p) / n + z2 / (4 * n * n))) / (1 + z2 / n);
        return [Math.max(0, centre - half), Math.min(1, centre + half)];
    }

    // =====================================================================
    // The charts, by slot id
    // =====================================================================
    const STAGES = [
        // report stages in workflow order; colours match the status chips
        { key: 'pending', label: 'Awaiting report', colour: () => token('--status-pending-fill', '#E9A23B'), ink: '#0F1B2A' },
        { key: 'draft', label: 'Report draft', colour: () => token('--status-draft-fill', '#7FA7CF'), ink: '#0F1B2A' },
        { key: 'released', label: 'Report released', colour: () => token('--status-released-fill', '#1E8A5A'), ink: '#fff' },
    ];

    const charts = {

        // ---- Dashboard: where each model's predictions are in the review process
        'chart-pipeline'(slot, data) {
            if (!data.models.length) return false;
            const rows = data.models.map(m => {
                const total = STAGES.reduce((s, st) => s + (m[st.key] || 0), 0);
                return {
                    label: m.label,
                    segments: STAGES.map(st => ({
                        value: total ? (m[st.key] || 0) / total * 100 : 0,
                        colour: st.colour(),
                        inside: num(m[st.key] || 0),
                        insideColour: st.ink,
                        tip: `${m.label}\n${st.label}: ${num(m[st.key] || 0)} of ${num(total)} (${pct(total ? (m[st.key] || 0) / total * 100 : 0)})`,
                        href: 'research-predictions.php?tab=all&status=' + st.key + '&version=' + encodeURIComponent(m.model),
                    })),
                    valueText: pct(total ? (m.released || 0) / total * 100 : 0, 0) + ' released',
                };
            });
            legend(slot, STAGES.map(st => [st.colour(), st.label]));
            stacked(slot, rows, { max: 100, ticks: [0, 25, 50, 75, 100], tickFmt: v => v + '%', rowH: 40, barH: 22, label: 'Share of each model version\'s predictions at each review stage' });
        },

        // ---- Dashboard: latest model accuracy by organ group
        'chart-group-accuracy'(slot, data) {
            const groups = data.groups.filter(g => g.n > 0);
            if (!groups.length) return false;
            const correct = groups.reduce((s, g) => s + g.model_pct * g.n / 100, 0);
            const total = groups.reduce((s, g) => s + g.n, 0);
            const overall = correct / total * 100;
            const rows = groups.slice().sort((a, b) => b.model_pct - a.model_pct || b.n - a.n).map(g => {
                const [lo, hi] = wilson(Math.round(g.model_pct * g.n / 100), g.n);
                return {
                    label: shortGroup(g.group, g.label), dot: groupColour(g.group), value: g.model_pct,
                    colour: groupColour(g.group), valueText: pct(g.model_pct) + '  ·  ' + num(g.n),
                    hatched: g.n < 30,
                    tip: `${g.label}\nMatched ${pct(g.model_pct)} of ${num(g.n)} patients\n95% interval ${pct(lo * 100, 0)}–${pct(hi * 100, 0)}` + (g.n < 30 ? '\nFew patients: treat with care' : ''),
                };
            });
            hbars(slot, rows, {
                max: 100, ticks: [0, 25, 50, 75, 100], tickFmt: v => v + '%', ref: { value: overall, label: 'All ' + pct(overall) },
                label: 'Share of predictions matching the diagnosis, by organ group',
            });
            note(slot, 'Value · patients. Hatched: fewer than 30 patients.');
        },

        // ---- Dashboard: patients with a mutation in each picked gene
        'chart-genes'(slot, data, state) {
            const genes = Object.keys(data.genes);
            if (!genes.length) return false;
            state.view = state.view || 'count';
            toggle(slot, [['count', 'Patients'], ['share', '% of each organ group']], state.view, v => { state.view = v; state.redraw(); }, 'Show the gene chart as');
            const groups = data.groups;
            if (state.view === 'count') {
                const rows = genes.map(gene => {
                    const total = groups.reduce((s, g) => s + (data.genes[gene][g.group] || 0), 0);
                    return {
                        label: gene, italic: true,
                        segments: groups.map(g => ({
                            value: data.genes[gene][g.group] || 0, colour: groupColour(g.group),
                            tip: `${gene} · ${g.label}\n${num(data.genes[gene][g.group] || 0)} patients (${pct(total ? (data.genes[gene][g.group] || 0) / total * 100 : 0, 0)} of ${gene} carriers)`,
                            href: 'researcher-dashboard.php?gene=' + encodeURIComponent(gene) + '#explorer-heading',
                        })),
                        valueText: num(total),
                    };
                });
                stacked(slot, rows, { label: 'Patients with a mutation in each gene, by organ group' });
                note(slot, 'Bar length: patients with at least one mutation in the gene. Click a segment to open the gene in the mutation explorer.');
            } else {
                const sizes = data.group_patients || {};
                let maxShare = 0;
                const cells = genes.map(gene => groups.map(g => {
                    const n = data.genes[gene][g.group] || 0, size = sizes[g.group] || 0;
                    const share = size ? n / size : 0;
                    maxShare = Math.max(maxShare, share);
                    return { share, n, size, gene, g };
                }));
                const grid = cells.map(row => row.map(c => ({
                    shade: maxShare ? c.share / maxShare : 0,
                    text: c.n ? pct(c.share * 100, 0) : '',
                    tip: `${c.gene} · ${c.g.label}\n${num(c.n)} of ${num(c.size)} patients (${pct(c.share * 100)})`,
                })));
                heatmap(slot, genes.map(gn => ({ label: gn, italic: true })),
                    groups.map(g => ({ label: shortGroup(g.group, g.label), dot: groupColour(g.group) })), grid,
                    { label: 'Share of each organ group\'s patients with a mutation in each gene', maxCell: 96 });
                rampLegend(slot, '0%', pct(maxShare * 100, 0) + ' of the group');
                note(slot, 'Each cell: the share of that organ group\'s patients with a mutation in the gene, so large groups don\'t dominate.');
            }
        },

        // ---- Doctors: how often the latest model matched each doctor's patients
        'chart-doctor-accuracy'(slot, data) {
            const docs = data.doctors.filter(d => d.n > 0 && d.model_pct !== null);
            if (!docs.length) return false;
            docs.sort((a, b) => b.model_pct - a.model_pct || b.n - a.n);
            const pooled = docs.reduce((s, d) => s + d.model_pct * d.n / 100, 0) / docs.reduce((s, d) => s + d.n, 0) * 100;
            const rows = docs.map(d => {
                const k = Math.round(d.model_pct * d.n / 100);
                const [lo, hi] = wilson(k, d.n);
                return Object.assign({}, d, { k, lo: lo * 100, hi: hi * 100 });
            });
            const minX = Math.max(0, Math.floor(Math.min(...rows.map(r => r.lo), pooled) / 10) * 10);
            const width = slot.clientWidth, rowH = 28, top = 22;
            const labelW = Math.min(width * 0.38, Math.max(...rows.map(r => textWidth(r.name, 12))) + 12);
            const valueW = Math.max(...rows.map(r => textWidth(pct(r.model_pct) + '  ·  ' + num(r.n), 12))) + 12;
            const plotX = labelW, plotW = width - labelW - valueW;
            const x = (v) => plotX + (v - minX) / (100 - minX) * plotW;
            const height = top + rows.length * rowH + 26;
            const svg = newSvg(slot, width, height, 'Share of each doctor\'s patients whose prediction matched the diagnosis, with 95% intervals');
            const ticks = []; for (let t = minX; t <= 100; t += (100 - minX) > 40 ? 20 : 5) ticks.push(t);
            ticks.forEach(t => {
                el('line', { x1: x(t), x2: x(t), y1: top, y2: top + rows.length * rowH, stroke: C.grid }, svg);
                text(svg, x(t), top + rows.length * rowH + 16, t + '%', { 'text-anchor': 'middle', fill: C.muted, 'font-size': 11 });
            });
            const px = x(pooled);
            el('line', { x1: px, x2: px, y1: top - 4, y2: top + rows.length * rowH, stroke: C.text, 'stroke-dasharray': '4 3', 'stroke-width': 1.25 }, svg);
            text(svg, px, 12, 'All doctors ' + pct(pooled), { 'text-anchor': px > plotX + plotW - 70 ? 'end' : 'middle', 'font-size': 11, 'font-weight': 600, fill: C.text });
            rows.forEach((r, i) => {
                const y = top + i * rowH + rowH / 2;
                const g = el('g', {}, svg);
                text(g, 0, y + 4, r.name, { fill: C.text });
                el('line', { x1: x(r.lo), x2: x(r.hi), y1: y, y2: y, stroke: C.primary, 'stroke-opacity': 0.45, 'stroke-width': 3, 'stroke-linecap': 'round' }, g);
                el('circle', { cx: x(r.model_pct), cy: y, r: 5.5, fill: C.primary, stroke: C.surface, 'stroke-width': 2 }, g);
                text(g, plotX + plotW + 10, y + 4, pct(r.model_pct) + '  ·  ' + num(r.n), { fill: C.body });
                hit(g, 0, y - rowH / 2, width, rowH,
                    `${r.name}\nMatched ${num(r.k)} of ${num(r.n)} (${pct(r.model_pct)})\n95% interval ${pct(r.lo, 0)}–${pct(r.hi, 0)}` + (r.avg_rating !== null ? `\nAverage rating given ${r.avg_rating.toFixed(1)} / 5` : ''),
                    'research-doctor.php?id=' + r.id);
            });
            bindTips(svg);
            note(slot, `Dot: matched %. Line: 95% interval (wider when a doctor has fewer patients). Axis starts at ${minX}%. Value · predictions.`);
        },

        // ---- Doctor detail: their ratings 1-5
        'chart-doctor-ratings'(slot, data) {
            const total = data.ratings.reduce((s, r) => s + r.count, 0);
            if (!total) return false;
            columns(slot, data.ratings.map(r => ({
                label: r.rating + ' / 5', value: r.count, colour: ratingColour(r.rating), valueText: num(r.count),
                tip: `Rated ${r.rating} / 5\n${num(r.count)} reviews (${pct(r.count / total * 100, 0)})`,
            })), { height: 190, label: 'How many reviews gave each rating', tickFmt: num });
        },

        // ---- Patient record: journey as three lanes on a days axis
        'chart-patient-timeline'(slot, data) {
            const events = data.events;
            if (!events.length) return false;
            // the oncologist workflow, top to bottom; a lane with no events is left out
            const lanes = [
                ['diagnosis', 'Diagnosis', C.text, 'diamond'],
                ['assessment', 'Doctor\'s call', token('--accent', '#6C4BB4'), 'diamond'],
                ['model', 'Model runs', C.primary, 'circle'],
                ['report', 'Report released', C.success, 'square'],
                ['review', 'Feedback', C.muted, 'square'],
            ].filter(([type]) => type === 'diagnosis' || type === 'model' || events.some(e => e.type === type));
            const width = slot.clientWidth, laneH = 34, top = 6, labelW = 112;
            const maxDay = Math.max(...events.map(e => e.day), 1);
            const ticks = niceTicks(maxDay, 5);
            const scaleMax = ticks[ticks.length - 1];
            const plotW = width - labelW - 16;
            const x = (d) => labelW + d / scaleMax * plotW;
            const height = top + lanes.length * laneH + 24;
            const svg = newSvg(slot, width, height, 'Timeline of this patient\'s diagnosis, model runs and reviews');
            ticks.forEach(t => {
                el('line', { x1: x(t), x2: x(t), y1: top, y2: top + lanes.length * laneH, stroke: C.grid }, svg);
                text(svg, x(t), top + lanes.length * laneH + 16, num(t), { 'text-anchor': 'middle', fill: C.muted, 'font-size': 11 });
            });
            lanes.forEach(([type, label, colour, shape], i) => {
                const y = top + i * laneH + laneH / 2;
                text(svg, 0, y + 4, label, { fill: C.text, 'font-weight': 500 });
                el('line', { x1: labelW, x2: labelW + plotW, y1: y, y2: y, stroke: C.axis }, svg);
                // events on the same day in a lane are fanned out slightly so each stays hoverable
                const seen = {};
                events.filter(e => e.type === type).forEach(e => {
                    const k = seen[e.day] = (seen[e.day] || 0) + 1;
                    const cx = x(e.day) + (k - 1) * 9, g = el('g', {}, svg);
                    if (shape === 'diamond') el('path', { d: `M${cx},${y - 7}L${cx + 7},${y}L${cx},${y + 7}L${cx - 7},${y}Z`, fill: colour, stroke: C.surface, 'stroke-width': 2 }, g);
                    else if (shape === 'square') el('rect', { x: cx - 6, y: y - 6, width: 12, height: 12, rx: 2, fill: colour, stroke: C.surface, 'stroke-width': 2 }, g);
                    else el('circle', { cx, cy: y, r: 6.5, fill: colour, stroke: C.surface, 'stroke-width': 2 }, g);
                    hit(g, cx - 10, y - laneH / 2, 20, laneH, `${e.label}\nDay ${num(e.day)} · ${e.month}`);
                });
            });
            bindTips(svg);
        },

        // ---- Patient record: mutations by impact level
        'chart-patient-impact'(slot, data) {
            const total = data.impacts.reduce((s, i) => s + i.count, 0);
            if (!total) return false;
            const names = { high: 'High', moderate: 'Moderate', low: 'Low', modifier: 'Modifier' };
            const base = location.search.replace(/([?&])(impact|mpage)=[^&]*/g, '$1').replace(/[?&]+$/, '');
            const sep = base.includes('?') ? '&' : '?';
            hbars(slot, data.impacts.map(i => ({
                label: names[i.level] || i.level, dot: token('--impact-' + i.level, C.muted), value: i.count,
                colour: token('--impact-' + i.level, C.muted), valueText: num(i.count) + '  ·  ' + pct(i.count / total * 100, 0),
                tip: `${names[i.level]} impact\n${num(i.count)} mutations (${pct(i.count / total * 100)})\nClick to list them`,
                href: (base || '?') + (base ? sep : '') + 'impact=' + i.level + '#mutations-heading',
            })), { label: 'Number of this patient\'s mutations at each impact level', tickFmt: num });
        },

        // ---- Prediction: probabilities, top 5 + the diagnosis + everything else
        'chart-probabilities'(slot, data) {
            const codes = data.cancer_types;
            if (!codes.length) return false;
            const meta = data.meta || {};
            const shown = codes.slice(0, 5);
            const dxRank = data.diagnosis ? codes.indexOf(data.diagnosis) : -1;
            if (dxRank >= 5) shown.push(data.diagnosis);
            const docRank = data.doctor ? codes.indexOf(data.doctor) : -1;
            if (docRank >= 5 && !shown.includes(data.doctor)) shown.push(data.doctor);
            const rest = codes.filter(c => !shown.includes(c));
            const restSum = rest.reduce((s, c) => s + data.probabilities[c], 0);
            const rows = shown.map((c, i) => ({
                label: c, dot: groupColour((meta[c] || {}).group || 'other'),
                value: data.probabilities[c],
                colour: i === 0 ? C.primary : token('--primary-muted', '#8DB9C8'),
                outline: c === data.diagnosis ? C.success : null,
                tag: [c === data.diagnosis ? 'Diagnosis' : null, c === data.doctor ? 'Doctor' : null].filter(Boolean).join(' · ') || null,
                tagBg: c === data.diagnosis ? '#E4F4EC' : '#EFEAF8',
                tagColour: c === data.diagnosis ? C.success : token('--accent', '#6C4BB4'),
                bold: i === 0,
                valueText: pct(data.probabilities[c]) + (i === 0 ? '  · call' : (c === data.diagnosis && dxRank >= 5 ? `  · rank ${dxRank + 1}` : '')),
                tip: `${c} · ${(meta[c] || {}).name || ''}\n${pct(data.probabilities[c], 2)} probability, rank ${codes.indexOf(c) + 1} of ${codes.length}`
                     + (c === data.diagnosis ? '\nThe recorded diagnosis' : '') + (c === data.doctor ? '\nThe doctor\'s initial call' : ''),
            }));
            if (rest.length) rows.push({
                label: `Other ${rest.length} types`, value: restSum, colour: '#C9D3DD', valueText: pct(restSum),
                tip: `Other ${rest.length} types together\n${pct(restSum, 2)}\nLargest: ${rest[0]} ${pct(data.probabilities[rest[0]], 2)}`,
            });
            hbars(slot, rows, { max: 100, ticks: [0, 25, 50, 75, 100], tickFmt: v => v + '%', label: 'The model\'s probability for each cancer type, with the recorded diagnosis marked' });
        },

        // ---- Model performance: confusion matrix, organ groups or all 33 types
        'chart-confusion'(slot, data, state) {
            state.view = state.view || 'groups';
            toggle(slot, [['groups', 'Organ groups'], ['types', 'All 33 types']], state.view, v => { state.view = v; state.redraw(); }, 'Show the confusion matrix by');
            const small = state.view === 'types';
            let rowsH, counts, link = null;
            if (!small) {
                rowsH = data.groups.map(g => ({ label: shortGroup(g.group, g.label), dot: groupColour(g.group), full: g.label }));
                counts = data.cells;
            } else {
                const keep = data.types.codes.map((_, i) => data.types.counts[i].some(v => v > 0) || data.types.counts.some(r => r[i] > 0));
                const idx = data.types.codes.map((_, i) => i).filter(i => keep[i]);
                rowsH = idx.map(i => ({ label: data.types.codes[i], dot: groupColour((data.types.groups || [])[i] || 'other'), full: data.types.codes[i], id: (data.types.ids || [])[i] }));
                counts = idx.map(i => idx.map(j => data.types.counts[i][j]));
                if (data.link) link = (r, c) => data.link + '&dx=' + rowsH[r].id + '&cancer=' + rowsH[c].id;
            }
            const grid = counts.map((row, i) => {
                const total = row.reduce((s, v) => s + v, 0);
                return row.map((v, j) => ({
                    shade: total ? v / total : 0,
                    text: v ? num(v) : '',
                    outline: i === j && v > 0,
                    tip: `Diagnosed ${rowsH[i].full}\nCalled ${rowsH[j].full}: ${num(v)} of ${num(total)} (${pct(total ? v / total * 100 : 0)})`,
                    href: link && v && i !== j ? link(i, j) : null,
                }));
            });
            heatmap(slot, rowsH, rowsH.map(r => ({ label: r.label, dot: r.dot })), grid,
                { small, rotateHeads: small, maxCell: 96, label: 'Confusion matrix: recorded diagnosis against the model\'s call' });
            rampLegend(slot, '0% of the row', '100%');
            note(slot, small ? 'Shade: share of that diagnosis given each call. Outlined: correct calls. Click an off-diagonal cell to list those predictions.'
                             : 'Shade: share of that diagnosis group given each call. Outlined: correct group.');
        },

        // ---- Prediction (logistic-regression model): genes behind the call
        'chart-prediction-genes'(slot, data) {
            if (!data.genes || !data.genes.length) return false;
            const max = Math.max(...data.genes.map(g => g.weight));
            hbars(slot, data.genes.map(g => ({
                label: g.gene, italic: true, value: g.weight,
                colour: g.in_sample ? C.primary : token('--primary-muted', '#8DB9C8'),
                tag: g.in_sample ? 'Mutated' : null, tagBg: '#E3F0F4', tagColour: C.primary,
                valueText: g.weight.toFixed(2),
                tip: `${g.gene}\nWeight ${g.weight.toFixed(3)} towards ${data.type}\n` + (g.in_sample ? 'Mutated in this patient: pushed the call up' : 'Not mutated in this patient'),
            })), { max, label: 'Genes with the largest weights towards the called type', tickFmt: v => v.toFixed(1), axisLabel: 'Weight towards ' + data.type });
            legend(slot, [[C.primary, 'Mutated in this patient'], [token('--primary-muted', '#8DB9C8'), 'Not mutated (strongest other genes)']]);
        },

        // ---- Model performance: doctor's initial assessment vs the model, on the same predictions
        'chart-doctor-vs-model'(slot, data) {
            if (!data.n) return false;
            const outcomes = [
                ['both_right', 'Both right', C.success],
                ['model_only', 'Only the model right', C.series1],
                ['doctor_only', 'Only the doctor right', token('--accent', '#6C4BB4')],
                ['both_wrong', 'Both wrong', token('--impact-high', '#B42318')],
            ];
            stacked(slot, [{
                label: 'Predictions',
                segments: outcomes.map(([key, name, colour]) => ({
                    value: data[key] / data.n * 100, colour, inside: data[key] ? num(data[key]) : '',
                    tip: `${name}\n${num(data[key])} of ${num(data.n)} (${pct(data[key] / data.n * 100)})`,
                })),
                valueText: num(data.n),
            }], { max: 100, ticks: [0, 25, 50, 75, 100], tickFmt: v => v + '%', rowH: 44, barH: 26, label: 'Outcomes when both the doctor and the model made a call' });
            legend(slot, outcomes.map(([, name, colour]) => [colour, name]));
        },

        // ---- Model performance: accuracy by model version
        'chart-version-accuracy'(slot, data) {
            if (!data.versions.length) return false;
            const width = slot.clientWidth, groupH = 52, barH = 16, top = 4;
            const labelW = Math.max(...data.versions.map(v => textWidth(v.label, 12, 600))) + 14;
            const plotW = width - labelW - 60;
            const x = (v) => labelW + v / 100 * plotW;
            const height = top + data.versions.length * groupH + 26;
            legend(slot, [[C.series1, 'Accuracy'], [C.series2, 'Balanced accuracy (each cancer type counts equally)']]);
            const svg = newSvg(slot, width, height, 'Accuracy and balanced accuracy for each model version');
            [0, 25, 50, 75, 100].forEach(t => {
                el('line', { x1: x(t), x2: x(t), y1: top, y2: top + data.versions.length * groupH, stroke: t ? C.grid : C.axis }, svg);
                text(svg, x(t), top + data.versions.length * groupH + 16, t + '%', { 'text-anchor': 'middle', fill: C.muted, 'font-size': 11 });
            });
            data.versions.forEach((v, i) => {
                const y = top + i * groupH;
                const g = el('g', {}, svg);
                text(g, 0, y + groupH / 2 + 4, v.label, { fill: C.text, 'font-weight': 600 });
                [['accuracy_pct', C.series1, 'Accuracy'], ['balanced_pct', C.series2, 'Balanced accuracy']].forEach(([key, colour, name], j) => {
                    const by = y + 8 + j * (barH + 4);
                    el('path', { d: hbarPath(labelW, by, x(v[key]) - labelW, barH), fill: colour }, g);
                    text(g, x(v[key]) + 6, by + barH - 3, pct(v[key]), { fill: C.text, 'font-weight': 600 });
                    hit(g, labelW, by - 2, plotW + 60, barH + 4, `${v.label}\n${name}: ${pct(v[key])}\n${num(v.n)} predictions`);
                });
            });
            bindTips(svg);
        },

        // ---- Model performance: accuracy for each of the 33 types
        'chart-type-accuracy'(slot, data) {
            if (!data.types.length) return false;
            const total = data.types.reduce((s, t) => s + t.n, 0);
            const overall = data.types.reduce((s, t) => s + t.model_pct * t.n / 100, 0) / total * 100;
            hbars(slot, data.types.map(t => {
                const [lo, hi] = wilson(Math.round(t.model_pct * t.n / 100), t.n);
                return {
                    label: t.type, dot: groupColour(t.group), value: t.model_pct, colour: groupColour(t.group),
                    hatched: t.n < 10, valueText: pct(t.model_pct, 0) + '  ·  ' + num(t.n),
                    tip: `${t.type} · ${t.name}\nMatched ${pct(t.model_pct)} of ${num(t.n)}\n95% interval ${pct(lo * 100, 0)}–${pct(hi * 100, 0)}` + (t.n < 10 ? '\nFew cases: treat with care' : ''),
                    href: data.link ? data.link + '&dx=' + t.id + '&match=no' : null,
                };
            }), { max: 100, ticks: [0, 25, 50, 75, 100], tickFmt: v => v + '%', rowH: 21, barH: 12, ref: { value: overall, label: 'All ' + pct(overall) }, label: 'Accuracy for each cancer type' });
            note(slot, 'Value · predictions. Hatched: fewer than 10. Click a type to list its wrong calls.');
        },

        // ---- Model performance: calibration (is a confident model right more often?)
        'chart-calibration'(slot, data) {
            const bands = data.bands;
            if (!bands.some(b => b.n)) return false;
            columns(slot, bands.map(b => ({
                label: b.from === 0 ? '<' + b.to + '%' : b.from + (b.to >= 100 ? '+' : '–' + b.to),
                sublabel: num(b.n) + ' pred.',
                value: b.correct_pct, colour: C.series1, hatched: b.n > 0 && b.n < 5,
                valueText: b.correct_pct === null ? '' : pct(b.correct_pct, 0),
                marker: b.n ? b.mean_conf : null,
                tip: b.n ? `Confidence ${b.from}–${Math.min(b.to, 100)}%\n${num(b.n)} predictions, ${pct(b.correct_pct)} correct\nAverage confidence ${pct(b.mean_conf)}` + (b.n < 5 ? '\nFewer than 5: treat with care' : '')
                         : `Confidence ${b.from}–${Math.min(b.to, 100)}%\nNo predictions`,
            })), { max: 100, ticks: [0, 25, 50, 75, 100], tickFmt: v => v + '%', height: 230, sublabels: true, barW: 44, label: 'Share correct in each confidence band, against the average confidence' });
            legend(slot, [[C.series1, '% correct'], [C.text, 'Average confidence (where a well-calibrated model would be)', 'dash']]);
        },
    };

    function shortGroup(key, label) {
        const short = { breast_gyn: 'Breast/gyn', urinary: 'Urinary', digestive: 'Digestive', lung_hn: 'Lung/H&N',
                        endocrine: 'Endocrine', brain: 'Brain', skin_eye: 'Skin/eye', blood: 'Blood' };
        return short[key] || label;
    }

    // =====================================================================
    // Wire every slot on the page
    // =====================================================================
    function setUp(id, draw) {
        const slot = document.getElementById(id);
        const dataEl = document.getElementById(id + '-data');
        if (!slot || !dataEl) return;
        let data;
        try { data = JSON.parse(dataEl.textContent); } catch (e) { return; }

        // Move the HTML fallback under the chart, behind "Show as table"
        const fallback = Array.from(slot.childNodes);
        const label = slot.getAttribute('aria-label') || '';
        const details = document.createElement('details');
        details.className = 'viz-table';
        const summary = document.createElement('summary');
        summary.textContent = 'Show as table';
        details.appendChild(summary);
        fallback.forEach(n => details.appendChild(n));

        // The slot now holds controls as well as the picture, so the "img" role moves to the SVG
        slot.removeAttribute('role');
        slot.removeAttribute('aria-label');
        slot.classList.add('viz');

        const state = {};
        let lastWidth = 0;
        state.redraw = () => {
            slot.replaceChildren();
            tip.hidden = true;
            if (draw(slot, data, state) === false) {
                // nothing to draw: put the fallback (its "no data" message) back
                fallback.forEach(n => slot.appendChild(n));
                details.remove();
                slot.setAttribute('role', 'img');
                slot.setAttribute('aria-label', label);
                return;
            }
            const svg = slot.querySelector('svg');
            if (svg && !svg.getAttribute('aria-label')) svg.setAttribute('aria-label', label);
            if (!details.isConnected) slot.after(details);
        };
        state.redraw();
        lastWidth = slot.clientWidth;

        if ('ResizeObserver' in window) {
            let timer = null;
            new ResizeObserver(() => {
                if (Math.abs(slot.clientWidth - lastWidth) < 4) return;
                clearTimeout(timer);
                timer = setTimeout(() => { lastWidth = slot.clientWidth; state.redraw(); }, 120);
            }).observe(slot);
        }
    }

    function init() {
        Object.keys(charts).forEach(id => setUp(id, charts[id]));
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
