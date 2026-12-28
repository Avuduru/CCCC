// My filter: what a visitor avoids, kept on their device only (localStorage; no account, nothing
// sent anywhere). The library and the work pages mark each work against it:
//   suits you / contains X / unsure (visitors disagree on X).
// The pages carry each work's community result as data-fit="sex:0 magic:1 gore:0/3"
// (lib/workpage.php wpFitAttr): id:level when visitors agree (0 = not in it), id:a/b when disputed,
// id:? when not known yet.
// Without a filter (or without storage) the pages work as before, just without the marks.
import { t, EN } from './i18n.js';
import { CATEGORIES } from './constants.js';

const KEY = 'cccc-avoid';
const MINE_KEY = 'cccc-mine';
const NAMES = Object.fromEntries(CATEGORIES.Mawjoodat.map(c => [c.id, c.label]));
export const CAT_IDS = Object.keys(NAMES);

/** { avoid: [ids], strict: bool } or null when the visitor hasn't set a filter. */
export function readFilter() {
    try {
        const v = JSON.parse(localStorage.getItem(KEY) || 'null');
        if (v && Array.isArray(v.avoid)) return { avoid: v.avoid.filter(id => CAT_IDS.includes(id)), strict: !!v.strict };
    } catch { /* storage blocked or bad JSON: no filter */ }
    return null;
}

export function saveFilter(f) {
    try {
        localStorage.setItem(KEY, JSON.stringify({ v: 1, avoid: f.avoid.filter(id => CAT_IDS.includes(id)), strict: !!f.strict }));
        return true;
    } catch {
        return false;
    }
}

function parseFit(s) {
    const out = {};
    for (const part of (s || '').trim().split(/\s+/)) {
        const [id, v] = part.split(':');
        if (!CAT_IDS.includes(id) || v === undefined) continue;
        out[id] = v === '?' ? '?' : v.includes('/') ? v.split('/').map(Number) : Number(v);
    }
    return out;
}

/**
 * yes / no / maybe for one work. A level counts when it's core or recurring (1, 2), and also
 * passing (3) for a strict filter. Disputed: "no" if both top answers count, "maybe" if one does.
 */
export function judge(fitAttr, f) {
    const levels = parseFit(fitAttr);
    const counts = (l) => l >= 1 && l <= (f.strict ? 3 : 2);
    const no = [], maybe = [];
    for (const id of f.avoid) {
        const v = levels[id];
        if (v === undefined) continue;   // not rated for this work (game-only category on a film)
        if (v === '?') { maybe.push(id); continue; }   // not known yet (too few raters finished it)
        if (Array.isArray(v)) {
            const n = v.filter(counts).length;
            if (n === 2) no.push(id); else if (n === 1) maybe.push(id);
        } else if (counts(v)) {
            no.push(id);
        }
    }
    if (no.length) return { k: 'no', cats: no };
    if (maybe.length) return { k: 'maybe', cats: maybe };
    return { k: 'yes', cats: [] };
}

// In an English sentence: "Contains sexual content, nudity" (LGBTQ+ keeps its capitals)
const inSentence = (s) => (EN && /^[A-Z][a-z]/.test(s) ? s[0].toLowerCase() + s.slice(1) : s);
const names = (ids) => ids.map(id => inSentence(NAMES[id])).join(t('fit.join'));
const label = (j) => j.k === 'yes' ? t('fit.yes') : t(j.k === 'no' ? 'fit.no' : 'fit.maybe', { cats: names(j.cats) });
const MARK = { yes: '✓', no: '✕', maybe: '?' };
const base = EN ? '/en' : '';

function el(tag, cls, text) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
}

function filterLine(f) {
    const p = el('p', 'fit-by');
    p.append(f.avoid.length ? t('fit.by', { cats: names(f.avoid) }) : t('fit.by_none'), ' · ');
    const a = el('a', '', t('fit.edit'));
    a.href = `${base}/my-filter?back=${encodeURIComponent(location.pathname + location.search)}`;
    p.append(a);
    return p;
}

function setLink(text) {
    const a = el('a', 'fit-set', text);
    a.href = `${base}/my-filter?back=${encodeURIComponent(location.pathname + location.search)}`;
    return a;
}

// Library cards: <li data-fit="…"> with .fit-badge and .fit-line inside
function markCards(f) {
    for (const li of document.querySelectorAll('li[data-fit]')) {
        const j = judge(li.dataset.fit, f);
        li.dataset.judge = j.k;
        const badge = li.querySelector('.fit-badge');
        const line = li.querySelector('.fit-line');
        if (badge) { badge.textContent = MARK[j.k]; badge.hidden = false; }
        if (line) line.textContent = label(j);
    }
}

// Library: the box under the type chips (filter summary + "only what suits me" switch, or a prompt)
function summary(box, f) {
    box.replaceChildren();
    if (!f) { box.append(setLink(t('fit.set'))); box.hidden = false; return; }
    let mine = false;
    try { mine = localStorage.getItem(MINE_KEY) === '1'; } catch { /* default off */ }
    const sw = el('button', 'fit-switch');
    sw.type = 'button';
    sw.setAttribute('role', 'switch');
    const text = el('span', 'fit-switch-text');
    text.append(el('b', '', t('fit.mine')), filterLine(f));
    const track = el('span', 'fit-track');
    track.append(el('span', 'fit-knob'));
    sw.append(text, track);
    // With the switch on, a shelf or grid with nothing that suits is hidden, and if nothing at all
    // suits, a line says so (with a way back to everything) instead of an empty page
    const lists = [...document.querySelectorAll('.lb-shelf, .lb-grid')];
    const none = el('p', 'fit-none');
    none.hidden = true;
    const all = el('button', 'fit-none-all', t('fit.show_all'));
    all.type = 'button';
    all.addEventListener('click', () => sw.click());
    none.append(el('span', '', t('fit.none')), all);
    const apply = () => {
        sw.setAttribute('aria-checked', mine ? 'true' : 'false');
        document.body.classList.toggle('fit-mine', mine);
        let any = false;
        for (const l of lists) {
            if (l.matches('.lb-bytype') && document.documentElement.dataset.lib !== 'type') continue;   // shelves switch: off
            const ok = !!l.querySelector('li.lb-card[data-judge="yes"]');
            l.classList.toggle('fit-empty', mine && !ok);
            any ||= ok;
        }
        none.hidden = !(mine && lists.length && !any);
    };
    sw.addEventListener('click', (e) => {
        if (e.target.closest('a')) return;   // the "edit" link inside it
        mine = !mine;
        try { localStorage.setItem(MINE_KEY, mine ? '1' : '0'); } catch { /* only this visit */ }
        apply();
    });
    apply();
    document.addEventListener('lib-view', apply);
    box.append(sw, none);
    box.hidden = false;
}

// Work page: a small chip next to the main button, only once the visitor has set a filter
// (the filter itself is set from the library and search). Opens the filter to edit it.
function verdict(chip, f) {
    if (!f) { chip.hidden = true; return; }
    const j = judge(chip.dataset.fit, f);
    chip.className = `fit-chip fit-v-${j.k}`;
    chip.href = `${base}/my-filter?back=${encodeURIComponent(location.pathname + location.search)}`;
    chip.title = (f.avoid.length ? t('fit.by', { cats: names(f.avoid) }) : t('fit.by_none'))
        + (j.k === 'no' ? '' : ' · ' + t(j.k === 'yes' ? 'fit.yes_detail' : 'fit.maybe_detail'));
    const mark = el('span', 'fit-v-mark', MARK[j.k]);
    mark.setAttribute('aria-hidden', 'true');
    chip.replaceChildren(mark, el('span', 'fit-v-title', label(j)));
    chip.hidden = false;
}

function run() {
    const f = readFilter();
    if (f) markCards(f);
    const box = document.querySelector('.fit-summary');
    if (box) summary(box, f);
    const v = document.querySelector('.fit-chip');
    if (v) verdict(v, f);
}

run();
// Coming back with the browser's Back button after editing the filter: mark again
window.addEventListener('pageshow', (e) => { if (e.persisted) run(); });
