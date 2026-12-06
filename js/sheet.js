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
