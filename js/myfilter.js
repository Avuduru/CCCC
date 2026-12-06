// The "My filter" page (/my-filter, built by lib/library.php): pick what you avoid, saved on this
// device by js/fit.js. The page's buttons carry data-cat (and data-on / data-off icon URLs) and
// data-strict; this script only toggles them and saves.
import { t } from './i18n.js';
import { readFilter, saveFilter } from './fit.js';

const tiles = [...document.querySelectorAll('.mf-tile[data-cat]')];
const modes = [...document.querySelectorAll('.mf-mode [data-strict]')];
const save = document.querySelector('.mf-save');
const msg = document.querySelector('.mf-msg');

const start = readFilter() || { avoid: [], strict: false };
const on = new Set(start.avoid);
let strict = start.strict;

function paint() {
    for (const b of tiles) {
        const sel = on.has(b.dataset.cat);
        b.setAttribute('aria-pressed', sel ? 'true' : 'false');
        const img = b.querySelector('img');
        if (img) img.src = sel ? b.dataset.on : b.dataset.off;
    }
    for (const b of modes) b.setAttribute('aria-pressed', (b.dataset.strict === '1') === strict ? 'true' : 'false');
    save.textContent = on.size ? t('fit.save', { n: on.size }) : t('fit.save_none');
}

for (const b of tiles) {
    b.addEventListener('click', () => {
        on.has(b.dataset.cat) ? on.delete(b.dataset.cat) : on.add(b.dataset.cat);
        paint();
    });
}
for (const b of modes) b.addEventListener('click', () => { strict = b.dataset.strict === '1'; paint(); });

// Back to the page the visitor came from (only a path on this site), else the library
function backUrl() {
    const back = new URLSearchParams(location.search).get('back') || '';
    try {
        // Parsed the way the browser would follow it (tabs, backslashes…), then must stay on this site
        const u = new URL(back, location.origin);
        if (back.startsWith('/') && u.origin === location.origin) return u.pathname + u.search;
    } catch { /* not a URL */ }
    return save.dataset.home;
}

save.addEventListener('click', () => {
    if (!saveFilter({ avoid: [...on], strict })) {
        msg.textContent = t('fit.save_failed');
        msg.hidden = false;
        return;
    }
    // Came from that page: step back to it (it re-marks itself on return, js/fit.js), so this page
    // isn't left in the history twice. Otherwise go there, replacing this page.
    const to = backUrl();
    let from = '';
    try { const r = new URL(document.referrer); if (r.origin === location.origin) from = r.pathname + r.search; } catch { /* none */ }
    if (from === to && history.length > 1) history.back();
    else location.replace(to);
});

document.querySelector('.mf-form').hidden = false;
document.querySelector('.mf-noscript')?.remove();
paint();
