/* Composition 2 colonnes : réduit le texte tant qu'il dépasse de sa colonne. */
(function () {
    function ajuster(col) {
        const inner = col.querySelector('.c2-contenu');
        if (!inner) return;
        let e = 1;
        col.style.setProperty('--c2-echelle', e);
        while (inner.scrollHeight > col.clientHeight && e > 0.45) {
            e = Math.round((e - 0.05) * 100) / 100;
            col.style.setProperty('--c2-echelle', e);
        }
    }
    function tout() { document.querySelectorAll('.c2-colonne').forEach(ajuster); }
    document.addEventListener('DOMContentLoaded', () => {
        tout();
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(tout);
    });
})();
