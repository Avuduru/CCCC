// Library home: the shelves switch. "Compact" = most rated + rated recently; "By type" adds a shelf per
// type. The pick is kept on this device (localStorage) and applied before paint by js/theme.js
// (html[data-lib="type"]), so the page doesn't jump. Without JavaScript the switch stays hidden.
const KEY = 'cccc-lib-view';
const box = document.querySelector('.lb-view');
if (box) {
    const root = document.documentElement;
    const show = () => {
        const v = root.dataset.lib === 'type' ? 'type' : 'short';
        for (const b of box.querySelectorAll('button')) b.setAttribute('aria-pressed', b.dataset.view === v ? 'true' : 'false');
    };
    box.addEventListener('click', (e) => {
        const b = e.target.closest('button[data-view]');
        if (!b) return;
        if (b.dataset.view === 'type') root.dataset.lib = 'type'; else delete root.dataset.lib;
        try { localStorage.setItem(KEY, b.dataset.view); } catch { /* private mode: this visit only */ }
        show();
        document.dispatchEvent(new Event('lib-view'));   // js/fit.js re-checks "only what suits me"
    });
    show();
    box.hidden = false;
}

// Covers: the cards use a small copy (lib/library.php libThumb); if a host has none, load the original instead
const toFull = (img) => { if (img.dataset.full && img.src !== img.dataset.full) img.src = img.dataset.full; };
document.addEventListener('error', (e) => { if (e.target instanceof HTMLImageElement) toFull(e.target); }, true);
for (const img of document.querySelectorAll('img[data-full]')) if (img.complete && img.naturalWidth === 0) toFull(img);
