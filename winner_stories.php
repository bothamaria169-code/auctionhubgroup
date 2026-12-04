<?php
// ============================================================
// AUCTION HUB GROUP — winner_stories.php
// "Driven Home" buyer stories: a handover video plus photos for a
// sold vehicle. Shown full-frame on the home page and on the Sold
// Vehicles page. Managed in Admin → Content → Winner Videos
// (admin_winners_tab.php + winner_stories_api.php).
//
// Files: the two starter stories ship with the site in
// assets/winners/<story>/ (in git). Admin uploads go to
// uploads/winners/ (server only, never in git). Paths are stored
// relative to the site root.
// Styles: style.css (.ws-*)
// ============================================================

const WS_UPLOAD_DIR   = 'uploads/winners';
const WS_VIDEO_TYPES  = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'];
const WS_PHOTO_TYPES  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const WS_MAX_VIDEO_MB = 200;
const WS_MAX_PHOTO_MB = 10;

/** True when the table exists; adds the two starter stories the first time. */
function wsReady(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    $ready = ahgSchemaReady();
    if ($ready) wsSeedOnce();
    return $ready;
}

/**
 * The first time only (remembered in site_settings, so stories the office
 * deletes never come back): two starter videos on the two most recently
 * sold vehicles. They are placeholders until the office uploads its own.
 */
function wsSeedOnce(): void {
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'winner_stories_seeded'");
        $st->execute();
        if ($st->fetchColumn()) return;
        $pdo->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES ('winner_stories_seeded', ?)
                       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([date('Y-m-d H:i:s')]);

        if ((int)$pdo->query("SELECT COUNT(*) FROM winner_stories")->fetchColumn() > 0) return;

        $sold = $pdo->query("SELECT id FROM auctions WHERE is_sold = 1 ORDER BY sold_date DESC, id DESC LIMIT 2")
                    ->fetchAll(PDO::FETCH_COLUMN);
        $starter = [
            ['dir' => 'ford-focus-2017', 'title' => '2017 Ford Focus 1.0 EcoBoost Trend Auto', 'poster' => 'gallery-1110-7509.webp'],
            ['dir' => 'bmw-m140i-2017',  'title' => '2017 BMW 1 Series M140i Auto',            'poster' => 'front.webp'],
        ];
        $ins = $pdo->prepare("INSERT INTO winner_stories (auction_id, title, video_path, poster_path, photos, is_published, sort_order)
                              VALUES (?, ?, ?, ?, ?, 1, ?)");
        foreach ($starter as $i => $s) {
            $dir = 'assets/winners/' . $s['dir'];
            $photos = [];
            foreach (glob(__DIR__ . '/' . $dir . '/*.{webp,jpg,jpeg,png}', GLOB_BRACE) ?: [] as $f) {
                $photos[] = $dir . '/' . basename($f);
            }
            // Poster first in the gallery
            usort($photos, fn($a, $b) => (basename($b) === $s['poster']) <=> (basename($a) === $s['poster']));
            $ins->execute([
                isset($sold[$i]) ? (int)$sold[$i] : null,
                $s['title'],
                $dir . '/handover.mp4',
                $dir . '/' . $s['poster'],
                json_encode($photos, JSON_UNESCAPED_SLASHES),
                $i,
            ]);
        }
    } catch (PDOException $e) {
        error_log('[AHG] winner_stories seed: ' . $e->getMessage());
    }
}

/** Public URL for a stored path (relative to the site root) or a full URL. */
function wsUrl(?string $path): string {
    $path = (string)$path;
    if ($path === '') return '';
    if (preg_match('#^https?://#i', $path)) return $path;
    return APP_URL . '/' . ltrim($path, '/');
}

/** A story row with photos decoded and the linked sold vehicle (if any). */
function wsShape(array $r): array {
    $photos = json_decode((string)($r['photos'] ?? ''), true);
    $r['photos'] = is_array($photos) ? array_values(array_filter($photos, 'is_string')) : [];
    $r['label']  = trim((string)$r['title']) !== '' ? $r['title'] : (string)($r['item_name'] ?? 'Sold vehicle');
    $r['poster'] = $r['poster_path'] ?: ($r['photos'][0] ?? '') ?: ($r['image_url'] ?? '');
    return $r;
}

/**
 * Stories, newest order first. $publishedOnly = what the public sees.
 * @return array<int, array>
 */
function wsStories(bool $publishedOnly = true, int $limit = 0): array {
    global $pdo;
    if (!wsReady()) return [];
    try {
        $sql = "SELECT w.*, a.item_name, a.year, a.final_price, a.sold_date, a.image_url, a.is_sold
                FROM winner_stories w
                LEFT JOIN auctions a ON a.id = w.auction_id
                WHERE w.video_path <> ''" . ($publishedOnly ? " AND w.is_published = 1" : "") . "
                ORDER BY w.sort_order ASC, w.id DESC" . ($limit > 0 ? " LIMIT " . (int)$limit : "");
        return array_map('wsShape', $pdo->query($sql)->fetchAll());
    } catch (PDOException $e) {
        error_log('[AHG] winner_stories: ' . $e->getMessage());
        return [];
    }
}

/** Published story per sold vehicle id: [auction_id => story]. */
function wsByAuction(array $ids): array {
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids) return [];
    $out = [];
    foreach (wsStories(true) as $s) {
        $aid = (int)$s['auction_id'];
        if ($aid && in_array($aid, $ids, true) && !isset($out[$aid])) $out[$aid] = $s;
    }
    return $out;
}

/** The story's photos in the Sold page lightbox format. */
function wsGallery(array $s): array {
    return array_map(fn($p) => ['full' => wsUrl($p), 'thumb' => wsUrl($p)], $s['photos']);
}

/**
 * The video at its own shape inside a 16:9 frame, with a big play button.
 * preload="none": nothing downloads until the visitor presses play.
 * Only one video plays at a time on a page (see wsPlayerScript()).
 */
function wsPlayer(array $s, string $class = '', string $id = ''): string {
    $poster = wsUrl($s['poster']);
    return '<div class="ws-player ' . e($class) . '"' . ($id !== '' ? ' id="' . e($id) . '"' : '') . '>'
         . '<video src="' . e(wsUrl($s['video_path'])) . '"' . ($poster ? ' poster="' . e($poster) . '"' : '')
         . ' controls playsinline preload="none" data-ws-video aria-label="Handover video: ' . e($s['label']) . '"></video>'
         . '<button type="button" class="ws-play" aria-label="Play the handover video of the ' . e($s['label']) . '">'
         . '<i class="fas fa-play" aria-hidden="true"></i></button>'
         . '</div>';
}

/** Play buttons + one-video-at-a-time. Print once per page, after the players. */
function wsPlayerScript(): string {
    return <<<'JS'
<script>
(function () {
    function bind(wrap) {
        if (wrap.dataset.wsBound) return;
        wrap.dataset.wsBound = '1';
        var v = wrap.querySelector('video'), b = wrap.querySelector('.ws-play');
        if (!v) return;
        if (b) b.addEventListener('click', function () { v.play(); });
        v.addEventListener('play', function () {
            wrap.classList.add('is-playing');
            document.querySelectorAll('video[data-ws-video]').forEach(function (o) { if (o !== v) o.pause(); });
        });
        v.addEventListener('pause', function () { wrap.classList.remove('is-playing'); });
        v.addEventListener('ended', function () { wrap.classList.remove('is-playing'); });
    }
    window.wsBindPlayers = function () { document.querySelectorAll('.ws-player').forEach(bind); };
    window.wsBindPlayers();
})();
</script>
JS;
}

/** Home page: the story buttons under the big player switch which story is shown. */
function wsSwitcherScript(): string {
    return <<<'JS'
<script>
(function () {
    document.querySelectorAll('[data-ws-switcher]').forEach(function (box) {
        var slides = box.querySelectorAll('[data-ws-slide]'), picks = box.querySelectorAll('[data-ws-pick]');
        picks.forEach(function (p) {
            p.addEventListener('click', function () {
                var n = p.getAttribute('data-ws-pick');
                slides.forEach(function (s) {
                    var on = s.getAttribute('data-ws-slide') === n;
                    if (!on) { var v = s.querySelector('video'); if (v) v.pause(); }
                    s.hidden = !on;
                    s.classList.toggle('is-active', on);
                });
                if (p.scrollIntoView) p.scrollIntoView({block: 'nearest', inline: 'nearest', behavior: 'smooth'});
                picks.forEach(function (o) {
                    var on = o === p;
                    o.classList.toggle('is-active', on);
                    o.setAttribute('aria-selected', on ? 'true' : 'false');
                });
            });
        });
    });
})();
</script>
JS;
}

/**
 * Saves an uploaded video or photo into uploads/winners and returns its
 * stored path. Throws RuntimeException with a message for the admin.
 */
function wsStoreUpload(array $file, string $kind): string {
    $types = $kind === 'video' ? WS_VIDEO_TYPES : WS_PHOTO_TYPES;
    $maxMb = $kind === 'video' ? WS_MAX_VIDEO_MB : WS_MAX_PHOTO_MB;
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException('The file is bigger than the server allows (' . ini_get('upload_max_filesize') . '). Make the video smaller or ask the host to raise upload_max_filesize.');
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        throw new RuntimeException('The upload did not arrive. Please try again.');
    }
    if ($file['size'] > $maxMb * 1024 * 1024) {
        throw new RuntimeException(($kind === 'video' ? 'Video' : 'Photo') . " must be under {$maxMb} MB.");
    }
    $mime = (string)mime_content_type($file['tmp_name']);
    if (!isset($types[$mime])) {
        throw new RuntimeException($kind === 'video' ? 'Video must be MP4, WebM or MOV.' : 'Photo must be JPG, PNG or WebP.');
    }
    $dir = __DIR__ . '/' . WS_UPLOAD_DIR;
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "# Media only: never run scripts from here\n<FilesMatch \"\\.(php|phtml|phar|pl|py|cgi|sh)$\">\n    Require all denied\n</FilesMatch>\nOptions -Indexes\n");
    }
    $name = $kind . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $types[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save the file on the server.');
    }
    return WS_UPLOAD_DIR . '/' . $name;
}

/** Deletes an uploaded file. Starter files in assets/ are never deleted. */
function wsDeleteFile(?string $path): void {
    $path = (string)$path;
    if (strpos($path, WS_UPLOAD_DIR . '/') !== 0 || strpos($path, '..') !== false) return;
    $full = __DIR__ . '/' . $path;
    if (is_file($full)) @unlink($full);
}
