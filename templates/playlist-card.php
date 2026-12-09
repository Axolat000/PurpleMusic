<?php
// Pochette d'une playlist, rendue par Alpine. $covers est une expression JS qui donne
// la liste des images (voir playlistCovers() dans js/player-ui.js) : une image, une
// mosaïque de 4, ou aucune, auquel cas une icône neutre remplace l'ancien dégradé + emoji.
function playlist_cover_markup(string $covers, string $class = ''): void { ?>
    <div class="playlist-cover <?php echo $class; ?>" :class="{ 'playlist-cover-collage': <?php echo $covers; ?>.length === 4 }">
        <template x-for="(src, i) in <?php echo $covers; ?>" :key="i">
            <img :src="src" loading="lazy" alt="" @error="$event.target.style.visibility = 'hidden'">
        </template>
        <svg class="ico playlist-cover-ph" x-show="!<?php echo $covers; ?>.length" aria-hidden="true"><use href="#ico-playlist"></use></svg>
    </div>
<?php }
