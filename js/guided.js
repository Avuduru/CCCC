// Guided rating (PROTOTYPE): the ratings panel asks its questions in steps
// and fills the same state the normal panel uses, so the card updates as you answer and
// «أختار بنفسي» shows the same choices. Mode is remembered in the browser.
// Its strings are in i18n.js (gd.*).
import { CATEGORIES, iconSrc } from './constants.js';
import { EN, t, tCount } from './i18n.js';
import { state } from './state.js';
import { renderControls, updatePreview } from './ui.js';
import { isIntro } from './card.js';

const NEXT = t('gd.arrow_next'); const BACK = t('gd.arrow_back');   // arrows point the way the page reads

const EX = {  // short "counts / doesn't count" examples per category, from the guide
    kufr: t('gd.ex.kufr'),
    magic: t('gd.ex.magic'),
    sex: t('gd.ex.sex'),
    nudity: t('gd.ex.nudity'),
    lgbt: t('gd.ex.lgbt'),
    gore: t('gd.ex.gore'),
    vices: t('gd.ex.vices'),
    addiction: t('gd.ex.addiction'),
    lootbox: t('gd.ex.lootbox'),
    p2w: t('gd.ex.p2w'),
};
const LV = { 1: t('level.1'), 2: t('level.2'), 3: t('level.3') };
// How much of the work each level covers, drawn as a strip of 10 cells under the answer:
// core most of it (with gaps, so it looks balanced), recurring a few spread out, passing one
const STRIP = { 1: '1110110101', 2: '0100101001', 3: '0000010000' };
const KEY = 'cccc-rate-mode';

let mode = 'guided';
try { mode = localStorage.getItem(KEY) || 'guided'; } catch (e) { /* private mode */ }
// The steps: «هل أكملته؟» → every category on one list → a level for each «نعم» → the badges on one list → summary
const G = { key: null, cur: null, hist: [], seen: {}, badge: {}, editing: false, open: new Set(), focus: null };

const isGame = () => state.type === 'game';
const verb = () => t(`gd.verb.${['game', 'manga', 'book', 'manual'].includes(state.type) ? state.type : 'watch'}`);
const reads = () => state.type === 'manga' || state.type === 'book';
const cats = () => CATEGORIES.Mawjoodat.filter(c => c.type !== 'game_only' || state.type === 'game' || state.type === 'manual');
// The plain line drawing (no words on it, so both languages use the same file; /en needs the leading /)
const catIcon = (c) => `${EN ? '/' : ''}assets/icons/${c.icon}.png?v=2`;
function finishOpts() {  // same rules as the normal panel's «هل أكملته؟» row
    const canOngoing = ['tv', 'anime', 'manga', 'manual'].includes(state.type) && state.airing !== false;
    const canYes = !(canOngoing && state.airing === true);
    return { canOngoing, canYes, airing: !canYes };
}
function badgeQs() {
    const r = reads(); const unsure = t('gd.not_sure');
    return [
        { id: 'nomusic',
          q: r ? t('gd.does_the_text_describe_music')
               : t('gd.did_you_hear_any_musical'),
          note: r ? t('gd.if_the_text_describes_playing')
                  : t('gd.the_human_voice_alone_nasheeds'),
          unsure },
        { id: 'noprofanity',
          q: t('gd.is_there_cursing_damn_obscene'),
          note: t('gd.mild_insults_like_you_idiot'),
          unsure: r ? unsure : t('gd.i_didn_t_follow_all') },
        { id: 'noaffairs',
          q: t('gd.is_there_romance_between_two'),
          note: t('gd.a_married_couple_family_love'),
          unsure },
    ];
}
function plan() {
    const p = [{ k: 'fin' }, { k: 'list' }];
    cats().forEach(c => { if (G.seen[c.id] && G.seen[c.id] !== 'no') p.push({ k: 'lv', c: c.id }); });
    if (state.finished !== false) p.push({ k: 'bds' });
    p.push({ k: 'sum' });
    return p;
}
const same = (x, y) => x && y && x.k === y.k && x.c === y.c;
function go(s) { if (G.cur) G.hist.push(G.cur); G.cur = s; draw(true); }
function advance() {
    const p = plan(); let n = p[p.findIndex(s => same(s, G.cur)) + 1] || { k: 'sum' };
    if (G.editing) {
        // Editing from the summary: after the list, only the levels still missing; otherwise back to it
        if (G.cur.k === 'list' || G.cur.k === 'lv') {
            while (n.k === 'lv' && parseInt(state.ratings[n.c], 10) > 0) n = p[p.indexOf(n) + 1] || { k: 'sum' };
            if (n.k !== 'lv') n = { k: 'sum' };
        } else n = { k: 'sum' };
    }
    if (n.k === 'sum') G.editing = false;
    go(n);
}
// renderControls redraws this panel too. «flash»: the answer changed the card, so make it blink once
function commit(flash) {
    renderControls(); updatePreview();
    const f = flash && document.querySelector('.stage-frame');
    if (f) { f.classList.remove('gd-cardflash'); void f.offsetWidth; f.classList.add('gd-cardflash'); }
}

// Export with «هل أكملته؟» unanswered: in guided mode, take the rater to that question (ui.js softCheck)
export function guidedNeedsFinish() {
    if (mode !== 'guided' || isIntro()) return false;
    G.hist = []; G.cur = { k: 'fin' }; G.flash = true; G.editing = true; draw(true);
    return true;
}

export function renderGuided() {
    const sec = document.querySelector('.ratings-section');
    if (!sec) return;
    let box = document.getElementById('guided');
    if (!box) {
        const sw = document.createElement('div');
        sw.className = 'gd-mode'; sw.setAttribute('role', 'group');
        sw.innerHTML = `<button type="button" data-m="guided">${t('gd.step_by_step')}</button><button type="button" data-m="manual">${t('gd.i_ll_choose')}</button>`;
        sec.querySelector('.ratings-head').after(sw);
        sw.addEventListener('click', (e) => {
            const b = e.target.closest('[data-m]'); if (!b) return;
            mode = b.dataset.m; try { localStorage.setItem(KEY, mode); } catch (er) { /* ignore */ }
            if (mode === 'guided' && G.cur && G.cur.k !== 'fin') { G.hist = []; G.cur = { k: 'sum' }; }
            draw();
        });
        box = document.createElement('div'); box.id = 'guided'; box.className = 'gd';
        sw.after(box);
        if (fitRO) fitRO.observe(box);
        if (document.fonts) document.fonts.ready.then(() => fitList(box));
    }
    const key = state.type + '|' + (state.meta.id || '');
    if (key !== G.key) {   // a new work: start over, from whatever the panel already holds
        G.key = key; G.cur = { k: 'fin' }; G.hist = []; G.badge = {}; G.editing = false; G.flash = false; G.focus = null;
        G.seen = Object.fromEntries(Object.entries(state.ratings).filter(([, v]) => parseInt(v, 10) > 0).map(([k]) => [k, 'yes']));
    }
    draw();
}

function draw(moved) {
    const sec = document.querySelector('.ratings-section');
    const box = document.getElementById('guided');
    if (!sec || !box) return;
    sec.classList.toggle('gd-on', mode === 'guided');
    sec.querySelectorAll('.gd-mode button').forEach(b => b.classList.toggle('active', b.dataset.m === mode));
    if (mode !== 'guided') return;
    if (isIntro()) { box.innerHTML = `<p class="gd-empty">${t('gd.search_for_a_work_and')}</p>`; return; }

    const p = plan(); const i = p.findIndex(s => same(s, G.cur)); const cur = G.cur;
    const top = `<div class="gd-top">${G.hist.length ? `<button type="button" class="gd-back">${BACK} ${t('gd.back')}</button>` : ''}
        <span class="gd-step">${stepLabel(p, cur)}</span>
        <span class="gd-bar"><i style="width:${Math.round(((i + 1) / p.length) * 100)}%"></i></span></div>`;
    let h = '';
    const strip = (lv) => `<span class="gd-strip lv${lv}">${[...STRIP[lv]].map(x => `<i${x === '1' ? ' class="on"' : ''}></i>`).join('')}</span>`;
    const opt = (v, label, sub, lv, sel) => `<button type="button" class="gd-opt${sel ? ' sel' : ''}" data-v="${v}"><b>${label}${lv ? `<span class="gd-lvn lv${lv}">${LV[lv]}</span>` : ''}</b>${sub ? `<small>${sub}</small>` : ''}${lv ? strip(lv) : ''}</button>`;
    // The head: the question as the title; on a level question, its category in a small pill above
    // (the other steps are already named in the bar above)
    const head = (pill, q, icon) => `<div class="gd-hd">${pill ? `<span class="gd-pill">${icon ? `<img src="${icon}" alt="">` : ''}${pill}</span>` : ''}<p class="gd-q">${q}</p></div>`;
    const yes = t('gd.yes'), no = t('gd.no');
    const nextBtn = (left, lbl) => `<button type="button" class="gd-go gd-next"${left ? ' disabled' : ''}>${left ? lbl : `${t('gd.next')} ${NEXT}`}</button>`;

    if (cur.k === 'fin') {
        const f = finishOpts(); const v = state.finished;
        h += head('', f.airing ? t('finish.q.airing') : t('finish.q'));
        const note = isGame() ? t('gd.in_a_game_with_no')
            : t('gd.if_you_didn_t_finish', { v: verb() });
        h += `<p class="gd-note${G.flash ? ' gd-flash' : ''}">${G.flash ? t('finish.required') + ' ' : ''}${note}</p><div class="gd-opts">`;
        if (f.canYes) h += opt('yes', yes, '', 0, v === true);
        if (f.canOngoing) h += opt('ongoing', f.airing ? yes : t('finish.ongoing'),
            f.airing ? t('gd.the_card_will_show_that') : t('gd.still_coming_out_and_you'), 0, v === 'ongoing');
        h += opt('no', no, t('gd.we_won_t_ask_about'), 0, v === false) + '</div>';
    }
    if (cur.k === 'lv') {
        const c = cats().find(x => x.id === cur.c); const v = parseInt(state.ratings[c.id], 10) || 0;
        const pill = c.label + (c.type === 'game_only' && state.type === 'manual' ? `<small>${t('gd.games_only')}</small>` : '');
        const icon = catIcon(c);
        if (c.type === 'game_only') {
            h += head(pill, t('gd.how_much_does_the_game'), icon) + '<div class="gd-opts">'
              + opt(1, t('gd.the_game_is_built_on'), t('gd.characters_progress_power_or_looks'), 1, v === 1)
              + opt(2, t('gd.it_keeps_pushing_me_to'), t('gd.but_i_can_progress_without'), 2, v === 2)
              + opt(3, t('gd.on_the_side'), t('gd.i_can_easily_ignore_it'), 3, v === 3) + '</div>';
        } else if (isGame()) {
            h += head(pill, t('gd.can_you_finish_the_game'), icon) + '<div class="gd-opts">'
              + opt(1, no, t('gd.in_the_main_missions_the'), 1, v === 1)
              + opt(2, t('gd.yes_but_avoiding_it_is'), t('gd.avoiding_it_makes_the_game'), 2, v === 2)
              + opt(3, t('gd.yes_easily'), t('gd.in_optional_content_that_s'), 3, v === 3) + '</div>';
        } else {
            const long = state.type === 'movie' ? t('gd.or_takes_up_a_long')
                : reads() ? t('gd.or_takes_up_a_long_2') : t('gd.or_fills_a_whole_episode');
            h += head(pill, t('gd.what_if_you_skip_every'), icon) + '<div class="gd-opts">'
              + opt(1, t('gd.there_s_nothing_left_to'), t('gd.it_s_in_most_of'), 1, v === 1)
              + opt(2, t('gd.i_can_follow_but_it'), t('gd.it_s_become_a_usual') + long, 2, v === 2)
              + opt(3, t('gd.i_can_follow_it_s'), t('gd.it_shows_up_a_little'), 3, v === 3) + '</div>';
        }
        if (c.id === 'lgbt' || c.id === 'vices') h += `<p class="gd-note">${t('gd.if_a_character_is_gay')}</p>`;
        h += `<p class="gd-hint">${t('gd.between_two_pick_the_more')}</p>`;
    }
    if (cur.k === 'list') {
        const left = cats().filter(c => !G.seen[c.id]).length;
        h += head('', t('gd.what_s_in_what_you', { v: verb() }))
          + `<p class="gd-note">${t('gd.for_each_category_yes_or')}</p><div class="gd-list">`;
        cats().forEach(c => {
            const s = G.seen[c.id]; const [y, n] = EX[c.id]; const v = parseInt(state.ratings[c.id], 10) || 0;
            h += `<div class="gd-row${s ? ' ans' : ''}${G.focus === c.id ? ' focus' : ''}" data-c="${c.id}">
              <div class="gd-rh"><img src="${catIcon(c)}" alt=""><b>${c.label}</b>${v && s !== 'no' ? `<span class="gd-lv lv${v}">${LV[v]}</span>` : ''}</div>
              <div class="gd-seg">${[['yes', yes], ['no', no], ['unsure', t('gd.not_sure')]].map(([a, l]) => `<button type="button" data-a="${a}"${s === a ? ' class="sel"' : ''}>${l}</button>`).join('')}</div>
              <p class="gd-eg">${t('gd.e_g')}${y[0]}</p>
              <details class="gd-more"${G.open.has(c.id) ? ' open' : ''}><summary>${t('gd.more')}</summary>
                <div class="gd-ex"><div class="y"><span>${t('gd.counts_e_g')}</span><ul>${y.map(x => `<li>${x}</li>`).join('')}</ul></div>
                <div class="n"><span>${t('gd.doesn_t_count')}</span><ul>${n.map(x => `<li>${x}</li>`).join('')}</ul></div></div>
                <a href="#" class="gd-rules" data-l="${c.label}">${t('gd.all_the_rules_for_v', { v: c.label })}</a></details>
            </div>`;
        });
        h += '</div>' + nextBtn(left, tCount('gd.left_cats', left));
    }
    if (cur.k === 'bds') {
        const left = badgeQs().filter(b => !G.badge[b.id]).length;
        h += head('', t('gd.what_is_it_free_of'))
          + `<p class="gd-note">${t('gd.a_badge_is_added_when')}</p><div class="gd-list">`;
        badgeQs().forEach(b => {
            const item = CATEGORIES.Mustathniyat.find(x => x.id === b.id); const a = G.badge[b.id];
            h += `<div class="gd-row gd-brow${a ? ' ans' : ''}${G.focus === b.id ? ' focus' : ''}" data-b="${b.id}">
              <div class="gd-rh"><img class="gd-bi" src="${iconSrc(item, 0)}" alt=""><b>${item.label}</b></div>
              <p class="gd-bq">${b.q}</p><p class="gd-eg">${b.note}</p>
              <div class="gd-seg gd-seg3">${[['yes', yes], ['no', t('gd.no_not_once')], ['unsure', b.unsure]].map(([v, l]) => `<button type="button" data-a="${v}"${a === v ? ' class="sel"' : ''}>${l}</button>`).join('')}</div>
            </div>`;
        });
        h += '</div>' + nextBtn(left, tCount('gd.left_badges', left));
    }
    if (cur.k === 'sum') {
        const marked = cats().filter(c => parseInt(state.ratings[c.id], 10) > 0);
        const f = state.finished;
        const fl = f === true ? t('gd.finished') : f === 'ongoing' ? t('finish.ongoing') : f === false ? t('gd.not_finished_preliminary') : t('gd.not_answered');
        h += head('', t('gd.your_rating')) + `<p class="gd-sub">${t('gd.tap_any_line_to_change')}</p>`;
        h += `<div class="gd-sum"><button type="button" class="gd-sr" data-go="fin"><span class="gd-t gd-t0"></span><b>${t('finish.q')}</b><span>${fl}</span></button></div>`;
        if (!marked.length && f !== false && f !== null) h += `<p class="gd-note">${t('gd.you_said_no_to_every')}</p>`;
        h += `<p class="gd-sec">${t('gd.categories')}</p><div class="gd-sum">`;
        cats().forEach(c => {
            const v = parseInt(state.ratings[c.id], 10) || 0;
            h += `<button type="button" class="gd-sr${v ? '' : ' off'}" data-go="list" data-f="${c.id}"><span class="gd-t"><img src="${v ? iconSrc(c, v) : catIcon(c)}" alt=""></span><b>${c.label}</b><span>${v ? LV[v] : t('gd.none')}</span></button>`;
        });
        h += `</div><p class="gd-sec">${t('gd.badges')}</p><div class="gd-sum">`;
        if (f === false) h += `<p class="gd-note">${t('badges.locked')}</p>`;
        else CATEGORIES.Mustathniyat.forEach(it => {
            const on = !!state.badges[it.id];
            h += `<button type="button" class="gd-sr${on ? '' : ' off'}" data-go="bds" data-f="${it.id}"><span class="gd-t gd-tb"><img src="${iconSrc(it, 0)}" alt=""></span><b>${it.label}</b><span>${on ? t('gd.added') : t('gd.not_added')}</span></button>`;
        });
        h += `</div><button type="button" class="gd-go" data-go="card">${t('gd.next_the_card')} ${NEXT}</button>`;
    }
    if (cur.k !== 'sum') h += `<button type="button" class="gd-skip">${t('gd.go_to_the_summary')} ${NEXT}</button>`;
    box.innerHTML = top + `<div class="gd-body${moved ? ' gd-anim' : ''}">${h}</div>`;
    wire(box); fitList(box);
    if (moved) {
        // Phones pin the card and, under it, the step bar: keep the step's top just below both.
        // Their pinned heights, not where they are now (the card pins only once the page scrolls).
        const phone = window.matchMedia('(max-width: 640px)').matches && !document.body.classList.contains('kb-open');
        const stage = phone && document.querySelector('.stage'); const bar = phone && document.querySelector('.st-steps');
        const off = stage ? stage.offsetHeight + (bar ? bar.offsetHeight : 0) + 8 : 12;
        const r = box.getBoundingClientRect();
        const row = G.focus && box.querySelector('.gd-row.focus');   // editing one row of a list: go to it
        if (row) row.scrollIntoView({ block: 'center', behavior: 'smooth' });
        else if (r.top < off || r.top > window.innerHeight * 0.6) window.scrollBy({ top: r.top - off, behavior: 'smooth' });
    }
}

// A category name that can't sit beside its Yes/No/Not sure buttons (a narrow panel, a long English
// name, a level tag) puts the whole list in the stacked layout: name on top, buttons full width below.
function fitList(box) {
    const l = box.querySelector('.gd-list'); if (!l || l.querySelector('.gd-brow')) return;
    l.classList.remove('gd-stack');
    if ([...l.querySelectorAll('.gd-rh')].some(h => h.scrollWidth > h.clientWidth + 1)) l.classList.add('gd-stack');
}
let fitW = 0;
const fitRO = typeof ResizeObserver === 'function' ? new ResizeObserver(([e]) => {
    const w = Math.round(e.contentRect.width); if (w === fitW) return; fitW = w; fitList(e.target);
}) : null;

function wire(box) {
    const cur = G.cur;
    const back = box.querySelector('.gd-back');
    if (back) back.onclick = () => { G.cur = G.hist.pop(); G.editing = false; G.focus = null; draw(true); };
    const skip = box.querySelector('.gd-skip');
    if (skip) skip.onclick = () => { G.editing = false; G.focus = null; go({ k: 'sum' }); };
    box.querySelectorAll('.gd-sr').forEach(b => b.onclick = () => {
        G.editing = true; G.focus = b.dataset.f || null;
        go({ k: b.dataset.go });
    });
    // The lists: answers fill in place (no move); «التالي» once every row is answered
    box.querySelectorAll('.gd-row .gd-seg button').forEach(btn => btn.onclick = () => {
        const row = btn.closest('.gd-row'); const a = btn.dataset.a; let changed;
        if (row.dataset.c) {
            G.seen[row.dataset.c] = a;
            changed = a === 'no' && parseInt(state.ratings[row.dataset.c], 10) > 0;
            if (a === 'no') state.ratings[row.dataset.c] = 0;
            if (cats().every(c => G.seen[c.id] === 'no') && state.finished !== false) state.checkedClean = true;
        } else {
            G.badge[row.dataset.b] = a;
            changed = !!state.badges[row.dataset.b] !== (a === 'no');
            state.badges[row.dataset.b] = a === 'no';
        }
        G.focus = null;
        commit(changed);
    });
    box.querySelectorAll('.gd-more').forEach(d => d.ontoggle = () => {
        const c = d.closest('.gd-row').dataset.c; if (d.open) G.open.add(c); else G.open.delete(c);
    });
    box.querySelectorAll('.gd-row .gd-rules').forEach(a => a.onclick = (e) => { e.preventDefault(); openRules(a.dataset.l); });
    const next = box.querySelector('.gd-next');
    if (next) next.onclick = () => { if (!next.disabled) { G.focus = null; advance(); } };
    box.querySelectorAll('.gd-opt').forEach(b => b.onclick = () => {
        b.classList.add('sel');
        const v = b.dataset.v; let changed = false;
        if (cur.k === 'fin') {
            G.flash = false;
            state.finished = v === 'ongoing' ? 'ongoing' : v === 'yes';
            if (state.finished === false) { state.badges = {}; G.badge = {}; }
        } else if (cur.k === 'lv') {
            changed = parseInt(state.ratings[cur.c], 10) !== parseInt(v, 10);
            state.ratings[cur.c] = parseInt(v, 10);
        }
        setTimeout(() => { advance(); commit(changed); }, 140);
    });
}

// The progress label: the part you're in, or which level question
function stepLabel(p, cur) {
    if (cur.k === 'lv') {
        const lv = p.filter(s => s.k === 'lv');
        const n = lv.findIndex(s => same(s, cur)) + 1;
        return t('gd.level_v_of_v2', { v: n, v2: lv.length });
    }
    return ({ fin: t('gd.finished_2'), list: t('gd.categories'), bds: t('gd.badges'), sum: t('gd.summary') })[cur.k] || '';
}

// Opens the guide pop-up at this category's tile, with its "counts / doesn't" open
function openRules(label) {
    document.getElementById('open-info-modal')?.click();
    setTimeout(() => {
        const tile = [...document.querySelectorAll('#info-modal .modal-item')].find(m => m.querySelector('strong')?.textContent.trim() === label);
        if (!tile) return;
        const d = tile.querySelector('details'); if (d) d.open = true;
        tile.scrollIntoView({ block: 'start', behavior: 'smooth' });
    }, 80);
}
