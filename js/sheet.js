// Work pages: a category row (button[data-sheet]) opens its panel (<dialog id="sheet-…">, built by
// lib/workpage.php wpSheet). Closing: the × (a method="dialog" form), Esc, or a tap outside the panel.
// While a panel is open the page behind it doesn't scroll (html.sheet-open, work.css).
// Without this script the rows simply don't open anything; the page still shows every result.
for (const btn of document.querySelectorAll('button[data-sheet]')) {
    const dlg = document.getElementById(btn.dataset.sheet);
    if (!dlg || typeof dlg.showModal !== 'function') continue;
    btn.addEventListener('click', () => {
        dlg.showModal();
        document.documentElement.classList.add('sheet-open');
    });
    dlg.addEventListener('close', () => document.documentElement.classList.remove('sheet-open'));
    // A tap on the backdrop lands on the <dialog> itself, outside its inner box
    dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
}

// The story under the title is capped at a few lines with a "read more"; when it all fits, drop both
const syn = document.querySelector('.wp-herosyn .wp-clamp');
if (syn) {
    const more = document.querySelector('.wp-herosyn .wp-more');
    const box = document.getElementById('wp-more');
    const fit = () => {
        if (box && box.checked) return;   // opened: leave it be
        syn.classList.remove('wp-fits');
        const fits = syn.scrollHeight <= syn.clientHeight + 2;
        syn.classList.toggle('wp-fits', fits);
        if (more) more.hidden = fits;
    };
    fit();
    if (document.fonts) document.fonts.ready.then(fit);   // the web font changes how many lines it takes
    addEventListener('resize', fit);

    // Desktop: the poster sits level with the bottom of the text, so opening the story would slide it down.
    // Remember where it sits while closed and hold it there while open; the text pushes the rest down instead.
    const hero = document.querySelector('.wp-hero');
    const cover = hero && hero.querySelector('.wp-cover');
    const wide = matchMedia('(min-width: 641px)');
    if (box && cover) {
        let top = null;
        const measure = () => { if (!box.checked) top = cover.offsetTop - parseFloat(getComputedStyle(hero).paddingTop); };
        const hold = () => {
            const on = box.checked && wide.matches && top !== null;
            cover.style.alignSelf = on ? 'start' : '';
            cover.style.marginTop = on ? top + 'px' : '';
        };
        measure();
        if (document.fonts) document.fonts.ready.then(measure);
        addEventListener('resize', () => { measure(); hold(); });
        box.addEventListener('change', hold);
    }
}
