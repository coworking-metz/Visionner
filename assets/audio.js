document.addEventListener('DOMContentLoaded', () => {
    const playlist = window.ECRAN_PLAYLIST || [];
    if (playlist.length === 0) return;

    const player = document.getElementById('player');
    player.volume = (window.ECRAN_VOLUME / 100);

    let currentIndex = 0;

    function shuffle(arr) {
        for (let i = arr.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [arr[i], arr[j]] = [arr[j], arr[i]];
        }
    }

    /* ---- Incrustation du morceau : 10 s au lancement, puis chaque minute de lecture ---- */
    const DUREE_MS = 10000;
    const bandeau = document.getElementById('now-playing');
    let infos = null;          // tags du morceau en cours (null = illisibles)
    let masquage = null;
    let minuteAffichee = 0;
    let debutEnAttente = false;
    let jeton = 0;

    // grand = carte détaillée du lancement ; sinon rappel discret de chaque minute
    function montrer(grand) {
        if (!bandeau || !infos) return;
        bandeau.classList.toggle('grand', !!grand);
        bandeau.classList.add('visible');
        // relance la barre de décompte (le délai de masquage repart à zéro)
        const barre = bandeau.querySelector('.np-barre');
        if (barre) { barre.style.animation = 'none'; void barre.offsetWidth; barre.style.animation = ''; }
        clearTimeout(masquage);
        masquage = setTimeout(() => bandeau.classList.remove('visible'), DUREE_MS);
    }

    function remplir(i) {
        bandeau.querySelector('.np-artiste').textContent = i.artiste || '';
        bandeau.querySelector('.np-titre').textContent = i.titre || '';
        // Album identique au titre (singles) : on ne le répète pas.
        const norm = t => (t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ').trim().toLowerCase();
        const album = norm(i.album) === norm(i.titre) ? '' : i.album;
        bandeau.querySelector('.np-details').textContent = [album, i.annee].filter(Boolean).join(' · ');
        const img = bandeau.querySelector('.np-pochette');
        if (i.pochette) { img.src = i.pochette; img.hidden = false; bandeau.classList.remove('sans-pochette'); }
        else { img.removeAttribute('src'); img.hidden = true; bandeau.classList.add('sans-pochette'); }
    }

    function chargerInfos(url) {
        const mon = ++jeton;
        infos = null;
        clearTimeout(masquage);
        bandeau?.classList.remove('visible');
        if (!bandeau) return;
        if (!/\.mp3$/i.test(url)) { console.warn('[visionner] tags lus uniquement pour les MP3 :', url); return; }
        fetch('/visionner/morceau/' + new URL(url).pathname.slice(1) + '?v=2')
            .then(r => r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)))
            .then(i => {
                if (mon !== jeton) return;
                infos = i;
                remplir(i);
                // les tags peuvent arriver après le début de lecture
                if (!debutEnAttente && player.currentTime < DUREE_MS / 1000) montrer(true);
            })
            .catch(e => console.warn('[visionner] tags du morceau illisibles :', url, e));
    }

    player.addEventListener('playing', () => {
        if (!debutEnAttente) return;
        debutEnAttente = false;
        montrer(true);
    });
    player.addEventListener('timeupdate', () => {
        const minute = Math.floor(player.currentTime / 60);
        if (minute > minuteAffichee) { minuteAffichee = minute; montrer(false); }
    });

    function playNext() {
        if (currentIndex >= playlist.length) {
            shuffle(playlist);
            currentIndex = 0;
        }
        // console.log('Playing audio:', playlist[currentIndex]);
        minuteAffichee = 0;
        debutEnAttente = true;
        chargerInfos(playlist[currentIndex]);
        player.src = playlist[currentIndex];
        player.play();
        currentIndex++;
    }

    player.addEventListener('ended', playNext);
    shuffle(playlist);
    playNext();
});
