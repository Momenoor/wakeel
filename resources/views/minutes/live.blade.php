{{--
    The live view of a meeting's minutes — the window the expert shares in
    the meeting (Teams), so the attendees see the minutes as they're
    written. Updated every two seconds from what "Record the meeting"
    saves; where it is being written is shown briefly and, with "Follow"
    on, scrolled to. The meeting is joined from its bar, and a file from
    the matter's OneDrive folders ($files — MinutesLiveFilesController)
    is shown over the minutes, which go on being drawn behind it: one the
    viewer picks from the Files list, or the one the office chose on
    Record the meeting ($shown, and the feed's file), on every view.

    The minutes are shown on their pages, as the PDF has them: the
    letterhead's background and placed elements ($layout — LetterPdf::liveLayout),
    the page's margins, its watermark, the text flowing on to the next page where it
    is full or the template breaks it, and what follows the text at each page's foot.
    Everything on a page is in millimetres and points, and A+ / A− zoom the
    whole page.
--}}
<!DOCTYPE html>
<html lang="{{ $rtl ? 'ar' : 'en' }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <link rel="stylesheet" href="{{ asset('fonts/Boutros.css') }}">
    {!! \App\Support\InterfaceFont::css() !!}
    <style>
        :root { --z: 1.25; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e5e7eb; color: #111827; font-family: var(--font-family, 'Boutros MBC Dinkum', Tahoma, Arial, sans-serif); }
        .bar { position: sticky; top: 0; z-index: 10; display: flex; align-items: center; gap: .75rem; padding: .5rem 1rem; background: #111827; color: #f9fafb; font-size: 14px; }
        .bar .title { flex: 1; font-weight: 600; }
        .bar button, .bar label { background: rgba(255,255,255,.12); color: inherit; border: 0; border-radius: .4rem; padding: .3rem .6rem; font: inherit; cursor: pointer; }
        .dot { display: inline-block; width: .6rem; height: .6rem; border-radius: 50%; background: #22c55e; box-shadow: 0 0 6px 2px rgba(34,197,94,.6); margin-inline-end: .35rem; }
        .dot.off { background: #ef4444; box-shadow: none; }

        /* The matter's files: a list under the bar, and the one chosen over the minutes. */
        #filesWrap { position: relative; }
        #filesPanel { position: absolute; top: calc(100% + .4rem); inset-inline-end: 0; width: min(26rem, calc(100vw - 2rem)); max-height: 70vh; display: flex; flex-direction: column; background: #fff; color: #111827; border-radius: .5rem; box-shadow: 0 8px 30px rgba(0,0,0,.3); overflow: hidden; }
        #filesPanel[hidden] { display: none; }
        #filesSearch { margin: .5rem; padding: .4rem .6rem; border: 1px solid #d1d5db; border-radius: .4rem; font: inherit; }
        #filesList { list-style: none; margin: 0; padding: 0 0 .25rem; overflow-y: auto; }
        #filesList button { display: block; width: 100%; text-align: start; background: none; color: inherit; border: 0; border-radius: 0; padding: .45rem .75rem; font: inherit; cursor: pointer; }
        #filesList button:hover { background: #eff6ff; }
        /* A name or a path in Arabic beside one in Latin letters: each read its own way. */
        #filesList .name, #filesList .where, #viewerBar .name { unicode-bidi: plaintext; }
        #filesList .name { display: block; font-weight: 600; word-break: break-word; }
        #filesList .where { display: block; font-size: 12px; color: #6b7280; }
        #filesList .note { padding: .6rem .75rem; color: #6b7280; }
        #viewer { position: fixed; inset: 0; z-index: 5; display: flex; flex-direction: column; background: #374151; }
        #viewer[hidden] { display: none; }
        #viewerBar { display: flex; align-items: center; gap: .75rem; padding: .4rem 1rem; background: #1f2937; color: #f9fafb; font-size: 14px; }
        #viewerBar .name { flex: 1; font-weight: 600; word-break: break-word; }
        #viewerBar a, #viewerBar button { background: rgba(255,255,255,.12); color: inherit; border: 0; border-radius: .4rem; padding: .3rem .6rem; font: inherit; cursor: pointer; text-decoration: none; white-space: nowrap; }
        #frame { flex: 1; width: 100%; border: 0; background: #fff; }
        #viewerNote { padding: 2rem; text-align: center; color: #f9fafb; }

        /* The pages, side by side down the screen. */
        #pages { zoom: var(--z); display: flex; flex-direction: column; align-items: center; gap: 12px; padding: 16px 0 32px; }
        .page { position: relative; flex: none; overflow: hidden; background: #fff no-repeat 0 0 / 100% 100%; box-shadow: 0 1px 10px rgba(0,0,0,.18); }
        /* The letterhead's placed elements: millimetres from the corner they are placed from. */
        .layer { position: absolute; inset: 0; direction: ltr; pointer-events: none; }
        .layer img { display: block; }
        /* The text, as in the PDF: 12 pt, line spacing 1.55, justified. */
        .text, .foot { position: absolute; font-size: 12pt; line-height: 1.55; text-align: justify; }
        .text { overflow: hidden; }
        .text > .after { margin-top: 4mm; }
        .watermark { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; }
        .watermark span { white-space: nowrap; transform: rotate(-45deg); color: #000; font-family: 'Boutros MBC Dinkum', Tahoma, sans-serif; }
        .watermark img { max-width: 100%; max-height: 100%; }
        .text p { margin: 0 0 6pt; }
        {!! $fonts !!}
        .layer, .foot { font-family: {!! \App\Support\EditorFonts::LETTER_STACK !!}; }
        .text ol, .text ul { margin: 0 0 6pt; padding-inline-start: 18pt; }
        .text li { margin-bottom: 3pt; }
        .text > :is(h1, h2, h3):first-child { margin-top: 0; }
        .text h1 { font-size: 18pt; } .text h2 { font-size: 16pt; } .text h3 { font-size: 14pt; }
        /* Tables as the PDF engine sets them: collapsed, a cell with 4 pt around it, its text in the middle, its lines at 1.2 and
           no space between its paragraphs — a cell's own border, shading, alignment and line height (inline) win. */
        .page table { border-collapse: collapse; width: 100%; margin: 0; line-height: 1.2; }
        .text td, .text th { border: 1px solid #9ca3af; padding: 4pt; vertical-align: middle; }
        .text th { text-align: center; }
        .page :is(td, th) :is(p, ul, ol, li, h1, h2, h3, h4) { margin-top: 0; margin-bottom: 0; }
        .text img { max-width: 100%; height: auto; vertical-align: middle; }
        /* Bold in the PDF is drawn with an outline where the font has one weight. */
        .page [style*="text-outline-width"], .page.outlined :is(strong, b, h1, h2, h3, th, [style*="font-weight: bold"], [style*="font-weight:bold"], [style*="font-weight: 7"], [style*="font-weight:7"]) { font-weight: normal !important; -webkit-text-stroke: .12mm currentColor; }
        .text .changed { animation: flash 2.5s ease-out; }
        @keyframes flash { from { background: rgba(250, 204, 21, .45); } to { background: transparent; } }
    </style>
</head>
<body>
    <div class="bar">
        <span><span id="dot" class="dot"></span><span id="state">{{ __('Live') }}</span></span>
        <span class="title">{{ $title }}</span>
        <button type="button" onclick="resize(-2)" aria-label="{{ __('Smaller text') }}">A−</button>
        <button type="button" onclick="resize(2)" aria-label="{{ __('Larger text') }}">A+</button>
        <label><input type="checkbox" id="follow" checked> {{ __('Follow') }}</label>
        @if ($files)
            <span id="filesWrap">
                <button type="button" id="filesBtn" onclick="toggleFiles()" title="{{ __('Show a file over the minutes') }}">{{ __('Files') }} ▾</button>
                <div id="filesPanel" hidden>
                    <input type="search" id="filesSearch" placeholder="{{ __('Search files') }}" autocomplete="off">
                    <ul id="filesList"></ul>
                </div>
            </span>
        @endif
        @if ($join)
            <a href="{{ $join }}" target="_blank" rel="noopener" style="background: #16a34a; color: #fff; border-radius: .4rem; padding: .3rem .7rem; text-decoration: none; font-weight: 600;">{{ __('Join the meeting') }}</a>
        @endif
    </div>

    <div id="pages"></div>

    <div id="viewer" hidden>
            <div id="viewerBar">
                <span class="name" id="viewerName"></span>
                <a id="viewerOpen" href="#" target="_blank" rel="noopener" hidden>{{ __('Open in OneDrive') }} ↗</a>
                <button type="button" onclick="closeFile()">✕ {{ __('Back to the minutes') }}</button>
            </div>
            <div id="viewerNote" hidden></div>
            <iframe id="frame" hidden allowfullscreen></iframe>
        </div>

    <script>
        let layout = @js($layout);
        let layoutVersion = @js($layoutVersion);
        const echoConfig = @js($echo);
        // Milliseconds between the page's own asks: with Pusher connected a safety net, else the only way.
        const pollEvery = { live: @js($poll['live'] * 1000), fallback: @js($poll['fallback'] * 1000) };
        const pagesEl = document.getElementById('pages');
        let version = @js($version);
        let zoom = null;     // set by A+ / A−; until then, as wide as the screen allows

        // 1 mm is 96 / 25.4 CSS pixels.
        const pagePx = () => layout.width * 96 / 25.4;
        function applyZoom() {
            const fit = (window.innerWidth - 24) / pagePx();
            document.documentElement.style.setProperty('--z', String(zoom ?? Math.min(1.25, fit)));
        }
        function resize(step) {
            zoom = Math.min(3, Math.max(0.4, (zoom ?? parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--z')) ?? 1.25) + step * 0.05));
            applyZoom();
            layAgain();
        }
        let resized = null;
        window.addEventListener('resize', () => {
            applyZoom();
            clearTimeout(resized);
            resized = setTimeout(layAgain, 200);
        });

        // The letterhead's watermark, over the page as the PDF draws it: a text across it (as large as fits,
        // 96 pt at most), or a picture in its middle.
        function watermark(page) {
            const mark = layout.watermark;
            if (! mark) { return; }
            const layer = document.createElement('div');
            layer.className = 'watermark';
            layer.style.opacity = mark.opacity;
            const item = document.createElement(mark.image ? 'img' : 'span');
            layer.appendChild(item);
            page.appendChild(layer);
            if (mark.image) { item.src = mark.image; return; }
            item.textContent = mark.text;
            const room = Math.min(layout.width, layout.height) * 96 / 25.4;
            for (let size = 96; size > 8; size -= 2) {
                item.style.fontSize = size + 'pt';
                if (item.offsetWidth + size * 0.94 <= room) { break; }
            }
        }

        // One page: the letterhead's background and elements, the area its text goes in and, at its foot,
        // what the letterhead places after the text (each page has it in the PDF; it takes its room from the text).
        function makePage(index) {
            const margins = index === 0 ? layout.margins.first : layout.margins.rest;
            const background = index === 0 ? layout.background.first : layout.background.rest;
            const page = document.createElement('div');
            page.className = 'page' + (layout.outline ? ' outlined' : '');
            page.style.width = layout.width + 'mm';
            page.style.height = layout.height + 'mm';
            if (background) { page.style.backgroundImage = 'url("' + background + '")'; }
            page.innerHTML = '<div class="layer"></div><div class="text"></div><div class="foot"></div>';
            page.querySelector('.layer').innerHTML = index === 0 ? layout.first : layout.rest;
            const text = page.querySelector('.text');
            const foot = page.querySelector('.foot');
            const across = { left: margins.left + 'mm', width: (layout.width - margins.left - margins.right) + 'mm' };
            text.dir = foot.dir = layout.rtl ? 'rtl' : 'ltr';
            foot.innerHTML = layout.after;
            Object.assign(foot.style, across, { bottom: margins.bottom + 'mm' });
            pagesEl.appendChild(page);
            const full = layout.height - margins.top - margins.bottom;
            // 2 mm between the text and what is under it, as the PDF.
            const taken = layout.after ? foot.getBoundingClientRect().height / page.getBoundingClientRect().height * layout.height + 2 : 0;
            const made = { page, text, foot, full, height: Math.max(20, full - taken), tall: layout.height };
            Object.assign(text.style, across, { top: margins.top + 'mm', height: made.height + 'mm' });
            watermark(page);
            return made;
        }

        const BLOCKS = 'p, div, table, ul, ol, li, h1, h2, h3, h4, h5, h6, section, article, blockquote, hr';
        const isBreak = (node) => node.nodeType === 8 && node.data.trim() === 'pagebreak';
        const hasBreak = (node) => Array.from(node.childNodes).some((child) => isBreak(child) || (child.nodeType === 1 && child.tagName !== 'TABLE' && hasBreak(child)));

        // Where a paragraph goes past the foot of the page: its first letter below it — the start of a line.
        function pastFoot(node, limit) {
            const texts = [];
            let total = 0;
            const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
            while (walker.nextNode()) {
                texts.push({ node: walker.currentNode, start: total });
                total += walker.currentNode.length;
            }
            const at = (i) => {
                const found = texts.findLast((text) => text.start <= i);
                return { node: found.node, offset: i - found.start };
            };
            const range = document.createRange();
            // Where a letter is; none for a space not drawn.
            const place = (i) => {
                const point = at(i);
                range.setStart(point.node, point.offset);
                range.setEnd(point.node, point.offset + 1);
                const rects = range.getClientRects();
                return rects.length ? rects[rects.length - 1] : null;
            };
            const below = (i) => {
                // A space not drawn: the next letter's.
                for (; i < total; i++) {
                    const rect = place(i);
                    if (rect) { return rect.bottom > limit; }
                }
                return true;
            };
            let low = 0;
            let high = total;
            while (low < high) {
                const middle = (low + high) >> 1;
                if (below(middle)) { high = middle; } else { low = middle + 1; }
            }
            if (low >= total) { return null; }
            // Back to the start of its line: numbers may be in another font than the Arabic round them, and
            // reach lower than it on the same line — the line is never cut at one.
            let letter = low;
            while (letter < total && ! place(letter)) { letter++; }
            if (letter < total) {
                const top = place(letter).top;
                for (let i = low - 1; i >= 0; i--) {
                    const rect = place(i);
                    if (rect && (rect.top + rect.bottom) / 2 < top) { break; }
                    low = i;
                }
            }
            return low > 0 ? at(low) : null;
        }

        // A paragraph's part that goes on over the page: its last line here is not the paragraph's last, so it
        // is spread like the others — only that one, not each line that ends where Enter was pressed.
        function spreadLast(part) {
            const last = Array.from(part.querySelectorAll('br')).pop();
            if (! last) { part.style.textAlignLast = 'justify'; return; }
            if (last.parentNode !== part || ! last.nextSibling) { return; }
            const line = document.createElement('span');
            line.style.display = 'block';
            line.style.textAlignLast = 'justify';
            while (last.nextSibling) { line.appendChild(last.nextSibling); }
            part.appendChild(line);
        }

        // The text laid out on pages as the PDF lays it: a new page where the template breaks it, a paragraph
        // that does not fit going on from its next line, a table row by row, and a box (the template may be
        // written in one) opened again on the next page for what is left of it.
        let written = '';
        function paginate(source) {
            written = source;
            const scrolled = window.scrollY;
            pagesEl.textContent = '';
            const holder = document.createElement('div');
            holder.innerHTML = source;
            // Numbered lists keep their numbers over a page.
            holder.querySelectorAll('ol').forEach((list) => {
                let number = list.start;
                Array.from(list.children).filter((item) => item.tagName === 'LI').forEach((item) => {
                    if (item.hasAttribute('value')) { number = item.value; }
                    item.value = number++;
                });
            });

            const pages = [];
            const boxes = [];    // the boxes open where the text has got to, outermost first
            let current = null;
            let target = null;   // the innermost of them, or the page's text
            let used = false;    // something is on this page

            const open = () => {
                current = makePage(pages.length);
                pages.push(current);
                target = current.text;
                used = false;
                boxes.forEach((box) => {
                    const again = box.cloneNode(false);
                    if (again.tagName === 'LI') { again.style.listStyleType = 'none'; }
                    target.appendChild(again);
                    target = again;
                });
            };
            const foot = () => current.text.getBoundingClientRect().bottom;
            const fits = (node) => node.getBoundingClientRect().bottom <= foot() + 1;
            // Taller than a whole page and nowhere to cut it: the page grows, nothing is hidden.
            const grow = (node) => {
                const area = current.text.getBoundingClientRect();
                const height = current.height * (node.getBoundingClientRect().bottom - area.top) / area.height;
                current.tall += height - current.height;
                current.height = height;
                current.text.style.height = height + 'mm';
                current.page.style.height = current.tall + 'mm';
                used = true;
            };

            const putTable = (table) => {
                table.remove();
                // Rows joined by a cell over several of them stay together.
                const groups = [];
                let until = 0;
                Array.from(table.rows).forEach((row, i) => {
                    if (i >= until) { groups.push([]); }
                    groups[groups.length - 1].push(row);
                    until = Math.max(until, i + 1, ...Array.from(row.cells).map((cell) => i + cell.rowSpan));
                });
                const head = table.tHead ? table.tHead.cloneNode(true) : null;
                const columns = Array.from(table.querySelectorAll(':scope > colgroup')).map((group) => group.cloneNode(true));
                const shell = (withHead) => {
                    const copy = table.cloneNode(false);
                    columns.forEach((group) => copy.appendChild(group.cloneNode(true)));
                    if (withHead && head) { copy.appendChild(head.cloneNode(true)); }
                    const body = copy.appendChild(document.createElement('tbody'));
                    target.appendChild(copy);
                    return body;
                };
                let body = shell(false);
                groups.forEach((rows) => {
                    body.append(...rows);
                    const last = rows[rows.length - 1];
                    if (! fits(last) && used) {
                        rows.forEach((row) => row.remove());
                        // Nothing of the table left here: no empty table behind.
                        const begun = body.children.length > 0;
                        if (! begun) { body.parentNode.remove(); }
                        open();
                        body = shell(begun);
                        body.append(...rows);
                    }
                    if (! fits(last)) { grow(last); }
                    used = true;
                });
            };

            const put = (node) => {
                if (isBreak(node)) { open(); return; }
                if (node.nodeType === 3) {
                    if (node.textContent.trim() === '') { target.appendChild(node); return; }
                    const span = document.createElement('span');
                    span.appendChild(node);
                    node = span;
                }
                if (node.nodeType !== 1) { return; }

                target.appendChild(node);
                const breaks = node.tagName !== 'TABLE' && hasBreak(node);
                if (! breaks && fits(node)) { used = true; return; }
                if (node.tagName === 'TABLE') { putTable(node); return; }

                const whole = node.classList.contains('sign-box');
                if (breaks || (! whole && Array.from(node.children).some((child) => child.matches(BLOCKS)))) {
                    const children = Array.from(node.childNodes);
                    const box = node.cloneNode(false);
                    node.replaceWith(box);
                    boxes.push(box);
                    target = box;
                    children.forEach(put);
                    boxes.pop();
                    target = target.parentNode;
                    return;
                }

                const point = whole ? null : pastFoot(node, foot() + 1);
                if (point) {
                    const range = document.createRange();
                    range.setStart(node, 0);
                    range.setEnd(point.node, point.offset);
                    const start = node.cloneNode(false);
                    start.appendChild(range.extractContents());
                    if (getComputedStyle(node).textAlign === 'justify') { spreadLast(start); }
                    start.style.marginBottom = '0';
                    node.replaceWith(start);
                    node.style.marginTop = '0';
                    node.style.textIndent = '0';
                    if (node.tagName === 'LI') { node.style.listStyleType = 'none'; }
                    open();
                    put(node);
                } else if (used) {
                    node.remove();
                    open();
                    put(node);
                } else {
                    grow(node);
                }
            };

            open();
            Array.from(holder.childNodes).forEach(put);

            // On the last page it follows the text, not at the page's foot.
            if (layout.after) {
                current.foot.remove();
                current.text.style.height = Math.max(current.full, current.height) + 'mm';
                const after = document.createElement('div');
                after.className = 'after';
                after.innerHTML = layout.after;
                current.text.appendChild(after);
            }

            pages.forEach(({ page }, i) => {
                page.querySelectorAll('.pageno').forEach((node) => { node.textContent = i + 1; });
                page.querySelectorAll('.pagecount').forEach((node) => { node.textContent = pages.length; });
            });
            window.scrollTo(window.scrollX, scrolled);
        }

        // Laid out again when the lines may break elsewhere than where they were measured: a font that arrives
        // after the page was laid out (each line was cut for another font: a cut line spread wide, white space
        // under it), another zoom, a picture whose size was not known yet.
        const layAgain = () => { if (written !== '') { paginate(written); } };
        document.fonts.addEventListener('loadingdone', layAgain);
        const pictures = new Set();
        pagesEl.addEventListener('load', (event) => {
            const source = event.target.getAttribute('src') ?? '';
            // Once each: laid out again, the picture is loaded again (from the browser's cache).
            if (source.startsWith('data:') || pictures.has(source)) { return; }
            pictures.add(source);
            layAgain();
        }, true);

        // Where it is being written: the first block that differs from before. (From the end, a question added
        // in the middle moved everything after it and the view jumped to the end.) Text taken out: the block
        // now where it was.
        function changed(before, after) {
            const same = (a, b) => a && b && a.innerHTML === b.innerHTML;
            let start = 0;
            while (start < after.length && same(before[start], after[start])) { start++; }
            if (start === after.length && after.length === before.length) { return null; }
            return after[Math.min(start, after.length - 1)] ?? null;
        }

        // Paragraphs, list items, headings — and a table's cells written straight in (the attendees, a form).
        const paragraphs = () => Array.from(pagesEl.querySelectorAll('.text p, .text li, .text h1, .text h2, .text h3, .text h4'))
            .concat(Array.from(pagesEl.querySelectorAll('.text td, .text th')).filter((cell) => ! cell.querySelector('p, li')))
            .sort((a, b) => (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING) ? -1 : 1);

        // Deleted, signed out or no longer allowed: asking again will not help — the page stops and says why.
        const ended = { 404: @js(__('These minutes were deleted')), 401: @js(__('Signed out — sign in again to follow')), 403: @js(__('You can no longer follow these minutes')) };
        let stopped = false;
        let final = false;

        async function refresh() {
            if (stopped) { return; }
            try {
                const response = await fetch(@js($feed) + '?layout=' + layoutVersion, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
                if (ended[response.status]) {
                    stopped = true;
                    document.getElementById('dot').classList.add('off');
                    document.getElementById('state').textContent = ended[response.status];
                    return;
                }
                if (! response.ok) { throw new Error(response.status); }
                const data = await response.json();
                final = Boolean(data.final);
                document.getElementById('dot').classList.remove('off');
                document.getElementById('state').textContent = data.final ? @js(__('Final')) : @js(__('Live'));
                followFile(data.file ?? null);

                if (data.version === version && ! data.layout) { return; }
                version = data.version;
                // The letterhead's own part changed (who signs at the page's foot, its number or date).
                if (data.layout) { layout = data.layout; layoutVersion = data.layoutVersion; }

                const before = paragraphs();
                paginate(data.html);
                const target = changed(before, paragraphs());

                if (target) {
                    target.classList.add('changed');
                    if (document.getElementById('follow').checked) {
                        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                }
            } catch (e) {
                document.getElementById('dot').classList.add('off');
                document.getElementById('state').textContent = @js(__('Reconnecting…'));
            }
        }

        // The matter's files in OneDrive: listed when asked for (searched when words are typed), the one
        // chosen shown over the minutes in a frame — by OneDrive's own preview, or as it is — and closed with
        // its button or Esc. The minutes go on being drawn behind.
        const filesUrl = @js($files);
        const filesPanel = document.getElementById('filesPanel');
        const viewer = document.getElementById('viewer');
        let filesListed = false;
        let searchTimer = null;

        function toggleFiles(open) {
            if (! filesPanel) { return; }
            const show = open ?? filesPanel.hidden;
            filesPanel.hidden = ! show;
            if (show) {
                if (! filesListed) { loadFiles(''); }
                document.getElementById('filesSearch').focus();
            }
        }

        function note(list, text) {
            const item = document.createElement('li');
            item.className = 'note';
            item.textContent = text;
            list.appendChild(item);
        }

        async function loadFiles(words) {
            const list = document.getElementById('filesList');
            list.textContent = '';
            note(list, @js(__('Loading…')));
            try {
                const response = await fetch(filesUrl + (words ? '?q=' + encodeURIComponent(words) : ''), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
                if (! response.ok) { throw new Error(response.status); }
                const data = await response.json();
                filesListed = words === '';
                list.textContent = '';
                if (data.files.length === 0) { note(list, @js(__('No files'))); }
                data.files.forEach((file) => {
                    const item = document.createElement('li');
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.innerHTML = '<span class="name"></span><span class="where"></span>';
                    button.querySelector('.name').textContent = file.name;
                    const where = button.querySelector('.where');
                    [file.assistant, file.where].filter(Boolean).forEach((part, i) => {
                        if (i > 0) { where.appendChild(document.createTextNode(' / ')); }
                        const piece = document.createElement('bdi');
                        piece.textContent = part;
                        where.appendChild(piece);
                    });
                    button.addEventListener('click', () => showFile(file));
                    item.appendChild(button);
                    list.appendChild(item);
                });
                (data.errors || []).forEach((error) => note(list, error));
            } catch (e) {
                list.textContent = '';
                note(list, @js(__('The files could not be read')));
            }
        }

        async function showFile(file) {
            toggleFiles(false);
            const frame = document.getElementById('frame');
            const message = document.getElementById('viewerNote');
            const open = document.getElementById('viewerOpen');
            document.getElementById('viewerName').textContent = file.name;
            open.hidden = true;
            frame.hidden = true;
            frame.src = 'about:blank';
            message.hidden = false;
            message.textContent = @js(__('Loading…'));
            viewer.style.top = document.querySelector('.bar').offsetHeight + 'px';
            viewer.hidden = false;
            try {
                const response = await fetch(file.url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
                if (! response.ok) { throw new Error(response.status); }
                const data = await response.json();
                open.href = data.open || '#';
                open.hidden = ! data.open;
                if (data.url) {
                    frame.src = data.url;
                    frame.hidden = false;
                    message.hidden = true;
                } else {
                    message.textContent = @js(__('This file cannot be shown here. Open it in OneDrive.'));
                }
            } catch (e) {
                message.textContent = @js(__('The file could not be shown'));
            }
        }

        function closeFile() {
            viewer.hidden = true;
            document.getElementById('frame').src = 'about:blank';
        }

        if (filesPanel) {
            document.getElementById('filesSearch').addEventListener('input', (event) => {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(() => loadFiles(event.target.value.trim()), 400);
            });
            document.addEventListener('click', (event) => {
                if (! filesPanel.hidden && ! event.target.closest('#filesWrap')) { toggleFiles(false); }
            });
            document.addEventListener('keydown', (event) => {
                if (event.key !== 'Escape') { return; }
                if (! viewer.hidden) { closeFile(); } else { toggleFiles(false); }
            });
        }

        // The file the office chose on Record the meeting: shown as soon as it is, taken off when hidden —
        // a change there, not what this viewer opened or closed by hand.
        let remoteFile = null;
        function followFile(file) {
            const url = file ? file.url : null;
            if (url === remoteFile) { return; }
            remoteFile = url;
            if (file) { showFile(file); } else { closeFile(); }
        }

        applyZoom();
        paginate(@js($html));
        followFile(@js($shown));
        // Pusher (or Reverb): the text is asked for when it changes; the poll is a slow safety net.
        // Without it, or while it is not connected, every five seconds.
        // Finalised, nothing more is typed: once a minute is enough. Not while the tab is in the
        // background: as soon as it is back.
        let live = false;
        const wait = () => (live || final ? Math.max(pollEvery.live, pollEvery.fallback) : pollEvery.fallback);
        const tick = () => { if (stopped) { return; } if (! document.hidden) { refresh(); } setTimeout(tick, wait()); };
        setTimeout(tick, wait());
        document.addEventListener('visibilitychange', () => { if (! document.hidden) { refresh(); } });

        if (echoConfig && echoConfig.key) {
            const script = document.createElement('script');
            script.src = 'https://js.pusher.com/8.4.0/pusher.min.js';
            script.onload = () => {
                try {
                    const options = {
                        forceTLS: echoConfig.forceTLS !== false,
                        channelAuthorization: { endpoint: echoConfig.authEndpoint, headers: { 'X-CSRF-TOKEN': @js(csrf_token()), 'Accept': 'application/json' } },
                    };
                    // Reverb speaks Pusher's protocol, on the office's own server.
                    if (echoConfig.broadcaster === 'reverb') {
                        Object.assign(options, { cluster: '', wsHost: echoConfig.wsHost, wsPort: echoConfig.wsPort, wssPort: echoConfig.wssPort, enabledTransports: echoConfig.enabledTransports, disableStats: true });
                    } else {
                        options.cluster = echoConfig.cluster;
                    }
                    const pusher = new Pusher(echoConfig.key, options);
                    const channel = pusher.subscribe('private-' + @js($channel));
                    let subscribed = false;
                    let lost = false;
                    const connected = () => { live = subscribed && pusher.connection.state === 'connected'; };
                    channel.bind('pusher:subscription_succeeded', () => { subscribed = true; connected(); });
                    // Not allowed to listen: the poll every five seconds goes on.
                    channel.bind('pusher:subscription_error', () => { subscribed = false; connected(); });
                    channel.bind('minutes.updated', () => refresh());
                    pusher.connection.bind('state_change', (states) => {
                        if (['unavailable', 'failed', 'disconnected'].includes(states.current)) { lost = true; }
                        connected();
                        // Back after being lost (a phone that slept): what was sent meanwhile never came.
                        if (states.current === 'connected' && lost) { lost = false; refresh(); }
                    });
                } catch (e) {
                    live = false;
                }
            };
            document.head.appendChild(script);
        }
    </script>
</body>
</html>
