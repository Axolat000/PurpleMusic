    <?php
    // Bibliothèque de playlists, organisée comme sur YT Music : trois onglets plutôt que
    // l'ancienne séparation « publiques / mes privées », qui mélangeait ses propres
    // playlists à celles des autres et cachait celles où l'on est invité. Rendue par
    // Alpine depuis $store.ui.playlists : une création ou un changement de visibilité
    // s'affiche sans recharger la page.
    require_once __DIR__ . '/playlist-card.php';
    $libraryTabs = [
        'mine' => t('lib_tab_mine'),
        'shared' => t('lib_tab_shared'),
        'discover' => t('lib_tab_discover'),
    ];
    ?>
    <main id="playlists" x-show="$store.ui.section === 'playlists'" x-cloak>
        <div class="page-head">
            <h2 class="page-title"><?php echo t('nav_playlists'); ?></h2>
            <div class="page-head-actions">
                <button type="button" class="btn btn-primary btn-sm" onclick="createPlaylist()">
                    <svg class="ico ico-sm" aria-hidden="true"><use href="#ico-plus"></use></svg>
                    <?php echo t('btn_create_playlist'); ?>
                </button>
                <button type="button" class="btn btn-outline btn-sm" onclick="openPlaylistGenerate()">
                    <svg class="ico ico-sm" aria-hidden="true"><use href="#ico-sort"></use></svg>
                    <?php echo t('playlist_gen_button'); ?>
                </button>
            </div>
        </div>

        <div class="genre-pills library-tabs" role="tablist">
            <?php foreach ($libraryTabs as $tab => $label): ?>
                <button type="button" class="genre-pill" role="tab"
                        :class="{ active: $store.ui.libraryTab === '<?php echo $tab; ?>' }"
                        :aria-selected="$store.ui.libraryTab === '<?php echo $tab; ?>'"
                        @click="$store.ui.libraryTab = '<?php echo $tab; ?>'">
                    <?php echo $label; ?>
                    <span class="library-tab-count tabular" x-text="libraryPlaylists('<?php echo $tab; ?>').length"></span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="playlist-grid" role="tabpanel" x-show="libraryPlaylists($store.ui.libraryTab).length">
            <template x-for="p in libraryPlaylists($store.ui.libraryTab)" :key="p.id">
                <article class="playlist-card" @click="openPlaylistDetail(p.id)" @contextmenu.prevent="openPlaylistContextMenu($event, p)">
                    <div class="playlist-card-art">
                        <?php playlist_cover_markup('playlistCovers(p)'); ?>
                        <button type="button" class="playlist-card-play"
                                aria-label="<?php echo htmlspecialchars(t('btn_play_all')); ?>"
                                @click.stop="playPlaylist(p.song_ids, p.id)">
                            <svg class="ico" aria-hidden="true"><use href="#ico-play"></use></svg>
                        </button>
                    </div>
                    <div class="playlist-card-foot">
                        <div class="playlist-card-text">
                            <h3 class="playlist-card-title" x-text="p.name"></h3>
                            <p class="playlist-card-sub">
                                <template x-if="isMyPlaylist(p)">
                                    <span class="vis-tag">
                                        <svg class="ico ico-sm" aria-hidden="true"><use :href="'#' + VISIBILITY_ICON[playlistVisibility(p)]"></use></svg>
                                        <span x-text="T('vis_' + playlistVisibility(p))"></span>
                                    </span>
                                </template>
                                <template x-if="!isMyPlaylist(p)">
                                    <span><?php echo t('created_by'); ?> <span x-text="p.username"></span></span>
                                </template>
                            </p>
                        </div>
                        <button type="button" class="track-row-btn playlist-card-more"
                                aria-label="<?php echo htmlspecialchars(t('pl_more_actions')); ?>"
                                @click.stop="openPlaylistContextMenu($event, p)">
                            <svg class="ico ico-sm" aria-hidden="true"><use href="#ico-more"></use></svg>
                        </button>
                    </div>
                </article>
            </template>
        </div>

        <!-- Un état vide par onglet : chacun dit comment le remplir. -->
        <div class="empty-state" x-show="$store.ui.libraryTab === 'mine' && !libraryPlaylists('mine').length">
            <svg class="ico" aria-hidden="true"><use href="#ico-playlist"></use></svg>
            <p class="empty-state-title"><?php echo t('empty_playlists_title'); ?></p>
            <p class="empty-state-hint"><?php echo t('empty_playlists_hint'); ?></p>
        </div>
        <div class="empty-state" x-show="$store.ui.libraryTab === 'shared' && !libraryPlaylists('shared').length" x-cloak>
            <svg class="ico" aria-hidden="true"><use href="#ico-artist"></use></svg>
            <p class="empty-state-title"><?php echo t('lib_empty_shared_title'); ?></p>
            <p class="empty-state-hint"><?php echo t('lib_empty_shared_hint'); ?></p>
        </div>
        <div class="empty-state" x-show="$store.ui.libraryTab === 'discover' && !libraryPlaylists('discover').length" x-cloak>
            <svg class="ico" aria-hidden="true"><use href="#ico-globe"></use></svg>
            <p class="empty-state-title"><?php echo t('lib_empty_discover_title'); ?></p>
            <p class="empty-state-hint"><?php echo t('lib_empty_discover_hint'); ?></p>
        </div>
    </main>

    <main id="playlist-detail" x-show="$store.ui.section === 'playlist-detail'" x-cloak>
        <button class="btn btn-outline btn-sm entity-back" onclick="goBackSection()">
            <svg class="ico ico-sm" aria-hidden="true"><use href="#ico-chevron-left"></use></svg>
            <?php echo t('btn_back_to_playlists'); ?>
        </button>
        <template x-if="$store.ui.playlistDetail">
            <div>
                <div class="playlist-detail-head">
                    <div class="playlist-detail-ident">
                        <?php playlist_cover_markup('$store.ui.playlistDetail.covers', 'playlist-detail-cover'); ?>
                        <div class="playlist-detail-meta">
                            <!-- Titre modifiable sur place : un clic sur le titre suffit,
                                 au lieu d'ouvrir la modale d'édition complète (qui recharge
                                 aussi la liste des morceaux) pour un simple renommage. -->
                            <h2 class="playlist-detail-title playlist-title-view"
                                x-show="!$store.ui.playlistTitleEditing"
                                :class="{ 'editable': $store.ui.playlistDetail.canEdit }"
                                :title="$store.ui.playlistDetail.canEdit ? T('btn_edit') : ''"
                                @click="$store.ui.playlistDetail.canEdit && startPlaylistTitleEdit()"
                                x-text="$store.ui.playlistDetail.name"></h2>
                            <input type="text" class="playlist-title-input"
                                   x-show="$store.ui.playlistTitleEditing" x-cloak
                                   x-ref="playlistTitleInput"
                                   x-model="$store.ui.playlistTitleDraft"
                                   @keydown.enter.prevent="savePlaylistTitleInline()"
                                   @keydown.escape="cancelPlaylistTitleEdit()"
                                   @blur="savePlaylistTitleInline()"
                                   maxlength="100">

                            <p class="playlist-detail-sub">
                                <?php echo t('created_by'); ?> <strong x-text="$store.ui.playlistDetail.username"></strong>
                                <span class="tabular" x-text="T('tracks_count_label', { n: $store.ui.playlistDetail.tracks.length })" x-show="!$store.ui.playlistDetail.loading"></span>
                            </p>

                            <?php /* La visibilité se lit d'un coup d'œil et se change d'un clic :
                                     c'était un interrupteur caché sur la carte, sans état « lien ». */ ?>
                            <template x-if="$store.ui.playlistDetail.canEdit">
                                <button type="button" class="vis-tag vis-tag-btn" @click="openPlaylistShare()">
                                    <svg class="ico ico-sm" aria-hidden="true"><use :href="'#' + VISIBILITY_ICON[$store.ui.playlistDetail.visibility]"></use></svg>
                                    <span x-text="T('vis_' + $store.ui.playlistDetail.visibility)"></span>
                                </button>
                            </template>

                            <div class="playlist-detail-actions">
                                <button class="btn btn-primary" onclick="playAllInPlaylistDetail()">
                                    <svg class="ico" aria-hidden="true"><use href="#ico-play"></use></svg>
                                    <?php echo t('entity_play_all'); ?>
                                </button>
                                <button class="btn btn-outline" onclick="shufflePlaylistDetail()">
                                    <svg class="ico" aria-hidden="true"><use href="#ico-shuffle"></use></svg>
                                    <?php echo t('entity_shuffle'); ?>
                                </button>
                                <template x-if="$store.ui.playlistDetail.canEdit">
                                    <button class="btn btn-outline" @click="openPlaylistShare()">
                                        <svg class="ico" aria-hidden="true"><use href="#ico-share"></use></svg>
                                        <?php echo t('playlist_share'); ?>
                                    </button>
                                </template>
                                <button type="button" class="btn btn-outline btn-icon"
                                        aria-label="<?php echo htmlspecialchars(t('pl_more_actions')); ?>"
                                        title="<?php echo htmlspecialchars(t('pl_more_actions')); ?>"
                                        @click.stop="openPlaylistDetailMenu($event)">
                                    <svg class="ico" aria-hidden="true"><use href="#ico-more"></use></svg>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Liste rendue en JS (et non par un x-for Alpine) : le glisser-déposer
                     manipule directement le DOM, et un re-rendu réactif d'Alpine au milieu
                     d'un glissement réinitialiserait les éléments en cours de déplacement.
                     Voir renderPlaylistDetailTracks() dans js/player-ui.js. -->
                <div class="track-list" id="playlist-detail-list"></div>
                <p class="playlist-reorder-hint" x-show="$store.ui.playlistDetail.canEditContent && $store.ui.playlistDetail.tracks.length > 1" x-cloak>
                    <svg class="ico ico-sm" aria-hidden="true"><use href="#ico-drag"></use></svg>
                    <?php echo t('queue_reorder_hint'); ?>
                </p>
            </div>
        </template>
    </main>
