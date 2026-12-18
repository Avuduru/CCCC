// Day / night theme (and closing the header's ☰ menu on an outside tap). Loaded in <head> without defer, so html[data-theme] is set before the page
// paints (no flash). Follows the system setting until the visitor presses the sun/moon key; their
// pick is kept in localStorage. Colours live in style.v3.css (tokens) and header.css (header).
(function () {
    var KEY = 'cccc-theme', root = document.documentElement;
    var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: light)') : null;

    function saved() {
        try { var t = localStorage.getItem(KEY); return t === 'day' || t === 'night' ? t : null; }
        catch (e) { return null; }
    }
    function apply(t) {
        root.setAttribute('data-theme', t);
        var m = document.querySelector('meta[name="theme-color"]');
        if (m) m.setAttribute('content', t === 'day' ? '#efede4' : '#0e1014');
    }
    function current() { return saved() || (mq && mq.matches ? 'day' : 'night'); }

    apply(current());
    // The library home's shelves switch (js/library.js), read here too so the page paints in the visitor's pick
    try { if (localStorage.getItem('cccc-lib-view') === 'type') root.setAttribute('data-lib', 'type'); } catch (e) { /* default */ }
    document.addEventListener('DOMContentLoaded', function () { apply(current()); });
    if (mq && mq.addEventListener) mq.addEventListener('change', function () { if (!saved()) apply(current()); });

    document.addEventListener('click', function (e) {
        // The header's ☰ menu (a <details>) closes when you tap anywhere outside it
        var open = document.querySelector('.fx-menu[open]');
        if (open && !open.contains(e.target)) open.removeAttribute('open');

        var key = e.target.closest && e.target.closest('.fx-theme');
        if (!key) return;
        var t = root.getAttribute('data-theme') === 'day' ? 'night' : 'day';
        try { localStorage.setItem(KEY, t); } catch (err) { /* private mode: still switches for this page */ }
        apply(t);
    });
})();
