<?php
// ============================================================
// AUCTION HUB GROUP — admin_sourcing.php (admin only)
// Sourcing leads: vehicles we found for sale elsewhere. Save the post as a
// lead (or use the "Save to AHG" bookmark button on the post), contact the
// seller, record the signed mandate and the inspection. Only then can the
// lead become a stock draft, with our own photos — see sourcing_helper.php.
// ============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/finance_helper.php';   // finCsrfToken(), finCsrfOk()
require_once __DIR__ . '/sourcing_helper.php';

$token = getTokenFromRequest();
if (!$token) redirect('login.php', 'Admin access required.', 'error');
$currentUser = verifyJWT($token);
if (!$currentUser || $currentUser['role'] !== 'admin') redirect('user_dashboard.php', 'Access denied.', 'error');
syncSession($currentUser);
global $pdo;
ahgSchemaReady();
$adminId = (int)$currentUser['sub'];

// Mandate download (admin only, private folder)
if (isset($_GET['dl'], $_GET['id'])) {
    $p = srcMandatePath((int)$_GET['id'], (string)$_GET['dl']);
    if (!$p) { http_response_code(404); exit('File not found.'); }
    header('Content-Type: ' . ((new finfo(FILEINFO_MIME_TYPE))->file($p) ?: 'application/octet-stream'));
    header('Content-Disposition: inline; filename="' . basename($p) . '"');
    header('X-Robots-Tag: noindex');
    readfile($p);
    exit;
}

$msg = ''; $err = '';
$back = function (int $id = 0, string $m = '', string $e = ''): never {
    $q = array_filter(['id' => $id ?: null, 'msg' => $m ?: null, 'err' => $e ?: null]);
    header('Location: admin_sourcing.php' . ($q ? '?' . http_build_query($q) : ''));
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!finCsrfOk()) $back((int)($_POST['lead_id'] ?? 0), '', 'Your session expired. Please try again.');
    $act = (string)($_POST['act'] ?? '');
    $leadId = (int)($_POST['lead_id'] ?? 0);
    $lead = $leadId ? srcLead($leadId) : null;
    if ($act !== 'save_lead' && !$lead) $back(0, '', 'Lead not found.');

    switch ($act) {
        case 'save_lead':
            [$id, $e] = srcSaveLead($_POST, $adminId);
            $e ? $back(0, '', $e) : $back($id, 'Lead saved. Contact the seller and log what happens.');

        case 'status':
            $s = isset(SRC_STATUSES[$_POST['status'] ?? '']) ? $_POST['status'] : $lead['contact_status'];
            if ($s === 'converted' && !$lead['draft_id']) $back($leadId, '', '"Converted" is set automatically when a draft is created.');
            $note = trim(strip_tags((string)($_POST['note'] ?? '')));
            $notes = trim(($lead['notes'] ?? '') . ($note !== '' ? "\n" . date('d M H:i') . ' — ' . $note : ''));
            $pdo->prepare("UPDATE sourcing_leads SET contact_status = ?, notes = ?, seller_contact = COALESCE(NULLIF(?, ''), seller_contact) WHERE id = ?")
                ->execute([$s, mb_substr($notes, 0, 5000), mb_substr(trim((string)($_POST['seller_contact'] ?? '')), 0, 300), $leadId]);
            $back($leadId, 'Updated.');

        case 'mandate':
            $ref = mb_substr(trim(strip_tags((string)($_POST['mandate_ref'] ?? ''))), 0, 200);
            $signed = (string)($_POST['signed_at'] ?? '');
            $expires = (string)($_POST['expires_at'] ?? '');
            if ($ref === '' || !strtotime($signed)) $back($leadId, '', 'Enter the mandate reference and the date it was signed.');
            if ($expires !== '' && strtotime($expires) < strtotime($signed)) $back($leadId, '', 'The expiry date is before the signing date.');
            $f = $_FILES['mandate_file'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) $back($leadId, '', 'Upload the signed mandate (PDF or photo).');
            $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name'])] ?? null;
            if (!$ext || $f['size'] > 15 * 1024 * 1024) $back($leadId, '', 'The mandate must be a PDF, JPG or PNG under 15 MB.');
            $file = 'mandate_' . time() . '.' . $ext;
            if (!move_uploaded_file($f['tmp_name'], srcDir($leadId) . '/' . $file)) $back($leadId, '', 'Could not save the file.');
            $pdo->prepare("INSERT INTO sourcing_mandates (lead_id, mandate_ref, file_name, signed_at, expires_at, added_by) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$leadId, $ref, $file, date('Y-m-d', strtotime($signed)), $expires !== '' ? date('Y-m-d', strtotime($expires)) : null, $adminId]);
            $back($leadId, 'Mandate recorded.');

        case 'inspection':
            $insp = mb_substr(trim(strip_tags((string)($_POST['inspector'] ?? ''))), 0, 200);
            $rep  = mb_substr(trim(strip_tags((string)($_POST['report_ref'] ?? ''))), 0, 300);
            $when = (string)($_POST['inspected_at'] ?? '');
            if ($insp === '' || $rep === '' || !strtotime($when) || !isset($_POST['passed'])) $back($leadId, '', 'Fill in the inspector, report number, date and result.');
            $pdo->prepare("INSERT INTO sourcing_inspections (lead_id, inspector, report_ref, passed, inspected_at, notes, added_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([$leadId, $insp, $rep, $_POST['passed'] === '1' ? 1 : 0, date('Y-m-d', strtotime($when)), mb_substr(trim(strip_tags((string)($_POST['notes'] ?? ''))), 0, 2000), $adminId]);
            $back($leadId, 'Inspection recorded.');

        case 'draft':
            $g = srcGate($leadId);
            if (!$g['ok']) $back($leadId, '', 'Not yet: this lead still needs ' . implode(' and ', $g['missing']) . '.');
            if ($lead['draft_id']) $back($leadId, '', 'A draft already exists for this lead.');
            $title = mb_substr(trim(strip_tags((string)($_POST['title'] ?? ''))), 0, 255);
            if (mb_strlen($title) < 3) $back($leadId, '', 'Enter the vehicle name.');
            $files = [];
            foreach ((array)($_FILES['photos']['tmp_name'] ?? []) as $i => $tmp) {
                $files[] = ['tmp_name' => $tmp, 'error' => $_FILES['photos']['error'][$i], 'size' => $_FILES['photos']['size'][$i]];
            }
            if (!$files) $back($leadId, '', 'Add your own photos from the inspection.');
            $draftId = saveUploadDraft([
                'branch_id' => (int)($_POST['branch_id'] ?? 0) ?: null, 'title' => $title,
                'description' => trim(strip_tags((string)($_POST['description'] ?? ''))),
                'year' => (int)($_POST['year'] ?? 0) ?: null, 'make_id' => (int)($_POST['make_id'] ?? 0) ?: null,
                'mileage' => (int)preg_replace('/\D/', '', (string)($_POST['mileage'] ?? '')) ?: null,
                'price' => (float)preg_replace('/[^\d.]/', '', (string)($_POST['price'] ?? '')) ?: null,
            ], $files, $adminId);
            $saved = json_decode((string)$pdo->query("SELECT photos FROM stock_drafts WHERE id = " . (int)$draftId)->fetchColumn(), true) ?: [];
            if (!$saved) {
                stockRemoveDraftFiles($draftId);
                $pdo->prepare("DELETE FROM stock_drafts WHERE id = ?")->execute([$draftId]);
                $back($leadId, '', 'None of the photos could be used. Upload JPG, PNG or WEBP photos.');
            }
            $pdo->prepare("UPDATE stock_drafts SET source = 'sourcing', sourcing_lead_id = ? WHERE id = ?")->execute([$leadId, $draftId]);
            $pdo->prepare("UPDATE sourcing_leads SET draft_id = ?, contact_status = 'converted' WHERE id = ?")->execute([$draftId, $leadId]);
            $back($leadId, 'Draft created. Check it under Import Vehicles → Drafts to check, then publish.');
    }
    $back($leadId);
}

$msg = (string)($_GET['msg'] ?? '');
$err = (string)($_GET['err'] ?? '');
$csrf = finCsrfToken();
$id = (int)($_GET['id'] ?? 0);
$lead = $id ? srcLead($id) : null;
$status = isset(SRC_STATUSES[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$counts = array_fill_keys(array_keys(SRC_STATUSES), 0);
foreach ($pdo->query("SELECT contact_status, COUNT(*) n FROM sourcing_leads GROUP BY contact_status") as $r) $counts[$r['contact_status']] = (int)$r['n'];
$leads = [];
if (!$lead) {
    $st = $pdo->prepare("SELECT * FROM sourcing_leads" . ($status !== '' ? " WHERE contact_status = ?" : '') . " ORDER BY FIELD(contact_status,'interested','new','contacted','no_reply','converted','declined'), updated_at DESC LIMIT 300");
    $st->execute($status !== '' ? [$status] : []);
    $leads = $st->fetchAll();
}
$makes = $pdo->query("SELECT id, name FROM makes ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
$branches = $pdo->query("SELECT id, name FROM branches ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
$pre = ['url' => (string)($_GET['url'] ?? ''), 'seller' => (string)($_GET['seller'] ?? ''), 'hint' => (string)($_GET['hint'] ?? '')];
header('X-Robots-Tag: noindex, nofollow');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Sourcing Leads — Auction Hub Group Admin</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<style>
  * { box-sizing:border-box; }
  body { font-family:Arial,Helvetica,sans-serif; background:#f4f6fb; color:#1a1a1a; margin:0; }
  .wrap { max-width:1100px; margin:0 auto; padding:14px; }
  h1 { color:#001F5C; font-size:1.35rem; margin:4px 0; } h2 { color:#001F5C; font-size:1.05rem; margin:0 0 .6rem; }
  a { color:#005BA1; } .muted { color:#5b6b7f; font-size:.86rem; }
  .card { background:#fff; border:1px solid #dde4ee; border-radius:12px; padding:14px; margin:12px 0; }
  .grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; } @media (max-width:760px){ .grid { grid-template-columns:1fr; } }
  label { display:flex; flex-direction:column; gap:3px; font-size:.8rem; font-weight:700; color:#445; margin-bottom:8px; }
  input, select, textarea { font:inherit; min-height:42px; border:1px solid #cdd7e4; border-radius:8px; padding:8px 10px; font-weight:400; }
  .btn { display:inline-flex; align-items:center; gap:6px; min-height:42px; padding:0 14px; border-radius:8px; border:0; font-weight:700; cursor:pointer; text-decoration:none; background:#005BA1; color:#fff; }
  .btn.ghost { background:#fff; color:#005BA1; border:1px solid #005BA1; } .btn[disabled], fieldset:disabled .btn { opacity:.45; cursor:not-allowed; }
  .chips { display:flex; gap:6px; flex-wrap:wrap; } .chip { padding:6px 12px; border-radius:999px; background:#e8eef6; color:#334; text-decoration:none; font-size:.85rem; font-weight:700; } .chip.on { background:#001F5C; color:#fff; }
  table { width:100%; border-collapse:collapse; font-size:.88rem; } td, th { padding:8px; border-bottom:1px solid #eef2f6; text-align:left; vertical-align:top; }
  .st { display:inline-block; padding:2px 8px; border-radius:6px; font-size:.75rem; font-weight:700; background:#eef2f7; }
  .st-new { background:#e0edff; color:#0b4a9c; } .st-interested { background:#e8f7ee; color:#14532d; } .st-declined { background:#fde8e8; color:#9b1c1c; } .st-converted { background:#fff4e5; color:#8a5a00; }
  .gate { border-left:4px solid #dc2626; background:#fff5f5; padding:10px 12px; border-radius:8px; } .gate.ok { border-color:#16a34a; background:#f0fdf4; }
  .alert { padding:10px 12px; border-radius:8px; margin:10px 0; } .alert.ok { background:#e8f7ee; color:#14532d; } .alert.err { background:#fde8e8; color:#9b1c1c; }
  .wrapx { overflow-x:auto; }
</style>
</head>
<body>
<div class="wrap">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
    <div><h1><i class="fas fa-binoculars"></i> Sourcing Leads</h1>
      <div class="muted">Vehicles found for sale elsewhere. A lead is someone to contact, not a listing: it becomes a draft only with a signed mandate and a passed inspection.</div></div>
    <a href="admin_dashboard.php?tab=stock">← Import Vehicles</a>
  </div>
  <?php if ($msg !== ''): ?><div class="alert ok"><?= e($msg) ?></div><?php endif; ?>
  <?php if ($err !== ''): ?><div class="alert err"><?= e($err) ?></div><?php endif; ?>

<?php if (!$lead): ?>
  <div class="grid">
    <div class="card">
      <h2><i class="fas fa-plus"></i> Save a lead</h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="save_lead">
        <label>Link to the post or advert *<input type="url" name="source_url" required value="<?= e($pre['url']) ?>" placeholder="https://www.facebook.com/…"></label>
        <label>Seller<input name="seller_name" maxlength="200" value="<?= e($pre['seller']) ?>"></label>
        <label>Seller's contact (phone / profile)<input name="seller_contact" maxlength="300"></label>
        <label>What the post says (vehicle)<textarea name="vehicle_hint" rows="3" maxlength="500"><?= e($pre['hint']) ?></textarea></label>
        <label>Notes<textarea name="notes" rows="2"></textarea></label>
        <button class="btn"><i class="fas fa-floppy-disk"></i> Save lead</button>
      </form>
    </div>
    <div class="card">
      <h2><i class="fas fa-bookmark"></i> "Save to AHG" button</h2>
      <p class="muted">Drag this button to your browser's bookmarks bar. On a Facebook post (or any advert), tap it: this page opens with the link, the seller and the post text filled in. Check them, add the contact and save. Nothing is copied into our listings.</p>
      <p><a class="btn ghost" href="<?= e(srcBookmarklet()) ?>" onclick="alert('Drag this button to your bookmarks bar, then use it on a post.');return false;"><i class="fas fa-bookmark"></i> Save to AHG</a></p>
      <p class="muted">On a phone: open the post, copy its link (Share → Copy link) and paste it in "Save a lead".</p>
      <p class="muted"><strong>Before you contact a seller:</strong> many "bank repossessed" posts are scams. Never pay anyone, and never list a vehicle until it is in our hands with a signed mandate and a passed inspection. Seller details are kept only to follow up the lead.</p>
    </div>
  </div>

  <div class="card">
    <div class="chips" style="margin-bottom:10px">
      <a class="chip<?= $status === '' ? ' on' : '' ?>" href="admin_sourcing.php">All (<?= array_sum($counts) ?>)</a>
      <?php foreach (SRC_STATUSES as $k => $l): ?><a class="chip<?= $status === $k ? ' on' : '' ?>" href="?status=<?= $k ?>"><?= $l ?> (<?= $counts[$k] ?>)</a><?php endforeach; ?>
    </div>
    <div class="wrapx"><table>
      <tr><th>Lead</th><th>Seller</th><th>Status</th><th>Updated</th></tr>
      <?php foreach ($leads as $l): ?>
        <tr><td><a href="?id=<?= (int)$l['id'] ?>"><strong>#<?= (int)$l['id'] ?></strong> <?= e(mb_strimwidth((string)($l['vehicle_hint'] ?: $l['source_url']), 0, 80, '…')) ?></a><br><span class="muted"><?= e(SRC_SOURCES[$l['source']] ?? $l['source']) ?></span></td>
          <td><?= e((string)$l['seller_name']) ?><br><span class="muted"><?= e((string)$l['seller_contact']) ?></span></td>
          <td><span class="st st-<?= e($l['contact_status']) ?>"><?= e(SRC_STATUSES[$l['contact_status']] ?? $l['contact_status']) ?></span></td>
          <td class="muted"><?= e(safeDate('d M H:i', $l['updated_at'])) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$leads): ?><tr><td colspan="4" class="muted">No leads yet.</td></tr><?php endif; ?>
    </table></div>
  </div>

<?php else: $g = srcGate($id);
    $mandates = $pdo->prepare("SELECT * FROM sourcing_mandates WHERE lead_id = ? ORDER BY id DESC"); $mandates->execute([$id]); $mandates = $mandates->fetchAll();
    $insps = $pdo->prepare("SELECT * FROM sourcing_inspections WHERE lead_id = ? ORDER BY id DESC"); $insps->execute([$id]); $insps = $insps->fetchAll(); ?>
  <p><a href="admin_sourcing.php">← All leads</a></p>
  <div class="card">
    <h2>Lead #<?= $id ?> <span class="st st-<?= e($lead['contact_status']) ?>"><?= e(SRC_STATUSES[$lead['contact_status']]) ?></span></h2>
    <p><a href="<?= e($lead['source_url']) ?>" target="_blank" rel="noopener noreferrer">Open the post (<?= e(SRC_SOURCES[$lead['source']] ?? $lead['source']) ?>)</a></p>
    <p><strong>Seller:</strong> <?= e((string)$lead['seller_name'] ?: '—') ?> · <strong>Contact:</strong> <?= e((string)$lead['seller_contact'] ?: '—') ?></p>
    <?php if ($lead['vehicle_hint']): ?><p class="muted"><?= nl2br(e($lead['vehicle_hint'])) ?></p><?php endif; ?>
    <?php if ($lead['notes']): ?><pre style="white-space:pre-wrap;background:#f6f8fb;padding:8px;border-radius:8px;font-size:.82rem"><?= e($lead['notes']) ?></pre><?php endif; ?>
    <form method="post" class="grid" style="align-items:end">
      <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="status"><input type="hidden" name="lead_id" value="<?= $id ?>">
      <label>Status<select name="status"><?php foreach (SRC_STATUSES as $k => $l): if ($k === 'converted' && !$lead['draft_id']) continue; ?><option value="<?= $k ?>"<?= $k === $lead['contact_status'] ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
      <label>Seller's contact<input name="seller_contact" value="<?= e((string)$lead['seller_contact']) ?>"></label>
      <label style="grid-column:1/-1">Log a call or message<input name="note" placeholder="e.g. Spoke to seller, vehicle at Midrand, will send mandate"></label>
      <div><button class="btn"><i class="fas fa-check"></i> Update</button></div>
    </form>
  </div>

  <div class="card"><div class="gate<?= $g['ok'] ? ' ok' : '' ?>">
    <?php if ($g['ok']): ?><strong><i class="fas fa-circle-check"></i> Ready:</strong> signed mandate <?= e($g['mandate']['mandate_ref']) ?> and a passed inspection (<?= e($g['inspection']['report_ref']) ?>). This lead can become a draft.
    <?php else: ?><strong><i class="fas fa-lock"></i> Not listable yet.</strong> Still needed: <?= e(implode(' and ', $g['missing'])) ?>.<?php endif; ?>
  </div></div>

  <div class="grid">
    <div class="card">
      <h2><i class="fas fa-file-signature"></i> Mandate to sell</h2>
      <?php foreach ($mandates as $m): ?><p class="muted"><strong><?= e($m['mandate_ref']) ?></strong> · signed <?= e(safeDate('d M Y', $m['signed_at'])) ?><?= $m['expires_at'] ? ' · expires ' . e(safeDate('d M Y', $m['expires_at'])) : '' ?> · <a href="?id=<?= $id ?>&amp;dl=<?= e(urlencode((string)$m['file_name'])) ?>" target="_blank">view</a></p><?php endforeach; ?>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="mandate"><input type="hidden" name="lead_id" value="<?= $id ?>">
        <label>Mandate reference *<input name="mandate_ref" required maxlength="200"></label>
        <div class="grid"><label>Signed on *<input type="date" name="signed_at" required></label><label>Expires on<input type="date" name="expires_at"></label></div>
        <label>Signed mandate (PDF / photo) *<input type="file" name="mandate_file" accept="application/pdf,image/jpeg,image/png" required></label>
        <button class="btn ghost"><i class="fas fa-upload"></i> Record mandate</button>
      </form>
    </div>
    <div class="card">
      <h2><i class="fas fa-clipboard-check"></i> Inspection</h2>
      <?php foreach ($insps as $i): ?><p class="muted"><strong><?= (int)$i['passed'] ? 'Passed' : 'Failed' ?></strong> · <?= e($i['inspector']) ?> · <?= e($i['report_ref']) ?> · <?= e(safeDate('d M Y', $i['inspected_at'])) ?></p><?php endforeach; ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="inspection"><input type="hidden" name="lead_id" value="<?= $id ?>">
        <label>Inspector (e.g. DEKRA branch) *<input name="inspector" required maxlength="200"></label>
        <div class="grid"><label>Report number *<input name="report_ref" required maxlength="300"></label><label>Date *<input type="date" name="inspected_at" required></label></div>
        <label>Result *<select name="passed" required><option value="">Choose…</option><option value="1">Passed</option><option value="0">Failed</option></select></label>
        <label>Notes<input name="notes"></label>
        <button class="btn ghost"><i class="fas fa-check"></i> Record inspection</button>
      </form>
    </div>
  </div>

  <div class="card">
    <h2><i class="fas fa-car"></i> Create a stock draft</h2>
    <?php if ($lead['draft_id']): ?>
      <p>Draft #<?= (int)$lead['draft_id'] ?> was created from this lead. Check and publish it under <a href="admin_dashboard.php?tab=stock">Import Vehicles → Drafts to check</a>.</p>
    <?php else: ?>
      <p class="muted">Use your <strong>own photos from the inspection</strong>, not the seller's. The draft goes to Drafts to check; publishing checks the mandate and inspection again.</p>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="draft"><input type="hidden" name="lead_id" value="<?= $id ?>">
        <fieldset <?= $g['ok'] ? '' : 'disabled' ?> style="border:0;padding:0;margin:0">
          <label>Vehicle name *<input name="title" required maxlength="255" placeholder="2019 Toyota Hilux 2.8 GD-6 Raider D/C"></label>
          <div class="grid">
            <label>Make<select name="make_id"><option value="">—</option><?php foreach ($makes as $mid => $mn): ?><option value="<?= (int)$mid ?>"><?= e($mn) ?></option><?php endforeach; ?></select></label>
            <label>Branch<select name="branch_id"><option value="">—</option><?php foreach ($branches as $bid => $bn): ?><option value="<?= (int)$bid ?>"><?= e($bn) ?></option><?php endforeach; ?></select></label>
            <label>Year<input type="number" name="year" min="1980" max="<?= date('Y') + 1 ?>"></label>
            <label>Mileage (km)<input name="mileage" inputmode="numeric"></label>
            <label>Starting price (R)<input name="price" inputmode="decimal"></label>
            <label>Our photos *<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required></label>
          </div>
          <label>Description<textarea name="description" rows="3"></textarea></label>
          <button class="btn"><i class="fas fa-plus"></i> Create draft</button>
        </fieldset>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>
</div>
</body>
</html>
