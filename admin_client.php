<?php
// ============================================================
// AUCTION HUB GROUP — admin_client.php (admin only)
// Client file: everything one client has done, on one page, grouped
// by desk — Registration, Finance, Pre-auction, General enquiries —
// plus refunds. Found by email and/or phone (?email=…&phone=…).
// Built for phones: one column, big tap targets, Call / WhatsApp / Email.
// ============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/finance_helper.php';
require_once __DIR__ . '/leads_helper.php';

$token = getTokenFromRequest();
if (!$token) redirect('login.php', 'Admin access required.', 'error');
$currentUser = verifyJWT($token);
if (!$currentUser || $currentUser['role'] !== 'admin') redirect('user_dashboard.php', 'Access denied.', 'error');
syncSession($currentUser);
global $pdo;
ahgSchemaReady();
header('X-Robots-Tag: noindex, nofollow');

$email = leadCleanEmail((string)($_GET['email'] ?? '')) ?: null;
$phone9 = leadPhoneKey((string)($_GET['phone'] ?? ''));
$askedName = trim((string)($_GET['name'] ?? ''));

/** Rows matching this client by email or by the last 9 digits of the phone number. */
$match = function (string $sql, string $emailCol, string $phoneCol) use ($pdo, $email, $phone9): array {
    $w = []; $a = [];
    if ($email)  { $w[] = "LOWER(TRIM($emailCol)) = ?"; $a[] = $email; }
    if ($phone9) { $w[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($phoneCol,' ',''),'-',''),'+',''),'(',''),')','') LIKE ?"; $a[] = '%' . $phone9; }
    if (!$w) return [];
    try { $st = $pdo->prepare(str_replace('{match}', '(' . implode(' OR ', $w) . ')', $sql)); $st->execute($a); return $st->fetchAll(); }
    catch (Throwable $e) { error_log('[AHG client file] ' . $e->getMessage()); return []; }
};

$users   = $match("SELECT id, full_name, email, phone, bidder_status, bidder_number, created_at, pop_uploaded_at, bank_name FROM users WHERE role = 'user' AND {match} ORDER BY id DESC", 'email', 'phone');
$enq     = $match("SELECT e.*, a.item_name, a.year AS a_year FROM enquiries e LEFT JOIN auctions a ON a.id = e.auction_id WHERE {match} ORDER BY e.created_at DESC LIMIT 200", 'e.email', 'e.phone');
$apps    = array_map('finDecode', $match("SELECT * FROM client_applications WHERE {match} ORDER BY created_at DESC LIMIT 100", 'email', 'phone'));
$paInv   = $match("SELECT id, invoice_number, status, total_price, commitment_fee_amount, vehicle_description AS vehicle_name, created_at FROM preauction_invoices WHERE {match} ORDER BY id DESC LIMIT 100", 'buyer_email', 'buyer_phone');
$uids    = array_map(fn($u) => (int)$u['id'], $users);
$banks = $refunds = [];
if ($uids) {
    $in = implode(',', $uids);
    try { $banks   = $pdo->query("SELECT id, user_id, status, created_at FROM bank_detail_requests WHERE user_id IN ($in) ORDER BY id DESC")->fetchAll(); } catch (Throwable $e) {}
    try { $refunds = $pdo->query("SELECT id, reference_type, reference_number, refund_amount, status, created_at FROM refund_requests WHERE user_id IN ($in) ORDER BY id DESC")->fetchAll(); } catch (Throwable $e) {}
}

// Who: the best name, email and phone across everything found
$name = $askedName; $mail = $email; $tel = $_GET['phone'] ?? '';
foreach (array_merge($users, $apps, $enq) as $r) {
    $n = trim((string)($r['full_name'] ?? $r['name'] ?? ''));
    if (mb_strlen($n) > mb_strlen($name)) $name = $n;
    $mail = $mail ?: leadCleanEmail($r['email'] ?? '');
    if (!leadPhoneKey($tel) && leadPhoneKey($r['phone'] ?? '')) $tel = (string)$r['phone'];
}
$wa = leadWaNumber($tel);

// Which bank they are with: every bank they named (newest first), from registration, enquiries and applications
$banks_named = [];
$addBank = function ($b, $where, $at) use (&$banks_named) {
    $b = trim((string)$b);
    if ($b === '') return;
    $k = strtolower($b);
    if (!isset($banks_named[$k]) || $at > $banks_named[$k]['at']) $banks_named[$k] = ['name' => $b, 'where' => $where, 'at' => (string)$at];
};
foreach ($users as $u) $addBank($u['bank_name'] ?? '', 'registration', $u['created_at']);
foreach ($enq as $r)   $addBank($r['bank_name'] ?? '', (ENQUIRY_TYPES[$r['type']] ?? 'enquiry'), $r['created_at']);
foreach ($apps as $a)  $addBank($a['details']['bank']['name'] ?? '', ($a['kind'] === 'finance' ? 'finance application' : 'pre-auction request'), $a['created_at']);
uasort($banks_named, fn($x, $y) => strcmp($y['at'], $x['at']));
$banks_named = array_values($banks_named);
$leadKey = leadKey($mail, $tel, 'x');
$status = null;
try { $st = $pdo->prepare("SELECT * FROM lead_status WHERE lead_key = ?"); $st->execute([$leadKey]); $status = $st->fetch() ?: null; } catch (Throwable $e) {}

// Desks
$byTopic = ['registration' => [], 'finance' => [], 'preauction' => [], 'general' => []];
foreach ($enq as $r) $byTopic[leadEntryTopic(['type' => 'enquiry', 'enq_type' => $r['type']])][] = $r;
$appsBy = ['finance' => array_values(array_filter($apps, fn($a) => $a['kind'] === 'finance')), 'preauction' => array_values(array_filter($apps, fn($a) => $a['kind'] === 'preauction'))];
$count = [
    'registration' => count($users) + count($byTopic['registration']) + count($banks),
    'finance'      => count($appsBy['finance']) + count($byTopic['finance']),
    'preauction'   => count($appsBy['preauction']) + count($paInv) + count($byTopic['preauction']),
    'general'      => count($byTopic['general']),
    'refunds'      => count($refunds),
];
$found = array_sum($count) > 0;
$bidderLabel0 = ['pending_approval' => 'Proof of payment waiting for approval', 'pending_payment' => 'Deposit not paid', 'registered' => 'Deposit not paid'];
// ── WhatsApp next steps: one tap opens WhatsApp with the right message for where they are ──
$latestEnq = fn(string $t) => $byTopic[$t][0] ?? null;   // newest first
$person = function (?array $r) use ($name, $tel, $mail, $users): array {
    return ['name' => $name, 'phone' => $tel, 'email' => $mail, 'type' => 'enquiry',
            'vehicle' => $r && $r['item_name'] ? leadVehicleTitle($r['a_year'], $r['item_name']) : '',
            'auction_id' => $r['auction_id'] ?? null, 'user_id' => $users[0]['id'] ?? null,
            'bidder_status' => $users[0]['bidder_status'] ?? null];
};
$next = [];   // [label, hint, url, template]
$finalStatus = ['completed', 'cancelled', 'refund', 'declined'];
foreach ($apps as $a) {
    if (in_array($a['status'], $finalStatus, true)) continue;
    $next[] = [($a['kind'] === 'finance' ? 'Finance ' : 'Pre-auction ') . finRef($a), FIN_STATUS_LABELS[$a['kind']][$a['status']] ?? $a['status'], finAdminWhatsAppUrl($a), 'app_' . $a['status']];
}
foreach (['finance' => 'Finance enquiry: send the application link', 'preauction' => 'Pre-auction enquiry: send the request link'] as $t => $lbl) {
    if ($byTopic[$t] && !$appsBy[$t]) {   // asked, but has not applied yet
        $p = $person($latestEnq($t)); $tpl = leadNextStepTpl($p, $t);
        $next[] = [$lbl, $p['vehicle'] ?: 'No vehicle named', leadWaLink($p, $tpl), $tpl];
    }
}
if ($users && ($users[0]['bidder_status'] ?? '') !== 'verified_bidder') {
    $p = $person(null); $tpl = leadNextStepTpl($p, 'registration');
    $next[] = [$tpl === 'register_pop' ? 'Registration: tell them we are verifying' : 'Registration: remind them to pay the deposit', $bidderLabel0[$users[0]['bidder_status']] ?? '', leadWaLink($p, $tpl), $tpl];
}
$anyEnq = $enq[0] ?? null;
$p = $person($anyEnq ?: null);
if (!$p['vehicle'] && $apps) $p['vehicle'] = (string)$apps[0]['vehicle'];
$next[] = ['Ask: are you going ahead?', 'Reply 1 yes · 2 question · 3 not now', leadWaLink($p, 'proceed_check'), 'proceed_check'];
$next = array_values(array_filter($next, fn($n) => $n[2] !== ''));

$bidderLabel = ['verified_bidder' => 'Verified bidder', 'pending_approval' => 'Proof of payment waiting for approval', 'pending_payment' => 'Registered — deposit not paid', 'registered' => 'Registered — deposit not paid'];
$enqLine = function (array $r): string {
    return '<div class="cf-item"><div class="cf-top"><strong>' . e(ENQUIRY_TYPES[$r['type']] ?? 'Enquiry') . '</strong><span class="cf-when">' . e(safeDate('d M Y H:i', $r['created_at'])) . '</span></div>'
        . ($r['item_name'] ? '<div>' . e(leadVehicleTitle($r['a_year'], $r['item_name'])) . ($r['auction_id'] ? ' · <a href="' . APP_URL . '/auction.php?id=' . (int)$r['auction_id'] . '" target="_blank">lot ' . (int)$r['auction_id'] . '</a>' : '') . '</div>' : '')
        . (!empty($r['bank_name']) ? '<div class="cf-when"><i class="fas fa-building-columns"></i> Bank: ' . e($r['bank_name']) . '</div>' : '')
        . ($r['message'] ? '<p class="cf-msg">' . nl2br(e(trim($r['message']))) . '</p>' : '')
        . '<span class="cf-pill' . ($r['status'] === 'new' ? ' new' : '') . '">' . e(ucfirst((string)$r['status'])) . '</span></div>';
};
$appLine = function (array $a): string {
    return '<a class="cf-item cf-link" href="admin_dashboard.php?tab=applications&amp;kind=' . e($a['kind']) . '&amp;app=' . (int)$a['id'] . '">'
        . '<div class="cf-top"><strong>' . e(finRef($a)) . '</strong><span class="cf-when">' . e(safeDate('d M Y', $a['created_at'])) . '</span></div>'
        . '<div>' . e((string)$a['vehicle']) . ' · ' . formatRand((float)$a['price']) . '</div>'
        . (!empty($a['details']['bank']['name']) ? '<div class="cf-when"><i class="fas fa-building-columns"></i> Bank: ' . e($a['details']['bank']['name']) . '</div>' : '')
        . '<div class="cf-badge">' . finBadge($a) . ($a['buyer_code'] ? ' <small>Buyer Code ' . e($a['buyer_code']) . '</small>' : '') . '</div>'
        . '<span class="cf-open">Open <i class="fas fa-chevron-right"></i></span></a>';
};
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= e($name ?: 'Client file') ?> — Client file — <?= e(COMPANY_TRADING_AS) ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link rel="stylesheet" href="style.css">
<style>
  body { background:#f4f6fb; margin:0; display:block; }
  .cf, .cf * { box-sizing:border-box; }
  .cf { width:100%; min-width:0; max-width:760px; margin:0 auto; padding:12px 12px 90px; font-family:Arial,Helvetica,sans-serif; color:#1a1a1a; }
  .cf a { color:#005BA1; }
  .cf-back { display:inline-flex; align-items:center; gap:6px; min-height:44px; font-weight:700; text-decoration:none; }
  .cf-head { background:linear-gradient(135deg,#001F5C,#005BA1); color:#fff; border-radius:14px; padding:16px; }
  .cf-head h1 { margin:0 0 4px; font-size:1.35rem; color:#fff; }
  .cf-head .sub { font-size:.88rem; opacity:.9; overflow-wrap:anywhere; }
  .cf-bank { margin-top:8px; font-size:.95rem; color:#fff; } .cf-bank strong { font-size:1.05rem; color:#fff; background:rgba(255,255,255,.16); padding:1px 8px; border-radius:6px; } .cf-bank small { opacity:.85; } .cf-bank em { opacity:.8; }
  .cf-stage { display:inline-block; margin-top:8px; background:rgba(255,255,255,.18); padding:3px 10px; border-radius:999px; font-size:.78rem; font-weight:700; }
  .cf-acts { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; margin:12px 0; }
  .cf-acts a { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:4px; min-height:56px; border-radius:12px; background:#fff; border:1px solid #dde4ee; font-weight:700; font-size:.82rem; text-decoration:none; color:#001F5C; }
  .cf-acts a i { font-size:1.15rem; } .cf-acts .wa { color:#128C7E; } .cf-acts a.off { opacity:.35; pointer-events:none; }
  .cf-chips { display:flex; gap:6px; overflow-x:auto; padding:2px 0 10px; position:sticky; top:0; background:#f4f6fb; z-index:5; scrollbar-width:none; }
  .cf-chips a { flex:0 0 auto; padding:8px 14px; border-radius:999px; background:#fff; border:1px solid #d0dce8; font-weight:700; font-size:.84rem; text-decoration:none; color:#334; min-height:38px; display:flex; align-items:center; gap:6px; }
  .cf-chips a b { background:#001F5C; color:#fff; border-radius:999px; padding:0 7px; font-size:.75rem; }
  .cf-chips a.empty { opacity:.5; }
  .cf-sec { background:#fff; border:1px solid #dde4ee; border-radius:14px; margin:12px 0; overflow:hidden; scroll-margin-top:60px; }
  .cf-sec h2 { margin:0; padding:12px 14px; font-size:1rem; color:#001F5C; background:#f1f5fb; display:flex; align-items:center; gap:8px; }
  .cf-sec h2 .n { margin-left:auto; font-size:.8rem; color:#5b6b7f; }
  .cf-body { padding:4px 14px 12px; }
  .cf-item { display:block; padding:12px 0; border-bottom:1px solid #eef2f7; font-size:.9rem; color:inherit; text-decoration:none; position:relative; }
  .cf-item:last-child { border-bottom:0; }
  .cf-link { padding-right:64px; } .cf-link:active { background:#f6f9ff; }
  .cf-top { display:flex; justify-content:space-between; gap:8px; flex-wrap:wrap; margin-bottom:3px; }
  .cf-when { color:#6b7385; font-size:.8rem; }
  .cf-msg { margin:6px 0; padding:8px 10px; background:#f6f8fb; border-radius:8px; font-size:.86rem; white-space:normal; overflow-wrap:anywhere; }
  .cf-pill { display:inline-block; font-size:.72rem; font-weight:700; padding:2px 8px; border-radius:6px; background:#eef2f7; color:#445; }
  .cf-pill.new { background:#e0edff; color:#0b4a9c; } .cf-pill.ok { background:#e8f7ee; color:#14532d; } .cf-pill.wait { background:#fff4e5; color:#8a5a00; }
  .cf-badge { margin-top:4px; } .cf-badge .badge { white-space:normal; }
  .cf-open { position:absolute; right:0; top:50%; transform:translateY(-50%); font-weight:700; font-size:.82rem; color:#005BA1; }
  .cf-none { color:#6b7385; font-size:.88rem; padding:10px 0; margin:0; }
  .cf-note { background:#fffaf0; border:1px solid #f5d58a; border-radius:10px; padding:10px 12px; font-size:.86rem; margin:10px 0; white-space:pre-wrap; }
  .cf-next h2 { background:#e9f8ef; color:#0f5132; }
  .cf-wa { display:flex; align-items:center; gap:12px; min-height:56px; padding:10px 12px; margin:8px 0; border-radius:12px; background:#0f7a5c; color:#fff !important; text-decoration:none; }
  .cf-wa:active { filter:brightness(.92); }
  .cf-wa i { font-size:1.4rem; flex:0 0 auto; }
  .cf-wa span { display:flex; flex-direction:column; line-height:1.25; min-width:0; }
  .cf-wa strong { font-size:.92rem; color:#fff; } .cf-wa small { font-size:.78rem; color:#e6fff5; overflow-wrap:anywhere; }
  .cf-tip { font-size:.78rem; color:#5b6b7f; margin:6px 0 0; }
  .cf-desk-link { display:inline-flex; align-items:center; gap:6px; min-height:40px; font-weight:700; font-size:.84rem; text-decoration:none; }
</style>
</head>
<body>
<div class="cf">
  <a class="cf-back" href="javascript:history.length>1?history.back():location.href='admin_dashboard.php?tab=overview'"><i class="fas fa-arrow-left"></i> Back</a>

  <div class="cf-head">
    <h1><i class="fas fa-folder-open"></i> <?= e($name ?: 'Client') ?></h1>
    <div class="sub"><?= e($tel ?: 'No phone') ?><?= $mail ? ' · ' . e($mail) : '' ?></div>
    <div class="cf-bank"><i class="fas fa-building-columns"></i> Bank:
      <?php if ($banks_named): ?><strong><?= e($banks_named[0]['name']) ?></strong>
        <?php if (count($banks_named) > 1): ?><small>(also named: <?= e(implode(', ', array_map(fn($b) => $b['name'], array_slice($banks_named, 1)))) ?>)</small><?php endif; ?>
      <?php else: ?><em>not given yet</em><?php endif; ?>
    </div>
    <?php if ($status): ?><span class="cf-stage">Follow-up: <?= e(LEAD_STAGES[$status['stage']] ?? $status['stage']) ?><?= $status['call_back_at'] ? ' · call back ' . e(safeDate('d M', $status['call_back_at'])) : '' ?></span><?php endif; ?>
  </div>

  <div class="cf-acts">
    <a href="tel:<?= e(preg_replace('/[^\d+]/', '', (string)$tel)) ?>" class="<?= leadPhoneKey($tel) ? '' : 'off' ?>"><i class="fas fa-phone"></i>Call</a>
    <a href="<?= $wa ? 'https://wa.me/' . e($wa) : '#' ?>" target="_blank" rel="noopener" class="wa<?= $wa ? '' : ' off' ?>"><i class="fab fa-whatsapp"></i>WhatsApp</a>
    <a href="<?= $mail ? 'mailto:' . e($mail) : '#' ?>" class="<?= $mail ? '' : 'off' ?>"><i class="fas fa-envelope"></i>Email</a>
  </div>

  <?php if ($wa && $next): ?>
  <section class="cf-sec cf-next">
    <h2><i class="fab fa-whatsapp"></i> Next step on WhatsApp</h2>
    <div class="cf-body">
      <?php foreach ($next as [$lbl, $hint, $url, $tpl]): ?>
        <a class="cf-wa" href="<?= e($url) ?>" target="_blank" rel="noopener" data-tpl="<?= e($tpl) ?>">
          <i class="fab fa-whatsapp"></i><span><strong><?= e($lbl) ?></strong><?php if ($hint !== ''): ?><small><?= e($hint) ?></small><?php endif; ?></span>
        </a>
      <?php endforeach; ?>
      <p class="cf-tip">Opens WhatsApp with the message ready. Check it, send it there, and it is logged as contacted.</p>
    </div>
  </section>
  <?php elseif (!$wa && $found): ?>
  <div class="cf-note">No usable phone number, so WhatsApp is not available. Email them for a number.</div>
  <?php endif; ?>

  <?php if (!$found): ?>
    <div class="cf-sec"><div class="cf-body"><p class="cf-none">Nothing found for this client yet.</p></div></div>
  <?php else: ?>
  <nav class="cf-chips" aria-label="Desks">
    <?php foreach (['registration' => 'Registration', 'finance' => 'Finance', 'preauction' => 'Pre-auction', 'general' => 'Enquiries', 'refunds' => 'Refunds'] as $k => $l): ?>
      <a href="#<?= $k ?>" class="<?= $count[$k] ? '' : 'empty' ?>"><?= $l ?> <b><?= $count[$k] ?></b></a>
    <?php endforeach; ?>
  </nav>
  <?php if (!empty($status['note'])): ?><div class="cf-note"><strong><i class="fas fa-note-sticky"></i> Call notes</strong><br><?= e($status['note']) ?></div><?php endif; ?>

  <section class="cf-sec" id="registration">
    <h2><i class="fas fa-id-card"></i> Registration <span class="n"><?= $count['registration'] ?></span></h2>
    <div class="cf-body">
      <?php foreach ($users as $u): $bs = (string)$u['bidder_status']; ?>
        <a class="cf-item cf-link" href="admin_dashboard.php?tab=users&amp;usearch=<?= e(urlencode((string)($u['email'] ?: $u['phone']))) ?>">
          <div class="cf-top"><strong>Bidder account<?= $u['bidder_number'] ? ' · ' . e($u['bidder_number']) : '' ?><?= !empty($u['bank_name']) ? ' · ' . e($u['bank_name']) : '' ?></strong><span class="cf-when">Joined <?= e(safeDate('d M Y', $u['created_at'])) ?></span></div>
          <span class="cf-pill <?= $bs === 'verified_bidder' ? 'ok' : ($bs === 'pending_approval' ? 'wait' : '') ?>"><?= e($bidderLabel[$bs] ?? ucfirst(str_replace('_', ' ', $bs))) ?></span>
          <?= $bs === 'pending_approval' ? ' <small>POP uploaded ' . e(safeDate('d M H:i', $u['pop_uploaded_at'])) . '</small>' : '' ?>
          <span class="cf-open">Open <i class="fas fa-chevron-right"></i></span>
        </a>
        <div class="cf-item"><a href="reg_invoice.php?user=<?= (int)$u['id'] ?>" target="_blank"><i class="fas fa-file-invoice"></i> Registration invoice REG-<?= (int)$u['id'] ?></a>
          <?php if ($bs === 'pending_approval'): ?> · <a href="admin_dashboard.php?tab=pop"><i class="fas fa-check"></i> Approve payment</a><?php endif; ?></div>
      <?php endforeach; ?>
      <?php foreach ($banks as $b): ?>
        <div class="cf-item"><div class="cf-top"><strong>Asked for banking details</strong><span class="cf-when"><?= e(safeDate('d M Y H:i', $b['created_at'])) ?></span></div>
          <span class="cf-pill <?= $b['status'] === 'pending' ? 'wait' : 'ok' ?>"><?= e(ucfirst((string)$b['status'] ?: 'pending')) ?></span>
          <?php if (($b['status'] ?: 'pending') === 'pending'): ?> · <a href="admin_dashboard.php?tab=banking">Send banking details</a><?php endif; ?></div>
      <?php endforeach; ?>
      <?php foreach ($byTopic['registration'] as $r) echo $enqLine($r); ?>
      <?php if (!$count['registration']): ?><p class="cf-none">Not registered to bid.</p><?php endif; ?>
    </div>
  </section>

  <?php foreach (['finance' => ['Finance', 'fa-file-signature'], 'preauction' => ['Pre-auction', 'fa-handshake']] as $k => [$l, $ic]): ?>
  <section class="cf-sec" id="<?= $k ?>">
    <h2><i class="fas <?= $ic ?>"></i> <?= $l ?> <span class="n"><?= $count[$k] ?></span></h2>
    <div class="cf-body">
      <?php foreach ($appsBy[$k] as $a) echo $appLine($a); ?>
      <?php if ($k === 'preauction') foreach ($paInv as $iv): ?>
        <a class="cf-item cf-link" href="invoice_view.php?id=<?= (int)$iv['id'] ?>" target="_blank">
          <div class="cf-top"><strong>Invoice <?= e($iv['invoice_number']) ?></strong><span class="cf-when"><?= e(safeDate('d M Y', $iv['created_at'])) ?></span></div>
          <div><?= e((string)$iv['vehicle_name']) ?> · <?= formatRand((float)$iv['total_price']) ?><?= (float)$iv['commitment_fee_amount'] ? ' · fee ' . formatRand((float)$iv['commitment_fee_amount']) : '' ?></div>
          <span class="cf-pill <?= $iv['status'] === 'approved' ? 'ok' : (in_array($iv['status'], ['pending', 'pop_uploaded'], true) ? 'wait' : '') ?>"><?= e(ucfirst(str_replace('_', ' ', (string)$iv['status']))) ?></span>
          <span class="cf-open">View <i class="fas fa-chevron-right"></i></span>
        </a>
      <?php endforeach; ?>
      <?php foreach ($byTopic[$k] as $r) echo $enqLine($r); ?>
      <?php if (!$count[$k]): ?><p class="cf-none">No <?= strtolower($l) ?> requests.</p><?php endif; ?>
    </div>
  </section>
  <?php endforeach; ?>

  <section class="cf-sec" id="general">
    <h2><i class="fas fa-comments"></i> Other enquiries <span class="n"><?= $count['general'] ?></span></h2>
    <div class="cf-body">
      <?php foreach ($byTopic['general'] as $r) echo $enqLine($r); ?>
      <?php if (!$count['general']): ?><p class="cf-none">No other enquiries.</p><?php endif; ?>
    </div>
  </section>

  <section class="cf-sec" id="refunds">
    <h2><i class="fas fa-rotate-left"></i> Refunds <span class="n"><?= $count['refunds'] ?></span></h2>
    <div class="cf-body">
      <?php foreach ($refunds as $rf): ?>
        <a class="cf-item cf-link" href="admin_dashboard.php?tab=refunds">
          <div class="cf-top"><strong><?= e(ucfirst(str_replace('_', ' ', (string)$rf['reference_type']))) ?><?= $rf['reference_number'] ? ' · ' . e($rf['reference_number']) : '' ?></strong><span class="cf-when"><?= e(safeDate('d M Y', $rf['created_at'])) ?></span></div>
          <div><?= formatRand((float)$rf['refund_amount']) ?></div>
          <span class="cf-pill <?= $rf['status'] === 'processed' ? 'ok' : (in_array($rf['status'], ['pending', 'under_review'], true) ? 'wait' : '') ?>"><?= e(ucfirst(str_replace('_', ' ', (string)$rf['status']))) ?></span>
          <span class="cf-open">Open <i class="fas fa-chevron-right"></i></span>
        </a>
      <?php endforeach; ?>
      <?php if (!$refunds): ?><p class="cf-none">No refund requests.</p><?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
</div>
<script>
// Log each WhatsApp next step against the client (New → Contacted), like the Leads desk does
document.querySelectorAll('.cf-wa').forEach(function (a) {
  a.addEventListener('click', function () {
    var fd = new FormData();
    fd.append('action', 'wa_log'); fd.append('key', <?= json_encode($leadKey) ?>); fd.append('template', a.dataset.tpl); fd.append('to', <?= json_encode($wa) ?>);
    try { fetch('leads_api.php', { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true }); } catch (e) {}
  });
});
</script>
</body>
</html>
