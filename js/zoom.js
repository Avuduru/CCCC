// Page scale for the header on pages without the tool's own script (about, library, work, my-filter):
// the same --app-zoom as index.html and guide.html, so the header is one size on every page.
// Phones get real size. Loaded as a plain script in <head>, before the page draws.
(function () {
    function update() {
        var w = window.innerWidth;
        var scale = Math.max(0.75, Math.min(1.5, Math.min(w / 1700, window.innerHeight / 940)));
        if (w <= 640) scale = 1;
        document.documentElement.style.setProperty('--app-zoom', scale);
    }
    window.addEventListener('resize', update);
    update();
})();
