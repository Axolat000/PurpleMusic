function showSection(id, doUpdateUrl = true) {
    // Pile de retour : mémorise d'où l'on vient AVANT de changer de section, pour
    // que goBackSection() ramène à l'écran précédent réel et non toujours à
    // l'accueil (voir js/discovery.js). Ignoré quand c'est goBackSection() qui
    // appelle, sinon on empilerait l'écran qu'on est en train de quitter.
    if (typeof _skipSectionHistoryPush !== 'undefined' && !_skipSectionHistoryPush
        && typeof currentSection !== 'undefined' && currentSection !== id) {
        pushSectionHistory(currentSection);
    }

    if (typeof startNavProgress === 'function') startNavProgress();
    if (window.Alpine) Alpine.store('ui').section = id;

    document.querySelectorAll('.mob-nav-item').forEach(s => s.classList.remove('active'));
    if(document.getElementById('mob-nav-' + id)) document.getElementById('mob-nav-' + id).classList.add('active');

    window.scrollTo(0,0);
    currentSection = id;
    if (doUpdateUrl) updateUrl();
    if (typeof endNavProgress === 'function') endNavProgress();

    // Les titres de la page Playlists sont rendus côté PHP au chargement, pendant que la section est
    // encore cachée par x-show (clientWidth = 0 tant qu'elle n'est pas affichée) — le test de dépassement
    // ne peut donc se faire qu'ici, une fois la section réellement visible, pas au chargement de la page.
    if (id === 'playlists' && window.Alpine) {
        // Alpine.nextTick (pas requestAnimationFrame) : x-show retire le display:none sur la section via
        // une micro-tâche Alpine, pas au prochain repaint — mesurer avant que ce changement soit appliqué
        // donnerait clientWidth = 0 partout et ne détecterait jamais de dépassement.
        Alpine.nextTick(() => {
            document.querySelectorAll('#playlists .marquee-wrap').forEach(applyMarqueeIfOverflowing);
        });
    }
}

// Ajoute .scrolling-active (voir style.css, réutilise l'animation déjà en place pour #fp-title) sur le
// <span> interne d'un conteneur .marquee-wrap seulement si le texte dépasse réellement la largeur
// disponible — jamais pour un titre qui tient déjà sur une ligne.
function applyMarqueeIfOverflowing(wrapperEl) {
    if (!wrapperEl) return;
    const span = wrapperEl.querySelector('span');
    if (!span) return;
    span.classList.remove('scrolling-active');

    // Un élément qui n'est pas mis en page (surface fermée, ancêtre en
    // display:none) rapporte clientWidth = 0. La comparaison devenait alors
    // "scrollWidth > 0", vraie pour n'importe quel texte : le titre du lecteur
    // plein écran défilait donc en permanence, même sur un mot de cinq lettres.
    // Symétriquement, le grand lecteur desktop mesurait 0 des deux côtés et
    // n'activait jamais le défilement, même sur un titre trop long.
    //
    // On ne décide pas sur une mesure invalide : la surface concernée relance
    // cette fonction à son ouverture (voir openSmartPlayer()/openDesktopPlayer()).
    if (wrapperEl.clientWidth === 0) return;

    if (span.scrollWidth > wrapperEl.clientWidth) span.classList.add('scrolling-active');
}

// Rangées d'accueil (Ajouts récents/Recommandé pour toi/Les plus écoutés/Tes Mixs) : rendues par Alpine
// (x-for réactif sur $store.ui.recentTracks etc., voir templates/home.php), donc pas mesurables tant que
// le DOM n'a pas réellement été mis à jour -- appelé après chaque affectation de ces listes dans init()
// (js/core.js), toujours via Alpine.nextTick pour la même raison que la page Playlists ci-dessus.
function refreshHomeRowMarquees() {
    document.querySelectorAll('#home-sections .marquee-wrap').forEach(applyMarqueeIfOverflowing);
}

function openModal(id) {
    if (window.Alpine) Alpine.store('ui').openModal(id);
}

// Ouvre la modale Paramètres directement sur un onglet donné.
//
// L'onglet actif vit dans le composant settingsModalForm (x-data posé sur
// .modal-content), pas dans le store : on l'atteint via Alpine.$data() sur
// l'élément plutôt que d'ajouter un état global qui n'aurait servi qu'ici.
// Utilisé par les boutons Égaliseur / Minuteur du lecteur plein écran, qui
// devaient sinon faire sortir l'utilisateur du lecteur pour rien.
function openSettingsTab(tab) {
    openModal('settingsModal');
    if (!window.Alpine) return;
    // nextTick : la modale est masquée par x-show au moment de l'appel ; son
    // composant existe déjà, mais on laisse Alpine appliquer l'ouverture d'abord
    // pour que le panneau ciblé soit celui réellement affiché.
    Alpine.nextTick(() => {
        const el = document.querySelector('#settingsModal .modal-content');
        if (!el) return;
        const data = Alpine.$data(el);
        if (data) data.activeTab = tab;
    });
}
function closeModal(id) {
    if (window.Alpine) Alpine.store('ui').closeModal(id);
}

function openEditTrackModal(id, title, artist, genre, album = '') {
    const unesc = (s) => (typeof unescapeHTML === 'function' ? unescapeHTML(s) : s);
    document.getElementById('edit-track-id').value = id;
    document.getElementById('edit-track-title').value = unesc(title);
    document.getElementById('edit-track-artist').value = unesc(artist);
    document.getElementById('edit-track-album').value = unesc(album);
    // Champ texte libre (avec suggestions) et non plus une liste fermée : on
    // affecte donc la valeur telle quelle, y compris un genre qui n'existe pas
    // encore dans la table genres — un <select> l'aurait silencieusement ignorée
    // et affiché la première option à la place.
    const gInput = document.getElementById('edit-track-genre');
    if (gInput) gInput.value = unesc(genre || '');
    openModal('editTrackModal');
}

function filterPlaylistTracks() {
    const term = document.getElementById('playlist-search').value.toLowerCase();
    document.querySelectorAll('.song-select-item').forEach(item => {
        item.style.display = item.dataset.title.includes(term) ? 'flex' : 'none';
    });
}

function toggleSelection(div) {
    const cb = div.querySelector('input');
    cb.checked = !cb.checked;
    cb.checked ? div.classList.add('selected') : div.classList.remove('selected');
    updateSelectedCount();
}
function updateSelectedCount() {
    const count = document.querySelectorAll('.song-cb:checked').length;
    const el = document.getElementById('selected-count');
    if (el) el.innerText = T('selected_count', { n: count });
}

function openCreateModal() {
    const title = document.getElementById('modal-playlist-title');
    if (title) title.innerText = T('playlist_new_title');
    document.getElementById('form-playlist-id').value = "";
    document.getElementById('form-playlist-name').value = "";
    const pPrivateNew = document.getElementById('form-playlist-private');
    if (pPrivateNew) pPrivateNew.value = '1';
    const pSearch = document.getElementById('playlist-search');
    if (pSearch) pSearch.value = "";
    resetPlaylistCoverPreview();

    document.querySelectorAll('.song-select-item').forEach(div => {
        div.classList.remove('selected');
        div.style.display = 'flex';
    });
    document.querySelectorAll('.song-cb').forEach(cb => cb.checked = false);
    updateSelectedCount();
    openModal('playlistModal');
}

function openEditModal(p) {
    const title = document.getElementById('modal-playlist-title');
    if (title) title.innerText = T('playlist_edit_title');
    document.getElementById('form-playlist-id').value = p.id;
    document.getElementById('form-playlist-name').value = p.name;
    const pPrivateEdit = document.getElementById('form-playlist-private');
    if (pPrivateEdit) pPrivateEdit.value = (parseInt(p.is_private) || 0) ? '1' : '';
    const pSearch = document.getElementById('playlist-search');
    if (pSearch) pSearch.value = "";
    setPlaylistCoverPreview(p.cover);

    const ids = String(p.song_ids).split(',');
    document.querySelectorAll('.song-select-item').forEach(div => {
        const cb = div.querySelector('.song-cb');
        cb.checked = ids.includes(cb.dataset.id);
        cb.checked ? div.classList.add('selected') : div.classList.remove('selected');
        div.style.display = 'flex';
    });
    updateSelectedCount();
    openModal('playlistModal');
}

// --- Aperçu en direct de la cover de playlist (modale création/édition) ---
function resetPlaylistCoverPreview() {
    const fileInput = document.getElementById('form-playlist-cover');
    if (fileInput) fileInput.value = '';
    const img = document.getElementById('playlist-cover-preview-img');
    if (img) { img.removeAttribute('src'); img.style.display = 'none'; }
}

function setPlaylistCoverPreview(cover) {
    const fileInput = document.getElementById('form-playlist-cover');
    if (fileInput) fileInput.value = '';
    const img = document.getElementById('playlist-cover-preview-img');
    if (!img) return;
    if (cover) { img.src = 'covers/' + cover; img.style.display = 'block'; }
    else { img.removeAttribute('src'); img.style.display = 'none'; }
}

function previewPlaylistCoverFile(input) {
    const img = document.getElementById('playlist-cover-preview-img');
    if (!img) return;
    const file = input.files && input.files[0];
    if (file) { img.src = URL.createObjectURL(file); img.style.display = 'block'; }
    else { img.removeAttribute('src'); img.style.display = 'none'; }
}
