<?php
/**
 * CRON JOB — Saved dealers: new stock every night
 *
 * Re-reads every saved dealer with "Every night" ticked (Admin → New stock & AI drafts →
 * Saved dealers). New vehicles with photos become hidden drafts (up to DEALER_SYNC_MAX_NEW
 * per dealer a night); vehicles the dealer no longer lists are shown as "gone at the dealer"
 * for an admin to check. Nothing is published, closed or deleted here.
 * Ported from EasyAuctions' dealers:sync.
 *
 * SETUP (cPanel Cron Jobs):
 *   Command:  /usr/local/bin/php /home/YOUR_CPANEL_USER/public_html/cron_dealer_sync.php
 *   Schedule: once a day at 03:00 (minute 0, hour 3, every day / month / weekday)
 *
 * Can also be called via browser for testing:
 *   https://auctionhubgroup.co.za/cron_dealer_sync.php?key=<AHG_CRON_KEY from config.secrets.php>
 */

if (php_sapi_name() === 'cli') {
    define('SKIP_SESSION', true);
}

require_once __DIR__ . '/config.php';

if (php_sapi_name() !== 'cli') {
    if (!defined('AHG_CRON_KEY') || AHG_CRON_KEY === '' || !hash_equals(AHG_CRON_KEY, (string)($_GET['key'] ?? ''))) {
        http_response_code(403);
        die('Forbidden');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

require_once __DIR__ . '/stock_import_helper.php';
require_once __DIR__ . '/dealer_stock_helper.php';

@set_time_limit(0);
ignore_user_abort(true);

$log = function (string $msg): void {
    $line = '[' . date('Y-m-d H:i:s') . '] [dealer-sync] ' . $msg;
    error_log($line);
    echo $line . PHP_EOL;
};

// One run at a time (a big website can take longer than the gap between two calls)
$lock = fopen(stockImportDir() . '/dealer_sync.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    $log('Another run is still going. Skipped.');
    exit(0);
}

if (!ahgSchemaReady()) {
    $log('Database not ready (see the error log). Nothing done.');
    exit(1);
}

$sources = dealer_sources_all(true);
if (!$sources) {
    $log('No saved dealer has "Every night" ticked.');
    exit(0);
}

$added = 0;
foreach ($sources as $src) {
    try {
        $r = dealer_sync_source($src);
        $added += $r['added'];
        $log($src['name'] . ': ' . $r['message']);
    } catch (Throwable $e) {
        $log($src['name'] . ': stopped with an error: ' . $e->getMessage());
    }
}
$log("Done. $added new draft(s) waiting on New stock & AI drafts.");

flock($lock, LOCK_UN);
fclose($lock);
