    <!-- Suggestions de genres, partagees par les formulaires d'import et d'edition.
         Un <datalist> propose les genres existants sans jamais empecher d'en saisir
         un nouveau — contrairement au <select> qu'il remplace. -->
    <datalist id="genre-suggestions">
        <?php foreach($genresList as $g): ?>
            <option value="<?php echo htmlspecialchars($g); ?>"></option>
        <?php endforeach; ?>
    </datalist>

    <!-- Aide des raccourcis clavier (touche « ? » ou icône de la barre supérieure).
         Les touches sont listées ici et non dans un fichier d'aide séparé : la table
         reste à côté du code qui les gère (js/shortcuts.js). -->
    <div id="shortcutsModal" class="modal" x-show="$store.ui.activeModal === 'shortcutsModal'" x-transition.opacity.duration.200ms x-cloak
         @click.self="$store.ui.closeModal('shortcutsModal')" @keydown.escape.window="$store.ui.closeModal('shortcutsModal')">
        <div class="modal-content" x-show="$store.ui.activeModal === 'shortcutsModal'" x-transition.duration.200ms style="max-width:480px;">
            <h2 style="margin-top:0;"><?php echo t('shortcuts_title'); ?></h2>
            <div class="shortcut-list">
                <?php
                // [libellé, touches] — l'ordre suit la fréquence d'usage attendue.
                $shortcuts = [
                    [t('shortcut_playpause'), ['Espace', 'K']],
                    [t('shortcut_next'), ['N']],
                    [t('shortcut_prev'), ['P']],
                    [t('shortcut_seek'), ['←', '→']],
                    [t('shortcut_volume'), ['↑', '↓']],
                    [t('shortcut_mute'), ['M']],
                    [t('shortcut_shuffle'), ['S']],
                    [t('shortcut_loop'), ['R']],
                    [t('shortcut_search'), ['/', 'Ctrl+K']],
                    [t('shortcut_close'), ['Echap']],
                    [t('shortcut_queue_move'), ['Alt+↑', 'Alt+↓']],
                    [t('shortcut_queue_remove'), ['Suppr']],
                    [t('shortcut_help'), ['?']],
                ];
                foreach ($shortcuts as [$label, $keys]): ?>
                <div class="shortcut-row">
                    <span><?php echo htmlspecialchars($label); ?></span>
                    <span class="shortcut-keys">
                        <?php foreach ($keys as $k): ?><kbd><?php echo htmlspecialchars($k); ?></kbd><?php endforeach; ?>
                    </span>
                </div>
                <?php endforeach; ?>
            </div>
            <button type="button" class="btn btn-primary" style="width:100%; justify-content:center; margin-top:20px;" onclick="closeModal('shortcutsModal')"><?php echo t('btn_close'); ?></button>
        </div>
    </div>





    <?php /* Collaborateurs d'une playlist. Un collaborateur ajoute et retire des
             morceaux ; il ne renomme pas, ne supprime pas et n'invite personne. La
             modale le dit, parce que "collaborer" ne veut pas dire la meme chose
             partout. */ ?>
    <div id="playlistCollabModal" class="modal" x-show="$store.ui.activeModal === 'playlistCollabModal'" x-transition.opacity.duration.200ms x-cloak
         @click.self="$store.ui.closeModal('playlistCollabModal')" @keydown.escape.window="$store.ui.closeModal('playlistCollabModal')">
        <div class="modal-content" x-show="$store.ui.activeModal === 'playlistCollabModal'" x-transition.duration.200ms style="max-width:520px;" x-data="playlistCollabForm">
            <h2 style="margin-top:0;"><?php echo t('playlist_collab_title'); ?></h2>
            <p style="color:var(--text-muted); font-size:0.9em;"><?php echo t('playlist_collab_intro'); ?></p>

            <template x-if="loading">
                <p style="color:var(--text-muted);"><?php echo t('search_loading'); ?></p>
            </template>

            <template x-if="!loading">
                <div>
                    <template x-if="collaborators.length === 0">
                        <p style="color:var(--text-muted); font-size:0.9em;"><?php echo t('playlist_collab_none'); ?></p>
                    </template>

                    <div class="adm-album-list" x-show="collaborators.length > 0">
                        <template x-for="c in collaborators" :key="c.id">
                            <div class="adm-genre-item">
                                <span class="profile-avatar" style="width:32px; height:32px; font-size:0.9em;" aria-hidden="true"
                                      x-text="(c.username || '?').charAt(0).toUpperCase()"></span>
                                <span class="adm-genre-name" x-text="c.username"></span>
                                <span class="adm-genre-actions">
                                    <button type="button" class="track-row-btn danger" :title="T('btn_delete_short')" @click="remove(c.id)">
                                        <svg class="ico ico-sm" aria-hidden="true"><use href="#ico-close"></use></svg>
                                    </button>
                                </span>
                            </div>
                        </template>
                    </div>

                    <div class="adm-assign-actions" style="margin-top:16px;">
                        <select x-model="pick" style="flex:1; min-width:180px;">
                            <option value="">— <?php echo t('playlist_collab_pick'); ?> —</option>
                            <template x-for="u in candidates" :key="u.id">
                                <option :value="u.id" x-text="u.username"></option>
                            </template>
                        </select>
                        <button type="button" class="btn btn-primary" :disabled="!pick || busy" @click="add()"><?php echo t('playlist_collab_add'); ?></button>
                    </div>
                </div>
            </template>

            <button type="button" class="btn btn-outline" style="width:100%; justify-content:center; margin-top:16px;"
                    @click="$store.ui.closeModal('playlistCollabModal')"><?php echo t('btn_close'); ?></button>
        </div>
    </div>

    <?php /* Profil d'ecoute public d'un autre compte. Ce que quelqu'un ecoute est une
             donnee personnelle : rien ne s'affiche ici tant que la personne n'a pas
             active son profil elle-meme, et le serveur le reverifie a chaque lecture. */ ?>
    <div id="publicProfileModal" class="modal" x-show="$store.ui.activeModal === 'publicProfileModal'" x-transition.opacity.duration.200ms x-cloak
         @click.self="$store.ui.closeModal('publicProfileModal')" @keydown.escape.window="$store.ui.closeModal('publicProfileModal')">
        <div class="modal-content" x-show="$store.ui.activeModal === 'publicProfileModal'" x-transition.duration.200ms style="max-width:540px;">
            <template x-if="$store.ui.publicProfile && $store.ui.publicProfile.loading">
                <p style="color:var(--text-muted);"><?php echo t('search_loading'); ?></p>
            </template>

            <template x-if="$store.ui.publicProfile && $store.ui.publicProfile.error">
                <p style="color:var(--text-muted);" x-text="$store.ui.publicProfile.error"></p>
            </template>

            <template x-if="$store.ui.publicProfile && $store.ui.publicProfile.user">
                <div>
                    <div class="profile-head">
                        <span class="profile-avatar profile-avatar-lg" aria-hidden="true"
                              x-text="($store.ui.publicProfile.user.username || '?').charAt(0).toUpperCase()"></span>
                        <div>
                            <h2 style="margin:0;" x-text="$store.ui.publicProfile.user.username"></h2>
                            <p class="share-sub" style="margin:4px 0 0; color:var(--text-muted); font-size:0.85em;"
                               x-text="T('profiles_window')"></p>
                        </div>
                    </div>

                    <div class="stat-grid" style="margin-top:18px;">
                        <div class="stat-tile">
                            <div class="stat-tile-value" x-text="$store.ui.publicProfile.totals.plays"></div>
                            <div class="stat-tile-label"><?php echo t('stats_total_plays'); ?></div>
                        </div>
                        <div class="stat-tile">
                            <div class="stat-tile-value" x-text="$store.ui.publicProfile.totals.distinct_tracks"></div>
                            <div class="stat-tile-label"><?php echo t('stats_distinct'); ?></div>
                        </div>
                    </div>

                    <template x-if="$store.ui.publicProfile.topTracks.length">
                        <section style="margin-top:18px;">
                            <h3 class="home-row-title"><?php echo t('profiles_top_tracks'); ?></h3>
                            <div class="rank-list">
                                <template x-for="(t, i) in $store.ui.publicProfile.topTracks" :key="t.id">
                                    <div class="rank-row" style="cursor:default;">
                                        <span class="rank-index tabular" x-text="i + 1"></span>
                                        <img class="rank-cover" :src="'covers/' + (t.cover || 'default.png')" alt="" loading="lazy" onerror="this.src='covers/default.png'">
                                        <span class="rank-body">
                                            <span class="rank-title" x-text="t.title"></span>
                                            <span class="rank-sub" x-text="t.artist"></span>
                                        </span>
                                        <span class="rank-count tabular" x-text="T('stats_plays_count', { n: t.plays })"></span>
                                    </div>
                                </template>
                            </div>
                        </section>
                    </template>

                    <template x-if="$store.ui.publicProfile.topArtists.length">
                        <section style="margin-top:18px;">
                            <h3 class="home-row-title"><?php echo t('profiles_top_artists'); ?></h3>
                            <div class="rank-list">
                                <template x-for="(a, i) in $store.ui.publicProfile.topArtists" :key="a.name">
                                    <div class="rank-row" style="cursor:default;">
                                        <span class="rank-index tabular" x-text="i + 1"></span>
                                        <span class="rank-body"><span class="rank-title" x-text="a.name"></span></span>
                                        <span class="rank-count tabular" x-text="T('stats_plays_count', { n: a.plays })"></span>
                                    </div>
                                </template>
                            </div>
                        </section>
                    </template>
                </div>
            </template>

            <button type="button" class="btn btn-outline" style="width:100%; justify-content:center; margin-top:20px;"
                    @click="$store.ui.closeModal('publicProfileModal')"><?php echo t('btn_close'); ?></button>
        </div>
    </div>

    <?php /* Generation d'une playlist par filtre. Le nombre de correspondances est
             annonce AVANT la creation : creer puis constater qu'on a 3000 titres (ou
             zero) est desagreable a defaire. */ ?>
    <div id="playlistGenerateModal" class="modal" x-show="$store.ui.activeModal === 'playlistGenerateModal'" x-transition.opacity.duration.200ms x-cloak
         @click.self="$store.ui.closeModal('playlistGenerateModal')" @keydown.escape.window="$store.ui.closeModal('playlistGenerateModal')">
        <div class="modal-content" x-show="$store.ui.activeModal === 'playlistGenerateModal'" x-transition.duration.200ms style="max-width:560px;" x-data="playlistGenerateForm">
            <h2 style="margin-top:0;"><?php echo t('playlist_gen_title'); ?></h2>
            <p style="color:var(--text-muted); font-size:0.9em;"><?php echo t('playlist_gen_intro'); ?></p>

            <label><?php echo t('playlist_gen_name'); ?></label>
            <input type="text" x-model="name" maxlength="100" placeholder="<?php echo htmlspecialchars(t('playlist_gen_name_placeholder')); ?>">

            <div class="gen-grid">
                <div>
                    <label><?php echo t('playlist_gen_genre'); ?></label>
                    <input type="text" x-model="genre" @input="schedulePreview()" list="gen-genre-list" placeholder="<?php echo htmlspecialchars(t('playlist_gen_any')); ?>">
                    <datalist id="gen-genre-list">
                        <template x-for="g in genreSuggestions" :key="g"><option :value="g"></option></template>
                    </datalist>
                </div>
                <div>
                    <label><?php echo t('playlist_gen_artist'); ?></label>
                    <input type="text" x-model="artist" @input="schedulePreview()" placeholder="<?php echo htmlspecialchars(t('playlist_gen_any')); ?>">
                </div>
                <div>
                    <label><?php echo t('playlist_gen_added'); ?></label>
                    <select x-model="days" @change="preview()">
                        <option value="0"><?php echo t('playlist_gen_any_time'); ?></option>
                        <option value="7"><?php echo t('playlist_gen_days', ['n' => 7]); ?></option>
                        <option value="30"><?php echo t('playlist_gen_days', ['n' => 30]); ?></option>
                        <option value="90"><?php echo t('playlist_gen_days', ['n' => 90]); ?></option>
                        <option value="365"><?php echo t('playlist_gen_days', ['n' => 365]); ?></option>
                    </select>
                </div>
                <div>
                    <label><?php echo t('playlist_gen_min_plays'); ?></label>
                    <select x-model="minPlays" @change="preview()">
                        <option value="0"><?php echo t('playlist_gen_any'); ?></option>
                        <option value="1">1+</option>
                        <option value="10">10+</option>
                        <option value="50">50+</option>
                        <option value="100">100+</option>
                    </select>
                </div>
                <div>
                    <label><?php echo t('playlist_gen_sort'); ?></label>
                    <select x-model="sort">
                        <option value="recent"><?php echo t('sort_recent'); ?></option>
                        <option value="oldest"><?php echo t('sort_oldest'); ?></option>
                        <option value="popular"><?php echo t('sort_popular'); ?></option>
                        <option value="alpha"><?php echo t('sort_alpha_asc'); ?></option>
                        <option value="random"><?php echo t('playlist_gen_random'); ?></option>
                    </select>
                </div>
                <div>
                    <label><?php echo t('playlist_gen_limit'); ?></label>
                    <select x-model="limit" @change="preview()">
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                        <option value="250">250</option>
                        <option value="500">500</option>
                    </select>
                </div>
            </div>

            <label class="gen-check">
                <input type="checkbox" x-model="likedOnly" @change="preview()">
                <span><?php echo t('playlist_gen_liked_only'); ?></span>
            </label>
            <label class="gen-check">
                <input type="checkbox" x-model="isPrivate">
                <span><?php echo t('playlist_private_label'); ?></span>
            </label>

            <p class="gen-count">
                <span x-show="previewing"><?php echo t('search_loading'); ?></span>
                <span x-show="!previewing && count !== null" x-text="T('playlist_gen_match', { n: count })"></span>
            </p>

            <div style="display:flex; gap:12px; margin-top:6px;">
                <button type="button" class="btn btn-outline" style="flex:1; justify-content:center;" @click="$store.ui.closeModal('playlistGenerateModal')"><?php echo t('btn_cancel'); ?></button>
                <button type="button" class="btn btn-primary" style="flex:1; justify-content:center;" :disabled="creating || !count" @click="create()"><?php echo t('playlist_gen_create'); ?></button>
            </div>
        </div>
    </div>

    <?php /* Partage d'une playlist : la visibilité en trois choix, chacun avec sa
             conséquence en une phrase, puis le lien quand il existe. C'est le seul
             endroit de l'app qui rend quelque chose lisible sans compte : ça se dit
             avant le clic. */ ?>
    <div id="playlistShareModal" class="modal" x-show="$store.ui.activeModal === 'playlistShareModal'" x-transition.opacity.duration.200ms x-cloak
         @click.self="$store.ui.closeModal('playlistShareModal')" @keydown.escape.window="$store.ui.closeModal('playlistShareModal')">
        <div class="modal-content" x-show="$store.ui.activeModal === 'playlistShareModal'" x-transition.duration.200ms style="max-width:520px;">
            <h2 style="margin-top:0;"><?php echo t('playlist_share_title'); ?></h2>
            <template x-if="$store.ui.playlistDetail">
                <div>
                    <div class="vis-options" role="radiogroup" aria-label="<?php echo htmlspecialchars(t('playlist_share_title')); ?>">
                        <?php foreach (['public', 'link', 'private'] as $v): ?>
                            <label class="vis-option" :class="{ active: $store.ui.playlistDetail.visibility === '<?php echo $v; ?>' }">
                                <input type="radio" name="pl-visibility" value="<?php echo $v; ?>"
                                       :checked="$store.ui.playlistDetail.visibility === '<?php echo $v; ?>'"
                                       @change="setPlaylistVisibility('<?php echo $v; ?>')">
                                <svg class="ico" aria-hidden="true"><use href="#<?php echo ['public' => 'ico-globe', 'link' => 'ico-link', 'private' => 'ico-lock'][$v]; ?>"></use></svg>
                                <span class="vis-option-text">
                                    <span class="vis-option-label"><?php echo t('vis_' . $v); ?></span>
                                    <span class="vis-option-hint"><?php echo t('vis_' . $v . '_hint'); ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <template x-if="$store.ui.playlistDetail.share_token">
                        <div class="share-link-row">
                            <input type="text" readonly class="share-link-input"
                                   :value="playlistShareUrl($store.ui.playlistDetail.share_token)" @focus="$event.target.select()">
                            <button type="button" class="btn btn-primary" @click="copyToClipboard(playlistShareUrl($store.ui.playlistDetail.share_token))"><?php echo t('pl_copy_link'); ?></button>
                        </div>
                    </template>
                    <?php /* Playlist publique d'avant cette version : pas encore de lien. */ ?>
                    <template x-if="!$store.ui.playlistDetail.share_token && $store.ui.playlistDetail.visibility === 'public'">
                        <button type="button" class="btn btn-outline share-link-row" @click="setPlaylistVisibility('public')"><?php echo t('playlist_share_create'); ?></button>
                    </template>
                </div>
            </template>

            <button type="button" class="btn btn-outline" style="width:100%; justify-content:center; margin-top:16px;" @click="$store.ui.closeModal('playlistShareModal')"><?php echo t('btn_close'); ?></button>
        </div>
    </div>

    <!-- Révélation du mot de passe temporaire généré par un admin (Admin Panel > Utilisateurs > Réinitialiser).
         Reste affiché jusqu'à fermeture manuelle (pas de toast auto-dismiss) pour laisser le temps de le copier. -->
    <div id="adminResetPasswordModal" class="modal" x-show="$store.ui.activeModal === 'adminResetPasswordModal'" x-transition.opacity.duration.200ms x-cloak @click.self="$store.ui.closeModal('adminResetPasswordModal')"><div class="modal-content" x-show="$store.ui.activeModal === 'adminResetPasswordModal'" x-transition.duration.200ms style="max-width:420px;">
        <h2 style="margin-top:0;"><?php echo t('admin_users_reset_password_title'); ?></h2>
        <p style="color:var(--text-muted); font-size:0.9em; margin-bottom:15px;" x-text="T('admin_users_reset_password_intro', { username: $store.ui.adminGeneratedPassword.username })"></p>
        <input type="text" readonly x-model="$store.ui.adminGeneratedPassword.password" onclick="this.select()" style="font-family:monospace; font-weight:700; text-align:center; letter-spacing:1px; margin-bottom:0;">
        <div style="display:flex; gap:15px; margin-top:20px;">
            <button type="button" class="btn btn-outline" style="flex:1; justify-content:center;" onclick="copyAdminGeneratedPassword()"><?php echo t('admin_users_copy_password'); ?></button>
            <button type="button" class="btn btn-primary" style="flex:1; justify-content:center;" onclick="closeModal('adminResetPasswordModal')"><?php echo t('btn_close'); ?></button>
        </div>
    </div></div>

    <!-- Popup de mise à jour (admin uniquement) : ouverte automatiquement par $store.ui.checkForUpdate()
         (voir app.js init()) quand une nouvelle version est détectée. Deux états selon que Watchtower est
         configuré côté serveur (bouton "Mettre à jour") ou non (install docker-compose sans sidecar /
         install "docker run" simple -> instructions manuelles, voir DOCKER.md/README.md). -->
    <?php if ($is_admin): ?>
    <div id="updateAvailableModal" class="modal" x-show="$store.ui.activeModal === 'updateAvailableModal'" x-transition.opacity.duration.200ms x-cloak @click.self="$store.ui.dismissUpdateNotice()"><div class="modal-content" x-show="$store.ui.activeModal === 'updateAvailableModal'" x-transition.duration.200ms style="max-width:480px;">
        <h2 style="margin-top:0;"><?php echo t('update_available_title'); ?></h2>

        <template x-if="$store.ui.updateTriggerState !== 'updating'">
            <div>
                <p style="color:var(--text-muted); font-size:0.9em; margin-bottom:15px;"><?php echo t('update_available_message'); ?></p>

                <template x-if="$store.ui.updateCheck.watchtowerConfigured">
                    <button type="button" class="btn btn-primary" style="width:100%; justify-content:center; margin-bottom:12px;" :disabled="$store.ui.updateTriggering" @click="$store.ui.triggerUpdate()">
                        <span x-show="!$store.ui.updateTriggering"><?php echo t('btn_update_now'); ?></span>
                        <span x-show="$store.ui.updateTriggering" x-cloak><?php echo t('update_triggering'); ?></span>
                    </button>
                </template>
                <template x-if="!$store.ui.updateCheck.watchtowerConfigured">
                    <div>
                        <p style="color:var(--text-muted); font-size:0.85em; margin-bottom:8px;"><?php echo t('update_manual_intro'); ?></p>
                        <code style="display:block; background:var(--bg-dark); border:1px solid var(--border-color); border-radius:10px; padding:10px 14px; font-size:0.8em; margin-bottom:10px; white-space:pre-wrap; word-break:break-all;">docker compose pull && docker compose up -d</code>
                        <p style="color:var(--text-muted); font-size:0.75em; margin-bottom:8px;"><?php echo t('update_manual_or_run'); ?></p>
                        <code style="display:block; background:var(--bg-dark); border:1px solid var(--border-color); border-radius:10px; padding:10px 14px; font-size:0.8em; white-space:pre-wrap; word-break:break-all;">docker pull ghcr.io/axolat000/purplemusic:latest
docker stop purplemusic && docker rm purplemusic</code>
                        <p style="color:var(--text-muted); font-size:0.75em; margin-top:8px;"><?php echo t('update_manual_rerun_note'); ?></p>
                    </div>
                </template>

                <p x-show="$store.ui.updateTriggerState === 'error'" x-cloak style="color:var(--danger); font-size:0.85em; margin-top:12px;" x-text="$store.ui.updateTriggerError"></p>

                <div style="display:flex; gap:15px; margin-top:20px;">
                    <button type="button" class="btn" style="flex:1; justify-content:center; color:var(--text-muted); border:1px solid var(--border-color);" @click="$store.ui.dismissUpdateNotice()"><?php echo t('btn_later'); ?></button>
                </div>
            </div>
        </template>

        <template x-if="$store.ui.updateTriggerState === 'updating'">
            <p style="color:var(--text-muted); font-size:0.95em;"><?php echo t('update_updating_message'); ?></p>
        </template>
    </div></div>
    <?php endif; ?>

    <div id="uploadModal" class="modal" x-show="$store.ui.activeModal === 'uploadModal'" x-transition.opacity.duration.200ms x-cloak @click.self="$store.ui.closeModal('uploadModal')"><div class="modal-content" x-show="$store.ui.activeModal === 'uploadModal'" x-transition.duration.200ms>
        <h2 style="margin-top:0;"><?php echo t('btn_upload'); ?></h2>
        <form method="post" enctype="multipart/form-data" onsubmit="return submitFormToApi(this, 'upload')">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="text" name="title" placeholder="<?php echo htmlspecialchars(t('upload_title_placeholder')); ?>">
            <input type="text" name="artist" placeholder="<?php echo htmlspecialchars(t('upload_artist_placeholder')); ?>">
            <input type="text" name="album" placeholder="<?php echo htmlspecialchars(t('upload_album_placeholder')); ?>">
            <label style="font-size:0.85em; color:var(--text-muted); display:block; margin-bottom:5px;"><?php echo t('select_genre_label'); ?></label>
            <!-- Saisie libre avec suggestions plutôt qu'une liste fermée : le genre
                 était limité aux entrées créées par un admin, donc tout ce qui n'y
                 figurait pas atterrissait dans "Autre" — d'où plus de la moitié de
                 la bibliothèque sans genre réel. Le <datalist> garde les genres
                 existants à portée de clic sans interdire d'en écrire un nouveau,
                 qui est alors enregistré côté serveur (voir api/tracks.php). -->
            <input type="text" name="genre" list="genre-suggestions" maxlength="50"
                   placeholder="<?php echo htmlspecialchars(t('genre_free_placeholder')); ?>">
            <label style="font-size:0.85em; color:var(--text-muted); display:block; margin-bottom:5px;"><?php echo t('audio_file_label'); ?></label>
            <input type="file" name="music" accept="audio/*" required>
            <label style="font-size:0.85em; color:var(--text-muted); display:block; margin-bottom:5px;"><?php echo t('cover_file_label'); ?></label>
            <input type="file" name="cover" accept="image/*">
            <div style="display:flex; gap:15px; margin-top:20px;">
                <button type="button" class="btn" style="flex:1; justify-content:center; color:var(--text-muted); border:1px solid var(--border-color);" onclick="closeModal('uploadModal')"><?php echo t('btn_cancel'); ?></button>
                <button type="submit" name="upload" class="btn btn-primary" style="flex:1; justify-content:center;"><?php echo t('btn_publish'); ?></button>
            </div>
        </form>
    </div></div>

    <div id="editTrackModal" class="modal" x-show="$store.ui.activeModal === 'editTrackModal'" x-transition.opacity.duration.200ms x-cloak @click.self="$store.ui.closeModal('editTrackModal')"><div class="modal-content" x-show="$store.ui.activeModal === 'editTrackModal'" x-transition.duration.200ms>
        <h2 style="margin-top:0;"><?php echo t('edit_track_title'); ?></h2>
        <form method="post" enctype="multipart/form-data" onsubmit="return submitFormToApi(this, 'edit_track')">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="track_id" id="edit-track-id">
            <input type="text" name="title" id="edit-track-title" placeholder="<?php echo htmlspecialchars(t('title_placeholder')); ?>" required>
            <input type="text" name="artist" id="edit-track-artist" placeholder="<?php echo htmlspecialchars(t('artist_placeholder')); ?>">
            <input type="text" name="album" id="edit-track-album" placeholder="<?php echo htmlspecialchars(t('album_placeholder')); ?>">
            <label style="font-size:0.85em; color:var(--text-muted); display:block; margin-bottom:5px;"><?php echo t('edit_genre_label'); ?></label>
            <!-- Même saisie libre qu'à l'import (voir plus haut) : corriger le genre
                 d'une piste ne doit pas obliger à passer d'abord par le Panel Admin
                 pour créer le genre voulu. -->
            <input type="text" name="new_genre" id="edit-track-genre" list="genre-suggestions" maxlength="50"
                   placeholder="<?php echo htmlspecialchars(t('genre_free_placeholder')); ?>">
            <label style="font-size:0.85em; color:var(--text-muted); display:block; margin-bottom:5px;"><?php echo t('change_cover_label'); ?></label>
            <input type="file" name="new_cover" accept="image/*">
            <div style="display:flex; gap:15px; margin-top:20px;">
                <button type="button" class="btn" style="flex:1; justify-content:center; color:var(--text-muted); border:1px solid var(--border-color);" onclick="closeModal('editTrackModal')"><?php echo t('btn_cancel'); ?></button>
                <button type="submit" name="edit_track" class="btn btn-primary" style="flex:1; justify-content:center;"><?php echo t('btn_save'); ?></button>
            </div>
        </form>
    </div></div>

    <div id="playlistModal" class="modal" x-show="$store.ui.activeModal === 'playlistModal'" x-transition.opacity.duration.200ms x-cloak @click.self="$store.ui.closeModal('playlistModal')"><div class="modal-content" x-show="$store.ui.activeModal === 'playlistModal'" x-transition.duration.200ms>
        <h2 id="modal-playlist-title" style="margin-top:0;">Playlist</h2>
        <form method="post" id="playlist-form" enctype="multipart/form-data" onsubmit="return submitFormToApi(this, 'playlist_save')">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="playlist_id" id="form-playlist-id">
            <input type="text" name="playlist_name" id="form-playlist-name" placeholder="<?php echo htmlspecialchars(t('playlist_name_placeholder')); ?>" required>
            <label style="font-size:0.85em; color:var(--text-muted); display:block; margin-bottom:5px;"><?php echo t('playlist_cover_label'); ?></label>
            <div style="display:flex; align-items:center; gap:15px; margin-bottom:15px;">
                <div class="playlist-cover playlist-modal-cover-preview" id="playlist-cover-preview-box"><svg class="ico playlist-cover-ph" aria-hidden="true"><use href="#ico-playlist"></use></svg><img id="playlist-cover-preview-img" style="display:none;" loading="lazy"></div>
                <input type="file" name="playlist_cover" id="form-playlist-cover" accept="image/png,image/jpeg,image/webp,image/gif" onchange="previewPlaylistCoverFile(this)" style="flex:1;">
            </div>
            <?php /* La visibilité se règle dans Partager. Le formulaire renvoie la valeur
                     actuelle telle quelle : playlist_save réécrit is_private à chaque envoi. */ ?>
            <input type="hidden" name="is_private" id="form-playlist-private" value="">
            <input type="text" id="playlist-search" placeholder="<?php echo htmlspecialchars(t('playlist_search_placeholder')); ?>" onkeyup="filterPlaylistTracks()" style="margin-bottom:10px;">
            <div style="display:flex; justify-content:space-between; font-size:0.85em; color:var(--text-muted); margin-bottom:10px;">
                <span><?php echo t('select_tracks_label'); ?></span>
                <span id="selected-count"><?php echo t('selected_count', ['n' => 0]); ?></span>
            </div>
            <div class="song-select-container">
                <?php foreach($all_tracks as $t): ?>
                    <div class="song-select-item" onclick="toggleSelection(this)" data-title="<?php echo strtolower(htmlspecialchars($t['title'])); ?>">
                        <input type="checkbox" name="selected_songs[]" value="<?php echo $t['id']; ?>" class="song-cb" data-id="<?php echo $t['id']; ?>">
                        <div class="check-indicator"></div>
                        <img src="covers/<?php echo htmlspecialchars($t['cover']); ?>" loading="lazy" style="width:40px; height:40px; border-radius:8px; margin-right:12px; object-fit:cover;" onerror="this.src='covers/default.png'">
                        <div style="flex:1; overflow:hidden;">
                            <div style="font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?php echo htmlspecialchars($t['title']); ?></div>
                            <div style="font-size:0.85em; color:var(--text-muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?php echo htmlspecialchars($t['artist']); ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div style="display:flex; gap:15px; margin-top:20px;">
                 <button type="button" class="btn" style="flex:1; justify-content:center; color:var(--text-muted); border:1px solid var(--border-color);" onclick="closeModal('playlistModal')"><?php echo t('btn_cancel'); ?></button>
                <button type="submit" name="save_playlist" class="btn btn-primary" style="flex:1; justify-content:center;"><?php echo t('btn_save'); ?></button>
            </div>
        </form>
    </div></div>

