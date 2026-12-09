// Guided rating (PROTOTYPE): the ratings panel asks its questions in steps
// and fills the same state the normal panel uses, so the card updates as you answer and
// «أختار بنفسي» shows the same choices. Mode is remembered in the browser.
// Every string sits here as T(Arabic, English); move them into i18n.js when this ships.
import { CATEGORIES, iconSrc } from './constants.js';
import { EN, t } from './i18n.js';
import { state } from './state.js';
import { renderControls, updatePreview } from './ui.js';
import { isIntro } from './card.js';

const T = (ar, en) => (EN ? en : ar);
const NEXT = T('←', '→'); const BACK = T('→', '←');   // arrows point the way the page reads

const EX = {  // short "counts / doesn't count" examples per category, from the guide
    kufr: T([['آلهة حقيقية في عالم العمل يُصلّى لها أو يُحلف بها', 'سخرية من الله أو الأنبياء أو الأديان', 'شخصية تقول «أنا الإله»'],
             ['معتقد تنقله الشخصيات ولا تؤكده القصة', 'معابد وتماثيل في الخلفية']],
            [["Gods that are real in the work's world, prayed to or sworn by", 'Mocking God, the prophets or religions', 'A character who says "I am god"'],
             ['A belief the characters report but the story never confirms', 'Temples and statues in the background']]),
    magic: T([['تعاويذ، أو دوائر سحرية وأختام', 'استحضار الأرواح، أو اللعنات', 'التنجيم وقراءة الطالع'],
              ['قوى خارقة بالولادة أو بالعلم، ومنها قراءة الأفكار', 'ألعاب الخفة']],
             [['Spells, magic circles or seals', 'Summoning spirits, or curses', 'Astrology and fortune-telling'],
              ['Superpowers from birth or science, mind-reading included', 'Sleight of hand']]),
    sex: T([['علاقة جنسية معروضة', 'مشهد ينقطع قبل العلاقة أو بعدها مباشرة', 'الاغتصاب المعروض أو المشار إليه بوضوح'],
            ['التقبيل واللمس والنكات ← في «مفاسد»', 'ذكر علاقة دون عرض ولا إشارة واضحة']],
           [['Intercourse shown', 'A scene that cuts away just before or after intercourse', 'Rape shown or clearly implied'],
            ['Kissing, touching and jokes → under "Vices"', 'Intercourse mentioned, with nothing shown or clearly signalled']]),
    nudity: T([['ملابس سباحة أو ملابس داخلية', 'للنساء: فوق الركبة، أو ملابس ضيقة تُظهر شكل الجسد', 'تعرٍّ ولو غُطّي بضوء أو بخار'],
               ['الشعر والذراعان والساقان تحت الركبة', 'صدر الرجل']],
              [['Swimwear or underwear', "For women: above the knee, or tight clothes that show the body's shape", 'Nudity, even if covered by light or steam'],
               ['Hair, arms, and legs below the knee', "A man's chest"]]),
    lgbt: T([['علاقة أو انجذاب مثلي يصرّح به العمل', 'لحظات يعرضها العمل رومانسية بين أبناء الجنس الواحد', 'التشبه بالجنس الآخر'],
             ['الصداقة والمودة بلا إطار رومانسي', 'قراءات المعجبين']],
            [['A same-sex relationship or attraction the work states', 'Moments the work presents as romantic between two of the same sex', 'Dressing as the other sex'],
             ['Friendship and affection with no romantic framing', 'Fan readings']]),
    gore: T([['جروح تنزف، أو أشلاء', 'تعذيب، أو انتحار', 'قتل اللاعب بقسوة (في الألعاب)'],
             ['الخدوش والكدمات', 'قتال بلا جروح']],
            [['Bleeding wounds, or body parts', 'Torture, or suicide', 'The player killing cruelly (in games)'],
             ['Scratches and bruises', 'Fighting with no wounds']]),
    vices: T([['شرب الخمر أو المخدرات، أو المراهنة', 'قبلة رومانسية، أو تحرش، أو نكات جنسية', 'لقطات تركّز على الجسد'],
              ['التدخين', 'زجاجات للزينة دون أن يشرب أحد']],
             [['Drinking alcohol or taking drugs, or betting', 'A romantic kiss, harassment, or sexual jokes', 'Shots that focus on the body'],
              ['Smoking', 'Bottles as decoration, with no one drinking']]),
    addiction: T([['مكافآت دخول يومي، أو مهام يومية', 'طاقة تمتلئ مع الوقت', 'تذكرة معركة تنتهي مع الموسم'],
                  ['الإنجازات الاختيارية', 'الدفع لتخطي الانتظار ← في «تبذير»']],
                 [['Daily login rewards, or daily tasks', 'Energy that refills over time', 'A battle pass that ends with the season'],
                  ['Optional achievements', 'Paying to skip the wait → under "Squandering"']]),
    lootbox: T([['صناديق حظ أو سحوبات شخصيات بالمال', 'سحوبات مجانية يمكن شراء المزيد منها'],
                ['غنيمة عشوائية مجانية من زعيم', 'القمار داخل القصة ← في «مفاسد»']],
               [['Paid loot boxes or character pulls', 'Free pulls you can buy more of'],
                ['Free random loot from a boss', 'Gambling inside the story → under "Vices"']]),
    p2w: T([['شراء القوة أو الشخصيات أو الأدوات', 'متجر أزياء ومظاهر', 'تذكرة معركة مدفوعة'],
            ['شراء اللعبة نفسها وتوسعاتها', 'الشراء العشوائي ← في «قمار»']],
           [['Buying power, characters or items', 'A shop for outfits and looks', 'A paid battle pass'],
            ['Buying the game itself and its expansions', 'Random purchases → under "Gambling"']]),
};
const LV = { 1: t('level.1'), 2: t('level.2'), 3: t('level.3') };
// How much of the work each level covers, drawn as a strip of 10 cells under the answer:
// core ~80%, recurring a few spread out, passing one
const STRIP = { 1: '1110111101', 2: '0100101001', 3: '0000010000' };
const KEY = 'cccc-rate-mode';

let mode = 'guided';
try { mode = localStorage.getItem(KEY) || 'guided'; } catch (e) { /* private mode */ }
// The steps: «هل أكملته؟» → every category on one list → a level for each «نعم» → the badges on one list → summary
const G = { key: null, cur: null, hist: [], seen: {}, badge: {}, editing: false, open: new Set(), focus: null };

const isGame = () => state.type === 'game';
const verb = () => (EN ? { game: 'played', manga: 'read', book: 'read', manual: 'watched or read' } : { game: 'لعبته', manga: 'قرأته', book: 'قرأته', manual: 'شاهدته أو قرأته' })[state.type] || T('شاهدته', 'watched');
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
    const r = reads(); const unsure = T('لست متأكدا', 'Not sure');
    return [
        { id: 'nomusic',
          q: r ? T('هل يصف النص عزفا، أو ترسم الصفحة آلة موسيقية تُعزف؟', 'Does the text describe music being played, or does a page draw an instrument being played?')
               : T('هل سمعت أي آلة موسيقية في العمل، ولو في شارة البداية أو النهاية؟', 'Did you hear any musical instrument in the work, even in the opening or ending theme?'),
          note: r ? T('إذا وصف النص عزفا أو رسمته الصفحة فلا تُضاف «لا موسيقى».', 'If the text describes playing or a page draws it, "No music" isn\'t added.')
                  : T('الصوت البشري وحده (الأناشيد والدندنة) وأصوات الطبيعة والمعارك لا تُحسب. وإذا لم تميّز بين الصوت والآلة فاعتبره آلة.',
                      "The human voice alone (nasheeds, humming), nature sounds and battle sounds don't count. If you can't tell a voice from an instrument, count it as an instrument."),
          unsure },
        { id: 'noprofanity',
          q: T('هل في العمل لعن («اللعنة»)، أو ألفاظ فاحشة، أو شتم بأسماء الحيوانات أو باسم الله؟', 'Is there cursing ("damn"), obscene words, or insults with animal names or the name of God?'),
          note: T('الشتائم الخفيفة مثل «يا غبي»، والتعجب مثل «يا إلهي»، لا تُحسب.', 'Mild insults like "you idiot" and exclamations like "oh my God" don\'t count.'),
          unsure: r ? unsure : T('لم أفهم كل الحوار', "I didn't follow all the dialogue") },
        { id: 'noaffairs',
          q: T('هل في العمل رومانسية بين شخصين ليسا زوجين، ولو إعجابا ظاهرا (احمرار أو شوق أو غيرة)؟', "Is there romance between two people who aren't married, even a crush shown on screen (blushing, longing, jealousy)?"),
          note: T('الزوجان، وحب الأسرة، والصداقة، وذكر عابر مثل «له زوجة»، لا تُحسب.', 'A married couple, family love, friendship, and a passing mention such as "he has a wife" don\'t count.'),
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
        sw.innerHTML = `<button type="button" data-m="guided">${T('خطوة بخطوة', 'Step by step')}</button><button type="button" data-m="manual">${T('أختار بنفسي', "I'll choose")}</button>`;
        sec.querySelector('.ratings-head').after(sw);
        sw.addEventListener('click', (e) => {
            const b = e.target.closest('[data-m]'); if (!b) return;
            mode = b.dataset.m; try { localStorage.setItem(KEY, mode); } catch (er) { /* ignore */ }
            if (mode === 'guided' && G.cur && G.cur.k !== 'fin') { G.hist = []; G.cur = { k: 'sum' }; }
            draw();
        });
        box = document.createElement('div'); box.id = 'guided'; box.className = 'gd';
        sw.after(box);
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
    if (isIntro()) { box.innerHTML = `<p class="gd-empty">${T('ابحث عن عمل واختره، ثم نسألك عنه خطوة بخطوة، وتمتلئ البطاقة مع كل جواب.', "Search for a work and pick it. Then we'll ask about it step by step, and the card fills in with each answer.")}</p>`; return; }

    const p = plan(); const i = p.findIndex(s => same(s, G.cur)); const cur = G.cur;
    const top = `<div class="gd-top">${G.hist.length ? `<button type="button" class="gd-back">${BACK} ${T('رجوع', 'Back')}</button>` : ''}
        <span class="gd-step">${stepLabel(p, cur)}</span>
        <span class="gd-bar"><i style="width:${Math.round(((i + 1) / p.length) * 100)}%"></i></span></div>`;
    let h = '';
    const strip = (lv) => `<span class="gd-strip lv${lv}">${[...STRIP[lv]].map(x => `<i${x === '1' ? ' class="on"' : ''}></i>`).join('')}</span>`;
    const opt = (v, label, sub, lv, sel) => `<button type="button" class="gd-opt${sel ? ' sel' : ''}" data-v="${v}"><b>${label}${lv ? `<span class="gd-lvn lv${lv}">${LV[lv]}</span>` : ''}</b>${sub ? `<small>${sub}</small>` : ''}${lv ? strip(lv) : ''}</button>`;
    // The head: the question as the title; on a level question, its category in a small pill above
    // (the other steps are already named in the bar above)
    const head = (pill, q, icon) => `<div class="gd-hd">${pill ? `<span class="gd-pill">${icon ? `<img src="${icon}" alt="">` : ''}${pill}</span>` : ''}<p class="gd-q">${q}</p></div>`;
    const yes = T('نعم', 'Yes'), no = T('لا', 'No');
    const nextBtn = (left, lbl) => `<button type="button" class="gd-go gd-next"${left ? ' disabled' : ''}>${left ? lbl : `${T('التالي', 'Next')} ${NEXT}`}</button>`;

    if (cur.k === 'fin') {
        const f = finishOpts(); const v = state.finished;
        h += head('', f.airing ? t('finish.q.airing') : t('finish.q'));
        const note = isGame() ? T('في اللعبة بلا نهاية، «أكملته» تعني أنك جرّبت كل أسلوب اللعب.', 'In a game with no end, "finished" means you\'ve tried every kind of play.')
            : T(`إذا لم تكمله فصنّف ما ${verb()} فقط، وسيظهر تصنيفك على أنه أولي.`, `If you didn't finish it, rate only what you ${verb()}; your rating will show as preliminary.`);
        h += `<p class="gd-note${G.flash ? ' gd-flash' : ''}">${G.flash ? t('finish.required') + ' ' : ''}${note}</p><div class="gd-opts">`;
        if (f.canYes) h += opt('yes', yes, '', 0, v === true);
        if (f.canOngoing) h += opt('ongoing', f.airing ? yes : t('finish.ongoing'),
            f.airing ? T('سيظهر على البطاقة أن العمل مستمر', 'The card will show that the work is ongoing') : T('لا يزال يصدر، ووصلت إلى آخر ما صدر منه', "Still coming out, and you're up to its latest release"), 0, v === 'ongoing');
        h += opt('no', no, T('لن نسألك عن الشارات، لأنها لمن أكمل العمل', "We won't ask about badges: they're for those who finished it"), 0, v === false) + '</div>';
    }
    if (cur.k === 'lv') {
        const c = cats().find(x => x.id === cur.c); const v = parseInt(state.ratings[c.id], 10) || 0;
        const pill = c.label + (c.type === 'game_only' && state.type === 'manual' ? `<small>${T('للألعاب فقط', 'games only')}</small>` : '');
        const icon = catIcon(c);
        if (c.type === 'game_only') {
            h += head(pill, T('كم تعتمد اللعبة عليها؟', 'How much does the game rely on it?'), icon) + '<div class="gd-opts">'
              + opt(1, T('اللعبة مبنية عليها', 'The game is built on it'), T('الشخصيات أو التقدم أو القوة أو المظاهر تأتي منها في الأساس', 'Characters, progress, power or looks come mainly from it'), 1, v === 1)
              + opt(2, T('تدفعني إليها باستمرار', 'It keeps pushing me to it'), T('لكني أتقدم دونها بلا مشقة كبيرة', 'But I can progress without it, without much trouble'), 2, v === 2)
              + opt(3, T('على الهامش', 'On the side'), T('أتجاهلها بسهولة', 'I can easily ignore it'), 3, v === 3) + '</div>';
        } else if (isGame()) {
            h += head(pill, T('هل تستطيع إنهاء اللعبة دونه؟', 'Can you finish the game without it?'), icon) + '<div class="gd-opts">'
              + opt(1, no, T('في المهمات الرئيسية، أو أسلوب اللعب الأساسي، أو مظهر شخصيتك، أو في كل مكان في العالم المفتوح', "In the main missions, the core gameplay, your character's look, or everywhere in the open world"), 1, v === 1)
              + opt(2, T('نعم، لكن تجنبه صعب', 'Yes, but avoiding it is hard'), T('تجنبه يجعلها أصعب، أو أقابله كثيرا في المهمات الجانبية والعالم المفتوح', 'Avoiding it makes the game harder, or I run into it a lot in side missions and the open world'), 2, v === 2)
              + opt(3, T('نعم، بسهولة', 'Yes, easily'), T('في محتوى اختياري أتركه بسهولة، أو في مشاهد قليلة', "In optional content that's easy to leave, or in a few scenes"), 3, v === 3) + '</div>';
        } else {
            const long = state.type === 'movie' ? T('أو يشغل جزءا طويلا من الفيلم (أكثر من عُشره)', 'or takes up a long part of the film (more than a tenth)')
                : reads() ? T('أو يشغل جزءا طويلا منه', 'or takes up a long part of it') : T('أو يشغل حلقة كاملة أو أكثر', 'or fills a whole episode or more');
            h += head(pill, T('لو تخطّيت كل جزء فيه، ماذا يحدث؟', 'What if you skip every part with it?'), icon) + '<div class="gd-opts">'
              + opt(1, T('لا يبقى ما أتابعه', "There's nothing left to follow"), T('موجود في معظم العمل، أو من أوله إلى آخره', "It's in most of the work, or runs from start to end"), 1, v === 1)
              + opt(2, T('أتابع، لكن كنت سأتخطى كثيرا', "I can follow, but I'd skip a lot"), T('يعود مرة بعد مرة، ', 'It keeps coming back, ') + long, 2, v === 2)
              + opt(3, T('أتابع، وأتخطى مرات قليلة', 'I can follow, skipping a few times'), T('يظهر قليلا هنا وهناك', 'It shows up a little here and there'), 3, v === 3) + '</div>';
        }
        h += `<p class="gd-hint">${T('بين اثنين؟ اختر الأكثر حضورا.', 'Between two? Pick the more present one.')}</p>`;
    }
    if (cur.k === 'list') {
        const left = cats().filter(c => !G.seen[c.id]).length;
        h += head('', T(`ما الذي في ما ${verb()}؟`, `What's in what you ${verb()}?`))
          + `<p class="gd-note">${T('لكل فئة: نعم أو لا. «لست متأكدا» نعدّها «نعم»: الأفضل أن تحذّر.', 'For each category: yes or no. "Not sure" counts as "yes": better to warn.')}</p><div class="gd-list">`;
        cats().forEach(c => {
            const s = G.seen[c.id]; const [y, n] = EX[c.id]; const v = parseInt(state.ratings[c.id], 10) || 0;
            h += `<div class="gd-row${s ? ' ans' : ''}${G.focus === c.id ? ' focus' : ''}" data-c="${c.id}">
              <div class="gd-rh"><img src="${catIcon(c)}" alt=""><b>${c.label}</b>${v && s !== 'no' ? `<span class="gd-lv lv${v}">${LV[v]}</span>` : ''}</div>
              <div class="gd-seg">${[['yes', yes], ['no', no], ['unsure', T('لست متأكدا', 'Not sure')]].map(([a, l]) => `<button type="button" data-a="${a}"${s === a ? ' class="sel"' : ''}>${l}</button>`).join('')}</div>
              <p class="gd-eg">${T('مثلا: ', 'e.g. ')}${y[0]}</p>
              <details class="gd-more"${G.open.has(c.id) ? ' open' : ''}><summary>${T('المزيد', 'More')}</summary>
                <div class="gd-ex"><div class="y"><span>${T('يُحتسب مثلا', 'Counts, e.g.')}</span><ul>${y.map(x => `<li>${x}</li>`).join('')}</ul></div>
                <div class="n"><span>${T('لا يُحتسب', "Doesn't count")}</span><ul>${n.map(x => `<li>${x}</li>`).join('')}</ul></div></div>
                <a href="#" class="gd-rules" data-l="${c.label}">${T(`قواعد «${c.label}» كاملة`, `All the rules for ${c.label}`)}</a></details>
            </div>`;
        });
        h += '</div>' + nextBtn(left, EN ? (left === 1 ? 'Answer the last category' : `Answer the ${left} left`)
            : `أجب عن ${left === 1 ? 'فئة واحدة باقية' : left === 2 ? 'الفئتين الباقيتين' : `الفئات الباقية (${left})`}`);
    }
    if (cur.k === 'bds') {
        const left = badgeQs().filter(b => !G.badge[b.id]).length;
        h += head('', T('ما الذي يخلو منه؟', 'What is it free of?'))
          + `<p class="gd-note">${T('تُضاف الشارة إذا كان الجواب «لا، ولا مرة». لا تضفها إلا إذا كنت متأكدا.', 'A badge is added when the answer is "No, not once". Add it only if you\'re sure.')}</p><div class="gd-list">`;
        badgeQs().forEach(b => {
            const item = CATEGORIES.Mustathniyat.find(x => x.id === b.id); const a = G.badge[b.id];
            h += `<div class="gd-row gd-brow${a ? ' ans' : ''}${G.focus === b.id ? ' focus' : ''}" data-b="${b.id}">
              <div class="gd-rh"><img class="gd-bi" src="${iconSrc(item, 0)}" alt=""><b>${item.label}</b></div>
              <p class="gd-bq">${b.q}</p><p class="gd-eg">${b.note}</p>
              <div class="gd-seg gd-seg3">${[['yes', yes], ['no', T('لا، ولا مرة', 'No, not once')], ['unsure', b.unsure]].map(([v, l]) => `<button type="button" data-a="${v}"${a === v ? ' class="sel"' : ''}>${l}</button>`).join('')}</div>
            </div>`;
        });
        h += '</div>' + nextBtn(left, EN ? (left === 1 ? 'Answer the last badge' : `Answer the ${left} left`)
            : `أجب عن ${left === 1 ? 'شارة واحدة باقية' : `الشارات الباقية (${left})`}`);
    }
    if (cur.k === 'sum') {
        const marked = cats().filter(c => parseInt(state.ratings[c.id], 10) > 0);
        const f = state.finished;
        const fl = f === true ? T('أكملته', 'Finished') : f === 'ongoing' ? t('finish.ongoing') : f === false ? T('لم أكمله · تصنيف أولي', 'Not finished · preliminary') : T('لم تجب', 'Not answered');
        h += head('', T('هذا تصنيفك', 'Your rating')) + `<p class="gd-sub">${T('اضغط أي سطر لتعدّله.', 'Tap any line to change it.')}</p>`;
        h += `<div class="gd-sum"><button type="button" class="gd-sr" data-go="fin"><span class="gd-t gd-t0"></span><b>${t('finish.q')}</b><span>${fl}</span></button></div>`;
        if (!marked.length && f !== false && f !== null) h += `<p class="gd-note">${T('قلت «لا» لكل الفئات، فسيُحسب تصنيفك على أنه «خالٍ» من كل الفئات.', 'You said "no" to every category, so your rating counts as free of all of them.')}</p>`;
        h += `<p class="gd-sec">${T('الفئات', 'Categories')}</p><div class="gd-sum">`;
        cats().forEach(c => {
            const v = parseInt(state.ratings[c.id], 10) || 0;
            h += `<button type="button" class="gd-sr${v ? '' : ' off'}" data-go="list" data-f="${c.id}"><span class="gd-t"><img src="${v ? iconSrc(c, v) : catIcon(c)}" alt=""></span><b>${c.label}</b><span>${v ? LV[v] : T('لا يوجد', 'None')}</span></button>`;
        });
        h += `</div><p class="gd-sec">${T('الشارات', 'Badges')}</p><div class="gd-sum">`;
        if (f === false) h += `<p class="gd-note">${t('badges.locked')}</p>`;
        else CATEGORIES.Mustathniyat.forEach(it => {
            const on = !!state.badges[it.id];
            h += `<button type="button" class="gd-sr${on ? '' : ' off'}" data-go="bds" data-f="${it.id}"><span class="gd-t gd-tb"><img src="${iconSrc(it, 0)}" alt=""></span><b>${it.label}</b><span>${on ? T('تُضاف', 'Added') : T('لا تُضاف', 'Not added')}</span></button>`;
        });
        h += `</div><button type="button" class="gd-go" data-go="card">${T('التالي: البطاقة', 'Next: the card')} ${NEXT}</button>`;
    }
    if (cur.k !== 'sum') h += `<button type="button" class="gd-skip">${T('انتقل إلى الملخص', 'Go to the summary')} ${NEXT}</button>`;
    box.innerHTML = top + `<div class="gd-body${moved ? ' gd-anim' : ''}">${h}</div>`;
    wire(box);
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
        return T(`الدرجة ${n} من ${lv.length}`, `Level ${n} of ${lv.length}`);
    }
    return ({ fin: T('هل أكملته؟', 'Finished?'), list: T('الفئات', 'Categories'), bds: T('الشارات', 'Badges'), sum: T('الملخص', 'Summary') })[cur.k] || '';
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
