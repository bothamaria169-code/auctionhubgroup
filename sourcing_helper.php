<?php
// ============================================================
// AUCTION HUB GROUP — sourcing_helper.php
// Sourcing leads: vehicles found for sale elsewhere (Facebook, Gumtree, a
// dealer site, a referral). A lead is a person to contact, never a listing.
// It can only become a stock draft — and a draft made from a lead can only be
// published — when srcGate() passes: a live signed mandate to sell, and a
// passed inspection. Photos for the draft are our own (taken at inspection),
// never copied from the seller's post.
// ============================================================

require_once __DIR__ . '/stock_import_helper.php';   // stockImportDir()

const SRC_SOURCES  = ['facebook' => 'Facebook', 'gumtree' => 'Gumtree', 'dealer_site' => 'Dealer website', 'referral' => 'Referral', 'other' => 'Other'];
const SRC_STATUSES = ['new' => 'New', 'contacted' => 'Contacted', 'no_reply' => 'No reply', 'interested' => 'Interested', 'declined' => 'Declined', 'converted' => 'Converted'];

/** Private folder for a lead's mandate files (outside public_html, like stock drafts). */
function srcDir(int $leadId): string {
    $d = stockImportDir() . '/sourcing/' . $leadId;
    if (!is_dir($d)) @mkdir($d, 0750, true);
    if (!is_file(dirname($d) . '/.htaccess')) @file_put_contents(dirname($d) . '/.htaccess', "Require all denied\nDeny from all\n");
    return $d;
}

function srcLead(int $id): ?array {
    global $pdo;
    $st = $pdo->prepare("SELECT * FROM sourcing_leads WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Saves a lead; the same link twice updates the first one. Returns [id, error]. */
function srcSaveLead(array $in, int $adminId): array {
    global $pdo;
    $url = trim((string)($in['source_url'] ?? ''));
    if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $url)) return [0, 'Paste the link to the post or advert.'];
    $url = mb_substr($url, 0, 2000);
    $source = isset(SRC_SOURCES[$in['source'] ?? '']) ? $in['source'] : (preg_match('~facebook\.com|fb\.com~i', $url) ? 'facebook' : (preg_match('~gumtree~i', $url) ? 'gumtree' : 'other'));
    $cut = fn($k, $n) => ($v = trim(strip_tags((string)($in[$k] ?? '')))) === '' ? null : mb_substr($v, 0, $n);
    $hash = sha1(strtolower(preg_replace('~[?#].*$~', '', $url)) . '|' . (preg_match('~[?&](story_fbid|fbid|id|multi_permalinks)=([\w.]+)~', $url, $m) ? $m[2] : ''));
    $pdo->prepare("INSERT INTO sourcing_leads (source, source_url, url_hash, seller_name, seller_contact, vehicle_hint, notes, captured_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE seller_name = COALESCE(VALUES(seller_name), seller_name),
                       seller_contact = COALESCE(VALUES(seller_contact), seller_contact),
                       vehicle_hint = COALESCE(VALUES(vehicle_hint), vehicle_hint),
                       notes = COALESCE(VALUES(notes), notes), id = LAST_INSERT_ID(id)")
        ->execute([$source, $url, $hash, $cut('seller_name', 200), $cut('seller_contact', 300), $cut('vehicle_hint', 500), $cut('notes', 5000), $adminId ?: null]);
    return [(int)$pdo->lastInsertId(), ''];
}

/**
 * The gate. Returns ['ok' => bool, 'missing' => [reasons], 'mandate' => row|null, 'inspection' => row|null].
 * Needs a mandate that is signed and not expired, and the latest inspection to have passed.
 */
function srcGate(int $leadId): array {
    global $pdo;
    $m = $pdo->prepare("SELECT * FROM sourcing_mandates WHERE lead_id = ? AND signed_at <= CURDATE() AND (expires_at IS NULL OR expires_at >= CURDATE()) ORDER BY signed_at DESC, id DESC LIMIT 1");
    $m->execute([$leadId]);
    $mandate = $m->fetch() ?: null;
    $i = $pdo->prepare("SELECT * FROM sourcing_inspections WHERE lead_id = ? ORDER BY inspected_at DESC, id DESC LIMIT 1");
    $i->execute([$leadId]);
    $insp = $i->fetch() ?: null;
    $missing = [];
    if (!$mandate) $missing[] = 'a signed mandate to sell that has not expired';
    if (!$insp)    $missing[] = 'an inspection';
    elseif (!(int)$insp['passed']) $missing[] = 'a passed inspection (the latest one failed)';
    return ['ok' => !$missing, 'missing' => $missing, 'mandate' => $mandate, 'inspection' => $insp];
}

/** Mandate file path for download by an admin (names are checked). */
function srcMandatePath(int $leadId, string $file): ?string {
    if (!preg_match('/^mandate_\d+\.(pdf|jpg|jpeg|png)$/', $file)) return null;
    $p = stockImportDir() . "/sourcing/$leadId/$file";
    return is_file($p) ? $p : null;
}

/** The bookmark button: opens the Sourcing page with this post's link, author and text filled in. */
function srcBookmarklet(): string {
    $page = APP_URL . '/admin_sourcing.php';
    $js = "(function(){var a=document.querySelector('div[role=\"article\"]')||document;"
        . "var n=(a.querySelector('h2 a,h3 a,strong a')||{}).textContent||'';"
        . "var t=(a.querySelector('div[dir=\"auto\"]')||{}).innerText||document.title||'';"
        . "var u=location.href;"
        . "window.open('" . $page . "?new=1&url='+encodeURIComponent(u)+'&seller='+encodeURIComponent(n.trim().slice(0,200))+'&hint='+encodeURIComponent(t.trim().slice(0,500)),'_blank');})();";
    return 'javascript:' . rawurlencode($js);
}
