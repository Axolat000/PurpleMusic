function formatTime(s) {
    if(isNaN(s) || !isFinite(s)) return "0:00";
    let min = Math.floor(s / 60);
    let sec = Math.floor(s % 60);
    return min + ":" + (sec < 10 ? "0" : "") + sec;
}

function toggleQueue() {
    if (queuePanel) queuePanel.classList.toggle('open');
    if (window.Alpine && queuePanel && queuePanel.classList.contains('open')) Alpine.store('ui').lyricsPanelOpen = false;
}

// --- PAROLES (lrclib.net) ---

// Parse un texte au format LRC en tableau trié [{time, text, words?}].
//
// Deux formats sont acceptés :
//   [mm:ss.xx] texte                          -> LRC simple, un temps par ligne
//   [mm:ss.xx] <mm:ss.xx> mot <mm:ss.xx> mot  -> LRC enrichi, un temps par MOT
//
// Le second (« enhanced LRC ») est ce qui permet un vrai karaoké mot à mot. Il
// reste rare : lrclib.net, la source de l'app, ne le fournit pas aujourd'hui. On
// le reconnaît quand même, parce que le jour où une source enrichie apparaît le
// rendu s'améliore tout seul — et parce qu'un fichier enrichi ne doit surtout pas
// s'afficher avec ses balises <mm:ss.xx> en clair au milieu du texte, ce qui était
// le comportement précédent.
function parseLRC(text) {
    const timeTagRe = /\[(\d{1,2}):(\d{2})(?:[.:](\d{1,3}))?\]/g;
    const wordTagRe = /<(\d{1,2}):(\d{2})(?:[.:](\d{1,3}))?>/g;
    const toSeconds = (m, s, ms) => (parseInt(m, 10) * 60) + parseInt(s, 10) + (ms ? parseInt(String(ms).padEnd(3, '0'), 10) / 1000 : 0);

    const result = [];
    text.split('\n').forEach(line => {
        const tags = [...line.matchAll(timeTagRe)];
        if (tags.length === 0) return;
        const body = line.replace(timeTagRe, '');

        // Découpage mot à mot, si la ligne porte des balises <...>.
        const wordTags = [...body.matchAll(wordTagRe)];
        let words = null;
        if (wordTags.length > 0) {
            words = [];
            wordTags.forEach((tag, i) => {
                const start = tag.index + tag[0].length;
                const end = (i + 1 < wordTags.length) ? wordTags[i + 1].index : body.length;
                const chunk = body.slice(start, end);
                if (chunk.trim() === '') return;
                words.push({ time: toSeconds(tag[1], tag[2], tag[3]), text: chunk });
            });
            if (!words.length) words = null;
        }

        // Le texte affiché est toujours débarrassé des balises de mot. Les espaces
        // sont recollés au passage : retirer "<00:11.00>" entre deux mots laisse
        // sinon un double espace bien visible à l'écran.
        const content = body.replace(wordTagRe, '').replace(/\s+/g, ' ').trim();

        tags.forEach(tag => {
            const entry = { time: toSeconds(tag[1], tag[2], tag[3]), text: content };
            if (words) entry.words = words;
            result.push(entry);
        });
    });
    result.sort((a, b) => a.time - b.time);
    return result;
}

// Avancement DANS la ligne en cours, de 0 à 1. C'est ce qui produit le balayage
// karaoké : le texte se remplit au fil de la ligne au lieu de s'allumer d'un bloc.
//
// Deux sources, dans cet ordre :
//   1. les temps de MOT, quand le LRC est enrichi -> le balayage tombe exactement
//      sur les frontières de mots, c'est la vraie donnée ;
//   2. sinon, une INTERPOLATION linéaire entre le début de la ligne et celui de la
//      suivante. C'est une approximation, pas une mesure : elle suppose un débit
//      régulier, ce qui est faux sur une tenue de note ou un silence en fin de
//      phrase. On l'assume — sans elle, l'immense majorité du catalogue n'aurait
//      aucun effet karaoké, la source de paroles utilisée ne donnant que des temps
//      de ligne.
function lyricLineProgress(lines, index, currentTime) {
    const line = lines[index];
    if (!line) return 0;

    if (line.words && line.words.length) {
        let done = 0;
        let chars = 0;
        line.words.forEach(w => {
            if (w.time <= currentTime) done = chars + w.text.length;
            chars += w.text.length;
        });
        return chars ? Math.max(0, Math.min(1, done / chars)) : 0;
    }

    const next = lines[index + 1];
    // Dernière ligne : aucune borne de fin connue, on retient 4 secondes plutôt
    // que de laisser le balayage courir jusqu'à la fin du morceau.
    const end = next ? next.time : line.time + 4;
    const span = end - line.time;
    if (span <= 0) return 1;
    return Math.max(0, Math.min(1, (currentTime - line.time) / span));
}

// Clic sur une ligne de paroles synchronisées -> avance/recule la lecture jusqu'à ce timestamp, sans
// changer l'état lecture/pause (comportement natif de <audio> quand on ne touche qu'à currentTime).
// Utilisé par les 3 surfaces de rendu des paroles (mobile .fp-lyrics-view, #lyrics-panel desktop, et la
// carte "paroles" du carrousel #desktop-player).
function seekToLyricLine(time) {
    if (audio && !isNaN(audio.duration)) audio.currentTime = time;
}

// Recherche par dichotomie de la dernière ligne dont le timestamp <= currentTime
function findActiveLyricIndex(lines, currentTime) {
    let lo = 0, hi = lines.length - 1, ans = -1;
    while (lo <= hi) {
        const mid = (lo + hi) >> 1;
        if (lines[mid].time <= currentTime) { ans = mid; lo = mid + 1; }
        else hi = mid - 1;
    }
    return ans;
}

// Cache mémoire des paroles, par identifiant de piste.
//
// Le serveur les met déjà en cache en base (colonnes lyrics_synced/lyrics_plain),
// mais le garde-fou existant ne couvrait QUE la piste courante : revenir sur un
// morceau déjà consulté relançait une requête complète à chaque fois. En mémoire
// et non en localStorage : des paroles complètes pour une longue session
// pourraient saturer le quota, alors qu'ici tout disparaît à la fermeture de
// l'onglet — le cache serveur prend le relais au rechargement.
const LYRICS_CACHE = new Map();
const LYRICS_CACHE_MAX = 80;

function cacheLyrics(trackId, payload) {
    // Éviction du plus ancien inséré (Map conserve l'ordre d'insertion) : borne
    // simple, les entrées étant toutes de taille comparable.
    if (LYRICS_CACHE.size >= LYRICS_CACHE_MAX) {
        LYRICS_CACHE.delete(LYRICS_CACHE.keys().next().value);
    }
    LYRICS_CACHE.set(String(trackId), payload);
}

async function loadLyricsForCurrentTrack(force = false) {
    if (!window.Alpine) return;
    const store = Alpine.store('ui');
    const track = queue[currentIndex];

    if (!track) {
        store.lyricsTrackId = null;
        store.lyricsFound = null;
        store.lyricsSynced = [];
        store.lyricsPlain = '';
        store.lyricsActiveIndex = -1;
        return;
    }

    // Déjà chargées pour cette piste : pas besoin de refetch.
    if (!force && store.lyricsTrackId === track.id && store.lyricsFound !== null) return;

    store.lyricsTrackId = track.id;
    store.lyricsActiveIndex = -1;

    // Piste déjà consultée dans cette session : restitution immédiate, sans
    // requête ni état de chargement visible.
    const cached = !force ? LYRICS_CACHE.get(String(track.id)) : null;
    if (cached) {
        store.lyricsSynced = cached.synced;
        store.lyricsPlain = cached.plain;
        store.lyricsFound = cached.found;
        store.lyricsLoading = false;
        return;
    }

    store.lyricsLoading = true;
    store.lyricsFound = null;
    store.lyricsSynced = [];
    store.lyricsPlain = '';

    try {
        const res = await fetch('api.php?action=get_lyrics&q=' + track.id);
        const data = await res.json();
        // La piste a pu changer pendant l'attente de la réponse : on ignore un résultat périmé.
        if (store.lyricsTrackId !== track.id) return;
        const synced = data.synced ? parseLRC(data.synced) : [];
        const plain = data.plain || '';
        const found = !!data.found;
        store.lyricsSynced = synced;
        store.lyricsPlain = plain;
        store.lyricsFound = found;
        // Une absence de paroles est mise en cache elle aussi : sans ça, un
        // morceau instrumental relancerait une requête à chaque réécoute.
        cacheLyrics(track.id, { synced, plain, found });
    } catch (e) {
        console.error(e);
        if (store.lyricsTrackId === track.id) store.lyricsFound = false;
    } finally {
        if (store.lyricsTrackId === track.id) store.lyricsLoading = false;
    }
}

// Bascule l'affichage des paroles à l'intérieur du lecteur plein écran (remplace la pochette en place).
function toggleLyricsInPlayer() {
    if (!window.Alpine) return;
    const store = Alpine.store('ui');
    store.showLyricsInPlayer = !store.showLyricsInPlayer;
    if (store.showLyricsInPlayer) {
        loadLyricsForCurrentTrack();
    }
    // Paroles et visualiseur se partagent la même zone (.fp-art-container, à la place de la pochette) :
    // mutuellement exclusifs. Ré-applique dans les deux sens -- arrête la boucle rAF en ouvrant les
    // paroles (x-show seul cacherait juste le canvas sans arrêter l'animation invisible), la relance en
    // les refermant si le réglage est toujours activé.
    applyVisualizerForContext('mobile');
}

// Bouton "Paroles" de la barre de lecture desktop : ouvre un panneau latéral droit
// (même mécanisme que la file d'attente), pas le lecteur plein écran.
// Sur mobile (pas de place pour un panneau latéral), on garde le comportement plein écran existant.
function openLyricsFromPlayerBar() {
    if (!window.Alpine) return;
    const store = Alpine.store('ui');
    if (window.innerWidth > 768) {
        // Toggle : un 2e clic referme le panneau au lieu de le laisser coincé ouvert.
        if (store.lyricsPanelOpen) { store.lyricsPanelOpen = false; return; }
        if (queuePanel) queuePanel.classList.remove('open');
        store.lyricsPanelOpen = true;
        loadLyricsForCurrentTrack();
    } else {
        loadLyricsForCurrentTrack();
        store.showLyricsInPlayer = true;
        const fp = document.getElementById('full-player');
        if (fp) {
            fp.classList.add('active');
            document.body.style.overflow = 'hidden';
            rememberFocusAndEnter(fp);
        }
        applyVisualizerForContext('mobile');
        // Le titre n'est mesurable qu'une fois la surface reellement affichee :
        // tant qu'elle est fermee, clientWidth vaut 0 et applyMarqueeIfOverflowing()
        // refuse (a juste titre) de trancher. On relance donc la mesure ici.
        if (window.Alpine) Alpine.nextTick(() => applyMarqueeIfOverflowing(document.getElementById('fp-title')));

    }
}

function closeLyricsPanel() {
    if (window.Alpine) Alpine.store('ui').lyricsPanelOpen = false;
}


// -----------------------------------------------------------------------------
// FOCUS DES SURFACES DE LECTURE (plein écran mobile, grand lecteur desktop)
// -----------------------------------------------------------------------------
// Ces surfaces se superposent à la page mais n'en retirent pas le contenu : sans
// piège de focus, tabuler depuis le lecteur ouvert emmenait dans la bibliothèque
// derrière, invisible mais focusable. On sortait de l'écran sans le savoir.
//
// Le focus est aussi mémorisé à l'ouverture et rendu à la fermeture : sans ça, il
// repart de <body> et il faut retraverser toute la page pour revenir là où on en
// était.
const FOCUSABLE_SELECTOR = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
let _focusReturnTarget = null;

function trapFocusIn(container, e) {
    if (!container || e.key !== 'Tab') return;
    const bounds = container.getBoundingClientRect();
    const items = [...container.querySelectorAll(FOCUSABLE_SELECTOR)].filter(el => {
        if (el.offsetParent === null) return false;
        // Le grand lecteur est un carrousel : ses cartes "paroles" et "file
        // d'attente" restent dans le DOM, simplement translatees hors du cadre. Sans
        // ce test, la tabulation traversait les controles de cartes invisibles --
        // le focus disparaissait de l'ecran sans rien fermer.
        const r = el.getBoundingClientRect();
        const cx = r.left + r.width / 2;
        const cy = r.top + r.height / 2;
        return cx >= bounds.left && cx <= bounds.right && cy >= bounds.top && cy <= bounds.bottom;
    });
    if (!items.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    // Le cycle est refermé à la main : le navigateur, lui, continuerait vers le
    // contenu de la page derrière la surface.
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
}

function rememberFocusAndEnter(container) {
    _focusReturnTarget = document.activeElement;
    if (!container) return;
    const first = container.querySelector(FOCUSABLE_SELECTOR);
    if (first) first.focus();
}

function restoreFocusAfterClose() {
    if (_focusReturnTarget && document.contains(_focusReturnTarget)) _focusReturnTarget.focus();
    _focusReturnTarget = null;
}

document.addEventListener('keydown', (e) => {
    const fp = document.getElementById('full-player');
    if (fp && fp.classList.contains('active')) { trapFocusIn(fp, e); return; }
    const dp = document.getElementById('desktop-player');
    if (dp && dp.classList.contains('active')) trapFocusIn(dp, e);
});

function openSmartPlayer() {
    if (window.innerWidth <= 768) {
        const fp = document.getElementById('full-player');
        if (fp) {
            fp.classList.add('active');
            document.body.style.overflow = 'hidden';
            rememberFocusAndEnter(fp);
        }
        applyVisualizerForContext('mobile');
        // Le titre n'est mesurable qu'une fois la surface reellement affichee :
        // tant qu'elle est fermee, clientWidth vaut 0 et applyMarqueeIfOverflowing()
        // refuse (a juste titre) de trancher. On relance donc la mesure ici.
        if (window.Alpine) Alpine.nextTick(() => applyMarqueeIfOverflowing(document.getElementById('fp-title')));
    } else {
        openDesktopPlayer();
    }
}

function closeFullPlayer() {
    const fp = document.getElementById('full-player');
    if (fp) {
        fp.classList.remove('active');
        document.body.style.overflow = 'auto';
        restoreFocusAfterClose();
    }
    // Arrête la boucle requestAnimationFrame du visualiseur mobile si elle tournait -- ne doit jamais
    // continuer à animer un canvas caché en arrière-plan. Le réglage visualizerEnabled lui-même n'est PAS
    // remis à false ici (c'est un réglage persistant, pas un état par session) -- il sera juste ré-appliqué
    // à la prochaine ouverture via applyVisualizerForContext().
    stopVisualizer('mobile');
}

// --- Lecteur "grand écran" desktop (#desktop-player) : ouvert en cliquant sur .player-info de la barre
// de lecture (largeur > 768px, voir openSmartPlayer() ci-dessus). Distinct de #full-player (mobile).
function openDesktopPlayer() {
    const dp = document.getElementById('desktop-player');
    if (dp) {
        dp.classList.add('active');
        document.body.style.overflow = 'hidden';
        rememberFocusAndEnter(dp);
    }
    // La mini-barre reste sinon visible/au-dessus du grand lecteur (aucun z-index ne l'en empêche) : on la
    // masque tant que le grand lecteur est ouvert, restaurée dans closeDesktopPlayer().
    const pb = document.getElementById('player-bar');
    if (pb) pb.style.display = 'none';
    // Les panneaux latéraux paroles/file d'attente (header, barre de lecture) n'ont pas de raison de
    // rester ouverts par-dessus le grand lecteur, qui a désormais ses propres cartes paroles/file
    // d'attente dédiées (voir le carrousel #desktop-player) — sinon les deux se superposaient.
    if (queuePanel) queuePanel.classList.remove('open');
    if (window.Alpine) {
        Alpine.store('ui').lyricsPanelOpen = false;
        // Toujours rouvrir sur la carte lecteur, jamais coincé sur paroles/file d'attente d'une session précédente.
        Alpine.store('ui').desktopPlayerView = 'player';
        if (dpVol) dpVol.value = audio ? audio.volume : dpVol.value;
        // Le titre n'est mesurable qu'une fois la carte réellement affichée :
        // fermée, elle rapporte clientWidth = 0 et applyMarqueeIfOverflowing()
        // refuse (à juste titre) de trancher. D'où cette relance à l'ouverture.
        Alpine.nextTick(() => applyMarqueeIfOverflowing(document.getElementById('dp-title')));
    }
    applyVisualizerForContext('desktop');
}

function closeDesktopPlayer() {
    restoreFocusAfterClose();
    const dp = document.getElementById('desktop-player');
    if (dp) {
        dp.classList.remove('active');
        document.body.style.overflow = 'auto';
    }
    const pb = document.getElementById('player-bar');
    if (pb) pb.style.display = '';
    // Fermer depuis n'importe quelle vue (croix, Échap, clic sur le fond) doit toujours réinitialiser le
    // carrousel sur la carte lecteur pour la prochaine ouverture.
    if (window.Alpine) Alpine.store('ui').desktopPlayerView = 'player';
    // Arrête la boucle requestAnimationFrame du visualiseur desktop si elle tournait -- même précaution
    // que closeFullPlayer() côté mobile. visualizerEnabled (réglage persistant) n'est pas touché ici.
    stopVisualizer('desktop');
}

// --- Carrousel du lecteur desktop : bascule entre les 3 cartes (lecteur / paroles / file d'attente).
// Le mapping des transforms (voir .dfp-card* dans style.css) est purement fonction de cet état, donc
// "revenir au lecteur" depuis n'importe quelle sous-vue est juste backToDesktopPlayer().
function showDesktopPlayerLyrics() {
    if (!window.Alpine) return;
    Alpine.store('ui').desktopPlayerView = 'lyrics';
    loadLyricsForCurrentTrack();
}

function showDesktopPlayerQueue() {
    if (!window.Alpine) return;
    Alpine.store('ui').desktopPlayerView = 'queue';
}

function backToDesktopPlayer() {
    if (!window.Alpine) return;
    Alpine.store('ui').desktopPlayerView = 'player';
}

// Construit le rendu de la file d'attente dans un conteneur donné. Extrait de updateQueueUI() pour être
// réutilisable : la file existe maintenant dans 2 endroits du DOM (#queue-list, panneau latéral existant ;
// #dp-queue-list, carte "file d'attente" du carrousel #desktop-player) qui doivent rester synchronisés.
// File d'attente : liste manipulable (réordonnancement par glisser-déposer,
// retrait d'une piste), et non plus une simple liste consultable.
//
// Structurée en trois blocs — déjà joué / en cours / à suivre — plutôt qu'une
// suite plate où seule une pastille distinguait la piste courante : on voit d'un
// coup d'œil ce qui reste à venir.
function renderQueueListInto(container) {
    if (!container) return;
    container.innerHTML = '';
    if (queue.length === 0) {
        container.innerHTML = typeof emptyStateHTML === 'function'
            ? emptyStateHTML('ico-queue', T('empty_queue_title'), T('empty_queue_hint'))
            : `<p style="color:var(--text-muted);">${T('queue_empty')}</p>`;
        return;
    }

    const addLabel = (text, extraClass = '') => {
        const p = document.createElement('p');
        p.className = 'queue-group-label ' + extraClass;
        p.textContent = text;
        container.appendChild(p);
    };

    if (currentIndex > 0) addLabel(T('queue_history'));

    queue.forEach((track, index) => {
        if (index === currentIndex) addLabel(T('queue_now_playing'), 'queue-group-current');
        if (index === currentIndex + 1) addLabel(T('queue_up_next'));

        const isCurrent = index === currentIndex;
        const isPast = index < currentIndex;

        const div = document.createElement('div');
        div.className = 'queue-item' + (isCurrent ? ' active' : '') + (isPast ? ' past' : '');
        // Seules les pistes à venir se réordonnent : déplacer un morceau déjà joué
        // ou celui en cours n'a pas de sens et compliquerait le suivi de currentIndex.
        div.draggable = !isCurrent && !isPast;
        div.dataset.index = String(index);
        // La ligne se comportait comme un bouton (elle lance la piste au clic) sans
        // en être un : ni focusable, ni activable au clavier, ni annoncée comme
        // cliquable. Le glisser-déposer, lui, n'avait aucune contrepartie clavier --
        // réordonner la file était donc impossible sans souris.
        div.tabIndex = 0;
        div.setAttribute('role', 'button');
        div.setAttribute('aria-label', `${track.title} — ${track.artist}`);

        div.innerHTML = `
            <span class="queue-drag-handle" aria-hidden="true">
                <svg class="ico ico-sm"><use href="#ico-drag"></use></svg>
            </span>
            <img src="covers/${escapeHTML(track.cover)}" loading="lazy" alt="" class="queue-item-cover" onerror="this.src='covers/default.png'">
            <div class="queue-item-body">
                <div class="queue-item-title">${escapeHTML(track.title)}</div>
                <div class="queue-item-artist">${escapeHTML(track.artist)}</div>
            </div>
            ${isCurrent ? '<span class="now-playing-bars"><span></span><span></span><span></span></span>' : ''}
            ${isCurrent ? '' : `<button type="button" class="queue-item-remove" aria-label="${escapeHTML(T('queue_remove'))}" title="${escapeHTML(T('queue_remove'))}">
                <svg class="ico ico-sm"><use href="#ico-close"></use></svg>
            </button>`}
        `;

        div.onclick = () => { currentIndex = index; loadTrack(true); };
        div.onkeydown = (e) => {
            // Entrée/Espace : convention d'activation d'un role="button".
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                currentIndex = index;
                loadTrack(true);
                return;
            }
            // Suppr/Retour arrière : retirer la piste, comme le ferait le × de la ligne.
            if ((e.key === 'Delete' || e.key === 'Backspace') && !isCurrent) {
                e.preventDefault();
                removeFromQueue(index);
                // La ligne disparaît : on rend le focus à celle qui prend sa place,
                // sinon il retombe sur <body> et on perd sa position dans la liste.
                focusQueueItem(container, Math.min(index, queue.length - 1));
                return;
            }
            // Alt + flèches : équivalent clavier du glisser-déposer. Alt et non les
            // flèches seules, qui pilotent déjà le volume et l'avance globalement.
            if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown') && div.draggable) {
                e.preventDefault();
                const to = index + (e.key === 'ArrowUp' ? -1 : 1);
                // On ne remonte pas au-dessus de la piste en cours : cette zone est
                // l'historique, et y déposer une piste "à venir" n'a pas de sens.
                if (to <= currentIndex || to >= queue.length) return;
                moveQueueItem(index, to);
                if (window.Alpine) Alpine.store('ui').showToast(T('toast_queue_reordered'), 'success');
                // updateQueueUI() a reconstruit la liste : le nœud qui avait le focus
                // n'existe plus, il faut le rendre à la ligne déplacée.
                focusQueueItem(container, to);
            }
        };
        const removeBtn = div.querySelector('.queue-item-remove');
        if (removeBtn) {
            removeBtn.onclick = (e) => {
                // Sans cette coupure, le clic remonterait au conteneur et lancerait
                // la piste qu'on vient de demander à retirer.
                e.stopPropagation();
                removeFromQueue(index);
            };
        }
        container.appendChild(div);
    });

    attachQueueDragHandlers(container);
}

// Redonne le focus à une ligne de file après une reconstruction de la liste.
// Sans ça, chaque déplacement au clavier renvoie le focus sur <body> et il faut
// retraverser toute la page à la tabulation pour déplacer la piste suivante.
function focusQueueItem(container, index) {
    if (!container || index < 0) return;
    const el = container.querySelector(`.queue-item[data-index="${index}"]`);
    if (el) el.focus();
}

// Glisser-déposer HTML5 natif (pas de bibliothèque tierce) : l'app n'a aucune
// dépendance JS hors Alpine, en ajouter une pour un seul écran serait
// disproportionné.
function attachQueueDragHandlers(container) {
    let dragFrom = null;

    container.querySelectorAll('.queue-item[draggable="true"]').forEach(item => {
        item.addEventListener('dragstart', (e) => {
            dragFrom = parseInt(item.dataset.index, 10);
            item.classList.add('dragging');
            // Firefox n'amorce pas de glisser sans données transférées.
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', String(dragFrom));
        });
        item.addEventListener('dragend', () => {
            item.classList.remove('dragging');
            container.querySelectorAll('.drag-over').forEach(el => el.classList.remove('drag-over'));
        });
        item.addEventListener('dragover', (e) => {
            // preventDefault est obligatoire : sans lui l'élément refuse le dépôt.
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            if (!item.classList.contains('dragging')) item.classList.add('drag-over');
        });
        item.addEventListener('dragleave', () => item.classList.remove('drag-over'));
        item.addEventListener('drop', (e) => {
            e.preventDefault();
            item.classList.remove('drag-over');
            const to = parseInt(item.dataset.index, 10);
            if (dragFrom === null || Number.isNaN(to)) return;
            moveQueueItem(dragFrom, to);
            dragFrom = null;
            if (window.Alpine) Alpine.store('ui').showToast(T('toast_queue_reordered'), 'success');
        });
    });
}

function updateQueueUI() {
    pmEach('queue-list', renderQueueListInto);
}

function playTrackById(id, autoPlay = true) {
    if (!currentPlaylistId) {
        originalQueue = [...CURRENT_VIEW_DATA];
        queue = isShuffle ? shuffleArray([...originalQueue]) : [...originalQueue];
        currentIndex = queue.findIndex(t => t.id == id);
    } else {
        let inPlaylistIndex = queue.findIndex(t => t.id == id);
        if (inPlaylistIndex === -1) {
            currentPlaylistId = null;
            return playTrackById(id, autoPlay);
        }
        currentIndex = inPlaylistIndex;
    }
    if (currentIndex === -1) currentIndex = 0;
    loadTrack(autoPlay);
}

async function playPlaylist(ids, pId = null) {
    const res = await fetch('api.php?action=get_playlist_tracks&q=' + ids);
    const data = await res.json();
    if(data.length > 0) {
        currentPlaylistId = pId;
        originalQueue = [...data];
        queue = isShuffle ? shuffleArray([...data]) : [...data];
        currentIndex = 0;
        loadTrack(true);
    } else if (window.Alpine) {
        Alpine.store('ui').showToast(T('toast_no_music'));
    } else {
        alert(T('toast_no_music'));
    }
}

// --- LECTURE DEPUIS LA VUE DÉTAIL D'UNE PLAYLIST (pas de lecture auto à l'ouverture) ---
async function openPlaylistDetail(id) {
    if (!window.Alpine) return;
    const store = Alpine.store('ui');
    const playlist = playlistById(id);
    if (!playlist) return;

    const canEdit = (playlist.creator_id == CURRENT_USER_ID) || IS_ADMIN;
    // Deux droits distincts : canEdit = disposer de la playlist (renommer, supprimer,
    // partager, inviter), canEditContent = modifier la liste des morceaux. Un
    // collaborateur a le second sans le premier.
    const canEditContent = canEdit || isCollabPlaylist(playlist);
    store.playlistDetail = {
        id: playlist.id,
        name: playlist.name,
        username: playlist.username,
        creator_id: playlist.creator_id,
        song_ids: playlist.song_ids,
        cover: playlist.cover,
        covers: playlistCovers(playlist),
        // Present uniquement pour ses propres playlists : index.php le met a null
        // pour celles des autres (voir le commentaire la-bas).
        share_token: playlist.share_token || null,
        visibility: playlistVisibility(playlist),
        canEdit: canEdit,
        canEditContent: canEditContent,
        tracks: [],
        loading: true
    };
    showSection('playlist-detail');

    renderPlaylistDetailTracks(true);

    try {
        const res = await fetch('api.php?action=get_playlist_tracks&q=' + playlist.song_ids);
        const data = await res.json();
        if (store.playlistDetail && store.playlistDetail.id == playlist.id) {
            store.playlistDetail.tracks = data;
            store.playlistDetail.loading = false;
            renderPlaylistDetailTracks(false);
        }
    } catch (e) {
        console.error(e);
        if (store.playlistDetail && store.playlistDetail.id == playlist.id) {
            store.playlistDetail.loading = false;
            renderPlaylistDetailTracks(false);
        }
    }
}

// Rend la liste du détail d'une playlist. En JS et non via un x-for Alpine : le
// glisser-déposer manipule le DOM directement, et un re-rendu réactif au milieu
// d'un glissement remplacerait les éléments en cours de déplacement.
function renderPlaylistDetailTracks(loading) {
    const container = document.getElementById('playlist-detail-list');
    if (!container || !window.Alpine) return;
    const pd = Alpine.store('ui').playlistDetail;
    if (!pd) return;

    container.innerHTML = '';

    if (loading) {
        // Squelettes plutôt qu'un « Chargement... » : la liste garde sa hauteur,
        // le contenu ne saute pas quand les vraies lignes arrivent.
        for (let i = 0; i < 5; i++) {
            const row = document.createElement('div');
            row.className = 'track-item';
            row.innerHTML = `
                <div class="skeleton" style="width:48px; height:48px; border-radius:var(--radius-sm);"></div>
                <div style="width:100%;">
                    <div class="skeleton skeleton-line" style="width:45%;"></div>
                    <div class="skeleton skeleton-line short"></div>
                </div>
                <div></div>`;
            container.appendChild(row);
        }
        return;
    }

    if (!pd.tracks.length) {
        container.innerHTML = emptyStateHTML('ico-playlist', T('playlist_empty'), pd.canEditContent ? T('pl_empty_hint') : '');
        return;
    }

    const frag = document.createDocumentFragment();
    pd.tracks.forEach((t, i) => {
        const row = buildTrackRowElement(t, () => playTrackInPlaylistDetail(t.id));
        if (pd.canEditContent) {
            const rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'track-row-btn';
            rm.title = rm.ariaLabel = T('pl_remove_track');
            rm.innerHTML = '<svg class="ico ico-sm" aria-hidden="true"><use href="#ico-close"></use></svg>';
            rm.onclick = () => removeTrackFromPlaylistDetail(t.id);
            row.querySelector('.track-row-actions').appendChild(rm);
            row.draggable = true;
            row.dataset.plIndex = String(i);
            // Poignée insérée en tête de ligne : signale que la ligne est
            // déplaçable, ce qu'un draggable seul ne montre pas.
            const handle = document.createElement('span');
            handle.className = 'queue-drag-handle playlist-drag-handle';
            handle.setAttribute('aria-hidden', 'true');
            handle.innerHTML = '<svg class="ico ico-sm"><use href="#ico-drag"></use></svg>';
            row.insertBefore(handle, row.firstChild);
        }
        frag.appendChild(row);
    });
    container.appendChild(frag);
    container.querySelectorAll('.marquee-wrap').forEach(applyMarqueeIfOverflowing);
    if (pd.canEditContent) attachPlaylistDragHandlers(container);
}

function attachPlaylistDragHandlers(container) {
    let dragFrom = null;

    container.querySelectorAll('.track-item[draggable="true"]').forEach(item => {
        item.addEventListener('dragstart', (e) => {
            dragFrom = parseInt(item.dataset.plIndex, 10);
            item.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', String(dragFrom));
        });
        item.addEventListener('dragend', () => {
            item.classList.remove('dragging');
            container.querySelectorAll('.drag-over').forEach(el => el.classList.remove('drag-over'));
        });
        item.addEventListener('dragover', (e) => {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            if (!item.classList.contains('dragging')) item.classList.add('drag-over');
        });
        item.addEventListener('dragleave', () => item.classList.remove('drag-over'));
        item.addEventListener('drop', (e) => {
            e.preventDefault();
            item.classList.remove('drag-over');
            const to = parseInt(item.dataset.plIndex, 10);
            if (dragFrom === null || Number.isNaN(to) || dragFrom === to) return;
            movePlaylistTrack(dragFrom, to);
            dragFrom = null;
        });
    });
}

// Déplace une piste puis persiste le nouvel ordre. L'affichage est mis à jour
// immédiatement (optimiste) : attendre l'aller-retour réseau donnerait
// l'impression que le glisser-déposer n'a pas fonctionné.
async function movePlaylistTrack(from, to) {
    if (!window.Alpine) return;
    const store = Alpine.store('ui');
    const pd = store.playlistDetail;
    if (!pd || !pd.canEditContent) return;

    const tracks = [...pd.tracks];
    if (from < 0 || to < 0 || from >= tracks.length || to >= tracks.length) return;
    const previous = [...tracks];
    const [moved] = tracks.splice(from, 1);
    tracks.splice(to, 0, moved);
    pd.tracks = tracks;
    const newIds = tracks.map(t => t.id).join(',');
    pd.song_ids = newIds;
    renderPlaylistDetailTracks(false);

    try {
        const fd = new FormData();
        fd.append('csrf_token', CSRF_TOKEN);
        fd.append('playlist_id', pd.id);
        fd.append('song_ids', newIds);
        const res = await fetch('api.php?action=playlist_reorder', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.status !== 'success') throw new Error(data.message || 'reorder failed');
        // Le cache client sert à rouvrir la playlist sans requête : sans cette
        // mise à jour, revenir dessus réafficherait l'ancien ordre.
        const cached = playlistById(pd.id);
        if (cached) cached.song_ids = newIds;
        store.showToast(T('toast_queue_reordered'), 'success');
    } catch (e) {
        // Échec serveur : on remet l'ordre précédent plutôt que de laisser
        // l'affichage mentir sur ce qui est réellement enregistré.
        pd.tracks = previous;
        pd.song_ids = previous.map(t => t.id).join(',');
        renderPlaylistDetailTracks(false);
        store.showToast(T('err_action_failed'), 'error');
    }
}

// --- RENOMMAGE SUR PLACE DU TITRE ---
function startPlaylistTitleEdit() {
    if (!window.Alpine) return;
    const store = Alpine.store('ui');
    if (!store.playlistDetail || !store.playlistDetail.canEdit) return;
    store.playlistTitleDraft = store.playlistDetail.name;
    store.playlistTitleEditing = true;
    // Le champ est masqué par x-show au moment de l'appel : focus() sur un élément
    // en display:none ne fait rien. Alpine.nextTick suffit — vérifié, le style
    // calculé est déjà appliqué dans ce callback.
    //
    // Surtout PAS de requestAnimationFrame ici : il est gelé dans un onglet en
    // arrière-plan ou masqué, et le champ ne recevrait alors jamais le focus.
    Alpine.nextTick(() => {
        const input = document.querySelector('.playlist-title-input');
        if (input) { input.focus(); input.select(); }
    });
}

function cancelPlaylistTitleEdit() {
    if (!window.Alpine) return;
    Alpine.store('ui').playlistTitleEditing = false;
}

async function savePlaylistTitleInline() {
    if (!window.Alpine) return;
    const store = Alpine.store('ui');
    if (!store.playlistTitleEditing) return; // le blur suit déjà un enregistrement par Entrée
    const pd = store.playlistDetail;
    const name = (store.playlistTitleDraft || '').trim();
    store.playlistTitleEditing = false;

    // Nom vide ou inchangé : rien à enregistrer, on ressort simplement du mode
    // édition (un nom vide rendrait la playlist introuvable dans les listes).
    if (!pd || !name || name === pd.name) return;

    const previousName = pd.name;
    pd.name = name;

    try {
        const fd = new FormData();
        fd.append('csrf_token', CSRF_TOKEN);
        fd.append('playlist_id', pd.id);
        fd.append('mode', 'rename');
        fd.append('new_name', name);
        const res = await fetch('api.php?action=playlist_mod', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.status !== 'success') throw new Error(data.message);
        const cached = playlistById(pd.id);
        if (cached) cached.name = name;
        // Le nouveau nom est déjà visible dans le titre : le toast confirme que
        // l'enregistrement serveur a bien eu lieu, d'où le nom repris en message.
        store.showToast(name, 'success');
    } catch (e) {
        pd.name = previousName;
        store.showToast(T('err_action_failed'), 'error');
    }
}

function shufflePlaylistDetail() {
    if (!window.Alpine) return;
    const pd = Alpine.store('ui').playlistDetail;
    if (!pd || !pd.tracks || !pd.tracks.length) return;
    currentPlaylistId = pd.id;
    originalQueue = [...pd.tracks];
    queue = shuffleArray([...pd.tracks]);
    currentIndex = 0;
    loadTrack(true);
}

// =============================================================================
// BIBLIOTHÈQUE DE PLAYLISTS
// =============================================================================
// Toutes les lectures et écritures passent par Alpine.store('ui').playlists, pour
// que la page Playlists, l'accueil et le détail se mettent à jour sans rechargement.

function playlistById(id) {
    return window.Alpine ? Alpine.store('ui').playlists.find(p => p.id == id) : null;
}

function isMyPlaylist(p) { return p.creator_id == CURRENT_USER_ID; }

function isCollabPlaylist(p) {
    return typeof MY_COLLAB_PLAYLISTS !== 'undefined' && MY_COLLAB_PLAYLISTS.includes(Number(p.id));
}

// Mes playlists / partagées avec moi (je peux en modifier le contenu) / publiques des autres.
// Un admin voit aussi en base les playlists privées des autres : elles ne sont listées nulle part.
function libraryPlaylists(tab) {
    const all = window.Alpine ? Alpine.store('ui').playlists : [];
    if (tab === 'mine') return all.filter(isMyPlaylist);
    if (tab === 'shared') return all.filter(p => !isMyPlaylist(p) && isCollabPlaylist(p));
    return all.filter(p => !isMyPlaylist(p) && !isCollabPlaylist(p) && !(parseInt(p.is_private) || 0));
}

// share_token n'est connu que pour ses propres playlists (null pour les autres).
function playlistVisibility(p) {
    if (!(parseInt(p.is_private) || 0)) return 'public';
    return p.share_token ? 'link' : 'private';
}

const VISIBILITY_ICON = { public: 'ico-globe', link: 'ico-link', private: 'ico-lock' };

// Pochette : l'image de la playlist, sinon une mosaïque des 4 premiers titres, sinon
// la pochette du premier. Tableau vide = pas d'image (le gabarit affiche une icône).
function playlistCovers(p) {
    if (p.cover) return ['covers/' + p.cover];
    const covers = [];
    for (const id of String(p.song_ids || '').split(',')) {
        const t = id && findTrackById(id);
        if (t && t.cover) covers.push('covers/' + t.cover);
        if (covers.length === 4) break;
    }
    return covers.length >= 4 ? covers : covers.slice(0, 1);
}

function playlistTrackCount(p) {
    return String(p.song_ids || '').split(',').filter(Boolean).length;
}

// Playlists où le compte peut ajouter un titre : les siennes et celles où il est invité.
function writablePlaylists() {
    return [...libraryPlaylists('mine'), ...libraryPlaylists('shared')];
}

// Sous-menu « Ajouter à une playlist » : rouvert au même endroit que le menu d'origine.
function openAddToPlaylistMenu(pos, trackId) {
    const items = writablePlaylists().map(p => ({
        icon: 'ico-playlist', label: p.name, action: () => addTrackToPlaylist(p.id, trackId),
    }));
    if (items.length) items.push({ separator: true });
    items.push({ icon: 'ico-plus', label: T('playlist_new_title'), action: () => createPlaylist(trackId) });
    // Différé : le clic qui a choisi l'entrée remonte encore jusqu'au document, dont
    // l'écouteur fermerait aussitôt ce nouveau menu.
    setTimeout(() => openContextMenu(pos, items), 0);
}

async function playlistModPost(playlistId, mode, trackId) {
    const fd = new FormData();
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('playlist_id', playlistId);
    fd.append('mode', mode);
    fd.append('track_id', trackId);
    const res = await fetch('api.php?action=playlist_mod', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.status !== 'success') throw new Error(data.message || 'playlist_mod');
}

async function addTrackToPlaylist(playlistId, trackId) {
    const store = Alpine.store('ui');
    const p = playlistById(playlistId);
    if (!p) return;
    const ids = String(p.song_ids || '').split(',').filter(Boolean);
    if (ids.includes(String(trackId))) { store.showToast(T('pl_already', { name: p.name })); return; }
    try {
        await playlistModPost(playlistId, 'add', trackId);
        p.song_ids = [...ids, String(trackId)].join(',');
        store.showToast(T('pl_added', { name: p.name }), 'success');
        if (store.playlistDetail && store.playlistDetail.id == playlistId) openPlaylistDetail(playlistId);
    } catch (e) {
        store.showToast(T('err_action_failed'), 'error');
    }
}

async function removeTrackFromPlaylistDetail(trackId) {
    const store = Alpine.store('ui');
    const pd = store.playlistDetail;
    if (!pd || !pd.canEditContent) return;
    try {
        await playlistModPost(pd.id, 'remove', trackId);
        pd.tracks = pd.tracks.filter(t => t.id != trackId);
        pd.song_ids = pd.tracks.map(t => t.id).join(',');
        const p = playlistById(pd.id);
        if (p) p.song_ids = String(p.song_ids || '').split(',').filter(id => id && id != trackId).join(',');
        renderPlaylistDetailTracks(false);
        store.showToast(T('pl_removed', { name: pd.name }), 'success');
    } catch (e) {
        store.showToast(T('err_action_failed'), 'error');
    }
}

// Nouvelle playlist : on ne demande que le nom (privée par défaut, comme sur YT Music) ;
// le reste se règle ensuite depuis la playlist. Avec trackId, le titre y est ajouté d'emblée.
function createPlaylist(trackId = null) {
    const store = Alpine.store('ui');
    store.promptAction(T('playlist_new_title'), '', async (name) => {
        try {
            const fd = new FormData();
            fd.append('csrf_token', CSRF_TOKEN);
            fd.append('playlist_name', name);
            fd.append('is_private', '1');
            if (trackId) fd.append('selected_songs[]', trackId);
            const res = await fetch('api.php?action=playlist_save', { method: 'POST', body: fd });
            const data = await res.json();
            if (data.status !== 'success' || !data.playlist_id) throw new Error(data.message);
            store.playlists.push({
                id: data.playlist_id, name, creator_id: CURRENT_USER_ID, username: CURRENT_USERNAME,
                song_ids: trackId ? String(trackId) : '', cover: null, is_private: 1, share_token: null,
            });
            store.showToast(T('pl_created', { name }), 'success');
            if (!trackId) openPlaylistDetail(data.playlist_id);
        } catch (e) {
            store.showToast(T('err_action_failed'), 'error');
        }
    });
}

async function setPlaylistVisibility(visibility) {
    const store = Alpine.store('ui');
    const pd = store.playlistDetail;
    if (!pd || !pd.canEdit) return;
    if (pd.visibility === visibility && (visibility === 'private' || pd.share_token)) return;
    try {
        const fd = new FormData();
        fd.append('csrf_token', CSRF_TOKEN);
        fd.append('playlist_id', pd.id);
        fd.append('visibility', visibility);
        const res = await fetch('api.php?action=playlist_visibility', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.status !== 'success') throw new Error(data.message);
        pd.share_token = data.token;
        pd.visibility = visibility;
        const p = playlistById(pd.id);
        if (p) { p.is_private = data.is_private; p.share_token = data.token; }
        store.showToast(T('vis_saved', { v: T('vis_' + visibility) }), 'success');
    } catch (e) {
        store.showToast(T('err_action_failed'), 'error');
    }
}

// Lien public (share.php) : lisible sans compte, contrairement au lien interne ?page=…
function playlistShareUrl(token) {
    return location.href.split('?')[0].replace(/[^/]*$/, '') + 'share.php?t=' + token;
}

function deletePlaylist(id) {
    const store = Alpine.store('ui');
    store.confirmAction(T('confirm_delete_playlist'), async () => {
        try {
            const fd = new FormData();
            fd.append('csrf_token', CSRF_TOKEN);
            fd.append('playlist_id', id);
            const res = await fetch('api.php?action=delete_playlist', { method: 'POST', body: fd });
            const data = await res.json();
            if (data.status !== 'success') throw new Error(data.message);
            store.playlists = store.playlists.filter(p => p.id != id);
            if (store.section === 'playlist-detail') showSection('playlists');
        } catch (e) {
            store.showToast(T('err_action_failed'), 'error');
        }
    });
}

// Menu ⋮ du détail : les actions rares, pour que la rangée de boutons tienne sur une ligne.
function openPlaylistDetailMenu(event) {
    const pd = Alpine.store('ui').playlistDetail;
    if (!pd) return;
    const items = [{ icon: 'ico-share', label: T('ctx_copy_link'), action: () => copyPlaylistLink(pd.id) }];
    if (pd.canEdit) {
        items.push({ icon: 'ico-artist', label: T('playlist_collab'), action: () => openPlaylistCollab() });
        items.push({ icon: 'ico-edit', label: T('btn_edit'), action: () => editPlaylistFromDetail() });
        items.push({ separator: true });
        items.push({ icon: 'ico-trash', label: T('btn_delete_short'), danger: true, action: () => deletePlaylist(pd.id) });
    }
    openContextMenu(event, items);
}

function playAllInPlaylistDetail() {
    if (!window.Alpine) return;
    const pd = Alpine.store('ui').playlistDetail;
    if (!pd) return;
    playPlaylist(pd.song_ids, pd.id);
}

function playTrackInPlaylistDetail(id) {
    if (!window.Alpine) return;
    const pd = Alpine.store('ui').playlistDetail;
    if (!pd || !pd.tracks || pd.tracks.length === 0) return;
    currentPlaylistId = pd.id;
    originalQueue = [...pd.tracks];
    queue = isShuffle ? shuffleArray([...pd.tracks]) : [...pd.tracks];
    currentIndex = queue.findIndex(t => t.id == id);
    if (currentIndex === -1) currentIndex = 0;
    loadTrack(true);
}

function backToPlaylists() {
    showSection('playlists');
}

function editPlaylistFromDetail() {
    if (!window.Alpine) return;
    const pd = Alpine.store('ui').playlistDetail;
    const playlist = pd && playlistById(pd.id);
    if (playlist) openEditModal(playlist);
}
