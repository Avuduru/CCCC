// Guided rating (PROTOTYPE, Arabic only): the ratings panel asks one question at a time
// and fills the same state the normal panel uses, so the card updates as you answer and
// «أختار بنفسي» shows the same choices. Mode is remembered in the browser.
import { CATEGORIES, iconSrc } from './constants.js';
import { EN } from './i18n.js';
import { state } from './state.js';
import { renderControls, updatePreview } from './ui.js';
import { isIntro } from './card.js';

const EX = {  // short "counts / doesn't count" examples per category, from the guide
    kufr: [['آلهة حقيقية في عالم العمل يُصلّى لها أو يُحلف بها', 'سخرية من الله أو الأنبياء أو الأديان', 'شخصية تقول «أنا الإله»'],
           ['معتقد تنقله الشخصيات ولا تؤكده القصة', 'معابد وتماثيل في الخلفية']],
    magic: [['تعاويذ، أو دوائر سحرية وأختام', 'استحضار الأرواح، أو اللعنات', 'التنجيم وقراءة الطالع'],
            ['قوى خارقة بالولادة أو بالعلم، ومنها قراءة الأفكار', 'ألعاب الخفة']],
    sex: [['علاقة جنسية معروضة', 'مشهد ينقطع قبل العلاقة أو بعدها مباشرة', 'الاغتصاب المعروض أو المشار إليه بوضوح'],
          ['التقبيل واللمس والنكات ← في «مفاسد»', 'ذكر علاقة دون عرض ولا إشارة واضحة']],
    nudity: [['ملابس سباحة أو ملابس داخلية', 'للنساء: فوق الركبة، أو ملابس ضيقة تُظهر شكل الجسد', 'تعرٍّ ولو غُطّي بضوء أو بخار'],
             ['الشعر والذراعان والساقان تحت الركبة', 'صدر الرجل']],
    lgbt: [['علاقة أو انجذاب مثلي يصرّح به العمل', 'لحظات يعرضها العمل رومانسية بين أبناء الجنس الواحد', 'التشبه بالجنس الآخر'],
           ['الصداقة والمودة بلا إطار رومانسي', 'قراءات المعجبين']],
    gore: [['جروح تنزف، أو أشلاء', 'تعذيب، أو انتحار', 'قتل اللاعب بقسوة (في الألعاب)'],
           ['الخدوش والكدمات', 'قتال بلا جروح']],
    vices: [['شرب الخمر أو المخدرات، أو المراهنة', 'قبلة رومانسية، أو تحرش، أو نكات جنسية', 'لقطات تركّز على الجسد'],
            ['التدخين', 'زجاجات للزينة دون أن يشرب أحد']],
    addiction: [['مكافآت دخول يومي، أو مهام يومية', 'طاقة تمتلئ مع الوقت', 'تذكرة معركة تنتهي مع الموسم'],
                ['الإنجازات الاختيارية', 'الدفع لتخطي الانتظار ← في «تبذير»']],
    lootbox: [['صناديق حظ أو سحوبات شخصيات بالمال', 'سحوبات مجانية يمكن شراء المزيد منها'],
              ['غنيمة عشوائية مجانية من زعيم', 'القمار داخل القصة ← في «مفاسد»']],
    p2w: [['شراء القوة أو الشخصيات أو الأدوات', 'متجر أزياء ومظاهر', 'تذكرة معركة مدفوعة'],
          ['شراء اللعبة نفسها وتوسعاتها', 'الشراء العشوائي ← في «قمار»']],
};
const GROUP = { kufr: 'محاذير عقدية', magic: 'محاذير عقدية', addiction: 'آليات الألعاب', lootbox: 'آليات الألعاب', p2w: 'آليات الألعاب' };
const LV = { 1: 'أساسي', 2: 'متكرر', 3: 'عابر' };
const KEY = 'cccc-rate-mode';
// Two designs to compare (prototype only, «للتجربة» switch): 'one' = a screen per question;
// 'list' = all categories on one screen, then a level question for each «نعم», then the badges on one screen
const VKEY = 'cccc-gd-variant';

let mode = 'guided';
try { mode = localStorage.getItem(KEY) || 'guided'; } catch (e) { /* private mode */ }
let variant = 'one';
try { variant = localStorage.getItem(VKEY) || 'one'; } catch (e) { /* private mode */ }
const G = { key: null, cur: null, hist: [], seen: {}, badge: {}, editing: false, open: new Set(), focus: null };

const isGame = () => state.type === 'game';
const verb = () => ({ game: 'لعبته', manga: 'قرأته', book: 'قرأته', manual: 'شاهدته أو قرأته' })[state.type] || 'شاهدته';
const reads = () => state.type === 'manga' || state.type === 'book';
const cats = () => CATEGORIES.Mawjoodat.filter(c => c.type !== 'game_only' || state.type === 'game' || state.type === 'manual');
function finishOpts() {  // same rules as the normal panel's «هل أكملته؟» row
    const canOngoing = ['tv', 'anime', 'manga', 'manual'].includes(state.type) && state.airing !== false;
    const canYes = !(canOngoing && state.airing === true);
    return { canOngoing, canYes, airing: !canYes };
}
function badgeQs() {
    const r = reads();
    return [
        { id: 'nomusic', q: r ? 'هل يصف النص عزفا، أو ترسم الصفحة آلة موسيقية تُعزف؟' : 'هل سمعت أي آلة موسيقية في العمل، ولو في شارة البداية أو النهاية؟',
          note: r ? 'إذا وصف النص عزفا أو رسمته الصفحة فلا تُضاف «لا موسيقى».' : 'الصوت البشري وحده (الأناشيد والدندنة) وأصوات الطبيعة والمعارك لا تُحسب. وإذا لم تميّز بين الصوت والآلة فاعتبره آلة.',
          unsure: 'لست متأكدا' },
        { id: 'noprofanity', q: 'هل في العمل لعن («اللعنة»)، أو ألفاظ فاحشة، أو شتم بأسماء الحيوانات أو باسم الله؟',
          note: 'الشتائم الخفيفة مثل «يا غبي»، والتعجب مثل «يا إلهي»، لا تُحسب.', unsure: r ? 'لست متأكدا' : 'لم أفهم كل الحوار' },
        { id: 'noaffairs', q: 'هل في العمل رومانسية بين شخصين ليسا زوجين، ولو إعجابا ظاهرا (احمرار أو شوق أو غيرة)؟',
          note: 'الزوجان، وحب الأسرة، والصداقة، وذكر عابر مثل «له زوجة»، لا تُحسب.', unsure: 'لست متأكدا' },
    ];
}
function plan() {
    const p = [{ k: 'fin' }];
    if (variant === 'list') {
        p.push({ k: 'list' });
        cats().forEach(c => { if (G.seen[c.id] && G.seen[c.id] !== 'no') p.push({ k: 'lv', c: c.id }); });
        if (state.finished !== false) p.push({ k: 'bds' });
    } else {
        cats().forEach(c => { p.push({ k: 'seen', c: c.id }); if (G.seen[c.id] && G.seen[c.id] !== 'no') p.push({ k: 'lv', c: c.id }); });
        if (state.finished !== false) badgeQs().forEach(b => p.push({ k: 'bd', b: b.id }));
    }
    p.push({ k: 'sum' });
    return p;
}
const same = (x, y) => x && y && x.k === y.k && x.c === y.c && x.b === y.b;
function go(s) { if (G.cur) G.hist.push(G.cur); G.cur = s; draw(true); }
function advance() {
    const p = plan(); let n = p[p.findIndex(s => same(s, G.cur)) + 1] || { k: 'sum' };
    if (variant === 'list' && G.editing) {
        // Editing from the summary: after the list, only the levels still missing; otherwise back to it
        if (G.cur.k === 'list' || G.cur.k === 'lv') {
            while (n.k === 'lv' && parseInt(state.ratings[n.c], 10) > 0) n = p[p.indexOf(n) + 1] || { k: 'sum' };
            if (n.k !== 'lv') n = { k: 'sum' };
        } else n = { k: 'sum' };
    } else if (G.editing && !(G.cur.k === 'seen' && n.k === 'lv')) n = { k: 'sum' };
    if (n.k === 'sum') G.editing = false;
    go(n);
}
function commit() { renderControls(); updatePreview(); }   // renderControls redraws this panel too

// Export with «هل أكملته؟» unanswered: in guided mode, take the rater to that question (ui.js softCheck)
export function guidedNeedsFinish() {
    if (EN || mode !== 'guided' || isIntro()) return false;
    G.hist = []; G.cur = { k: 'fin' }; G.flash = true; G.editing = true; draw(true);
    return true;
}

export function renderGuided() {
    if (EN) return;
    const sec = document.querySelector('.ratings-section');
    if (!sec) return;
    let box = document.getElementById('guided');
    if (!box) {
        const sw = document.createElement('div');
        sw.className = 'gd-mode'; sw.setAttribute('role', 'group');
        sw.innerHTML = '<button type="button" data-m="guided">خطوة بخطوة</button><button type="button" data-m="manual">أختار بنفسي</button>';
        sec.querySelector('.ratings-head').after(sw);
        sw.addEventListener('click', (e) => {
            const b = e.target.closest('[data-m]'); if (!b) return;
            mode = b.dataset.m; try { localStorage.setItem(KEY, mode); } catch (er) { /* ignore */ }
            if (mode === 'guided' && G.cur && G.cur.k !== 'fin') { G.hist = []; G.cur = { k: 'sum' }; }
            draw();
        });
        box = document.createElement('div'); box.id = 'guided'; box.className = 'gd';
        sw.after(box);
        const pv = document.createElement('div');
        pv.className = 'gd-proto';
        pv.innerHTML = '<span>للتجربة:</span><button type="button" data-var="one">سؤال لكل شاشة</button><button type="button" data-var="list">قائمة</button>';
        sw.before(pv);
        pv.addEventListener('click', (e) => {
            const b = e.target.closest('[data-var]'); if (!b || b.dataset.var === variant) return;
            variant = b.dataset.var; try { localStorage.setItem(VKEY, variant); } catch (er) { /* ignore */ }
            G.hist = []; G.cur = { k: 'fin' }; G.editing = false; draw(true);
        });
    }
    const key = state.type + '|' + (state.meta.id || '');
    if (key !== G.key) {   // a new work: start over, from whatever the panel already holds
        G.key = key; G.cur = { k: 'fin' }; G.hist = []; G.badge = {}; G.editing = false; G.flash = false;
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
    sec.querySelectorAll('.gd-proto button').forEach(b => b.classList.toggle('active', b.dataset.var === variant));
    if (mode !== 'guided') return;
    if (isIntro()) { box.innerHTML = '<p class="gd-empty">ابحث عن عمل واختره، ثم نسألك عنه خطوة بخطوة، وتمتلئ البطاقة مع كل جواب.</p>'; return; }

    const p = plan(); const i = p.findIndex(s => same(s, G.cur)); const cur = G.cur;
    const top = `<div class="gd-top">${G.hist.length ? '<button type="button" class="gd-back">→ رجوع</button>' : ''}
        <span class="gd-step">${stepLabel(p, i, cur)}</span>
        <span class="gd-bar"><i style="width:${Math.round(((i + 1) / p.length) * 100)}%"></i></span></div>`;
    let h = '';
    const opt = (v, label, sub, lv, sel) => `<button type="button" class="gd-opt${sel ? ' sel' : ''}" data-v="${v}"><b>${label}${lv ? `<span class="gd-lv lv${lv}">${LV[lv]}</span>` : ''}</b>${sub ? `<small>${sub}</small>` : ''}</button>`;
    const head = (c) => `<div class="gd-hd"><img src="assets/icons/${c.icon}.png?v=2" alt=""><div><small>${GROUP[c.id] || 'محاذير أخلاقية'}${c.type === 'game_only' && state.type === 'manual' ? ' · للألعاب فقط' : ''}</small><strong>${c.label}</strong></div></div>`;

    if (cur.k === 'fin') {
        const f = finishOpts(); const v = state.finished;
        h += `<div class="gd-hd"><div><small>قبل البدء</small><strong>${f.airing ? 'هل وصلت إلى آخر ما صدر؟' : 'هل أكملته؟'}</strong></div></div>`;
        h += `<p class="gd-note${G.flash ? ' gd-flash' : ''}">${G.flash ? 'أجب عن هذا السؤال قبل التصدير. ' : ''}${isGame() ? 'في اللعبة بلا نهاية، «أكملته» تعني أنك جرّبت كل أسلوب اللعب.' : `إذا لم تكمله فصنّف ما ${verb()} فقط، وسيظهر تصنيفك على أنه أولي.`}</p><div class="gd-opts">`;
        if (f.canYes) h += opt('yes', 'نعم', '', 0, v === true);
        if (f.canOngoing) h += opt('ongoing', f.airing ? 'نعم' : 'العمل مستمر', f.airing ? 'سيظهر على البطاقة أن العمل مستمر' : 'لا يزال يصدر، ووصلت إلى آخر ما صدر منه', 0, v === 'ongoing');
        h += opt('no', 'لا', 'لن نسألك عن الشارات، لأنها لمن أكمل العمل', 0, v === false) + '</div>';
    }
    if (cur.k === 'seen') {
        const c = cats().find(x => x.id === cur.c); const [y, n] = EX[c.id]; const s = G.seen[c.id];
        h += head(c) + `<p class="gd-q">هل في ما ${verb()} شيء من «${c.label}»؟</p>
          <div class="gd-ex"><div class="y"><span>يُحتسب مثلا</span><ul>${y.map(x => `<li>${x}</li>`).join('')}</ul></div>
          <div class="n"><span>لا يُحتسب</span><ul>${n.map(x => `<li>${x}</li>`).join('')}</ul></div></div>
          <div class="gd-opts gd-yn">${opt('yes', 'نعم', '', 0, s === 'yes')}${opt('no', 'لا', '', 0, s === 'no')}${opt('unsure', 'لست متأكدا', 'نعدّها «نعم»: الأفضل أن تحذّر', 0, s === 'unsure')}</div>
          <p class="gd-hint"><a href="#" class="gd-rules" data-l="${c.label}">قواعد «${c.label}» كاملة</a></p>`;
    }
    if (cur.k === 'lv') {
        const c = cats().find(x => x.id === cur.c); const v = parseInt(state.ratings[c.id], 10) || 0;
        h += head(c);
        if (c.type === 'game_only') {
            h += `<p class="gd-q">كم تعتمد اللعبة على «${c.label}»؟</p><div class="gd-opts">`
              + opt(1, 'اللعبة مبنية عليها', 'الشخصيات أو التقدم أو القوة أو المظاهر تأتي منها في الأساس', 1, v === 1)
              + opt(2, 'تدفعني إليها باستمرار', 'لكني أتقدم دونها بلا مشقة كبيرة', 2, v === 2)
              + opt(3, 'على الهامش', 'أتجاهلها بسهولة', 3, v === 3) + '</div>';
        } else if (isGame()) {
            h += `<p class="gd-q">هل تستطيع إنهاء اللعبة دون «${c.label}»؟</p><div class="gd-opts">`
              + opt(1, 'لا', 'في المهمات الرئيسية، أو أسلوب اللعب الأساسي، أو مظهر شخصيتك، أو في كل مكان في العالم المفتوح', 1, v === 1)
              + opt(2, 'نعم، لكن تجنبه صعب', 'تجنبه يجعلها أصعب، أو أقابله كثيرا في المهمات الجانبية والعالم المفتوح', 2, v === 2)
              + opt(3, 'نعم، بسهولة', 'في محتوى اختياري أتركه بسهولة، أو في مشاهد قليلة', 3, v === 3) + '</div>';
        } else {
            const long = state.type === 'movie' ? 'أو يشغل جزءا طويلا من الفيلم (أكثر من عُشره)' : reads() ? 'أو يشغل جزءا طويلا منه' : 'أو يشغل حلقة كاملة أو أكثر';
            h += `<p class="gd-q">تخيّل أنك تتخطى كل جزء فيه «${c.label}». ماذا يحدث؟</p><div class="gd-opts">`
              + opt(1, 'لا يبقى ما أتابعه', 'موجود في معظم العمل، أو من أوله إلى آخره', 1, v === 1)
              + opt(2, 'أتابع، لكن كنت سأتخطى كثيرا', 'يعود مرة بعد مرة، ' + long, 2, v === 2)
              + opt(3, 'أتابع، وأتخطى مرات قليلة', 'يظهر قليلا هنا وهناك', 3, v === 3) + '</div>';
        }
        h += '<p class="gd-hint">لست متأكدا بين اثنين؟ اختر الأكثر حضورا. والدرجة تعني كم يظهر، لا مدى قوته.</p>';
    }
    if (cur.k === 'bd') {
        const b = badgeQs().find(x => x.id === cur.b); const item = CATEGORIES.Mustathniyat.find(x => x.id === b.id); const a = G.badge[b.id];
        h += `<div class="gd-hd"><img class="gd-bi" src="${iconSrc(item, 0)}" alt=""><div><small>شارة</small><strong>${item.label}</strong></div></div>
          <p class="gd-q">${b.q}</p><p class="gd-note">${b.note}</p><div class="gd-opts">
          ${opt('yes', 'نعم', '', 0, a === 'yes')}${opt('no', 'لا، ولا مرة', 'تُضاف الشارة', 0, a === 'no')}${opt('unsure', b.unsure, 'لا تُضاف: لا تضف الشارة إلا إذا كنت متأكدا', 0, a === 'unsure')}</div>`;
    }
    if (cur.k === 'list') {
        const left = cats().filter(c => !G.seen[c.id]).length;
        h += `<div class="gd-hd"><div><small>الفئات</small><strong>ما الذي في ما ${verb()}؟</strong></div></div>
          <p class="gd-note">لكل فئة: نعم أو لا. «لست متأكدا» نعدّها «نعم»: الأفضل أن تحذّر.</p><div class="gd-list">`;
        cats().forEach(c => {
            const s = G.seen[c.id]; const [y, n] = EX[c.id]; const v = parseInt(state.ratings[c.id], 10) || 0;
            h += `<div class="gd-row${s ? ' ans' : ''}${G.focus === c.id ? ' focus' : ''}" data-c="${c.id}">
              <div class="gd-rh"><img src="assets/icons/${c.icon}.png?v=2" alt=""><b>${c.label}</b>${v && s !== 'no' ? `<span class="gd-lv lv${v}">${LV[v]}</span>` : ''}</div>
              <div class="gd-seg">${[['yes', 'نعم'], ['no', 'لا'], ['unsure', 'لست متأكدا']].map(([a, l]) => `<button type="button" data-a="${a}"${s === a ? ' class="sel"' : ''}>${l}</button>`).join('')}</div>
              <p class="gd-eg">مثلا: ${y[0]}</p>
              <details class="gd-more"${G.open.has(c.id) ? ' open' : ''}><summary>المزيد</summary>
                <div class="gd-ex"><div class="y"><span>يُحتسب مثلا</span><ul>${y.map(x => `<li>${x}</li>`).join('')}</ul></div>
                <div class="n"><span>لا يُحتسب</span><ul>${n.map(x => `<li>${x}</li>`).join('')}</ul></div></div>
                <a href="#" class="gd-rules" data-l="${c.label}">قواعد «${c.label}» كاملة</a></details>
            </div>`;
        });
        h += `</div><button type="button" class="gd-go gd-next"${left ? ' disabled' : ''}>${left ? `أجب عن ${left === 1 ? 'فئة واحدة باقية' : left === 2 ? 'الفئتين الباقيتين' : `الفئات الباقية (${left})`}` : 'التالي ←'}</button>`;
    }
    if (cur.k === 'bds') {
        const left = badgeQs().filter(b => !G.badge[b.id]).length;
        h += `<div class="gd-hd"><div><small>الشارات</small><strong>ما الذي يخلو منه؟</strong></div></div>
          <p class="gd-note">تُضاف الشارة إذا كان الجواب «لا، ولا مرة». لا تضفها إلا إذا كنت متأكدا.</p><div class="gd-list">`;
        badgeQs().forEach(b => {
            const item = CATEGORIES.Mustathniyat.find(x => x.id === b.id); const a = G.badge[b.id];
            h += `<div class="gd-row gd-brow${a ? ' ans' : ''}" data-b="${b.id}">
              <div class="gd-rh"><img class="gd-bi" src="${iconSrc(item, 0)}" alt=""><b>${item.label}</b></div>
              <p class="gd-bq">${b.q}</p><p class="gd-eg">${b.note}</p>
              <div class="gd-seg gd-seg3">${[['yes', 'نعم'], ['no', 'لا، ولا مرة'], ['unsure', b.unsure]].map(([v, l]) => `<button type="button" data-a="${v}"${a === v ? ' class="sel"' : ''}>${l}</button>`).join('')}</div>
            </div>`;
        });
        h += `</div><button type="button" class="gd-go gd-next"${left ? ' disabled' : ''}>${left ? `أجب عن ${left === 1 ? 'شارة واحدة باقية' : `الشارات الباقية (${left})`}` : 'التالي ←'}</button>`;
    }
    if (cur.k === 'sum') {
        const marked = cats().filter(c => parseInt(state.ratings[c.id], 10) > 0);
        const f = state.finished;
        const fl = f === true ? 'أكملته' : f === 'ongoing' ? 'العمل مستمر' : f === false ? 'لم أكمله · تصنيف أولي' : 'لم تجب';
        h += `<div class="gd-sum"><button type="button" class="gd-sr" data-go="fin"><span class="gd-t gd-t0"></span><b>هل أكملته؟</b><span>${fl}</span></button></div>`;
        if (!marked.length && f !== false && f !== null) h += '<p class="gd-note">قلت «لا» لكل الفئات، فسيُحسب تصنيفك على أنه «خالٍ» من كل الفئات.</p>';
        h += '<p class="gd-sec">الفئات · اضغط سطرا لتعدّله</p><div class="gd-sum">';
        cats().forEach(c => {
            const v = parseInt(state.ratings[c.id], 10) || 0;
            h += `<button type="button" class="gd-sr${v ? '' : ' off'}" data-go="seen" data-c="${c.id}"><span class="gd-t">${v ? `<img src="${iconSrc(c, v)}" alt="">` : `<img src="assets/icons/${c.icon}.png?v=2" alt="">`}</span><b>${c.label}</b><span>${v ? LV[v] : 'لا يوجد'}</span></button>`;
        });
        h += '</div><p class="gd-sec">الشارات</p><div class="gd-sum">';
        if (f === false) h += '<p class="gd-note">الشارات لمن أكمل العمل.</p>';
        else CATEGORIES.Mustathniyat.forEach(it => {
            const on = !!state.badges[it.id];
            h += `<button type="button" class="gd-sr${on ? '' : ' off'}" data-go="bd" data-b="${it.id}"><span class="gd-t gd-tb"><img src="${iconSrc(it, 0)}" alt=""></span><b>${it.label}</b><span>${on ? 'تُضاف' : 'لا تُضاف'}</span></button>`;
        });
        h += `</div><button type="button" class="gd-go" data-go="card">التالي: البطاقة ←</button>`;
    }
    if (cur.k !== 'sum') h += '<button type="button" class="gd-skip">انتقل إلى الملخص ←</button>';
    box.innerHTML = top + `<div class="gd-body${moved ? ' gd-anim' : ''}">${h}</div>`;
    wire(box);
    if (moved) {
        // Phones pin the card and, under it, the step bar: keep the step's top just below both.
        // Their pinned heights, not where they are now (the card pins only once the page scrolls).
        const phone = window.matchMedia('(max-width: 640px)').matches && !document.body.classList.contains('kb-open');
        const stage = phone && document.querySelector('.stage'); const bar = phone && document.querySelector('.st-steps');
        const off = stage ? stage.offsetHeight + (bar ? bar.offsetHeight : 0) + 8 : 12;
        const r = box.getBoundingClientRect();
        const row = G.focus && box.querySelector('.gd-row.focus');   // editing one category of the list: go to its row
        if (row) row.scrollIntoView({ block: 'center', behavior: 'smooth' });
        else if (r.top < off || r.top > window.innerHeight * 0.6) window.scrollBy({ top: r.top - off, behavior: 'smooth' });
    }
}

function wire(box) {
    const cur = G.cur;
    const back = box.querySelector('.gd-back');
    if (back) back.onclick = () => { G.cur = G.hist.pop(); G.editing = false; draw(true); };
    const skip = box.querySelector('.gd-skip');
    if (skip) skip.onclick = () => { G.editing = false; go({ k: 'sum' }); };
    const rules = box.querySelector('.gd-hint .gd-rules');
    if (rules) rules.onclick = (e) => { e.preventDefault(); openRules(rules.dataset.l); };
    box.querySelectorAll('.gd-sr').forEach(b => b.onclick = () => {
        G.editing = true;
        if (variant === 'list' && b.dataset.go !== 'fin') {
            G.focus = b.dataset.c || null;
            return go({ k: b.dataset.go === 'bd' ? 'bds' : 'list' });
        }
        go({ k: b.dataset.go, c: b.dataset.c, b: b.dataset.b });
    });
    // The list screens: answers fill in place (no move); «التالي» once every row is answered
    box.querySelectorAll('.gd-row .gd-seg button').forEach(btn => btn.onclick = () => {
        const row = btn.closest('.gd-row'); const a = btn.dataset.a;
        if (row.dataset.c) {
            G.seen[row.dataset.c] = a;
            if (a === 'no') state.ratings[row.dataset.c] = 0;
            if (cats().every(c => G.seen[c.id] === 'no') && state.finished !== false) state.checkedClean = true;
        } else {
            G.badge[row.dataset.b] = a; state.badges[row.dataset.b] = a === 'no';
        }
        G.focus = null;
        commit();
    });
    box.querySelectorAll('.gd-more').forEach(d => d.ontoggle = () => {
        const c = d.closest('.gd-row').dataset.c; if (d.open) G.open.add(c); else G.open.delete(c);
    });
    box.querySelectorAll('.gd-row .gd-rules').forEach(a => a.onclick = (e) => { e.preventDefault(); openRules(a.dataset.l); });
    const next = box.querySelector('.gd-next');
    if (next) next.onclick = () => { if (!next.disabled) advance(); };
    box.querySelectorAll('.gd-opt').forEach(b => b.onclick = () => {
        b.classList.add('sel');
        const v = b.dataset.v;
        if (cur.k === 'fin') {
            G.flash = false;
            state.finished = v === 'ongoing' ? 'ongoing' : v === 'yes';
            if (state.finished === false) { state.badges = {}; G.badge = {}; }
        } else if (cur.k === 'seen') {
            G.seen[cur.c] = v;
            if (v === 'no') state.ratings[cur.c] = 0;
        } else if (cur.k === 'lv') {
            state.ratings[cur.c] = parseInt(v, 10);
        } else if (cur.k === 'bd') {
            G.badge[cur.b] = v; state.badges[cur.b] = v === 'no';
        }
        // Every category answered "no" by a rater who finished: that's the "clean" confirmation
        const all = cats().every(c => G.seen[c.id] === 'no');
        if (all && state.finished !== false) state.checkedClean = true;
        setTimeout(() => { advance(); commit(); }, 140);
    });
}

// The progress label: «3 من 15» (one question a screen) or the part you're in (list)
function stepLabel(p, i, cur) {
    if (cur.k === 'sum') return 'الملخص';
    if (variant !== 'list') return `${i + 1} من ${p.length}`;
    if (cur.k === 'lv') {
        const lv = p.filter(s => s.k === 'lv');
        return `الدرجة ${lv.findIndex(s => same(s, cur)) + 1} من ${lv.length}`;
    }
    return { fin: 'هل أكملته؟', list: 'الفئات', bds: 'الشارات' }[cur.k] || '';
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
