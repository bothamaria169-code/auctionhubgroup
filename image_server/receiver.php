<?php
// ============================================================
// AUCTION HUB GROUP — image_server/receiver.php
// Runs on the image server (the Contabo setup: this PC, served
// through the Cloudflare tunnel). Receives photo uploads and
// deletes from the website and stores the files under
// ahg_images/files/. NOT part of the cPanel website: deploy it
// only to the image server.
//
// Requests (POST, multipart/form-data):
//   action=upload  key=<IMAGE_SERVER_KEY>  folder=pva/vehicles/2026
//                  name=<slug>  file=<image>
//     → {"success":true,"url":...,"file_id":...,"file_path":...,"width":..,"height":..}
//   action=delete  key=<IMAGE_SERVER_KEY>  file_path=/pva/vehicles/2026/x.jpg
//     → {"success":true}
// ============================================================

// Upload key: set IMAGE_SERVER_KEY in the server's own config (never in git).
$secretsFile = __DIR__ . '/receiver.secrets.php';
$expectedKey = is_file($secretsFile) ? (string)(include $secretsFile)['IMAGE_SERVER_KEY'] : '';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function imgReply(int $code, array $body): void {
    http_response_code($code);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') imgReply(405, ['success' => false, 'message' => 'POST only.']);
if ($expectedKey === '') imgReply(503, ['success' => false, 'message' => 'Image server key not configured.']);

$key = (string)($_POST['key'] ?? '');
if (!hash_equals($expectedKey, $key)) imgReply(403, ['success' => false, 'message' => 'Bad key.']);

const IMG_MAX_BYTES = 10 * 1024 * 1024;
const IMG_TYPES     = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

$filesRoot = __DIR__ . '/files';
if (!is_dir($filesRoot) && !mkdir($filesRoot, 0755, true)) {
    imgReply(500, ['success' => false, 'message' => 'Cannot create storage folder.']);
}

$action = (string)($_POST['action'] ?? '');

// ── Helpers ──────────────────────────────────────────────────
// Folder: only letters, digits, dashes, underscores and slashes. No dots, so no "..".
function imgCleanFolder(string $folder): ?string {
    $folder = trim($folder, '/');
    if ($folder === '') return '';
    if (!preg_match('#^[A-Za-z0-9_\-/]+$#', $folder) || strpos($folder, '//') !== false) return null;
    return $folder;
}

/** Pre-made copies at 240, 600 and 1200 wide (name.w240.jpg ...). The site picks one per width. */
function imgMakeSizes(string $path, string $ext): void {
    if (!class_exists('Imagick')) return;
    foreach ([240, 600, 1200] as $w) {
        try {
            $im = new Imagick($path);
            $im->autoOrient();
            if ($im->getImageWidth() > $w) $im->resizeImage($w, 0, Imagick::FILTER_LANCZOS, 1);
            $im->stripImage();
            if ($ext === 'jpg') { $im->setImageFormat('jpeg'); $im->setImageCompressionQuality(82); }
            $im->writeImage(substr($path, 0, -strlen($ext) - 1) . ".w$w." . $ext);
            $im->destroy();
        } catch (Throwable $e) { /* the original is still saved; that size just is not there */ }
    }
}

if ($action === 'upload') {
    $folder = imgCleanFolder((string)($_POST['folder'] ?? ''));
    if ($folder === null) imgReply(400, ['success' => false, 'message' => 'Bad folder.']);

    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        imgReply(400, ['success' => false, 'message' => 'No file received.']);
    }
    if ($f['size'] > IMG_MAX_BYTES) imgReply(413, ['success' => false, 'message' => 'File too large (max 10 MB).']);

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    if (!isset(IMG_TYPES[$mime])) imgReply(415, ['success' => false, 'message' => "Not a supported image type: $mime"]);
    $ext = IMG_TYPES[$mime];

    $info = @getimagesize($f['tmp_name']);
    if ($info === false) imgReply(415, ['success' => false, 'message' => 'File is not a readable image.']);

    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string)($_POST['name'] ?? ''))), '-');
    $slug = substr($slug, 0, 100) ?: 'image';
    // Random suffix: a new upload can never overwrite another photo with the same name.
    $fileName = $slug . '-' . bin2hex(random_bytes(4)) . '.' . $ext;

    $dir = $filesRoot . ($folder !== '' ? '/' . $folder : '');
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) imgReply(500, ['success' => false, 'message' => 'Cannot create folder.']);
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $fileName)) imgReply(500, ['success' => false, 'message' => 'Could not save file.']);
    imgMakeSizes($dir . '/' . $fileName, $ext);

    $filePath = '/' . ($folder !== '' ? $folder . '/' : '') . $fileName;
    imgReply(200, [
        'success'   => true,
        'file_id'   => $filePath,           // stored in the website's cloudinary_public_id column, used for delete
        'file_path' => $filePath,
        'url_path'  => '/files' . $filePath, // the website prepends IMAGE_SERVER_PUBLIC_URL
        'width'     => (int)$info[0],
        'height'    => (int)$info[1],
    ]);
}

if ($action === 'delete') {
    $path = (string)($_POST['file_path'] ?? '');
    if (!preg_match('#^/[A-Za-z0-9_\-/]+\.(jpg|png|webp|gif)$#', $path) || strpos($path, '..') !== false) {
        imgReply(400, ['success' => false, 'message' => 'Bad file path.']);
    }
    $full = $filesRoot . $path;
    $ok   = is_file($full) && @unlink($full);
    if ($ok) {                                   // remove the size copies too
        $ext = pathinfo($full, PATHINFO_EXTENSION);
        foreach ([240, 600, 1200] as $w) @unlink(substr($full, 0, -strlen($ext) - 1) . ".w$w." . $ext);
    }
    imgReply($ok ? 200 : 404, ['success' => $ok, 'message' => $ok ? 'Deleted.' : 'File not found.']);
}

imgReply(400, ['success' => false, 'message' => 'Unknown action.']);
