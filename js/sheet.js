// Work pages: a category row (button[data-sheet]) opens its panel (<dialog id="sheet-…">, built by
// lib/workpage.php wpSheet). Closing: the × (a method="dialog" form), Esc, or a tap outside the panel.
// Without this script the rows simply don't open anything; the page still shows every result.
for (const btn of document.querySelectorAll('button[data-sheet]')) {
    const dlg = document.getElementById(btn.dataset.sheet);
    if (!dlg || typeof dlg.showModal !== 'function') continue;
    btn.addEventListener('click', () => dlg.showModal());
    // A tap on the backdrop lands on the <dialog> itself, outside its inner box
    dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
}
