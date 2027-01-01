// Card v4: renders the share card from state and fits every text block by
// measuring the real DOM. The card is laid out at export size (1920×1080 or
// 1200×1500); the preview is the same element scaled down (scalePreview), so
// what the user sees is exactly what is exported.
import { state } from './state.js';
import { CATEGORIES, iconSrc, badgesFor } from './constants.js';
import { EN, t as tr } from './i18n.js';

export const CARD_SIZE = { h: { w: 1920, h: 1080 }, v: { w: 1200, h: 1500 } };

// Title: one line at `one`px if it fits, else the largest size ≤ `two` that
// fits in two lines (down to `min`), then a word-boundary "…".
// Title: one line first — shrink from `one` down to `floor` until it fits.
// Only a title too long for one line at `floor` uses two balanced lines
// (from `two` down to `min`), and only past two lines does it end in "…".
const TITLE = {
    h:    { one: 156, floor: 84, two: 104, min: 72 },   // C-H / CH-stress
    wide: { one: 118, floor: 80, two: 84,  min: 60, tight: 96 },   // CV-wide; tight = one line only when stickers wrap
    tall: { one: 124, floor: 80, two: 84,  min: 60 },   // A-V / CVside
};
const SYNOPSIS = { min: 26, max: 52 };
const STICKER = { gap: 16, groupGap: 28, one: 190, two: { h: 140, wide: 120, tall: 150 } };

// Hints shown in empty manual-mode fields (preview only, never exported)
export const MANUAL_PH = {
    title: tr('manual.ph.title'),
    synopsis: tr('manual.ph.synopsis'),
    stats: tr('manual.ph.stats'),
    genres: tr('manual.ph.genres'),
};

const $ = (sel, root) => (root || document).querySelector(sel);
export const cardEl = () => document.getElementById('preview-canvas');

// Start panel: before a work is picked (first visit, or after switching type) the card
// shows the logo over the icons and three steps instead of an empty cover and synopsis.
// Manual mode has its own hints, so it never shows the panel.
export const isIntro = () => state.type !== 'manual' && !state.meta.id;

function buildIntro(card) {
    if (card.dataset.introBuilt) return;
    card.dataset.introBuilt = '1';
    const logo = $('.cd-brand-logo', card).getAttribute('src');
    const cats = CATEGORIES.Mawjoodat;
    const free = CATEGORIES.Mustathniyat;
    const order = [0, 3, 6, 1, 8, 4, 2, 9, 5, 7];   // mixed, so neighbours differ
    // Every colour the system uses: severe red, moderate orange, mild yellow, and
    // (every 4th tile) a green exception badge
    const tile = (i) => (i % 4 === 3
        ? iconSrc(free[Math.floor(i / 4) % free.length], 0)
        : iconSrc(cats[order[(i + Math.floor(i / 6)) % order.length]], [1, 2, 3][(i + Math.floor(i / 5)) % 3]));
    const art = () => {
        const d = document.createElement('div');
        d.className = 'cd-intro-art';
        d.setAttribute('aria-hidden', 'true');
        const m = document.createElement('div');
        m.className = 'cd-intro-mosaic';
        for (let i = 0; i < 40; i++) {
            const img = document.createElement('img');
            img.src = tile(i);
            img.alt = '';
            m.appendChild(img);
        }
        const b = document.createElement('div');
        b.className = 'cd-intro-brand';
        b.innerHTML = `<img src="${logo}" alt=""><span>${tr('intro.tagline')}</span>`;
        d.append(m, b);
        return d;
    };
    ['#poster-img', '#cd-tall-poster'].forEach(sel => { const host = $(sel, card); if (host) host.appendChild(art()); });
    const steps = $('.cd-intro-steps', card);
    steps.innerHTML = tr('intro.steps').map(([title, sub], i) =>
        `<li><span class="cd-intro-num">0${i + 1}</span><span><b>${title}</b><small>${sub}</small></span></li>`).join('');
    const legend = $('.cd-intro-legend', card);
    legend.innerHTML = `<span class="cd-intro-legend-label">${tr('intro.levels')}</span>` +
        [1, 2, 3].map(v => `<span class="cd-intro-lvl lvl-${v}"><i></i>${tr('level.' + v)}</span>`).join('');
}

export function layoutOf() {
    if (state.orientation !== 'vertical') return 'h';
    // The start panel uses the band layout: art on top, the steps get the full width
    return (state.meta.wide || isIntro()) ? 'wide' : 'tall';
}

const isFocused = (el) => el && document.activeElement === el;
const startsLatin = (t) => /^[\sA-Za-z0-9À-ɏ@"'(]/.test(t || '') && /[A-Za-z]/.test((t || '').slice(0, 12));
const startsArabic = (t) => /^[\s\d"'(]*[؀-ۿ]/.test(t || '');
// Text direction for a title or name: the page's own direction unless the text
// clearly starts in the other script (an English title on the Arabic site, or the reverse)
const textDir = (t) => (EN ? (startsArabic(t) ? 'rtl' : 'ltr') : (startsLatin(t) ? 'ltr' : 'rtl'));

// ── Text helpers ─────────────────────────────────────────────────────────
// Shorten el's text until fits() is true, cutting at a word boundary with "…".
// Falls back to a character cut when a single word is too long.
export function truncateToFit(el, fits) {
    if (fits()) return;
    const original = el.textContent;
    const parts = original.split(/(\s+)/);
    const setWords = (n) => { el.textContent = parts.slice(0, n).join('').trimEnd() + '…'; };
    let lo = 0, hi = parts.length;
    while (hi - lo > 1) {
        const mid = (lo + hi) >> 1;
        setWords(mid);
        if (fits()) lo = mid; else hi = mid;
    }
    if (lo > 0) { setWords(lo); return; }
    let clo = 0, chi = original.length;
    while (chi - clo > 1) {
        const mid = (clo + chi) >> 1;
        el.textContent = original.slice(0, mid) + '…';
        if (fits()) clo = mid; else chi = mid;
    }
    el.textContent = original.slice(0, clo) + '…';
}

const lineHeightPx = (el) => {
    const cs = getComputedStyle(el);
    const lh = parseFloat(cs.lineHeight);
    return isNaN(lh) ? parseFloat(cs.fontSize) * 1.2 : lh;
};
const lineCount = (el) => Math.round(el.scrollHeight / lineHeightPx(el));

// One fit per frame, however many images finish loading in it
let fitQueued = false;
function scheduleFit() {
    if (fitQueued) return;
    fitQueued = true;
    requestAnimationFrame(() => { fitQueued = false; fitCard(); });
}

// ── Rendering ────────────────────────────────────────────────────────────
function setBg(el, url) {
    if (!el) return;
    el.style.backgroundImage = url ? `url("${url}")` : 'none';
    el.classList.toggle('empty-poster', !url);
}

function renderPills(g, stats, genres, shown) {
    g.textContent = '';
    stats.forEach(s => {
        const p = document.createElement('span');
        p.className = 'cd-pill cd-pill-stat stats-pill';
        p.textContent = s;
        g.appendChild(p);
    });
    genres.slice(0, shown).forEach(t => {
        const p = document.createElement('span');
        p.className = 'cd-pill cd-pill-genre';
        p.textContent = t;
        g.appendChild(p);
    });
    if (shown < genres.length) {
        const p = document.createElement('span');
        p.className = 'cd-pill cd-pill-genre more-pill';
        p.dir = 'ltr'; // "+3", not "3+"
        p.textContent = `+${genres.length - shown}`;
        g.appendChild(p);
    }
}

export function renderStickers(card = cardEl()) {
    if (!card) return;
    const warn = [];
    for (const cat of CATEGORIES.Mawjoodat) {
        const lvl = parseInt(state.ratings[cat.id], 10);
        if (lvl > 0) warn.push({ src: iconSrc(cat, lvl), alt: cat.label, fallback: `/assets/icons/${cat.icon}.png?v=2` });
    }
    const free = badgesFor(state.type).filter(b => state.badges[b.id])
        .map(b => ({ src: iconSrc(b, 0), alt: b.label }));

    const fill = (grid, list) => {
        grid.textContent = '';
        list.forEach(s => {
            const img = document.createElement('img');
            img.className = 'cd-sticker';
            img.addEventListener('load', scheduleFit);
            img.src = s.src; img.alt = s.alt;
            if (s.fallback) img.onerror = () => { if (img.src.indexOf(s.fallback) < 0) img.src = s.fallback; };
            grid.appendChild(img);
        });
    };
    fill($('#active-stickers', card), warn);
    fill($('#free-stickers', card), free);
    $('#cd-group-warn', card).classList.toggle('hidden', !warn.length);
    $('#cd-group-free', card).classList.toggle('hidden', !free.length);
    $('#cd-divider', card).classList.toggle('hidden', !(warn.length && free.length));
    $('#cd-stickers', card).classList.toggle('hidden', !(warn.length || free.length));
}

// A dashed pill before the genres: «تصنيف أولي» when the rater answered "No" to «هل أكملته؟»,
// «العمل مستمر» (blue) when they answered "Ongoing" (card.css)
export function renderPrelim(card = cardEl()) {
    if (!card) return;
    let pill = $('.cd-prelim', card);
    if (!pill) {
        pill = document.createElement('span');
        pill.className = 'cd-prelim';
        $('.cd-pills', card).prepend(pill);
    }
    const ongoing = state.finished === 'ongoing';
    pill.textContent = tr(ongoing ? 'ongoing.mark' : 'prelim.mark');
    card.classList.toggle('cd-is-prelim', state.finished === false || ongoing);
    card.classList.toggle('cd-is-ongoing', ongoing);
    scheduleFit();
}

export function renderClassifier(card = cardEl()) {
    if (!card) return;
    const name = (state.classifier.name || '').trim();
    const rating = (state.classifier.rating || '').toString().trim();
    card.querySelectorAll('.cd-classifier').forEach(c => {
        const n = $('.cd-cl-name', c);
        n.textContent = name;
        n.dataset.full = name;
        n.dir = EN ? (startsArabic(name) ? 'rtl' : 'ltr') : (/^[A-Za-z@]/.test(name) ? 'ltr' : 'rtl');
        $('.cd-cl-num', c).textContent = rating;
        $('.cd-cl-text', c).classList.toggle('hidden', !name);
        $('.cd-cl-sep', c).classList.toggle('hidden', !(name && rating));
        $('.cd-cl-rating', c).classList.toggle('hidden', !rating);
        c.classList.toggle('hidden', !(name || rating));
    });
}

export function applyLayout(card = cardEl()) {
    if (!card) return;
    const L = layoutOf();
    card.classList.toggle('cd-h', L === 'h');
    card.classList.toggle('cd-v', L !== 'h');
    card.classList.toggle('cd-wide', L === 'wide');
    card.classList.toggle('cd-tall', L === 'tall');
    card.dataset.layout = L;
}

export function renderCard() {
    const card = cardEl();
    if (!card) return;
    applyLayout(card);
    const m = state.meta;
    const L = card.dataset.layout;

    // Images: H uses the tall poster (wide art as a fallback); V-wide the wide art;
    // V-tall the tall poster beside the synopsis.
    const tall = m.poster || m.wide || '';
    setBg($('#poster-img', card), L === 'wide' ? m.wide : tall);
    setBg($('#cd-tall-poster', card), tall);
    const manual = state.type === 'manual';
    card.querySelectorAll('.cd-upload-target').forEach(t => {
        t.classList.toggle('manual-mode', manual);
        const hint = $('.upload-overlay', t);
        if (hint) hint.classList.toggle('hidden', !(manual && !tall));
    });

    card.dataset.imgPos = manual ? (m.imgPos || 'center') : 'center';

    const intro = isIntro();
    card.classList.toggle('cd-intro', intro);
    if (intro) buildIntro(card);

    // Empty manual fields show a dimmed hint in the preview (class cd-ph);
    // js/export.js removes every hint from the exported image.
    const t = $('#title-text', card);
    if (!isFocused(t)) {
        const ph = manual && !(m.title || '').trim();
        const text = ph ? MANUAL_PH.title : intro ? tr('intro.title') : (m.title || '');
        t.textContent = text;
        t.dataset.full = text;
        t.classList.toggle('cd-ph', ph);
        t.dir = textDir(text);
    }

    // Manual cards have no score pill: the classifier's own rating is their score
    const score = manual ? '' : (m.score ?? '').toString().trim();
    $('#score-text', card).textContent = score;
    $('#score-badge', card).classList.toggle('hidden', !score);

    const g = $('#genre-text', card);
    if (!isFocused(g)) {
        let stats = (m.stats || '').split(' • ').map(s => s.trim()).filter(Boolean);
        let genres = (m.genre || '').split(/،|,/).map(s => s.trim()).filter(Boolean);
        const ph = manual && !stats.length && !genres.length;
        if (ph) { stats = [MANUAL_PH.stats]; genres = MANUAL_PH.genres.slice(); }
        g.classList.toggle('cd-ph', ph);
        g.dataset.stats = JSON.stringify(stats);
        g.dataset.genres = JSON.stringify(genres);
        renderPills(g, stats, genres, genres.length);
    }

    const syn = $('#synopsis-text', card);
    if (!isFocused(syn)) {
        const ph = manual && !(m.synopsis || '').trim();
        const text = ph ? MANUAL_PH.synopsis : (m.synopsis || '');
        syn.textContent = text;
        syn.dataset.full = text;
        syn.classList.toggle('cd-ph', ph);
    }

    renderStickers(card);
    renderClassifier(card);
    renderPrelim(card);
    requestAnimationFrame(() => { fitCard(card); scalePreview(); });
}

// ── Fitting (measured) ───────────────────────────────────────────────────
// Largest size in [lo, hi] (2px steps) at which `fits()` holds, or 0 if none.
function largestFitting(el, lo, hi, fits) {
    let best = 0;
    lo = Math.ceil(lo / 2); hi = Math.floor(hi / 2);
    while (lo <= hi) {
        const mid = (lo + hi) >> 1;
        el.style.fontSize = mid * 2 + 'px';
        if (fits()) { best = mid * 2; lo = mid + 1; } else hi = mid - 1;
    }
    return best;
}

function fitTitle(card, L) {
    const t = $('#title-text', card);
    const cfg = TITLE[L];
    if (!isFocused(t) && t.dataset.full !== undefined) t.textContent = t.dataset.full;
    const oneLine = () => lineCount(t) <= 1;

    // Wide-image vertical with two sticker rows: always one line (from cfg.tight), then "…"
    const tight = L === 'wide' && card.querySelectorAll('.cd-sticker').length > 6;

    // 1. One line, shrinking down to the floor
    t.classList.add('cd-one-line');
    const one = largestFitting(t, tight ? cfg.min : cfg.floor, tight ? cfg.tight : cfg.one, oneLine);
    if (one) { t.style.fontSize = one + 'px'; return; }
    if (tight) {
        t.style.fontSize = cfg.min + 'px';
        if (!isFocused(t)) {
            // glyphs overhang the 0.95 line-height a little, so allow up to 1.5 lines of height
            const maxH = lineHeightPx(t) * 1.5;
            truncateToFit(t, () => t.scrollHeight <= maxH);
        }
        return;
    }

    // 2. Two balanced lines (CSS text-wrap: balance), shrinking down to min
    t.classList.remove('cd-one-line');
    const two = largestFitting(t, cfg.min, cfg.two, () => lineCount(t) <= 2);
    t.style.fontSize = (two || cfg.min) + 'px';

    // 3. Still longer: end the second line on a whole word with "…"
    if (!isFocused(t) && lineCount(t) > 2) {
        const maxH = lineHeightPx(t) * 2 + 2;
        truncateToFit(t, () => t.scrollHeight <= maxH);
    }
}

function fitPills(card) {
    const row = $('.cd-pills', card);
    const g = $('#genre-text', card);
    if (isFocused(g) || !g.dataset.genres) return;
    const stats = JSON.parse(g.dataset.stats || '[]');
    const genres = JSON.parse(g.dataset.genres || '[]');
    let shown = genres.length;
    renderPills(g, stats, genres, shown);
    while (row.scrollWidth > row.clientWidth + 1 && shown > 1) {
        shown--;
        renderPills(g, stats, genres, shown);
    }
}

// Stickers grow to fill the panel (up to 190px), fixed 16px gaps, groups centred;
// more than 6 in total → two balanced rows.
function fitStickers(card, L) {
    const panel = $('#cd-stickers', card);
    if (panel.classList.contains('hidden')) return;
    const warn = $('#active-stickers', card), free = $('#free-stickers', card);
    const n1 = warn.children.length, n2 = free.children.length;
    const cs = getComputedStyle(panel);
    const innerW = panel.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
    const rows = (n1 + n2) > 6 ? 2 : 1;
    const per1 = n1 ? Math.ceil(n1 / rows) : 0;
    const per2 = n2 ? Math.ceil(n2 / rows) : 0;
    const divider = (n1 && n2) ? 2 + STICKER.groupGap * 2 : 0;
    const gaps = (Math.max(per1 - 1, 0) + Math.max(per2 - 1, 0)) * STICKER.gap;
    const max = rows === 2 ? STICKER.two[L] : STICKER.one;
    const size = Math.floor(Math.min(max, (innerW - divider - gaps) / (per1 + per2)));
    const apply = (grid, per) => {
        grid.style.width = per ? (per * size + (per - 1) * STICKER.gap) + 'px' : '';
        // html2canvas has no object-fit: keep each icon's own aspect (exception icons are ~0.97 wide)
        Array.from(grid.children).forEach(img => {
            const r = img.naturalWidth && img.naturalHeight ? img.naturalWidth / img.naturalHeight : 1;
            img.style.width = Math.round(size * Math.min(r, 1)) + 'px';
            img.style.height = size + 'px';
        });
    };
    apply(warn, per1);
    apply(free, per2);
}

// V-tall: the poster takes the row's full height at 2:3, so no space is left unused.
function fitTallPoster(card, L) {
    const poster = $('#cd-tall-poster', card);
    // No image: drop the empty box so the synopsis gets the whole row. Manual mode
    // keeps it in the preview (it's the upload target), never in the export clone.
    const empty = poster.classList.contains('empty-poster');
    // (the start panel fills the empty poster, so it stays)
    poster.classList.toggle('cd-no-img', empty && !card.classList.contains('cd-intro') && (state.type !== 'manual' || card !== cardEl()));
    if (L !== 'tall') { poster.style.width = ''; poster.style.height = ''; return; }
    const row = $('.cd-row', card);
    const cs = getComputedStyle(row);
    const h = row.clientHeight - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom);
    poster.style.height = h + 'px';
    poster.style.width = Math.round(h * 2 / 3) + 'px';
}

// Fill-to-fit: the largest size (26–52px) whose text fits the box; still too
// long at 26px → ends on the last whole word with "…".
function fitSynopsis(card) {
    const el = $('#synopsis-text', card);
    const box = el.parentElement;
    if (!isFocused(el) && el.dataset.full !== undefined) el.textContent = el.dataset.full;
    if (!el.textContent.trim()) { el.style.fontSize = SYNOPSIS.max + 'px'; return; }
    const fits = () => el.scrollHeight <= box.clientHeight + 1;
    let lo = SYNOPSIS.min, hi = SYNOPSIS.max, best = SYNOPSIS.min;
    while (lo <= hi) {
        const mid = (lo + hi) >> 1;
        el.style.fontSize = mid + 'px';
        if (fits()) { best = mid; lo = mid + 1; } else hi = mid - 1;
    }
    el.style.fontSize = best + 'px';
    if (!isFocused(el) && !fits()) truncateToFit(el, fits);
}

// The classifier never spills: max = cover/band width − margins, or the footer space.
function fitClassifier(card, L) {
    const c = L === 'tall' ? $('.cd-footer .cd-classifier', card) : $('.cd-media .cd-classifier', card);
    if (!c || c.classList.contains('hidden')) return;
    const name = $('.cd-cl-name', c);
    if (name.dataset.full !== undefined) name.textContent = name.dataset.full;
    let maxW;
    if (L === 'tall') {
        const footer = $('.cd-footer', card);
        const brand = $('.cd-footer-brand', card);
        const fcs = getComputedStyle(footer);
        maxW = Math.min(680, footer.clientWidth - parseFloat(fcs.paddingLeft) - parseFloat(fcs.paddingRight) - brand.offsetWidth - 48);
    } else {
        maxW = c.parentElement.clientWidth;
    }
    // scrollWidth: the pill's max-width clamps offsetWidth while the text overflows
    truncateToFit(name, () => Math.max(c.offsetWidth, c.scrollWidth) <= maxW);
}

export function fitCard(card = cardEl()) {
    if (!card) return;
    const L = card.dataset.layout || layoutOf();
    fitTitle(card, L);
    fitPills(card);
    fitStickers(card, L);
    // Poster layout with no synopsis: centre the poster instead of leaving half
    // the row empty. The (empty) synopsis stays clickable underneath so it can be typed into.
    const syn = $('#synopsis-text', card);
    const synText = isFocused(syn) ? syn.innerText : (syn.dataset.full ?? syn.textContent);
    card.classList.toggle('cd-no-syn', L === 'tall' && !card.classList.contains('cd-intro') && !(synText || '').trim());
    fitTallPoster(card, L);
    fitSynopsis(card);
    fitClassifier(card, L);
}

// ── Preview scaling ──────────────────────────────────────────────────────
export function scalePreview() {
    const card = cardEl();
    if (!card) return;
    const scaler = card.parentElement;
    const size = card.dataset.layout === 'h' || !card.dataset.layout ? CARD_SIZE.h : CARD_SIZE.v;
    const availW = scaler.clientWidth;
    if (!availW) return;
    let k = availW / size.w;
    if (size === CARD_SIZE.v) k = Math.min(k, Math.min(760, window.innerHeight * 0.8) / size.h);
    scaler.style.height = Math.round(size.h * k) + 'px';
    card.style.transform = `scale(${k})`;
    card.style.left = Math.round((availW - size.w * k) / 2) + 'px';
}

export function initCard() {
    const card = cardEl();
    if (!card) return;
    // Keep the untruncated text in step with what the user types, so a later
    // re-fit restores their words rather than the old ones.
    ['#title-text', '#synopsis-text'].forEach(sel => {
        const el = $(sel, card);
        el.addEventListener('input', () => { el.dataset.full = el.innerText; });
    });
    const st = $('#score-text', card);
    st.addEventListener('input', () => { state.meta.score = st.innerText.trim(); });
    if ('ResizeObserver' in window) new ResizeObserver(() => scalePreview()).observe(card.parentElement);
    window.addEventListener('resize', scalePreview);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(() => fitCard());
    renderCard();
}
