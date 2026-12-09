// Three stages in the side panel (PROTOTYPE): العمل → التصنيف → البطاقة (Work → Rating → Card).
// Strings are T(Arabic, English) here; move them into i18n.js when this ships.
// Each stage shows only its part of the panel, so the questions start at the top next to the card.
// Picking a work moves to التصنيف; changing the type goes back to العمل. The step bar
// (red · yellow · green, from the logo) lets the rater jump back.
import { state } from './state.js';
import { CATEGORIES } from './constants.js';
import { EN } from './i18n.js';
import { isIntro } from './card.js';

const T = (ar, en) => (EN ? en : ar);
const NEXT = T('←', '→');   // arrows point the way the page reads

const STAGES = [['work', T('العمل', 'Work')], ['rate', T('التصنيف', 'Rating')], ['card', T('البطاقة', 'Card')]];
const P = (d) => `<path d="${d}"/>`;
const TYPES = [  // value, label (the real name comes from the type menu), icon (24px line drawing)
    // أنمي: a big anime eye with lashes and a star-shaped shine (our own drawing, 12-08)
    ['anime', 'أنمي', P('M2.5 11.5C5.5 6 16.5 4 21 9') + P('M21 9l2-.8M19.6 7.2l1.4-1.7M17.6 5.9l.8-2') + P('M7 17.8c3 1.3 7 1.3 10.5-.8')
        + '<ellipse cx="12" cy="13" rx="3.9" ry="5.5"/>'
        + '<path class="f" d="M10.4 9.4c.25 1.15.75 1.65 1.9 1.9-1.15.25-1.65.75-1.9 1.9-.25-1.15-.75-1.65-1.9-1.9 1.15-.25 1.65-.75 1.9-1.9z"/>'
        + '<circle class="f" cx="13.7" cy="16.2" r=".6"/>'],
    ['manga', 'مصوّرة', P('M4 4h16v16H4zM4 11h9M13 4v16M13 14h7')],
    ['movie', 'فيلم', P('M3 9h18v11H3zM3 9l2-5h16l-2 5M8 4l-2 5M14 4l-2 5')],
    ['tv', 'مسلسل', P('M3 7h18v12H3zM8 3l4 4 4-4M7 22h10')],
    ['game', 'لعبة', P('M6 8h12a4 4 0 0 1 4 4v1a4 4 0 0 1-7 2.6h-6A4 4 0 0 1 2 13v-1a4 4 0 0 1 4-4zM7 10.5v4M5 12.5h4M16 11.5h.01M18 13.5h.01')],
    ['book', 'كتاب', P('M5 4h11a2 2 0 0 1 2 2v14H7a2 2 0 0 1-2-2zM5 18a2 2 0 0 1 2-2h11M9 8h5')],
    ['manual', 'يدوي', P('M4 20l1-4L16 5l3 3L8 19zM14 7l3 3')],
];
// The type menu holds each type's name and its "what it covers" line (index.html .dd-name / .dd-sub)
const menuItem = (v) => document.querySelector(`#type-dropdown .dropdown-item[data-value="${v}"]`);
const menuName = (v) => menuItem(v)?.querySelector('.dd-name')?.textContent.trim() || '';
const coverOf = (v) => menuItem(v)?.querySelector('.dd-sub')?.textContent.trim() || '';
const PH = EN ? { anime: 'Type the anime\'s name…', manga: 'Type the manga or comic\'s name…', movie: 'Type the film\'s name…', tv: 'Type the series\' name…', game: 'Type the game\'s name…', book: 'Type the book\'s name…' }
    : { anime: 'اكتب اسم الأنمي…', manga: 'اكتب اسم المانجا أو الكوميكس…', movie: 'اكتب اسم الفيلم…', tv: 'اكتب اسم المسلسل…', game: 'اكتب اسم اللعبة…', book: 'اكتب اسم الكتاب…' };
const SUB = () => (state.type === 'manual' ? T('اكتب بيانات العمل بنفسك، ثم صنّفه.', "Write the work's details yourself, then rate it.") : T('اختر النوع، ثم ابحث عن العمل باسمه.', 'Pick the type, then search for the work by name.'));
let stage = 'work';
let key = null;
const isPhone = () => window.matchMedia('(max-width: 640px)').matches;
const hasWork = () => !isIntro();   // manual counts as soon as it's chosen

// A work was picked from the search (ui.js selectItem), or the panel was redrawn (renderControls)
export function syncStages() {
    build();
    const k = state.type + '|' + (state.meta.id || '');
    if (k !== key) { key = k; stage = state.meta.id ? 'rate' : 'work'; paint(true); return; }
    paint();
}

export function showStage(s) {
    if (s !== 'work' && !hasWork()) return;
    stage = s; paint(true);
}

function build() {
    const aside = document.querySelector('.top-controls');
    if (!aside || aside.querySelector('.st-steps')) return;
    const tsec = document.querySelector('.type-row')?.closest('.panel-section');
    const wsec = document.getElementById('search-row')?.closest('.panel-section');
    tsec?.classList.add('st-tsec'); wsec?.classList.add('st-wsec');
    tsec?.querySelector('.control-row:not(.type-row)')?.classList.add('st-tpl');

    const nav = document.createElement('nav');
    nav.className = 'st-steps'; nav.setAttribute('aria-label', T('مراحل التصنيف', 'Rating steps'));
    nav.innerHTML = STAGES.map(([s, l], i) => `${i ? `<i aria-hidden="true">${NEXT}</i>` : ''}<button type="button" class="st-${s}" data-s="${s}">${l}</button>`).join('');
    nav.addEventListener('click', (e) => { const b = e.target.closest('[data-s]'); if (b && !b.disabled) showStage(b.dataset.s); });
    aside.prepend(nav);
    // Phones: the step bar stays pinned just under the pinned card (guided.css reads --stage-h)
    const stageEl = document.querySelector('.stage');
    if (stageEl && 'ResizeObserver' in window) {
        new ResizeObserver(() => document.documentElement.style.setProperty('--stage-h', stageEl.offsetHeight + 'px')).observe(stageEl);
    }

    const work = document.createElement('div');
    work.className = 'st-workline';
    nav.after(work);

    // العمل: a heading, the types as tiles (they click the real dropdown items), and the guide as one line
    const intro = document.createElement('div');
    intro.className = 'st-intro';
    intro.innerHTML = `<h2 class="st-h">${T('ما الذي تصنّفه؟', 'What are you rating?')}</h2><p class="st-sub">${SUB()}</p>
        <div class="st-types" role="group" aria-label="${T('نوع المحتوى', 'Content type')}">${TYPES.map(([v, l, svg]) =>
            `<button type="button" data-type="${v}"><svg viewBox="0 0 24 24" aria-hidden="true">${svg}</svg><span>${menuName(v) || l}</span></button>`).join('')}</div>
        <p class="st-cover" aria-live="polite"></p>`;
    work.after(intro);
    // What a type covers («ياباني · دونهوا صيني · كوري»): the picked one, or the one under the pointer
    const cover = intro.querySelector('.st-cover');
    intro.addEventListener('pointerover', (e) => { const b = e.target.closest('[data-type]'); if (b) cover.textContent = coverOf(b.dataset.type); });
    intro.querySelector('.st-types').addEventListener('pointerleave', () => { cover.textContent = coverOf(state.type); });
    intro.addEventListener('click', (e) => {
        const b = e.target.closest('[data-type]');
        if (b) document.querySelector(`#type-dropdown .dropdown-item[data-value="${b.dataset.type}"]`)?.click();
    });
    wsec?.insertAdjacentHTML('afterend', `<a href="#" class="st-guide"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2.5 3h4a2 2 0 0 1 2 2v8.5a1.5 1.5 0 0 0-1.5-1.5h-4.5zM13.5 3h-4a2 2 0 0 0-1.5.7M13.5 3v9h-4.5A1.5 1.5 0 0 0 8 13.5"/></svg>
        <span>${T('أول مرة تصنّف؟ <b>اقرأ دليل التصنيف المحافظ</b>', 'First time rating? <b>Read the conservative rating guide</b>')}</span><i>${NEXT}</i></a>`);
    aside.querySelector('.st-guide').addEventListener('click', (e) => { e.preventDefault(); document.getElementById('open-info-modal')?.click(); });

    // العمل with a work already picked (came back via «تغيير»): show it, with the way on
    wsec?.insertAdjacentHTML('beforeend', `<div class="st-picked"><p class="st-pk">${T('اخترت', 'You picked')}</p><div class="st-workline st-pickline"></div><button type="button" class="st-next" data-go="rate">${T('التالي: التصنيف', 'Next: rating')} ${NEXT}</button></div>`);
    // العمل (manual): a "next" under the form, since nothing is picked from a search
    document.getElementById('manual-panel')?.insertAdjacentHTML('afterend',
        `<button type="button" class="st-next st-next-manual" data-go="rate">${T('التالي: التصنيف', 'Next: rating')} ${NEXT}</button>`);
    // التصنيف (choose-it-yourself mode): a "next" under the panel; the guided summary has its own
    document.querySelector('.ratings-section')?.insertAdjacentHTML('beforeend',
        `<button type="button" class="st-next st-next-rate" data-go="card">${T('التالي: البطاقة', 'Next: the card')} ${NEXT}</button>`);
    // البطاقة: what was rated (with «تعديل»), then the card's look, name and score, then export
    tsec?.insertAdjacentHTML('beforebegin', '<div class="st-cardsum"></div>');
    const btns = document.createElement('div');
    btns.className = 'st-cardbtns';
    btns.innerHTML = `<button type="button" class="st-next" data-click="export-btn">${T('صدّر البطاقة', 'Export the card')} ↓</button><button type="button" class="st-next ghost" data-click="copy-btn">${T('نسخ الصورة', 'Copy image')}</button>`;
    (aside.querySelector('.phone-links') || aside.lastElementChild).before(btns);

    aside.addEventListener('click', (e) => {
        const go = e.target.closest('[data-go]');
        if (go && go.closest('.top-controls')) { e.preventDefault(); showStage(go.dataset.go); return; }
        const c = e.target.closest('[data-click]');
        if (c) document.getElementById(c.dataset.click)?.click();
    });
}

function paint(moved) {
    const aside = document.querySelector('.top-controls');
    if (!aside) return;
    if (!hasWork()) stage = 'work';
    document.body.classList.remove('st-on-work', 'st-on-rate', 'st-on-card');
    document.body.classList.add('st-on', 'st-on-' + stage);
    document.body.classList.toggle('st-manual', state.type === 'manual');   // nothing to pick: the form has its own «التالي»
    const sub = document.querySelector('.st-intro .st-sub');
    if (sub) sub.textContent = SUB();
    const at = STAGES.findIndex(([s]) => s === stage);
    aside.querySelectorAll('.st-steps button').forEach((b, i) => {
        b.classList.toggle('on', i === at);
        b.classList.toggle('done', i < at);
        b.disabled = i > 0 && !hasWork();
        b.setAttribute('aria-current', i === at ? 'step' : 'false');
    });

    aside.querySelectorAll('.st-types [data-type]').forEach(b => { const on = b.dataset.type === state.type; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); });
    const q = document.getElementById('search-query');
    if (q && PH[state.type]) q.placeholder = PH[state.type];
    aside.querySelectorAll('.st-cover').forEach(c => { c.textContent = coverOf(state.type); });

    // The picked work, with «تغيير» back to العمل
    const typeName = menuName(state.type);
    const meta = [typeName, state.meta.year, state.meta.stats].filter(Boolean).join(' · ');
    const title = state.meta.title || (state.type === 'manual' ? T('بلا عنوان', 'Untitled') : '');
    aside.querySelectorAll('.st-workline').forEach(wl => fillWork(wl, title, meta));

    // البطاقة: one line on what was rated
    const n = CATEGORIES.Mawjoodat.filter(c => parseInt(state.ratings[c.id], 10) > 0).length;
    const nb = Object.values(state.badges).filter(Boolean).length;
    const cats = EN ? (n === 0 ? 'free of every category' : n === 1 ? '1 category' : `${n} categories`)
        : n === 0 ? 'خالٍ من كل الفئات' : n === 1 ? 'فئة واحدة' : n === 2 ? 'فئتان' : `${n} فئات`;
    const bad = EN ? (nb === 0 ? 'no badges' : nb === 1 ? '1 badge' : `${nb} badges`)
        : nb === 0 ? 'بلا شارات' : nb === 1 ? 'شارة واحدة' : nb === 2 ? 'شارتان' : `${nb} شارات`;
    const f = state.finished;
    const fin = f === true ? T('أكملته', 'finished') : f === 'ongoing' ? T('العمل مستمر', 'ongoing') : f === false ? T('تصنيف أولي', 'preliminary') : T('لم تجب عن «هل أكملته؟»', '"Did you finish it?" not answered');
    aside.querySelector('.st-cardsum').innerHTML = `<div class="st-sumline"><span>${T('تصنيفك', 'Your rating')}: <b>${cats} · ${bad} · ${fin}</b></span><a href="#" data-go="rate">${T('تعديل', 'Edit')}</a></div>
        <p class="st-note">${T('اختر شكل البطاقة، وأضف اسمك وتقييمك إن أردت، ثم صدّرها.', "Pick the card's look, add your name and score if you like, then export it.")}</p>`;

    if (moved) {
        // Bring the stage's start into view: on phones just below the pinned card (the step bar,
        // pinned there too, is the panel's first child, so the panel's top is where it would sit)
        const stageEl = isPhone() && !document.body.classList.contains('kb-open') && document.querySelector('.stage');
        const off = stageEl ? stageEl.offsetHeight : 12;   // its pinned height (it pins only once the page scrolls)
        const top = aside.getBoundingClientRect().top;
        if (top < off - 1 || top > window.innerHeight * 0.5) window.scrollBy({ top: top - off, behavior: 'smooth' });
        if (stage === 'work' && !isPhone() && state.type !== 'manual') document.getElementById('search-query')?.focus({ preventScroll: true });
    }
}

function fillWork(wl, title, meta) {
    const pick = wl.classList.contains('st-pickline');
    wl.innerHTML = `${state.meta.poster ? `<img src="${state.meta.poster}" alt="">` : '<span class="st-noimg"></span>'}
        <div><b></b><small></small>${pick && state.meta.genre ? '<em></em>' : ''}</div>${pick ? '' : `<a href="#" data-go="work">${T('تغيير', 'Change')}</a>`}`;
    if (wl.querySelector('em')) wl.querySelector('em').textContent = state.meta.genre;
    wl.querySelector('img')?.addEventListener('error', (e) => e.target.replaceWith(Object.assign(document.createElement('span'), { className: 'st-noimg' })));
    wl.querySelector('b').textContent = title;
    wl.querySelector('small').textContent = meta;
}
