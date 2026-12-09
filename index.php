<?php
session_start();
require_once 'i18n.php';

// PURPLEMUSIC_DATA_DIR permet de stocker config.php/la base ailleurs que le code
// (utilisé par l'image Docker pour survivre aux mises à jour) — absent = comportement
// inchangé (tout reste dans le dossier de l'app, comme avant).
$dataDir = getenv('PURPLEMUSIC_DATA_DIR') ?: __DIR__;
if (!is_dir($dataDir)) @mkdir($dataDir, 0755, true);
$configFile = $dataDir . '/config.php';
$isInstalled = file_exists($configFile);

// Cache-busting pour app.js/style.css/alpine : sans ça, un CDN (Cloudflare, etc.) devant l'app
// continue de servir les anciens fichiers pendant toute sa durée de cache après une mise à jour
// (vécu en prod : app.js resté servi 4h après un déploiement, page cassée entre-temps). On réutilise
// le SHA baké au build (APP_COMMIT_SHA) qui change à chaque nouvelle image ; en dev local (absent),
// on retombe sur filemtime() de ce fichier.
// En dev (pas de SHA baké), filemtime(__FILE__) ne suivait QUE index.php : modifier
// un css/*.css ou un js/*.js ne changeait pas le jeton, le navigateur resservait sa
// version en cache et la modification semblait sans effet. On prend donc la date de
// modification la plus récente parmi les assets réellement servis.
$assetVersion = getenv('APP_COMMIT_SHA');
if (!$assetVersion) {
    $mtimes = [filemtime(__FILE__)];
    foreach (array_merge(glob(__DIR__ . '/css/*.css') ?: [], glob(__DIR__ . '/js/*.js') ?: []) as $assetPath) {
        $mtimes[] = filemtime($assetPath);
    }
    $assetVersion = (string) max($mtimes);
}

// --- 1. MODE INSTALLATION ---
if (!$isInstalled) {
    include 'install.php';
    exit;
}

// --- 2. CONFIGURATION ET BASE DE DONNÉES ---
require_once $configFile;
require_once 'functions.php';

try {
    $db = new PDO('sqlite:' . DB_NAME);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // --- MIGRATIONS AUTOMATIQUES (PAROLES / lrclib.net) ---
    // (miroir de la migration dans api.php, les deux scripts partagent music_app.db)
    $lyricsCols = $db->query("PRAGMA table_info(tracks)")->fetchAll(PDO::FETCH_ASSOC);
    $hasLyricsSynced = false;
    $hasLyricsPlain = false;
    $hasLyricsCheckedAt = false;
    foreach ($lyricsCols as $c) {
        if ($c['name'] === 'lyrics_synced') $hasLyricsSynced = true;
        if ($c['name'] === 'lyrics_plain') $hasLyricsPlain = true;
        if ($c['name'] === 'lyrics_checked_at') $hasLyricsCheckedAt = true;
    }
    if (!$hasLyricsSynced) $db->exec("ALTER TABLE tracks ADD COLUMN lyrics_synced TEXT");
    if (!$hasLyricsPlain) $db->exec("ALTER TABLE tracks ADD COLUMN lyrics_plain TEXT");
    if (!$hasLyricsCheckedAt) $db->exec("ALTER TABLE tracks ADD COLUMN lyrics_checked_at INTEGER");

    // --- MIGRATION AUTOMATIQUE (COVER PLAYLIST) ---
    // (miroir de la migration dans api.php, les deux scripts partagent music_app.db)
    $playlistCols = $db->query("PRAGMA table_info(playlists)")->fetchAll(PDO::FETCH_ASSOC);
    $hasPlaylistCover = false;
    foreach ($playlistCols as $c) {
        if ($c['name'] === 'cover') $hasPlaylistCover = true;
    }
    if (!$hasPlaylistCover) $db->exec("ALTER TABLE playlists ADD COLUMN cover TEXT");
    $hasPlaylistPrivate = false;
    foreach ($playlistCols as $c) {
        if ($c['name'] === 'is_private') $hasPlaylistPrivate = true;
    }
    if (!$hasPlaylistPrivate) $db->exec("ALTER TABLE playlists ADD COLUMN is_private INTEGER DEFAULT 0");

    // --- MIGRATION AUTOMATIQUE (ACCEPTATION DES CGU) ---
    // (miroir de la migration dans api.php, les deux scripts partagent music_app.db) -- NULL par défaut :
    // tout compte existant AVANT l'introduction des CGU se retrouve donc automatiquement "non accepté"
    // et devra les accepter pour continuer à utiliser le service, exactement comme un nouveau compte.
    $colsUsersTerms = $db->query("PRAGMA table_info(users)")->fetchAll(PDO::FETCH_ASSOC);
    $hasTermsAcceptedAt = false;
    foreach ($colsUsersTerms as $c) {
        if ($c['name'] === 'terms_accepted_at') $hasTermsAcceptedAt = true;
    }
    if (!$hasTermsAcceptedAt) $db->exec("ALTER TABLE users ADD COLUMN terms_accepted_at INTEGER DEFAULT NULL");

    // Likes + analytique d'écoute (miroir de la migration dans api.php, voir les commentaires là-bas).
    $db->exec("CREATE TABLE IF NOT EXISTS likes (user_id INTEGER NOT NULL, track_id INTEGER NOT NULL, created_at INTEGER, PRIMARY KEY (user_id, track_id))");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_likes_track ON likes(track_id)");
    $db->exec("CREATE TABLE IF NOT EXISTS listen_events (id INTEGER PRIMARY KEY AUTOINCREMENT, track_id INTEGER NOT NULL, user_id INTEGER NOT NULL, listened_seconds INTEGER DEFAULT 0, created_at INTEGER)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_listen_track ON listen_events(track_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_listen_user ON listen_events(user_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_listen_created ON listen_events(created_at)");

    // Migrations partagées avec api.php (voir migrations.php).
    require_once __DIR__ . '/migrations.php';
    purplemusic_migrate_albums($db);
    purplemusic_migrate_waveform($db);
    purplemusic_migrate_admin_log($db);
    purplemusic_migrate_playlist_share($db);
    purplemusic_migrate_public_profile($db);
    purplemusic_migrate_playlist_collab($db);
    purplemusic_migrate_push($db);
    purplemusic_migrate_perf($db);

    // Récupération des paramètres -- avant require_once 'auth.php' : le traitement de l'inscription
    // dans auth.php a besoin de $terms_enabled pour savoir si accept_terms doit être exigé.
    $settingsRaw = $db->query("SELECT * FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $site_name = $settingsRaw['site_name'] ?? 'Purple Music';

    $color_bg = $settingsRaw['color_bg'] ?? '#0f0c1d';
    $color_panel = $settingsRaw['color_panel'] ?? '#1b1429';
    $color_primary = $settingsRaw['color_primary'] ?? '#8e44ad';
    $color_accent = $settingsRaw['color_accent'] ?? '#bb86fc';
    $color_text = $settingsRaw['color_text'] ?? '#e0e0e0';
    $color_text_muted = $settingsRaw['color_text_muted'] ?? '#a196b4';
    $color_border = $settingsRaw['color_border'] ?? '#3d2b56';
    $color_search_bg = $settingsRaw['color_search_bg'] ?? '#241b36';
    $color_header_bg = $settingsRaw['color_header_bg'] ?? 'rgba(27, 20, 41, 0.85)';
    $color_player_bg = $settingsRaw['color_player_bg'] ?? 'rgba(30, 24, 45, 0.85)';
    $color_mob_nav_bg = $settingsRaw['color_mob_nav_bg'] ?? 'rgba(21, 16, 32, 0.95)';
    $color_fp_gradient_1 = $settingsRaw['color_fp_gradient_1'] ?? '#302b63';
    $color_fp_gradient_2 = $settingsRaw['color_fp_gradient_2'] ?? '#0f0c29';

    $default_cover = $settingsRaw['default_cover'] ?? 'default.png';
    $favicon_file = $settingsRaw['favicon'] ?? 'favicon.png';
    // Placeholder générique par défaut (template open source, voir cgu.php) : chaque instance
    // auto-hébergée renseigne son propre contact légal depuis le Panel Admin, jamais codé en dur.
    $legal_contact_email = $settingsRaw['legal_contact_email'] ?? '[email]';
    // CGU désactivées par défaut (fraîche installation open source) : un admin doit explicitement les
    // activer depuis le Panel Admin (onglet Conditions Générales) une fois son contact légal renseigné --
    // sinon tout resterait bloqué sur une instance qui n'a jamais configuré ses CGU.
    $terms_enabled = ($settingsRaw['terms_enabled'] ?? '0') === '1';

    // Gestion de l'authentification
    require_once 'auth.php';

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    $csrf_token = $_SESSION['csrf_token'];

    // CGU : bloque l'accès au reste de l'app (voir plus bas, juste avant le rendu) tant que
    // terms_accepted_at est NULL -- vrai pour tout compte existant avant l'ajout de cette colonne
    // (migration ci-dessus) et pour tout nouveau compte tant qu'il n'a pas coché la case d'acceptation
    // à l'inscription (voir auth.php). Sans objet du tout si $terms_enabled est faux : jamais de blocage
    // sur une instance qui n'a pas activé cette fonctionnalité.
    $terms_accepted = true;
    if ($terms_enabled && $user_id) {
        $stmtTerms = $db->prepare("SELECT terms_accepted_at FROM users WHERE id = ?");
        $stmtTerms->execute([$user_id]);
        $terms_accepted = (bool) $stmtTerms->fetchColumn();
    }

    $genresList = $db->query("SELECT name FROM genres ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
    if(empty($genresList)) {
        $genresList = ['Phonk/Funk', 'Rap', 'Pop', 'Rock', 'Electro', 'Hyperpop', 'Nightcore', 'Qualité inférieure', 'Autre'];
    }

    // Nombre de pistes par genre : affiché dans le Panel Admin à côté de chaque
    // genre. Supprimer ou fusionner sans savoir combien de morceaux sont
    // concernés revenait à agir à l'aveugle sur toute la bibliothèque.
    $genreCounts = [];
    if ($is_admin) {
        foreach ($db->query("SELECT COALESCE(NULLIF(genre, ''), 'Autre') AS g, COUNT(*) AS n FROM tracks GROUP BY g")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $genreCounts[$row['g']] = (int) $row['n'];
        }
    }

    // like_count : public. is_liked : propre à l'utilisateur connecté (contrairement à api.php?action=list,
    // qui reste anonyme -- ici la session PHP donne déjà l'identité, pas besoin d'un endpoint séparé
    // comme my_likes côté Android).
    //
    // Rien pour un visiteur non connecté : la page de connexion embarquait toute la bibliothèque
    // (paroles, pseudos des uploaders, playlists publiques) dans son HTML.
    $all_tracks = $all_playlists = [];
    if ($user_id) {
    $tracksStmt = $db->prepare(
        "SELECT tracks.*, users.username as uploader_name,
                (SELECT COUNT(*) FROM likes WHERE likes.track_id = tracks.id) as like_count,
                (SELECT COUNT(*) FROM likes WHERE likes.track_id = tracks.id AND likes.user_id = ?) as is_liked
         FROM tracks JOIN users ON tracks.uploader_id = users.id ORDER BY play_count DESC, id DESC"
    );
    $tracksStmt->execute([$user_id]);
    $all_tracks = $tracksStmt->fetchAll(PDO::FETCH_ASSOC);
    // Paroles, forme d'onde et volume sont lus par l'API à la demande (get_lyrics, waveform) :
    // les embarquer ici alourdissait chaque chargement de page pour rien. Retirés après coup
    // plutôt que listés dans le SELECT : certaines colonnes n'existent qu'après migration.
    foreach ($all_tracks as &$tr) {
        unset($tr['lyrics_synced'], $tr['lyrics_plain'], $tr['lyrics_checked_at'], $tr['waveform'], $tr['loudness'], $tr['peak_amp']);
    }
    unset($tr);
    // Playlists privées (is_private=1) : visibles seulement par leur créateur (ou un admin) -- jamais par
    // les autres utilisateurs, contrairement au comportement historique où toutes les playlists de tout
    // le monde étaient publiques par défaut (voir aussi la même règle dans api.php?action=playlists).
    if ($is_admin) {
        $all_playlists = $db->query("SELECT playlists.*, users.username FROM playlists JOIN users ON playlists.creator_id = users.id")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $playlistsStmt = $db->prepare("SELECT playlists.*, users.username FROM playlists JOIN users ON playlists.creator_id = users.id WHERE playlists.is_private = 0 OR playlists.creator_id = ? OR playlists.id IN (SELECT playlist_id FROM playlist_collaborators WHERE user_id = ?)");
        $playlistsStmt->execute([$user_id, $user_id]);
        $all_playlists = $playlistsStmt->fetchAll(PDO::FETCH_ASSOC);
    }
    } // $user_id

    // Le jeton de partage est un secret que SEUL le proprietaire doit pouvoir
    // rediffuser. Sans ce filtre, il partirait dans le HTML de tous les comptes qui
    // voient la playlist, et n'importe lequel pourrait re-partager un lien que le
    // proprietaire croyait avoir donne a une seule personne.
    //
    // Les admins ne font pas exception : ils peuvent deja creer ou revoquer un lien
    // par l'API si besoin, connaitre celui des autres en plus ne leur sert a rien.
    foreach ($all_playlists as &$plRow) {
        if ((int) $plRow['creator_id'] !== (int) $user_id) $plRow['share_token'] = null;
    }
    unset($plRow);

    // Playlists dont le compte courant est COLLABORATEUR (sans en etre le createur).
    // Envoye au client pour qu'il affiche les commandes d'edition de contenu au bon
    // endroit : sans cette liste, un collaborateur verrait une playlist en lecture
    // seule alors que le serveur accepterait ses modifications.
    $my_collab_playlists = [];
    if ($user_id) {
        $mc = $db->prepare("SELECT playlist_id FROM playlist_collaborators WHERE user_id = ?");
        $mc->execute([$user_id]);
        $my_collab_playlists = array_map('intval', $mc->fetchAll(PDO::FETCH_COLUMN));
    }

    // Visibilite du profil d'ecoute du compte courant. Lue ici pour que l'interrupteur
    // des Parametres affiche l'etat REEL au chargement, sans requete supplementaire.
    $profile_public = false;
    if ($user_id) {
        $pp = $db->prepare("SELECT profile_public FROM users WHERE id = ?");
        $pp->execute([$user_id]);
        $profile_public = (bool) $pp->fetchColumn();
    }

    // Liste des comptes, pour l'onglet "Utilisateurs" de l'Admin Panel (page dédiée, admin uniquement).
    $all_users = $is_admin ? $db->query("SELECT id, username, is_admin FROM users ORDER BY username COLLATE NOCASE ASC")->fetchAll(PDO::FETCH_ASSOC) : [];

    // Onglet initial de l'Admin Panel (préservé après un redirect POST/GET depuis une action de cette page, ex: ?admin_tab=users).
    $adminTabOptions = ['general', 'legal', 'theme', 'media', 'genres', 'albums', 'users', 'log', 'import'];
    $initialAdminTab = in_array($_GET['admin_tab'] ?? '', $adminTabOptions, true) ? $_GET['admin_tab'] : 'general';

} catch (Exception $e) { die(t('err_db_prefix') . $e->getMessage()); }
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($lang); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo htmlspecialchars($site_name); ?></title>
    <link rel="icon" href="<?php echo htmlspecialchars($favicon_file); ?>?v=<?php echo time(); ?>">
    <!-- PWA : manifeste généré (nom/couleurs/icône configurables par instance) +
         couleur de barre système sur mobile. -->
    <link rel="manifest" href="manifest.php">
    <meta name="theme-color" content="<?php echo htmlspecialchars($color_primary); ?>">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="<?php echo htmlspecialchars($favicon_file); ?>">
    <?php
    // style.css a été scindé en plusieurs fichiers (css/*.css) -- la cascade CSS ne dépend que de l'ordre
    // relatif des règles, préservé ici puisque les fichiers sont chargés dans le même ordre que l'original.
    // Préchargement de la police : sans lui, le navigateur ne découvre le woff2
    // qu'après avoir téléchargé ET analysé tokens.css, donc la page s'affiche un
    // instant en police système avant de basculer (font-display:swap). Seul le
    // sous-ensemble latin est préchargé -- latin-ext ne sert qu'à quelques
    // caractères et ne doit pas être payé par tout le monde.
    // crossorigin est OBLIGATOIRE même en même origine : une police est toujours
    // récupérée en mode CORS, et sans cet attribut le préchargement ne serait pas
    // réutilisé (le fichier serait téléchargé deux fois).
    ?>
    <link rel="preload" href="fonts/manrope-latin.woff2" as="font" type="font/woff2" crossorigin>
    <?php
    $appStyles = ['tokens', 'base', 'components', 'ui', 'player', 'responsive'];
    foreach ($appStyles as $s): ?>
    <link rel="stylesheet" href="css/<?php echo $s; ?>.css?v=<?php echo urlencode($assetVersion); ?>">
    <?php endforeach; ?>
    <style>
        /* Variables dynamiques injectées depuis la BDD */
        :root {
            --bg-dark: <?php echo $color_bg; ?>; 
            --bg-panel: <?php echo $color_panel; ?>; 
            --primary: <?php echo $color_primary; ?>; 
            --accent: <?php echo $color_accent; ?>; 
            --text: <?php echo $color_text; ?>; 
            --text-muted: <?php echo $color_text_muted; ?>;
            --border-color: <?php echo $color_border; ?>;
            --search-bg: <?php echo $color_search_bg; ?>;
            --header-bg: <?php echo $color_header_bg; ?>;
            --player-bg: <?php echo $color_player_bg; ?>;
            --mob-nav-bg: <?php echo $color_mob_nav_bg; ?>;
            --fp-gradient-1: <?php echo $color_fp_gradient_1; ?>;
            --fp-gradient-2: <?php echo $color_fp_gradient_2; ?>;
        }
    </style>
</head>
<body x-data>

<?php if (!$user_id): ?>
    <?php
        // Après un échec de soumission (identifiants invalides, mot de passe trop court, nom déjà pris...), on
        // rouvre la page sur le même mode (connexion/inscription) que la tentative, et on repré-remplit le nom
        // d'utilisateur (jamais le mot de passe) — sinon l'utilisateur perd tout son contexte à chaque rechargement.
        $authInitialMode = (isset($error) && isset($_POST['register'])) ? 'register' : 'login';
        $authPrefillUsername = (isset($error) && isset($_POST['username'])) ? (string)$_POST['username'] : '';
    ?>
    <div class="auth-page" x-data="authForm('<?php echo $authInitialMode; ?>', '<?php echo htmlspecialchars(addslashes($authPrefillUsername)); ?>')">
        <div class="logo" style="font-size:3em; text-align:center; margin-bottom:8px;"><?php echo htmlspecialchars($site_name); ?></div>
        <p class="auth-subtitle"><?php echo t('login_page_subtitle'); ?></p>

        <div class="auth-card">
            <!-- Bascule connexion / inscription : deux onglets clairement distincts (même langage visuel pilule
                 que .settings-tabs), plutôt que l'ancien second bouton "Créer un compte" en bas de formulaire
                 qui se confondait facilement avec un simple bouton secondaire. -->
            <div class="settings-tabs auth-mode-tabs">
                <button type="button" class="settings-tab-btn" :class="{ active: mode === 'login' }" @click="switchMode('login')"><?php echo t('login_btn'); ?></button>
                <button type="button" class="settings-tab-btn" :class="{ active: mode === 'register' }" @click="switchMode('register')"><?php echo t('login_register_btn'); ?></button>
            </div>

            <?php if (isset($error)): ?>
                <p class="auth-server-error" x-show="showServerError" x-cloak><?php echo $error; ?></p>
            <?php endif; ?>

            <form method="post" @submit="onSubmit($event)">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <input type="text" name="username" x-model="username" placeholder="<?php echo htmlspecialchars(t('login_username_placeholder')); ?>" autocomplete="username" required>
                <input type="password" name="password" x-model="password" placeholder="<?php echo htmlspecialchars(t('login_password_placeholder')); ?>" :autocomplete="mode === 'login' ? 'current-password' : 'new-password'" required>
                <!-- Champ de confirmation : uniquement en mode inscription (absent du mode connexion, qui n'a jamais
                     besoin de le poser). :required suit x-show pour ne pas bloquer la validation native HTML quand
                     le champ est masqué. -->
                <div x-show="mode === 'register'" x-cloak>
                    <input type="password" name="confirm_password" x-model="confirmPassword" placeholder="<?php echo htmlspecialchars(t('login_confirm_password_placeholder')); ?>" autocomplete="new-password" :required="mode === 'register'">
                    <?php if ($terms_enabled): ?>
                    <label class="auth-terms-check">
                        <input type="checkbox" name="accept_terms" value="1" x-model="acceptTerms" :required="mode === 'register'">
                        <span><?php echo t('login_accept_terms_html'); ?></span>
                    </label>
                    <?php endif; ?>
                </div>
                <p x-show="clientError" x-cloak class="auth-client-error" x-text="clientError"></p>
                <button type="submit" :name="mode" class="btn btn-primary auth-submit-btn" x-text="mode === 'login' ? T('login_btn') : T('login_register_btn')"><?php echo $authInitialMode === 'login' ? t('login_btn') : t('login_register_btn'); ?></button>
            </form>
        </div>

        <?php if ($terms_enabled): ?>
        <p class="auth-terms-footer"><?php echo t('login_terms_footer_html'); ?></p>
        <?php endif; ?>
    </div>
<?php else: ?>

<?php if (!$terms_accepted): ?>
    <?php include __DIR__ . '/templates/terms-gate.php'; ?>
<?php else: ?>

<?php include __DIR__ . '/templates/icons.php'; ?>

    <!-- Liseré de progression des changements de section / chargements réseau. -->
    <div id="nav-progress" aria-hidden="true"></div>

    <!-- En-tête mobile uniquement (sous 900px) : la navigation passe par la barre
         d'onglets du bas, cet en-tête ne porte plus que l'identité et les réglages. -->
    <header class="mobile-header">
        <div class="logo"><?php echo htmlspecialchars($site_name); ?></div>
        <div class="mobile-header-actions">
            <?php if ($is_admin): ?>
            <button class="mobile-settings-btn mobile-admin-btn" onclick="showSection('admin')" aria-label="<?php echo htmlspecialchars(t('nav_admin_panel')); ?>">
                <svg class="ico" aria-hidden="true"><use href="#ico-stats"></use></svg>
            </button>
            <?php endif; ?>
            <button class="mobile-settings-btn" onclick="openModal('settingsModal')" aria-label="<?php echo htmlspecialchars(t('btn_settings')); ?>">
                <svg class="ico" aria-hidden="true"><use href="#ico-admin"></use></svg>
            </button>
        </div>
    </header>

<?php include __DIR__ . '/templates/panels.php'; ?>

    <div class="app-shell">
<?php include __DIR__ . '/templates/sidebar.php'; ?>
        <div class="app-main">
<?php include __DIR__ . '/templates/topbar.php'; ?>
            <div class="app-content">
<?php include __DIR__ . '/templates/home.php'; ?>
<?php include __DIR__ . '/templates/entities.php'; ?>
<?php include __DIR__ . '/templates/playlists.php'; ?>
<?php include __DIR__ . '/templates/admin.php'; ?>
            </div>
        </div>
    </div>

    <!-- Barre d'onglets mobile : 5 entrées maximum (au-delà, les libellés se
         tronquent et les cibles tactiles passent sous 44px). Artistes remplace
         l'ancienne entrée Admin, désormais accessible depuis l'en-tête mobile —
         un admin navigue dans sa bibliothèque bien plus souvent qu'il n'ouvre
         le panneau de configuration. -->
    <nav id="mobile-bottom-nav" aria-label="<?php echo htmlspecialchars(t('sidebar_browse')); ?>">
        <button class="mob-nav-item active" id="mob-nav-accueil" onclick="showSection('accueil')">
            <svg class="ico" aria-hidden="true"><use href="#ico-library"></use></svg><?php echo t('mob_nav_library'); ?>
        </button>
        <button class="mob-nav-item" id="mob-nav-artists-page" onclick="showArtistsIndex()">
            <svg class="ico" aria-hidden="true"><use href="#ico-artist"></use></svg><?php echo t('nav_artists'); ?>
        </button>
        <button class="mob-nav-item" id="mob-nav-playlists" onclick="showSection('playlists')">
            <svg class="ico" aria-hidden="true"><use href="#ico-playlist"></use></svg><?php echo t('mob_nav_mixes'); ?>
        </button>
        <button class="mob-nav-item" onclick="toggleQueue()">
            <svg class="ico" aria-hidden="true"><use href="#ico-queue"></use></svg><?php echo t('btn_queue'); ?>
        </button>
        <button class="mob-nav-item" onclick="openModal('uploadModal')">
            <svg class="ico" aria-hidden="true"><use href="#ico-upload"></use></svg><?php echo t('btn_upload'); ?>
        </button>
    </nav>

<?php include __DIR__ . '/templates/modal-settings.php'; ?>

<?php include __DIR__ . '/templates/modals.php'; ?>
<?php include __DIR__ . '/templates/chrome.php'; ?>

<?php endif; // $terms_accepted ?>

<?php endif; // $user_id ?>

<?php include __DIR__ . '/templates/scripts.php'; ?>
    <?php
    // app.js a été scindé en plusieurs fichiers (js/*.js), chargés dans le MÊME ordre que le fichier
    // d'origine -- "defer" garantit une exécution dans l'ordre du DOM, donc ceci équivaut exactement à
    // l'ancien fichier unique concaténé. Pas de modules ES ici : Alpine.js et les onclick="..." inline
    // référencent des fonctions dans le scope global, ce que type="module" casserait.
    $appScripts = ['core', 'theme', 'player-controls', 'library', 'player-ui', 'playback', 'ui-modals', 'discovery', 'stats', 'shortcuts', 'admin-albums', 'admin-log', 'admin-import', 'playlist-generate', 'offline', 'push', 'waveform', 'audio-effects', 'crossfade'];
    foreach ($appScripts as $s): ?>
    <script defer src="js/<?php echo $s; ?>.js?v=<?php echo urlencode($assetVersion); ?>"></script>
    <?php endforeach; ?>
    <script defer src="vendor/alpine.min.js"></script>
</body>
</html>
