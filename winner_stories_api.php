<?php
// ============================================================
// AUCTION HUB GROUP — winner_stories_api.php
// Admin-only actions for Admin → Content → Winner Videos.
//   POST save          id?, auction_id?, title, buyer_name, buyer_town, quote,
//                      is_published, sort_order, video (file)?, poster (file)?,
//                      photos[] (files)?          → create or update one story
//   POST remove_photo  id, path                   → drop one photo
//   POST remove_poster id                         → back to the first photo
//   POST publish       id, on (0|1)
//   POST delete        id                         → story + its uploaded files
// Starter files in assets/winners are never deleted from disk.
// ============================================================
ob_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/winner_stories.php';

function wsOut(bool $ok, string $message = '', array $extra = []): void {
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode(['success' => $ok, 'message' => $message] + $extra);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') wsOut(false, 'POST only.');

// A post bigger than post_max_size arrives with no fields at all
if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    wsOut(false, 'The upload is bigger than the server allows (' . ini_get('post_max_size') . '). Make the video smaller, or ask the host to raise post_max_size and upload_max_filesize.');
}

$admin = requireAuth();
if (($admin['role'] ?? '') !== 'admin') {
    http_response_code(403);
    wsOut(false, 'Admin access required.');
}
if (!wsReady()) wsOut(false, 'The database is not ready for winner videos.');

$action = $_POST['action'] ?? '';
$id     = (int)($_POST['id'] ?? 0);

function wsRow(int $id): array {
    global $pdo;
    $st = $pdo->prepare("SELECT * FROM winner_stories WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch();
    if (!$r) wsOut(false, 'That story no longer exists.');
    $r['photos'] = json_decode((string)$r['photos'], true) ?: [];
    return $r;
}

/** Files posted as photos[] → list of single-file arrays. */
function wsPostedFiles(string $field): array {
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'])) return [];
    $out = [];
    foreach ($f['name'] as $i => $name) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $out[] = ['name' => $name, 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    }
    return $out;
}

try {
    switch ($action) {
        case 'save': {
            $row = $id ? wsRow($id) : null;
            $auctionId = (int)($_POST['auction_id'] ?? 0) ?: null;
            if ($auctionId) {
                $chk = $pdo->prepare("SELECT 1 FROM auctions WHERE id = ?");
                $chk->execute([$auctionId]);
                if (!$chk->fetchColumn()) wsOut(false, 'Vehicle ID ' . $auctionId . ' was not found.');
            }
            $fields = [
                'auction_id'   => $auctionId,
                'title'        => mb_substr(trim((string)($_POST['title'] ?? '')), 0, 200),
                'buyer_name'   => mb_substr(trim((string)($_POST['buyer_name'] ?? '')), 0, 100) ?: null,
                'buyer_town'   => mb_substr(trim((string)($_POST['buyer_town'] ?? '')), 0, 100) ?: null,
                'quote'        => mb_substr(trim((string)($_POST['quote'] ?? '')), 0, 500) ?: null,
                'is_published' => !empty($_POST['is_published']) ? 1 : 0,
                'sort_order'   => (int)($_POST['sort_order'] ?? 0),
            ];

            $newFiles = [];   // remove these again if anything below fails
            $hasVideo = isset($_FILES['video']) && ($_FILES['video']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if (!$row && !$hasVideo) wsOut(false, 'Choose the handover video to upload.');
            try {
                if ($hasVideo) {
                    $fields['video_path'] = $newFiles[] = wsStoreUpload($_FILES['video'], 'video');
                }
                if (isset($_FILES['poster']) && ($_FILES['poster']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $fields['poster_path'] = $newFiles[] = wsStoreUpload($_FILES['poster'], 'photo');
                }
                $photos = $row['photos'] ?? [];
                foreach (wsPostedFiles('photos') as $f) {
                    $photos[] = $newFiles[] = wsStoreUpload($f, 'photo');
                }
                $fields['photos'] = json_encode(array_values($photos), JSON_UNESCAPED_SLASHES);
            } catch (RuntimeException $e) {
                foreach ($newFiles as $p) wsDeleteFile($p);
                wsOut(false, $e->getMessage());
            }

            if ($row) {
                $set = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fields)));
                $pdo->prepare("UPDATE winner_stories SET $set WHERE id = ?")->execute([...array_values($fields), $id]);
                // Replaced files: remove the old uploads
                if (isset($fields['video_path']) && $fields['video_path'] !== $row['video_path']) wsDeleteFile($row['video_path']);
                if (isset($fields['poster_path']) && $fields['poster_path'] !== $row['poster_path']) wsDeleteFile($row['poster_path']);
                wsOut(true, isset($fields['video_path']) ? 'Video replaced and story saved.' : 'Story saved.', ['id' => $id]);
            }
            $cols = implode(', ', array_keys($fields));
            $pdo->prepare("INSERT INTO winner_stories ($cols) VALUES (" . implode(',', array_fill(0, count($fields), '?')) . ")")
                ->execute(array_values($fields));
            wsOut(true, 'Winner video added.', ['id' => (int)$pdo->lastInsertId()]);
        }

        case 'remove_photo': {
            $row  = wsRow($id);
            $path = (string)($_POST['path'] ?? '');
            $left = array_values(array_filter($row['photos'], fn($p) => $p !== $path));
            $pdo->prepare("UPDATE winner_stories SET photos = ? WHERE id = ?")->execute([json_encode($left, JSON_UNESCAPED_SLASHES), $id]);
            wsDeleteFile($path);
            wsOut(true, 'Photo removed.');
        }

        case 'remove_poster': {
            $row = wsRow($id);
            $pdo->prepare("UPDATE winner_stories SET poster_path = NULL WHERE id = ?")->execute([$id]);
            if (!in_array($row['poster_path'], $row['photos'], true)) wsDeleteFile($row['poster_path']);
            wsOut(true, 'Cover image removed. The first photo is used instead.');
        }

        case 'publish': {
            wsRow($id);
            $on = !empty($_POST['on']) ? 1 : 0;
            $pdo->prepare("UPDATE winner_stories SET is_published = ? WHERE id = ?")->execute([$on, $id]);
            wsOut(true, $on ? 'Story is live on the website.' : 'Story hidden from the website.');
        }

        case 'delete': {
            $row = wsRow($id);
            $pdo->prepare("DELETE FROM winner_stories WHERE id = ?")->execute([$id]);
            wsDeleteFile($row['video_path']);
            wsDeleteFile($row['poster_path']);
            foreach ($row['photos'] as $p) wsDeleteFile($p);
            wsOut(true, 'Story deleted.');
        }
    }
} catch (PDOException $e) {
    error_log('[AHG] winner_stories_api: ' . $e->getMessage());
    wsOut(false, 'Database error. Please try again.');
}

wsOut(false, 'Unknown action.');
