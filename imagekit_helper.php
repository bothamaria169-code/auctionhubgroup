<?php
// ============================================================
// AUCTION HUB GROUP — imagekit_helper.php
// Upload and delete site images on ImageKit, which replaced
// Cloudinary as the image store in September 2026.
//
// Usage:
//   require_once 'imagekit_helper.php';
//
//   $up = uploadToImageServer($_FILES['photo']['tmp_name'], 'pva/team', 'team-jane-doe');
//   // $up['url']     → stored in the table's image URL column
//   // $up['file_id'] → stored in its cloudinary_public_id column (the column
//   //                  keeps its old name) so the file can be deleted later
//
//   deleteStoredImage($row['photo_url'], $row['cloudinary_public_id']);
//
// The private API key is never kept in the site files. It is read from the
// IMAGEKIT_PRIVATE_KEY environment variable or, failing that, from
// ahg_secrets.php in the folder ABOVE the site (outside public_html on
// cPanel, C:\xampp\htdocs locally), which contains:
//
//   <?php return ['IMAGEKIT_PRIVATE_KEY' => 'private_xxxxxxxxxxxxxxxx'];
// ============================================================

require_once __DIR__ . '/config.php';

// ── Credentials ───────────────────────────────────────────────

/**
 * The ImageKit private API key, or '' when none is configured.
 */
function imagekitPrivateKey(): string
{
    static $key = null;

    if ($key === null) {
        $key  = (string)getenv('IMAGEKIT_PRIVATE_KEY');
        $file = dirname(__DIR__) . '/ahg_secrets.php';
        if ($key === '' && is_file($file)) {
            $secrets = include $file;
            $key = is_array($secrets) ? (string)($secrets['IMAGEKIT_PRIVATE_KEY'] ?? '') : '';
        }
    }

    return $key;
}

// ── Upload ────────────────────────────────────────────────────

/**
 * Upload a local file or remote image URL to the image server (the Contabo
 * setup on this PC, behind the Cloudflare tunnel). Replaces ImageKit for all
 * new uploads. The receiver is image_server/receiver.php.
 *
 * @param  string $source  Local file path OR http(s) URL
 * @param  string $folder  e.g. 'pva/vehicles/2026'
 * @param  string $name    Name hint (slugged here); a random suffix is added
 *                         by the server so names never collide
 * @return array{url: string, file_id: string, file_path: string, width: int, height: int}
 * @throws RuntimeException on any failure
 */
function uploadToImageServer(string $source, string $folder, string $name): array
{
    if (!imageServerConfigured()) {
        throw new RuntimeException('Image server is not configured (IMAGE_SERVER_KEY / IMAGE_SERVER_UPLOAD_URL).');
    }

    // Remote images are downloaded here first so slow sources (AI generators)
    // run on our own timeout.
    $download = preg_match('#^https?://#i', $source) ? imagekitDownload($source) : null;
    $local    = $download ?? $source;

    try {
        if (!is_file($local)) {
            throw new RuntimeException('Image file not found.');
        }
        $mime = (string)mime_content_type($local);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw new RuntimeException("Not a supported image type: $mime");
        }
        $ext      = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime];
        $slug     = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        $fileName = substr($slug, 0, 100) . '.' . $ext;

        $ch = curl_init(IMAGE_SERVER_UPLOAD_URL);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_POSTFIELDS     => [
                'action' => 'upload',
                'key'    => IMAGE_SERVER_KEY,
                'folder' => trim($folder, '/'),
                'name'   => $slug !== '' ? $slug : 'image',
                'file'   => new CURLFile($local, $mime, $fileName),
            ],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
    } finally {
        if ($download !== null) @unlink($download);
    }

    $data = json_decode((string)$body, true);
    if ($code !== 200 || empty($data['success']) || empty($data['file_path'])) {
        $why = $data['message'] ?? ($err ?: substr((string)$body, 0, 200));
        throw new RuntimeException("Image server upload failed (HTTP $code): $why");
    }

    return [
        'url'       => IMAGE_SERVER_PUBLIC_URL . implode('/', array_map('rawurlencode', explode('/', $data['url_path']))),
        'file_id'   => (string)$data['file_id'],
        'file_path' => (string)$data['file_path'],
        'width'     => (int)($data['width'] ?? 0),
        'height'    => (int)($data['height'] ?? 0),
    ];
}

/**
 * True when the image server settings are in place.
 */
function imageServerConfigured(): bool
{
    return IMAGE_SERVER_KEY !== '' && IMAGE_SERVER_UPLOAD_URL !== '' && IMAGE_SERVER_PUBLIC_URL !== '';
}

/**
 * Delete a file from the image server. The stored id is the file path.
 */
function deleteFromImageServer(string $url, string $fileId = ''): bool
{
    if (!imageServerConfigured()) return false;

    $path = $fileId !== '' ? $fileId : (imageServerPathFromUrl($url) ?? '');
    if ($path === '') return false;

    $ch = curl_init(IMAGE_SERVER_UPLOAD_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_POSTFIELDS     => ['action' => 'delete', 'key' => IMAGE_SERVER_KEY, 'file_path' => $path],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200) error_log("[AHG image server] delete of $path returned HTTP $code: " . substr((string)$body, 0, 200));
    return $code === 200;
}

/**
 * The file path ('/pva/vehicles/2026/x.jpg') a stored image-server URL points at.
 */
function imageServerPathFromUrl(string $url): ?string
{
    $prefix = IMAGE_SERVER_PUBLIC_URL . '/';
    if (strpos($url, $prefix) !== 0) return null;
    return '/' . rawurldecode(explode('?', substr($url, strlen($prefix)), 2)[0]);
}

/**
 * Download a remote image to a temp file and return its path.
 *
 * @throws RuntimeException when the download fails
 */
function imagekitDownload(string $url): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'ahg_img_');
    $fh  = fopen($tmp, 'wb');
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fh,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_FAILONERROR    => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_USERAGENT      => 'AuctionHubGroup/1.0 (+https://auctionhubgroup.co.za)',
    ]);
    $ok  = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    fclose($fh);

    if (!$ok || filesize($tmp) === 0) {
        @unlink($tmp);
        throw new RuntimeException('Could not download the source image: ' . ($err ?: 'empty response'));
    }
    return $tmp;
}

// ── URLs ──────────────────────────────────────────────────────

/**
 * Add an ImageKit transformation to a stored URL, e.g. 'w-800,h-600' for an
 * 800×600 crop or 'w-600,h-600,fo-face' for a face-centred square.
 * Non-ImageKit URLs are returned unchanged.
 */
function imagekitTransformUrl(string $url, string $transform): string
{
    $prefix = IMAGEKIT_URL_ENDPOINT . '/';
    if (strpos($url, $prefix) !== 0) return $url;
    return $prefix . 'tr:' . $transform . '/' . substr($url, strlen($prefix));
}

/**
 * The file path inside ImageKit ('/pva/vehicles/2026/x.jpg') that a stored
 * URL points at, ignoring any transformation or query string.
 * Returns null for URLs on any other host.
 */
function imagekitPathFromUrl(string $url): ?string
{
    $prefix = IMAGEKIT_URL_ENDPOINT . '/';
    if (strpos($url, $prefix) !== 0) return null;

    $path = explode('?', substr($url, strlen($prefix)), 2)[0];
    $path = preg_replace('#^tr:[^/]*/#', '', $path);
    return '/' . rawurldecode($path);
}

// ── Delete ────────────────────────────────────────────────────

/**
 * Delete a stored image wherever it lives: ImageKit, Cloudinary (rows not
 * switched over yet) or a local fallback copy under uploads/.
 *
 * @param  string|null $url       The stored URL or relative path
 * @param  string|null $storedId  The row's cloudinary_public_id value
 * @return bool  true when the file was deleted
 */
function deleteStoredImage(?string $url, ?string $storedId = null): bool
{
    $url      = (string)$url;
    $storedId = (string)$storedId;
    if ($url === '') return false;

    if (imageServerConfigured() && strpos($url, IMAGE_SERVER_PUBLIC_URL . '/') === 0) {
        return deleteFromImageServer($url, $storedId);
    }

    if (strpos($url, IMAGEKIT_URL_ENDPOINT . '/') === 0) {
        return deleteFromImageKit($url, $storedId);
    }

    if (strpos($url, 'res.cloudinary.com/') !== false) {
        if ($storedId === '') return false;
        require_once __DIR__ . '/cloudinary_helper.php';
        return deleteFromCloudinary($storedId);
    }

    // Local copy, stored either as a relative path or as a full APP_URL link
    $rel = ltrim(str_replace(APP_URL, '', $url), '/');
    if (strpos($rel, 'uploads/') !== 0 || strpos($rel, '..') !== false) return false;
    return is_file(__DIR__ . '/' . $rel) && @unlink(__DIR__ . '/' . $rel);
}

/**
 * Delete a file from ImageKit.
 *
 * New uploads store ImageKit's fileId, which deletes directly. Photos copied
 * over from Cloudinary still carry their Cloudinary public_id (always a path
 * containing "/"), so those are looked up by their URL instead.
 *
 * @param  string $url     The stored ImageKit URL
 * @param  string $fileId  The stored id, if any
 * @return bool  true when ImageKit confirmed the delete
 */
function deleteFromImageKit(string $url, string $fileId = ''): bool
{
    if (imagekitPrivateKey() === '') {
        error_log('[AHG ImageKit] delete skipped, no private key configured: ' . $url);
        return false;
    }

    if ($fileId === '' || strpos($fileId, '/') !== false) {
        $fileId = imagekitFileIdForUrl($url) ?? '';
    }
    if ($fileId === '') {
        error_log('[AHG ImageKit] delete skipped, file not found: ' . $url);
        return false;
    }

    [$code] = imagekitApi('DELETE', 'https://api.imagekit.io/v1/files/' . rawurlencode($fileId));
    if ($code !== 204) {
        error_log("[AHG ImageKit] delete of $fileId returned HTTP $code");
    }
    return $code === 204;
}

/**
 * Look up the fileId of the ImageKit file a stored URL points at.
 */
function imagekitFileIdForUrl(string $url): ?string
{
    $path = imagekitPathFromUrl($url);
    if ($path === null) return null;

    // Exact-name search inside the file's own folder (ImageKit searches one level only)
    $cut = strrpos($path, '/');
    [$code, $files] = imagekitApi('GET', 'https://api.imagekit.io/v1/files?' . http_build_query([
        'path'        => substr($path, 0, $cut + 1),
        'searchQuery' => 'name = "' . substr($path, $cut + 1) . '"',
    ], '', '&', PHP_QUERY_RFC3986));
    if ($code !== 200 || !is_array($files)) return null;

    foreach ($files as $f) {
        if (($f['filePath'] ?? '') === $path && !empty($f['fileId'])) {
            return (string)$f['fileId'];
        }
    }
    return null;
}

/**
 * Call the ImageKit management API. Returns [HTTP status, decoded JSON body].
 */
function imagekitApi(string $method, string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => imagekitPrivateKey() . ':',
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [$code, json_decode((string)$body, true)];
}
