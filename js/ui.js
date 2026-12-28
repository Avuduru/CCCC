import { CATEGORIES, iconSrc, badgesFor, SILENT_TYPES } from './constants.js';
import { EN, t, formatCount } from './i18n.js';
import { state, updateState } from './state.js';
import { handleSearch } from './api.js';
import { countEvent } from './analytics.js';
import { translateGenres, translateText } from './translations.js';
import { debounce } from './utils.js';
import { initCard, renderCard, fitCard, scalePreview, isIntro } from './card.js';

// Cache for prefetched game covers
const gameCoverCache = {};
const coverPending = new Set();   // covers being fetched right now (one request per game)

// Fetch a game's tall card cover (SteamGridDB, through our image proxy) ahead of the click.
// Only the first result is fetched up front (the usual pick); the others wait for hover or
// touch — each costs an API call, and 5 per search used up a visitor's limit 6× faster.
function prefetchGameCover(searchName) {
    if (!searchName || gameCoverCache[searchName] || coverPending.has(searchName)) return;
    coverPending.add(searchName);
    fetch(`proxy.php?query=${encodeURIComponent(searchName)}&type=game_cover`)
        .then(resp => resp.json())
        .then(data => {
            const coverUrl = data && data.success && data.data && data.data.length > 0 ? data.data[0].url : '';
            if (coverUrl) gameCoverCache[searchName] = `proxy.php?query=${encodeURIComponent(coverUrl)}&type=image_proxy`;
        })
        .catch(err => console.error('Failed to prefetch cover:', err))
        .finally(() => coverPending.delete(searchName));
}

// DOM Elements
const els = {
    ratingsList: () => document.getElementById('ratings-list'),
    togglesList: () => document.getElementById('toggles-list'),
    activeStickers: () => document.getElementById('active-stickers'),
    typeButtons: () => document.querySelectorAll('.type-btn'),
    posterImg: () => document.getElementById('poster-img'),
    titleText: () => document.getElementById('title-text'),
    genreText: () => document.getElementById('genre-text'),
    scoreBadge: () => document.getElementById('score-badge'),
    scoreText: () => document.getElementById('score-text'),
    synopsisText: () => document.getElementById('synopsis-text'),
    searchQuery: () => document.getElementById('search-query'),
    searchResults: () => document.getElementById('search-results'),
    exportBtn: () => document.getElementById('export-btn'),
    previewCanvas: () => document.getElementById('preview-canvas'),
    infoModal: () => document.getElementById('info-modal'),
    openModalBtn: () => document.getElementById('open-info-modal'),
    closeModalBtn: () => document.getElementById('close-modal'),
};

export function initUI() {
    renderControls();
    initCard();
    setupModal();
    setupManualForm();
    syncManualForm();

    // Re-fit the synopsis while the user types in it (debounced)
    const synText = els.synopsisText();
    if (synText) {
        synText.addEventListener('input', debounce(() => fitCard(), 300));
    }
}

export function renderControls() {
    const list = els.ratingsList();
    const toggles = els.togglesList();

    if (!list || !toggles) return;

    // Clear lists
    list.innerHTML = '';
    toggles.innerHTML = '';

    // Update Title based on active dropdown item
    const dropdownItems = document.querySelectorAll('.dropdown-item');
    dropdownItems.forEach(item => {
        if (item.dataset.value === state.type) {
            const title = document.querySelector('.ratings-title');
            // Manual has no type name to join ("محتوى اليدوي" is wrong Arabic), so it reads just "المحتوى"
            if (title) title.innerHTML = state.type === 'manual'
                ? t('ratings.title.manual')
                : t('ratings.title.type', { type: item.textContent.trim() });
        }
    });

    const isGameOrManual = state.type === 'game' || state.type === 'manual';
    const availableCloud = document.getElementById('available-categories');
    if (availableCloud) availableCloud.innerHTML = '';

    // 1. Render Rating Bars or Category Tags (Mawjoodat)
    CATEGORIES.Mawjoodat.forEach(cat => {
        if (cat.type === 'game_only' && !isGameOrManual) return;

        const currentLevel = state.ratings[cat.id] ? parseInt(state.ratings[cat.id]) : 0;

        if (currentLevel > 0) {
            // Render Slider Row
            const row = document.createElement('div');
            row.className = 'rating-row';
            row.innerHTML = `
                <div class="rating-row-label">
                    <span>${cat.label}</span>
                    <button class="remove-slider-btn" data-id="${cat.id}">&times;</button>
                </div>
                <div class="rating-bar-container" data-id="${cat.id}" data-level="${currentLevel}">
                    <div class="bar-segment seg-gray" data-val="0"></div>
                    <div class="bar-segment seg-yellow" data-val="3"></div>
                    <div class="bar-segment seg-orange" data-val="2"></div>
                    <div class="bar-segment seg-red" data-val="1"></div>
                    <div class="rating-knob"></div>
                </div>
                <div class="level-btns" role="group" aria-label="${t('ratings.level.group', { category: cat.label })}">
                    ${[3, 2, 1].map(v => [v, t('level.' + v)]).map(([v, name]) =>
                        `<button type="button" class="level-btn lvl-${v}${currentLevel === v ? ' active' : ''}" data-id="${cat.id}" data-val="${v}" aria-pressed="${currentLevel === v}">${name}</button>`).join('')}
                </div>
                <p class="row-hint">${t('hint.' + cat.id)}</p>
            `;
            list.appendChild(row);

            // Apply correct initial UI state manually so knob is aligned
            setTimeout(() => {
                const container = row.querySelector('.rating-bar-container');
                const knob = container.querySelector('.rating-knob');
                updateRatingUI(container, knob, currentLevel);
            }, 0);

        } else {
            // Render Tag Cloud Pill
            if (availableCloud) {
                const tag = document.createElement('button');
                tag.className = 'category-tag';
                tag.dataset.id = cat.id;
                tag.innerHTML = `<span class="plus-icon">+</span> ${cat.label}`;
                tag.title = t('hint.' + cat.id);   // hover hint; the full line shows once it's added (row-hint)
                availableCloud.appendChild(tag);
            }
        }
    });

    // An all-empty rating is confirmed as "clean" in the check before export (softCheck); marking anything undoes it
    if (CATEGORIES.Mawjoodat.some(c => parseInt(state.ratings[c.id], 10) > 0)) state.checkedClean = false;

    // 1c. «هل أكملته؟» — "No" makes the rating preliminary and locks the badges
    const finishRow = extraRow('finish-row', toggles, 'before');
    if (finishRow) {
        if (state.finished !== null) finishRow.classList.remove('needs-answer');
        // "Ongoing" only where a work keeps coming out: series, anime, manga (and manual, which can be any of them).
        // When the source says the work still comes out, there's nothing to finish yet (no «أكملته»); when it
        // says it ended, it isn't ongoing (no «العمل مستمر»). Unknown: all three.
        const canOngoing = ['tv', 'anime', 'manga', 'manual'].includes(state.type) && state.airing !== false;
        const canYes = !(canOngoing && state.airing === true);
        if (!canOngoing && state.finished === 'ongoing') state.finished = null;
        if (!canYes && state.finished === true) state.finished = null;
        const f = state.finished;
        // Still coming out: the question becomes "are you caught up?" (yes = ongoing, saved and shown as such)
        const airing = !canYes;
        const q = t(airing ? 'finish.q.airing' : 'finish.q');
        const btn = (v, val, label, cls) => `<button type="button" data-finished="${v}" class="${f === val ? 'active ' + cls : ''}" aria-pressed="${f === val}">${label}</button>`;
        finishRow.innerHTML = `<div class="finish-line"><span class="finish-q">${q}</span>
            <div class="finish-seg" role="group" aria-label="${q}">
              ${canYes ? btn('yes', true, t('finish.yes'), '') : ''}${canOngoing ? btn('ongoing', 'ongoing', t(airing ? 'finish.yes' : 'finish.ongoing'), 'ongoing') : ''}${btn('no', false, t('finish.no'), 'no')}
            </div></div>` + (canOngoing && !airing ? `<p class="finish-hint">${t('finish.hint')}</p>` : '')
            + (f === false ? `<p class="finish-note">${t('finish.note.no')}</p>` : f === 'ongoing' ? `<p class="finish-note ongoing">${t('finish.note.ongoing')}</p>` : '')
            + `<p class="finish-required">${t('finish.required')}</p>`;
    }
    const locked = state.finished === false;
    toggles.classList.toggle('locked', locked);
    const lockNote = extraRow('badges-lock', toggles, 'after');
    if (lockNote) { lockNote.hidden = !locked; lockNote.textContent = t('badges.locked'); }

    // 2. Render Toggles (Mustathniyat) — only the badges this type can have
    if (SILENT_TYPES.includes(state.type)) delete state.badges.nomusic;
    badgesFor(state.type).forEach(item => {
        const div = document.createElement('div');
        div.className = 'toggle-badge' + (state.badges[item.id] ? ' active' : '');
        if (locked) div.setAttribute('aria-disabled', 'true');
        div.dataset.id = item.id;
        div.innerHTML = `
            <div class="toggle-square"></div>
            <span>${item.label}</span>
        `;
        toggles.appendChild(div);
    });

    attachControlListeners();
}

// A row the panel adds next to a static container (created once, reused on every render)
function extraRow(id, anchor, where) {
    let el = document.getElementById(id);
    if (!el && anchor) {
        el = document.createElement('div');
        el.id = id;
        el.className = id;
        anchor.insertAdjacentElement(where === 'before' ? 'beforebegin' : 'afterend', el);
    }
    return el;
}

function attachControlListeners() {
    // «هل أكملته؟»
    document.querySelectorAll('[data-finished]').forEach(b => {
        b.addEventListener('click', () => {
            const v = b.dataset.finished;
            state.finished = v === 'ongoing' ? 'ongoing' : v === 'yes';
            if (!state.finished) state.badges = {};   // badges are for raters who finished the work
            renderControls();
            updatePreview();
        });
    });

    // 1. Tag Cloud Addition Logic
    document.querySelectorAll('.category-tag').forEach(tag => {
        tag.addEventListener('click', () => {
            const id = tag.dataset.id;
            // Set entirely new active base level
            state.ratings[id] = 1; // Default to highest severity (Red)
            renderControls();     // Re-run builder
            updatePreview();
        });
    });

    // 2. Slider Removal Logic
    document.querySelectorAll('.remove-slider-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = btn.dataset.id;
            state.ratings[id] = 0; // Reset
            renderControls();      // Re-run builder
            updatePreview();
        });
    });

    // 2b. Level buttons (phones show these instead of the drag bar; phone.css)
    document.querySelectorAll('.level-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            state.ratings[btn.dataset.id] = parseInt(btn.dataset.val, 10);
            renderControls();
            updatePreview();
        });
    });

    // 3. Rating Bars Interaction (Draggable)
    document.querySelectorAll('.rating-bar-container').forEach(container => {
        const id = container.dataset.id;
        const knob = container.querySelector('.rating-knob');

        const handleMove = (clientX) => {
            const rect = container.getBoundingClientRect();
            let x = clientX - rect.left;
            // Clamp
            if (x < 0) x = 0;
            if (x > rect.width) x = rect.width;

            // The bar runs gray → yellow → orange → red from its start edge:
            // the right on the Arabic site, the left on the English one.
            const rtl = getComputedStyle(container).direction === 'rtl';
            const fromStart = rtl ? 1 - (x / rect.width) : x / rect.width;

            let level = 1; // Red (end)
            if (fromStart < 0.25) level = 0; // Gray (start)
            else if (fromStart < 0.50) level = 3; // Yellow
            else if (fromStart < 0.75) level = 2; // Orange

            // Only update if changed
            if (parseInt(state.ratings[id]) !== level) {
                state.ratings[id] = level;
                updateRatingUI(container, knob, level);
                updatePreview();
            }
        };

        // Mouse Events
        container.addEventListener('mousedown', (e) => {
            e.preventDefault(); // Prevent text selection
            handleMove(e.clientX); // Jump to click position immediately

            const onMouseMove = (moveEvent) => handleMove(moveEvent.clientX);
            const onMouseUp = () => {
                document.removeEventListener('mousemove', onMouseMove);
                document.removeEventListener('mouseup', onMouseUp);
            };

            document.addEventListener('mousemove', onMouseMove);
            document.addEventListener('mouseup', onMouseUp);
        });

        // Touch Events
        container.addEventListener('touchstart', (e) => {
            e.preventDefault(); // Prevent scrolling while dragging slider
            const touch = e.touches[0];
            handleMove(touch.clientX);

            const onTouchMove = (moveEvent) => {
                moveEvent.preventDefault();
                handleMove(moveEvent.touches[0].clientX);
            };
            const onTouchEnd = () => {
                document.removeEventListener('touchmove', onTouchMove);
                document.removeEventListener('touchend', onTouchEnd);
            };

            document.addEventListener('touchmove', onTouchMove, { passive: false });
            document.addEventListener('touchend', onTouchEnd);
        });
    });

    // Toggles Interaction
    document.querySelectorAll('.toggle-badge').forEach(btn => {
        btn.addEventListener('click', () => {
            const id = btn.dataset.id;
            if (state.finished === false) return;     // locked: see «هل أكملته؟»
            state.badges[id] = !state.badges[id];

            // Update UI
            if (state.badges[id]) btn.classList.add('active');
            else btn.classList.remove('active');

            updatePreview();
        });
    });

    // --- Watermark Logic ---
    // Classifier name + rating (out of 10) \u2192 shown on the card (bound once)
    const reviewerInput = document.getElementById('reviewer-name-input');
    const ratingInput = document.getElementById('reviewer-rating-input');
    if (reviewerInput && !reviewerInput.dataset.bound) {
        reviewerInput.dataset.bound = '1';
        reviewerInput.addEventListener('input', (e) => {
            state.classifier.name = e.target.value.trim();
            renderCard();
        });
    }
    if (ratingInput && !ratingInput.dataset.bound) {
        ratingInput.dataset.bound = '1';
        ratingInput.addEventListener('input', (e) => {
            state.classifier.rating = normalizeRating(e.target.value);
            renderCard();
        });
        ratingInput.addEventListener('blur', () => {
            ratingInput.value = state.classifier.rating;
        });
    }
}

// Accepts 0\u201310 with up to two decimals ("7.5", "6.25", Arabic digits or "\u066B");
// anything else is dropped so the card never shows e.g. "11/10".
export function normalizeRating(raw) {
    let t = String(raw || '').trim()
        .replace(/[\u0660-\u0669]/g, d => '\u0660\u0661\u0662\u0663\u0664\u0665\u0666\u0667\u0668\u0669'.indexOf(d))
        .replace(/[\u066B,]/g, '.');
    if (!t) return '';
    const m = t.match(/^\d{1,2}(\.\d{0,2})?/);
    if (!m) return '';
    let n = parseFloat(m[0]);
    if (isNaN(n) || n < 0) return '';
    if (n > 10) n = 10;
    return String(Math.round(n * 100) / 100);
}

// ── Manual mode form (side panel) ─────────────────────────────────────────
// Every card field as a normal input, so manual cards can be made on a phone,
// where the scaled-down card is too small to edit. Editing on the card still works;
// both write to state.meta, and syncManualForm copies state back into the form.
const mf = (id) => document.getElementById(id);
const splitList = (t) => String(t || '').split(/[،,\n•]/).map(s => s.trim()).filter(Boolean);

export function syncManualForm() {
    const manual = state.type === 'manual';
    const panel = mf('manual-panel');
    if (!panel) return;
    panel.classList.toggle('hidden', !manual);
    const search = mf('search-row');
    if (search) search.classList.toggle('hidden', manual);   // nothing to search in manual mode
    if (!manual) return;
    const m = state.meta;
    const set = (id, v) => { const el = mf(id); if (el && document.activeElement !== el) el.value = v; };
    set('mf-title', m.title || '');
    set('mf-genres', splitList(m.genre).join(t('list.sep')));
    set('mf-stats', splitList(m.stats).join(t('list.sep')));
    set('mf-synopsis', m.synopsis || '');
    const hasImage = !!(m.poster || m.wide);
    mf('mf-upload').textContent = hasImage ? t('manual.image.change') : t('manual.image.upload');
    mf('mf-remove').classList.toggle('hidden', !hasImage);
    mf('mf-pos').classList.toggle('hidden', !hasImage);
    mf('mf-pos').querySelectorAll('button').forEach(b => b.classList.toggle('active', b.dataset.pos === (m.imgPos || 'center')));
}

function setupManualForm() {
    if (!mf('manual-panel')) return;
    const on = (id, ev, fn) => mf(id).addEventListener(ev, fn);
    const changed = () => renderCard();

    on('mf-title', 'input', e => { state.meta.title = e.target.value; changed(); });
    on('mf-genres', 'input', e => { state.meta.genre = e.target.value; changed(); });
    on('mf-genres', 'blur', () => { state.meta.genre = splitList(state.meta.genre).join(t('list.sep')); syncManualForm(); });
    on('mf-stats', 'input', e => { state.meta.stats = splitList(e.target.value).join(' • '); changed(); });
    on('mf-synopsis', 'input', e => { state.meta.synopsis = e.target.value; state.meta.synopsisEdited = true; changed(); });
    on('mf-upload', 'click', () => mf('manual-cover-upload').click());
    on('mf-remove', 'click', () => { state.meta.poster = ''; state.meta.wide = ''; changed(); syncManualForm(); });
    mf('mf-pos').querySelectorAll('button').forEach(b => b.addEventListener('click', () => {
        state.meta.imgPos = b.dataset.pos; changed(); syncManualForm();
    }));
}

function setupModal() {
    const modal = els.infoModal();
    const openBtn = els.openModalBtn();
    const closeBtn = els.closeModalBtn();

    if (!modal || !openBtn || !closeBtn) return;

    const openModal = (e) => {
        e.preventDefault();
        modal.classList.remove('hidden');
        document.body.style.overflow = 'hidden'; // Prevent Scroll
    };
    openBtn.addEventListener('click', openModal);
    // Phones: the "دليل التصنيف المحافظ" panel at the top of the controls
    const guidePanel = document.getElementById('open-guide-panel');
    if (guidePanel) guidePanel.addEventListener('click', openModal);

    const closeModal = () => {
        modal.classList.add('hidden');
        document.body.style.overflow = ''; // Restore Scroll
    };

    closeBtn.addEventListener('click', closeModal);
    modal.addEventListener('click', (e) => {
        if (e.target === modal) closeModal();
    });

    // Close on Escape
    window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !modal.classList.contains('hidden')) {
            closeModal();
        }
    });
}

export function updateRatingUI(container, knob, level) {
    container.dataset.level = level;
    container.className = `rating-bar-container active-${level}`;

    // 4 Segments from the bar's start edge (right in Arabic, left in English):
    // Gray(0) 12.5% · Yellow(3) 37.5% · Orange(2) 62.5% · Red(1) 87.5%
    let pos = '12.5%';
    if (level === 3) pos = '37.5%';
    if (level === 2) pos = '62.5%';
    if (level === 1) pos = '87.5%';

    // ltr.css positions the English knob from the left
    if (getComputedStyle(container).direction === 'rtl') knob.style.right = pos;
    else knob.style.left = pos;
}

export function updatePreview() {
    renderCard();
}

export function reAdjustLayout() {
    fitCard();
    scalePreview();
}

export function showSearchResults(data, type) {
    let results = [];
    if (type === 'movie' || type === 'tv') results = data.results || [];
    else if (type === 'game') results = data.results || [];
    else if (type === 'anime' || type === 'manga') results = data.data || [];
    else if (type === 'book') results = data.docs || []; // proxy.php: Hardcover → Google Books → Open Library, one shape

    // Opened from a work page: pick that work straight away when the search finds it
    if (state.autoPick) {
        const want = state.autoPick;
        state.autoPick = null;
        const hit = results.find(it => resultId(it, type) === want);
        if (hit) { selectItem(hit, type); return; }
        // A book rated under another source's id (an older Open Library one) isn't listed first any
        // more: fetch that very book, so the rating joins the same work
        if (type === 'book' && want) {
            fetch(`proxy.php?query=${encodeURIComponent(want)}&type=book_item`).then(r => r.json()).then(d => {
                const b = d && d.docs && d.docs[0];
                if (b && state.type === 'book' && !state.meta.id) selectItem(b, 'book');
            }).catch(() => {});
        }
    }

    const container = els.searchResults();
    container.innerHTML = '';

    if (!results.length) {
        container.innerHTML = `<div class="search-result-item">${t('search.no_results')}</div>`;
        // A dead end only if it is still showing after a pause (not a half-typed word)
        const shown = container.firstChild;
        setTimeout(() => {
            if (container.firstChild === shown && !container.classList.contains('hidden')) {
                countEvent(`no-results-${type}`, { oncePerPage: true });
            }
        }, 3000);
    } else {
        results.slice(0, 5).forEach((item, i) => {
            const title = item.title || item.name || item.title_english || (item.volumeInfo ? item.volumeInfo.title : 'No Title');
            // Neutral 2:3 tile for results without artwork
            let poster = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='46' height='69'%3E%3Crect width='46' height='69' fill='%23262a33'/%3E%3C/svg%3E";

            if (item.poster_path) poster = `https://image.tmdb.org/t/p/w92${item.poster_path}`;
            else if (item.background_image) poster = item.background_image; // RAWG
            else if (item.thumbnail) poster = item.thumbnail; // FreeToGame (legacy)
            else if (item.images?.jpg?.small_image_url) poster = item.images.jpg.small_image_url;
            else if (item.volumeInfo?.imageLinks?.thumbnail) poster = item.volumeInfo.imageLinks.thumbnail;
            else if (item.thumb_url) poster = item.thumb_url; // books (Hardcover / Google / Open Library)
            else if (item.cover_i) poster = `https://covers.openlibrary.org/b/id/${item.cover_i}-S.jpg`; // Open Library covers

            const div = document.createElement('div');
            div.className = 'search-result-item';
            
            const img = document.createElement('img');
            img.src = poster;
            img.loading = 'lazy';
            img.decoding = 'async';
            
            const span = document.createElement('span');
            span.textContent = title;
            
            div.appendChild(img);
            div.appendChild(span);
            div.addEventListener('click', () => selectItem(item, type));
            container.appendChild(div);

            // Card cover ahead of the click: the first result now, the rest on hover / touch
            // (the small thumbnails above come with the search itself and are unaffected)
            if (type === 'game') {
                const searchName = item.name || item.title;
                if (i === 0) prefetchGameCover(searchName);
                else {
                    const early = () => prefetchGameCover(searchName);
                    div.addEventListener('mouseenter', early, { once: true });
                    div.addEventListener('touchstart', early, { once: true, passive: true });
                }
            }
        });
    }
    if (type === 'book') container.appendChild(bookNotFoundRow());
    container.classList.remove('hidden');
}

// Books: under the results (or instead of them), the way on when the book isn't there: paste its
// link, or enter it yourself. A hand-entered book is saved as waiting and looked up again daily
// (book_waiting, lib/books.php). `link`: a pasted link we couldn't read, kept with it.
export function bookNotFoundRow(link = '') {
    const row = document.createElement('div');
    row.className = 'search-result-item search-book-miss';
    const hint = document.createElement('span');
    hint.textContent = t('book.miss');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'search-book-add';
    btn.textContent = t('book.add_self');
    btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const typed = link ? '' : els.searchQuery().value.trim();
        const manual = document.querySelector('.dropdown-item[data-value="manual"]');
        if (!manual) return;
        manual.click();                  // the normal switch to manual (resets the card)
        state.manualKind = 'book';       // ...but remembered as a book (export.js sends it)
        state.bookLink = link || '';
        if (typed) state.meta.title = typed;
        state.meta.genre = t('book.genre');
        updateDisplayedInfo();
        syncManualForm();
        countEvent('book-add-self');
    });
    row.appendChild(hint);
    row.appendChild(btn);
    return row;
}

// TMDB tv status -> still comes out (true) / ended (false) / unknown (null); see workAiring in proxy.php
function tmdbAiring(status) {
    if (['Returning Series', 'In Production', 'Planned', 'Pilot'].includes(status)) return true;
    if (['Ended', 'Canceled'].includes(status)) return false;
    return null;
}

// The picked work's airing state (state.airing); redraws the finish row when it changes
function setAiring(v) {
    v = v === true || v === false ? v : null;
    if (state.airing === v) return;
    state.airing = v;
    renderControls();
    updatePreview();
}

// The id a search result is saved under (the same one work pages link back with)
export function resultId(item, type) {
    if (type === 'anime' || type === 'manga') {
        // AniList, Kitsu and (older ratings) MyAnimeList use different ID spaces — namespace them
        return item.mal_id ? `${item.id_source || 'mal'}:${item.mal_id}` : '';
    }
    if (type === 'book') return item.key || ''; // hc:123 · gb:AbC… · gr:123 · /works/OL893414W (lib/books.php)
    return String(item.slug || item.id || '');
}

function selectItem(item, type) {
    countEvent(`picked-${type}`);
    state.meta.id = resultId(item, type);
    state.meta.title = item.title || item.name || item.title_english || (item.volumeInfo ? item.volumeInfo.title : 'No Title');
    state.meta.score = '';
    state.meta.stats = '';
    state.meta.wide = '';
    state.meta.synopsisEdited = false;   // a freshly picked work starts with the auto-fetched synopsis
    setAiring(type === 'anime' || type === 'manga' ? item.airing : null);   // tv: once its details arrive
    const proxied = (u) => u ? `proxy.php?query=${encodeURIComponent(u)}&type=image_proxy` : '';


    if (type === 'movie' || type === 'tv') {
        if (item.vote_average) state.meta.score = parseFloat(item.vote_average).toFixed(1);
        // Proxied so the export canvas isn't tainted (CORS). w780 poster, w1280 backdrop.
        state.meta.poster = item.poster_path ? proxied(`https://image.tmdb.org/t/p/w780${item.poster_path}`) : '';
        state.meta.wide = item.backdrop_path ? proxied(`https://image.tmdb.org/t/p/w1280${item.backdrop_path}`) : '';

        // Default fallback genre while fetching
        state.meta.genre = translateGenres(type === 'movie' ? 'Movie' : 'TV Series');

        // Fetch details for runtime/episodes and genres
        const detailType = type === 'movie' ? 'movie_details' : 'tv_details';
        fetch(`proxy.php?query=${item.id}&type=${detailType}`)
            .then(resp => resp.json())
            .then(data => {
                if (data.genres && data.genres.length > 0) {
                    const genreText = data.genres.map(g => g.name).join(', ');
                    state.meta.genre = translateGenres(genreText);
                }

                if (type === 'movie' && data.runtime) {
                    state.meta.stats = formatArabicPlural(data.runtime, 'minute');
                } else if (type === 'tv' && data.number_of_episodes) {
                    state.meta.stats = formatArabicPlural(data.number_of_episodes, 'episode');
                }
                if (type === 'tv' && state.meta.id === String(item.id)) setAiring(tmdbAiring(data.status));
                updateDisplayedInfo();
            }).catch(e => console.error(e));

        // Translate synopsis asynchronously
        if (item.overview) {
            state.meta.synopsis = t('card.translating');
            updateDisplayedInfo();
            translateText(item.overview).then(translated => {
                state.meta.synopsis = translated;
                updateDisplayedInfo();
            });
        }
    } else if (type === 'game') {
        if (item.metacritic) state.meta.score = item.metacritic;
        // RAWG format - fetch full game details for description
        state.meta.poster = ''; // Start empty, will be filled by SteamGridDB (600×900)
        state.meta.wide = proxied(item.background_image); // RAWG key art (16:9)
        const genreText = item.genres ? item.genres.map(g => g.name).join(', ') : 'Game';
        state.meta.genre = translateGenres(genreText);

        // Show loading message  
        state.meta.synopsis = t('card.loading');
        updateDisplayedInfo();

        // Fetch full game details asynchronously
        if (item.slug) {
            const gameName = item.name || item.title;

            // Fire RAWG details + HLTB in parallel
            const detailsPromise = fetch(`proxy.php?query=${item.slug}&type=game_details`)
                .then(resp => resp.json())
                .catch(err => { console.error('Failed to fetch game details:', err); return null; });

            const hltbPromise = gameName
                ? fetch(`proxy.php?query=${encodeURIComponent(gameName)}&type=hltb`)
                    .then(resp => resp.json())
                    .catch(err => { console.error('HLTB fetch failed:', err); return null; })
                : Promise.resolve(null);

            Promise.all([detailsPromise, hltbPromise]).then(([data, hltbData]) => {
                // --- RAWG details ---
                if (data) {
                    let description = '';
                    if (data.description_raw) {
                        description = data.description_raw;
                    } else if (data.description) {
                        description = data.description.replace(/<[^>]*>/g, '');
                    } else {
                        const platform = item.platforms ? item.platforms.map(p => p.platform.name).slice(0, 3).join(', ') : '';
                        const released = item.released ? `Released: ${item.released}` : '';
                        description = [platform, released].filter(Boolean).join(' • ') || 'No description available';
                    }
                    if (data.metacritic) state.meta.score = data.metacritic;

                    // --- Playtime: prefer HLTB, fallback to RAWG ---
                    if (hltbData && hltbData.success && hltbData.data && hltbData.data.main_story > 0) {
                        state.meta.stats = formatArabicPlural(hltbData.data.main_story, 'hour');
                    } else if (data.playtime) {
                        // Fallback to RAWG average playtime
                        state.meta.stats = formatArabicPlural(data.playtime, 'hour');
                    }

                    // Translate description
                    translateText(description).then(translated => {
                        state.meta.synopsis = translated;
                        updateDisplayedInfo();
                    });
                } else {
                    // RAWG failed entirely — still try HLTB for stats
                    if (hltbData && hltbData.success && hltbData.data && hltbData.data.main_story > 0) {
                        state.meta.stats = formatArabicPlural(hltbData.data.main_story, 'hour');
                    }
                    const platform = item.platforms ? item.platforms.map(p => p.platform.name).slice(0, 3).join(', ') : '';
                    const released = item.released ? `Released: ${item.released}` : '';
                    state.meta.synopsis = [platform, released].filter(Boolean).join(' • ') || 'No description available';
                }
                updateDisplayedInfo();
            });
        }

        // 2. Fetch vertical cover asynchronously (SteamGridDB)
        const searchName = item.name || item.title;
        if (searchName) {
            // Check cache first for instant display
            if (gameCoverCache[searchName]) {
                state.meta.poster = gameCoverCache[searchName];
                updateDisplayedInfo();
            } else {
                // Fetch if not in cache
                fetch(`proxy.php?query=${encodeURIComponent(searchName)}&type=game_cover`)
                    .then(resp => resp.json())
                    .then(data => {
                        if (data.success && data.data && data.data.length > 0) {
                            const coverUrl = data.data[0].url;
                            if (coverUrl) {
                                // Proxy the image to avoid CORS issues during export
                                const proxiedUrl = `proxy.php?query=${encodeURIComponent(coverUrl)}&type=image_proxy`;
                                gameCoverCache[searchName] = proxiedUrl; // Cache it
                                state.meta.poster = proxiedUrl;
                                updateDisplayedInfo();
                            }
                        }
                    })
                    .catch(err => console.error('Failed to fetch steamgriddb cover:', err));
            }
        }

        // Update display immediately with what we have
        updateDisplayedInfo();
        els.searchResults().classList.add('hidden');
        els.searchQuery().value = state.meta.title;
        return; // Early return since we handle display updates in async callback
    } else if (type === 'anime' || type === 'manga') {
        if (item.score) state.meta.score = parseFloat(item.score).toFixed(2);
        
        if (type === 'anime' && item.episodes) {
            state.meta.stats = formatArabicPlural(item.episodes, 'episode');
        } else if (type === 'manga') {
            let statsParts = [];
            if (item.chapters) statsParts.push(formatArabicPlural(item.chapters, 'chapter'));
            if (item.volumes) statsParts.push(formatArabicPlural(item.volumes, 'volume'));
            if (statsParts.length > 0) state.meta.stats = statsParts.join(' • ');
        }
        
        const rawPoster = item.images.jpg.large_image_url;
        state.meta.poster = `proxy.php?query=${encodeURIComponent(rawPoster)}&type=image_proxy`;

        // Translate genre
        const genreText = item.genres ? item.genres.map(g => g.name).join(', ') : '';
        state.meta.genre = translateGenres(genreText);

        // Translate synopsis (without source credits like "(Source: Crunchyroll)")
        const cleanSynopsis = cleanSourceNotes(item.synopsis || '');
        state.meta.synopsis = cleanSynopsis ? t('card.translating') : '';
        updateDisplayedInfo();
        if (cleanSynopsis) {
            translateText(cleanSynopsis).then(translated => {
                state.meta.synopsis = translated;
                updateDisplayedInfo();
            });
        }
    } else if (type === 'book') {
        if (item.ratings_average) state.meta.score = parseFloat(item.ratings_average).toFixed(1);
        if (item.number_of_pages_median) state.meta.stats = formatArabicPlural(item.number_of_pages_median, 'page');
        const rawPoster = item.cover_url || (item.cover_i ? `https://covers.openlibrary.org/b/id/${item.cover_i}-L.jpg` : '');
        state.meta.poster = proxied(rawPoster);

        // Genre pill: the source's genres when it has them, otherwise the first publication year
        const categories = (item.categories || []).join(', ');
        state.meta.genre = categories ? translateGenres(categories)
            : (item.first_publish_year ? t('card.book_published', { year: item.first_publish_year }) : translateGenres('Book'));

        // Description and (for a book without one) a cover: book_details looks at the book's own source,
        // then the same book (by ISBN) elsewhere. The search's own text is the fallback.
        const fallback = item.description || item.first_sentence?.join?.(' ') || '';
        const selectedKey = state.meta.id;
        state.meta.synopsis = t('card.loading');
        updateDisplayedInfo();
        const detailsPromise = selectedKey
            ? fetch(`proxy.php?query=${encodeURIComponent(selectedKey)}&type=book_details`).then(r => r.json()).catch(() => null)
            : Promise.resolve(null);
        detailsPromise.then(details => {
            if (state.meta.id !== selectedKey) return; // user picked something else meanwhile
            // No cover, or only a small one (some of Hardcover's are 98 px wide): use the one found elsewhere
            if ((!rawPoster || item.cover_small) && details && details.cover && details.cover !== item.cover_url) {
                state.meta.poster = proxied(details.cover);
                updatePreview();
            }
            const description = (details && details.description) || fallback;
            if (!description) { state.meta.synopsis = ''; updateDisplayedInfo(); return; }
            translateText(description).then(translated => {
                if (state.meta.id !== selectedKey) return;
                state.meta.synopsis = translated;
                updateDisplayedInfo();
            });
        });
    }

    updateDisplayedInfo();
    els.searchResults().classList.add('hidden');
    els.searchQuery().value = state.meta.title;
}

export function updateDisplayedInfo() {
    renderCard();
}

// Remove source credits that AniList/MAL append to synopses, e.g.
// "(Source: Crunchyroll)", "[Written by MAL Rewrite]", "(Source: Square Enix)".
function cleanSourceNotes(text) {
    return text
        .replace(/[(\[]\s*(?:source|written by|via)\b[^)\]]*[)\]]/gi, '')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

// Length pill text ("24 حلقة" / "24 episodes"); the rules live in js/i18n.js
export const formatArabicPlural = formatCount;

export function preloadStickers() {
    // Only preload once to save bandwidth
    if (window._stickersPreloaded) return;
    window._stickersPreloaded = true;

    const cacheImage = (src) => {
        const img = new Image();
        img.src = src;
    };

    // Preload Mawjoodat (Severities 1, 2, 3)
    CATEGORIES.Mawjoodat.forEach(cat => {
        for (let i = 1; i <= 3; i++) {
            cacheImage(iconSrc(cat, i));
        }
    });

    // Preload Mustathniyat (Exception Badges 0)
    CATEGORIES.Mustathniyat.forEach(item => {
        cacheImage(iconSrc(item, 0));
    });
}

// Before export / copy: «هل أكملته؟» must be answered (the row turns red and scrolls into view);
// a rating with nothing marked asks once whether the work really is clean (state.checkedClean).
// `go` runs inside a click, so the iOS clipboard still sees a user gesture.
export function softCheck(go) {
    if (isIntro()) return go();
    if (state.finished === null) {
        document.querySelector('.preview-sheet-close')?.click();   // phones: close the enlarged preview
        const row = document.getElementById('finish-row');
        if (row) {
            row.classList.remove('needs-answer');
            void row.offsetWidth;                                // restart the shake
            row.classList.add('needs-answer');
            row.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        countEvent('finish-required');
        return;
    }
    const marked = CATEGORIES.Mawjoodat.some(c => parseInt(state.ratings[c.id], 10) > 0);
    // A rater who didn't finish can't know the work is clean, so they aren't asked (their empty rating isn't counted)
    if (marked || state.checkedClean || state.finished === false) return go();
    let dlg = document.getElementById('soft-check');
    if (!dlg) {
        dlg = document.createElement('dialog');
        dlg.id = 'soft-check';
        dlg.className = 'soft-check';
        document.body.appendChild(dlg);
    }
    dlg.innerHTML = `<h3>${t('check.empty.title')}</h3><p>${t('check.empty.q')}</p><p class="sc-note">${t('check.empty.note')}</p>
        <div class="soft-check-btns"><button type="button" class="sc-back">${t('check.back')}</button>
        <button type="button" class="sc-go">${t('check.empty.yes')}</button></div>`;
    dlg.querySelector('.sc-back').onclick = () => dlg.close();
    dlg.querySelector('.sc-go').onclick = () => { state.checkedClean = true; dlg.close(); go(); };
    dlg.showModal();
    countEvent('empty-check');
}
