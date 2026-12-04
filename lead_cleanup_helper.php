<?php
// ============================================================
// AUCTION HUB GROUP — lead_cleanup_helper.php
// Shared by Admin → Leads (all desks) and Admin → Finance & Pre-Auction.
//
// 1. Date ranges: Today, Yesterday, This week, This month, Last month,
//    the rolling periods and a custom from/to, plus the date headings
//    the lists are grouped under ("Today", "Yesterday", "Wed 2 Dec 2026").
// 2. Deleting old enquiries and applications. Only website enquiries
//    (table enquiries) and finance / pre-auction applications without
//    money attached (client_applications) can be deleted. Sign-ups,
//    banking requests, saved searches and newsletter sign-ups belong to
//    the client's account; field leads belong to the worker's daily log.
//    A person linked to an invoice, commitment fee or payment is never
//    deleted: those rows are skipped and counted.
//    Before an enquiry is deleted, its campaign attribution (source page,
//    Google Ads / GA4 click data) is copied to lead_deletions without
//    the name, email or phone, so Ads reporting keeps the conversion.
// Requires: config.php, db_schema.php, leads_helper.php
// ============================================================

/** Date filter options, in the order they are shown. '30' is the default. */
const LEAD_RANGES = [
    'today'      => 'Today',
    'yesterday'  => 'Yesterday',
    'week'       => 'This week',
    'month'      => 'This month',
    'last_month' => 'Last month',
    '30'         => 'Last 30 days',
    '90'         => 'Last 90 days',
    '365'        => 'Last 12 months',
    'all'        => 'All dates',
    'custom'     => 'Custom',
];

/** Admin → Leads loads a year of history at most unless a custom range asks for more. */
const LEAD_RANGES_LEADS = ['today', 'yesterday', 'week', 'month', 'last_month', '30', '90', '365', 'custom'];

/** "Delete enquiries older than" choices, in days. */
const LEAD_CLEANUP_AGES = [30, 60, 90, 180];

/** Application statuses that mean an invoice was issued or money changed hands. */
const LEAD_MONEY_APP_STATUSES = ['invoiced', 'pop_uploaded', 'expired', 'paid', 'approved', 'completed', 'refund'];

function leadValidDate(?string $d): ?string {
    $d = trim((string)$d);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
    [$y, $m, $day] = array_map('intval', explode('-', $d));
    return checkdate($m, $day, $y) ? $d : null;
}

/**
 * [start, end) as 'Y-m-d H:i:s' for a range key. Custom needs from and/or to (Y-m-d).
 * Returns null for an unknown key or an empty custom range.
 */
function leadRangeBounds(string $key, ?string $from = null, ?string $to = null): ?array {
    $today = new DateTimeImmutable('today');
    $fmt = fn(DateTimeImmutable $d) => $d->format('Y-m-d H:i:s');
    switch ($key) {
        case 'today':      return [$fmt($today), $fmt($today->modify('+1 day'))];
        case 'yesterday':  return [$fmt($today->modify('-1 day')), $fmt($today)];
        case 'week':       $mon = $today->modify('monday this week'); return [$fmt($mon), $fmt($mon->modify('+7 days'))];
        case 'month':      $first = $today->modify('first day of this month'); return [$fmt($first), $fmt($first->modify('+1 month'))];
        case 'last_month': $first = $today->modify('first day of last month'); return [$fmt($first), $fmt($first->modify('+1 month'))];
        case '30': case '90': case '365':
            return [$fmt($today->modify('-' . ((int)$key - 1) . ' days')), $fmt($today->modify('+1 day'))];
        case 'all':        return ['2000-01-01 00:00:00', $fmt($today->modify('+1 day'))];
        case 'custom':
            $f = leadValidDate($from); $t = leadValidDate($to);
            if (!$f && !$t) return null;
            if ($f && $t && $f > $t) [$f, $t] = [$t, $f];
            return [$f ? $f . ' 00:00:00' : '2000-01-01 00:00:00',
                    $fmt(new DateTimeImmutable(($t ?: $today->format('Y-m-d')) . ' +1 day'))];
    }
    return null;
}

/**
 * The date filter and sort order chosen on a list page, from $_GET.
 * Keys: range, from, to, start, end, label, sort ('newest' | 'oldest').
 */
function leadRangeFromRequest(array $q, string $default = '30', ?array $allowed = null): array {
    $allowed = $allowed ?? array_map('strval', array_keys(LEAD_RANGES));
    $range = (string)($q['range'] ?? '');
    // Old links (?days=7|30|90|365) still work.
    if ($range === '' && isset($q['days'])) $range = ['7' => 'week', '30' => '30', '90' => '90', '365' => '365'][(string)$q['days']] ?? $default;
    if (!in_array($range, $allowed, true)) $range = $default;
    $from = leadValidDate($q['from'] ?? null);
    $to   = leadValidDate($q['to'] ?? null);
    $b = leadRangeBounds($range, $from, $to);
    if (!$b) { $range = $default; $b = leadRangeBounds($range); }
    if ($range === 'custom') {
        $label = $from && $to ? date('j M Y', strtotime(min($from, $to))) . ' to ' . date('j M Y', strtotime(max($from, $to)))
               : ($from ? 'From ' . date('j M Y', strtotime($from)) : 'Up to ' . date('j M Y', strtotime($to)));
    } else {
        $label = LEAD_RANGES[$range];
    }
    return ['range' => $range, 'from' => $from, 'to' => $to, 'start' => $b[0], 'end' => $b[1], 'label' => $label,
            'sort' => ($q['sort'] ?? '') === 'oldest' ? 'oldest' : 'newest', 'keys' => $allowed];
}

/** The query-string part for a range (keeps custom dates and the sort order). */
function leadRangeQuery(array $r, array $override = []): string {
    $p = array_merge(['range' => $r['range'], 'from' => $r['range'] === 'custom' ? $r['from'] : null,
                      'to' => $r['range'] === 'custom' ? $r['to'] : null, 'sort' => $r['sort'] === 'oldest' ? 'oldest' : null], $override);
    return http_build_query(array_filter($p, fn($v) => $v !== null && $v !== ''));
}

/** The earliest start among all preset ranges and the chosen one, to load enough rows for every count. */
function leadRangeEarliest(array $r): string {
    $earliest = $r['start'];
    foreach ($r['keys'] as $k) {
        if ($k === 'custom') continue;
        $b = leadRangeBounds((string)$k);
        if ($b[0] < $earliest) $earliest = $b[0];
    }
    return $earliest;
}

/**
 * How many rows fall in each preset range (and the chosen custom one).
 * $dates: list of 'Y-m-d H:i:s'.
 */
function leadRangeCounts(array $dates, array $r): array {
    $out = [];
    foreach ($r['keys'] as $k) {
        $k = (string)$k;
        $b = $k === 'custom' ? ($r['range'] === 'custom' ? [$r['start'], $r['end']] : null) : leadRangeBounds($k);
        if (!$b) continue;
        $out[$k] = count(array_filter($dates, fn($d) => $d >= $b[0] && $d < $b[1]));
    }
    return $out;
}

/** Heading for one day: "Today", "Yesterday", or "Wed 2 Dec 2026". */
function leadDayHeading(string $at): string {
    $day = date('Y-m-d', strtotime($at));
    if ($day === date('Y-m-d')) return 'Today';
    if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    return date('D j M Y', strtotime($day));
}

/** "2 Dec 2026, 14:05" */
function leadDateTime(string $at): string {
    return date('j M Y, H:i', strtotime($at));
}

/** The date-filter bar shared by the list pages. $base: query string of the page without range/sort. */
function leadRangeBarHtml(array $r, array $counts, string $base, string $idPrefix): string {
    $h = '<div class="lr-bar" role="group" aria-label="Filter by date">';
    foreach ($r['keys'] as $k) {
        $k = (string)$k;
        if ($k === 'custom') continue;
        $label = LEAD_RANGES[$k];
        $h .= '<a class="lr-chip' . ($r['range'] === $k ? ' on' : '') . '" href="?' . e($base . '&' . leadRangeQuery($r, ['range' => $k, 'from' => null, 'to' => null])) . '">'
            . e($label) . ' <b>' . (int)($counts[$k] ?? 0) . '</b></a>';
    }
    parse_str($base, $baseVars);
    $h .= '<form method="get" class="lr-custom" id="' . e($idPrefix) . 'Custom">';
    foreach ($baseVars as $bk => $bv) if (is_string($bv)) $h .= '<input type="hidden" name="' . e($bk) . '" value="' . e($bv) . '">';
    $h .= '<input type="hidden" name="range" value="custom">'
        . ($r['sort'] === 'oldest' ? '<input type="hidden" name="sort" value="oldest">' : '')
        . '<label>From <input type="date" class="form-control" name="from" value="' . e((string)($r['range'] === 'custom' ? $r['from'] : '')) . '" max="' . date('Y-m-d') . '"></label>'
        . '<label>To <input type="date" class="form-control" name="to" value="' . e((string)($r['range'] === 'custom' ? $r['to'] : '')) . '" max="' . date('Y-m-d') . '"></label>'
        . '<button type="submit" class="btn btn-sm ' . ($r['range'] === 'custom' ? 'btn-primary' : 'btn-outline') . '">Custom'
        . ($r['range'] === 'custom' ? ' <b>' . (int)($counts['custom'] ?? 0) . '</b>' : '') . '</button></form>';
    $other = $r['sort'] === 'oldest' ? 'newest' : 'oldest';
    $h .= '<a class="lr-sort" href="?' . e($base . '&' . leadRangeQuery($r, ['sort' => $other === 'oldest' ? 'oldest' : null])) . '">'
        . '<i class="fas fa-arrow-' . ($r['sort'] === 'oldest' ? 'up' : 'down') . '-wide-short"></i> '
        . ($r['sort'] === 'oldest' ? 'Oldest first' : 'Newest first') . '</a>';
    return $h . '</div>';
}

// ── Protection: who has money attached ──────────────────────────

/**
 * Emails and phone keys (last 9 digits) of everyone linked to an invoice, commitment fee or payment:
 * pre-auction and finance invoices, applications past the invoice stage or with a Buyer Code,
 * and account holders with a registration payment, purchase, refund, win or paid deposit.
 */
function leadProtectedContacts(): array {
    global $pdo;
    static $cache = null;
    if ($cache !== null) return $cache;
    $emails = []; $phones = [];
    $add = function ($email, $phone) use (&$emails, &$phones) {
        if ($e = leadCleanEmail($email)) $emails[$e] = true;
        if ($p = leadPhoneKey($phone))   $phones[$p] = true;
    };
    $q = function (string $sql) use ($pdo, $add) {
        try { foreach ($pdo->query($sql) as $r) $add($r['email'] ?? null, $r['phone'] ?? null); }
        catch (Throwable $e) { error_log('[AHG lead cleanup] ' . $e->getMessage()); }
    };
    $money = "'" . implode("','", LEAD_MONEY_APP_STATUSES) . "'";
    $q("SELECT buyer_email AS email, buyer_phone AS phone FROM preauction_invoices");
    $q("SELECT email, phone FROM client_applications
        WHERE status IN ($money) OR buyer_code IS NOT NULL OR id IN (SELECT application_id FROM preauction_invoices WHERE application_id IS NOT NULL)
           OR details LIKE '%\"invoice_row_id\"%' OR details LIKE '%\"pa_invoice_id\"%'");
    $q("SELECT email, phone FROM bidder_registrations");
    $q("SELECT email, phone FROM purchase_requests");
    $q("SELECT u.email, u.phone FROM users u WHERE u.bidder_status IN ('pending_approval','verified_bidder')
           OR EXISTS (SELECT 1 FROM bidder_registrations b WHERE b.user_id = u.id)
           OR EXISTS (SELECT 1 FROM purchase_requests p WHERE p.user_id = u.id)
           OR EXISTS (SELECT 1 FROM refund_requests r WHERE r.user_id = u.id)
           OR EXISTS (SELECT 1 FROM user_win_notifications w WHERE w.user_id = u.id)");
    return $cache = ['emails' => $emails, 'phones' => $phones];
}

function leadIsProtected(?string $email, ?string $phone): bool {
    $p = leadProtectedContacts();
    $e = leadCleanEmail($email); $k = leadPhoneKey($phone);
    return ($e && isset($p['emails'][$e])) || ($k && isset($p['phones'][$k]));
}

/** Is this application linked to an invoice, commitment fee, payment or uploaded documents? */
function leadAppIsProtected(array $app): bool {
    global $pdo;
    if (in_array($app['status'], LEAD_MONEY_APP_STATUSES, true) || !empty($app['buyer_code'])) return true;
    $d = is_array($app['details'] ?? null) ? $app['details'] : (json_decode((string)($app['details'] ?? ''), true) ?: []);
    if (!empty($d['invoice_row_id']) || !empty($d['pa_invoice_id'])) return true;
    foreach (($d['docs'] ?? []) as $doc) if (!empty($doc['files'])) return true;
    try {
        $st = $pdo->prepare("SELECT 1 FROM preauction_invoices WHERE application_id = ? LIMIT 1");
        $st->execute([(int)$app['id']]);
        if ($st->fetchColumn()) return true;
    } catch (Throwable $e) { return true; } // unsure: keep it
    return leadIsProtected($app['email'] ?? null, $app['phone'] ?? null);
}

// ── Enquiries (Admin → Leads) ────────────────────────────────────

/** The desk an enquiry type belongs to (same rule as leadEntryTopic). */
function leadEnquiryTopic(string $type): string {
    return in_array($type, ['registration', 'finance', 'preauction'], true) ? $type : 'general';
}

/**
 * Which enquiries a delete would remove. $scope:
 *   ['ids' => int[]]                         selected rows / one card
 *   ['before' => 'Y-m-d H:i:s', 'topic' => ''] everything older than a date, optionally one desk
 * Returns ['delete' => rows, 'skipped' => int, 'found' => int].
 */
function leadEnquiryCleanupPlan(array $scope): array {
    global $pdo;
    $rows = [];
    try {
        if (!empty($scope['ids'])) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)$scope['ids']))));
            if ($ids) {
                $st = $pdo->prepare("SELECT * FROM enquiries WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
                $st->execute($ids);
                $rows = $st->fetchAll();
            }
        } elseif (!empty($scope['before'])) {
            $st = $pdo->prepare("SELECT * FROM enquiries WHERE created_at < ? ORDER BY id");
            $st->execute([$scope['before']]);
            $rows = $st->fetchAll();
        }
    } catch (Throwable $e) { error_log('[AHG lead cleanup] plan: ' . $e->getMessage()); }

    $topic = (string)($scope['topic'] ?? '');
    if ($topic !== '' && isset(LEAD_TOPICS[$topic])) $rows = array_values(array_filter($rows, fn($r) => leadEnquiryTopic((string)$r['type']) === $topic));

    $delete = []; $skipped = 0;
    foreach ($rows as $r) {
        if (leadIsProtected($r['email'], $r['phone'])) { $skipped++; continue; }
        $delete[] = $r;
    }
    return ['delete' => $delete, 'skipped' => $skipped, 'found' => count($rows)];
}

/** Is anything left for this person in any lead source? */
function leadPersonHasEntries(?string $email, ?string $phoneKey): bool {
    global $pdo;
    $checks = [];
    if ($email) {
        $checks[] = ["SELECT 1 FROM enquiries WHERE LOWER(email) = ? LIMIT 1", $email];
        $checks[] = ["SELECT 1 FROM users WHERE LOWER(email) = ? LIMIT 1", $email];
        $checks[] = ["SELECT 1 FROM newsletter_subscribers WHERE LOWER(email) = ? AND is_active = 1 LIMIT 1", $email];
    }
    if ($phoneKey) {
        $digits = "RIGHT(REGEXP_REPLACE(%s, '[^0-9]', ''), 9) = ?";
        $checks[] = ["SELECT 1 FROM enquiries WHERE " . sprintf($digits, 'phone') . " LIMIT 1", $phoneKey];
        $checks[] = ["SELECT 1 FROM users WHERE " . sprintf($digits, 'phone') . " LIMIT 1", $phoneKey];
        $checks[] = ["SELECT 1 FROM worker_leads WHERE " . sprintf($digits, 'lead_phone') . " LIMIT 1", $phoneKey];
    }
    foreach ($checks as [$sql, $arg]) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute([$arg]);
            if ($st->fetchColumn()) return true;
        } catch (Throwable $e) { return true; } // unsure: keep the progress notes
    }
    return false;
}

/**
 * Deletes the enquiries in a plan. Attribution goes to lead_deletions first.
 * Call progress (lead_status) and the message log (lead_messages) are removed only for
 * people with nothing left in any lead source. Returns the number deleted.
 */
function leadEnquiryCleanupRun(array $plan, string $by): int {
    global $pdo;
    if (!$plan['delete']) return 0;
    $people = [];
    $pdo->beginTransaction();
    try {
        $log = $pdo->prepare("INSERT INTO lead_deletions (source, source_id, lead_type, source_page, attribution, lead_created_at, deleted_by)
                              VALUES ('enquiry', ?, ?, ?, ?, ?, ?)");
        $del = $pdo->prepare("DELETE FROM enquiries WHERE id = ?");
        $n = 0;
        foreach ($plan['delete'] as $r) {
            $log->execute([(int)$r['id'], (string)$r['type'], $r['source_page'], $r['attribution'], $r['created_at'], mb_substr($by, 0, 150)]);
            $del->execute([(int)$r['id']]);
            $n += $del->rowCount();
            $e = leadCleanEmail($r['email']); $p = leadPhoneKey($r['phone']);
            $people[($e ?? '') . '|' . ($p ?? '')] = [$e, $p];
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    foreach ($people as [$e, $p]) {
        if (leadPersonHasEntries($e, $p)) continue;
        $keys = array_values(array_filter([$e ? 'e:' . $e : null, $p ? 'p:' . $p : null]));
        if (!$keys) continue;
        $in = implode(',', array_fill(0, count($keys), '?'));
        try {
            $pdo->prepare("DELETE FROM lead_status WHERE lead_key IN ($in)")->execute($keys);
            $pdo->prepare("DELETE FROM lead_messages WHERE lead_key IN ($in)")->execute($keys);
        } catch (Throwable $ex) { error_log('[AHG lead cleanup] status: ' . $ex->getMessage()); }
    }
    unset($_SESSION['ahg_lead_badge2']);
    return $n;
}

// ── Applications (Admin → Finance & Pre-Auction) ─────────────────

/**
 * Which applications a delete would remove. $scope: ['ids' => int[]] or ['before' => datetime, 'kind' => ''].
 * Returns ['delete' => rows, 'skipped' => int, 'found' => int].
 */
function leadAppCleanupPlan(array $scope): array {
    global $pdo;
    $rows = [];
    try {
        if (!empty($scope['ids'])) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)$scope['ids']))));
            if ($ids) {
                $st = $pdo->prepare("SELECT * FROM client_applications WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
                $st->execute($ids);
                $rows = $st->fetchAll();
            }
        } elseif (!empty($scope['before'])) {
            $args = [$scope['before']];
            $kind = in_array($scope['kind'] ?? '', ['finance', 'preauction'], true) ? $scope['kind'] : '';
            if ($kind) $args[] = $kind;
            $st = $pdo->prepare("SELECT * FROM client_applications WHERE created_at < ?" . ($kind ? " AND kind = ?" : '') . " ORDER BY id");
            $st->execute($args);
            $rows = $st->fetchAll();
        }
    } catch (Throwable $e) { error_log('[AHG lead cleanup] app plan: ' . $e->getMessage()); }

    $delete = []; $skipped = 0;
    foreach ($rows as $r) {
        if (leadAppIsProtected($r)) { $skipped++; continue; }
        $delete[] = $r;
    }
    return ['delete' => $delete, 'skipped' => $skipped, 'found' => count($rows)];
}

/** Deletes the applications in a plan and the emails held for them in the Outbox. Returns the number deleted. */
function leadAppCleanupRun(array $plan, string $by): int {
    global $pdo;
    if (!$plan['delete']) return 0;
    $pdo->beginTransaction();
    try {
        $log = $pdo->prepare("INSERT INTO lead_deletions (source, source_id, lead_type, source_page, attribution, lead_created_at, deleted_by)
                              VALUES ('application', ?, ?, NULL, NULL, ?, ?)");
        $ob  = $pdo->prepare("DELETE FROM client_outbox WHERE app_id = ?");
        $del = $pdo->prepare("DELETE FROM client_applications WHERE id = ?");
        $n = 0;
        foreach ($plan['delete'] as $r) {
            $log->execute([(int)$r['id'], (string)$r['kind'], $r['created_at'], mb_substr($by, 0, 150)]);
            $ob->execute([(int)$r['id']]);
            $del->execute([(int)$r['id']]);
            $n += $del->rowCount();
        }
        $pdo->commit();
        return $n;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Same CSRF token as the finance forms (finance_helper.php → finCsrfToken). */
function leadCsrfToken(): string {
    if (empty($_SESSION['fin_csrf'])) $_SESSION['fin_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['fin_csrf'];
}

function leadCsrfOk(): bool {
    return !empty($_POST['csrf']) && !empty($_SESSION['fin_csrf']) && hash_equals($_SESSION['fin_csrf'], (string)$_POST['csrf']);
}

/** One line in Admin → Overview → Recent activity. */
function leadCleanupLog(array $admin, string $action, string $what): void {
    global $pdo;
    try {
        $pdo->prepare("INSERT INTO admin_activity_log (admin_id, admin_name, action, auction_id, item_name, details) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([(int)($admin['sub'] ?? $admin['id'] ?? 0), (string)($admin['full_name'] ?? 'Admin'), $action, null, '', json_encode(['text' => mb_substr($what, 0, 500)])]);
    } catch (Throwable $e) { /* optional */ }
}

// ── Shared page parts ────────────────────────────────────────────

/**
 * The "Delete old …" panel. $what: enquiries | applications. $scope: the extra POST fields (topic / kind).
 * $note: what is and is not deleted, in one or two sentences.
 */
function leadCleanupPanelHtml(string $what, string $scopeLabel, string $note): string {
    $noun = $what === 'applications' ? 'applications' : 'enquiries';
    $opts = '';
    foreach (LEAD_CLEANUP_AGES as $d) $opts .= '<option value="' . $d . '"' . ($d === 90 ? ' selected' : '') . '>' . $d . ' days</option>';
    $opts .= '<option value="date">a date I choose</option>';
    return '<details class="card lc-panel" id="lcPanel">'
        . '<summary><i class="fas fa-trash-can"></i> Delete old ' . $noun . '</summary>'
        . '<div class="lc-body">'
        . '<p class="lc-note">' . $note . ' You will see how many will be deleted before anything is removed.</p>'
        . '<div class="lc-row"><label class="lc-age">Delete ' . e($scopeLabel) . ' older than '
        . '<select class="form-control" id="lcAge">' . $opts . '</select></label>'
        . '<label class="lc-date" id="lcDateWrap" hidden>Before <input type="date" class="form-control" id="lcBefore" max="' . date('Y-m-d') . '"></label>'
        . '<button type="button" class="btn btn-sm btn-danger" id="lcOld"><i class="fas fa-trash-can"></i> Delete old ' . $noun . '</button></div>'
        . '<div class="lc-row"><label class="lc-all"><input type="checkbox" id="lcAll"> Select all shown</label>'
        . '<button type="button" class="btn btn-sm btn-outline" id="lcSel" disabled><i class="fas fa-trash-can"></i> <span>Delete selected (<b id="lcSelN">0</b>)</span></button></div>'
        . '</div></details>';
}

/**
 * Script for the panel, the row checkboxes (.lc-check, value = ids) and the row buttons ([data-lc-delete] = ids).
 * $fields: extra POST fields, e.g. ['what' => 'enquiries', 'topic' => 'finance'].
 * Rows hidden by a filter (the [hidden] attribute on the row or its group) are not selected by "Select all shown".
 */
function leadCleanupScript(array $fields): string {
    $cfg = json_encode($fields + ['csrf' => leadCsrfToken()], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
    return <<<JS
<script>
(function () {
  var CFG = $cfg, \$ = function (id) { return document.getElementById(id); };
  function toast(m, ok) { if (typeof showToast === 'function') showToast(m, ok ? 'success' : 'error'); else alert(m); }
  function post(extra) {
    var fd = new FormData();
    Object.keys(CFG).forEach(function (k) { fd.append(k, CFG[k]); });
    Object.keys(extra).forEach(function (k) { fd.append(k, extra[k]); });
    fd.append('action', 'cleanup');
    return fetch('leads_api.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  /** Ask the server how many rows would go, confirm, then delete. */
  function run(scope, btn) {
    if (btn) btn.disabled = true;
    post(Object.assign({ step: 'preview' }, scope)).then(function (d) {
      if (!d.success) { toast(d.message, false); return; }
      if (!d.count) { alert(d.message); return; }
      if (!confirm(d.message + String.fromCharCode(10, 10) + 'Deleted records cannot be restored. Delete now?')) return;
      return post(Object.assign({ step: 'delete' }, scope)).then(function (r) {
        toast(r.message, r.success);
        if (r.success) setTimeout(function () { location.reload(); }, 900);
      });
    }).catch(function () { toast('Could not reach the server. Nothing was deleted.', false); })
      .finally(function () { if (btn) btn.disabled = false; });
  }
  function shown(el) { for (var n = el; n && n !== document.body; n = n.parentElement) if (n.hidden) return false; return true; }
  function picked() { return Array.prototype.filter.call(document.querySelectorAll('.lc-check'), function (c) { return c.checked && shown(c); }); }
  function count() {
    var n = picked().length; if (\$('lcSelN')) \$('lcSelN').textContent = n; if (\$('lcSel')) \$('lcSel').disabled = n === 0;
  }
  window.lcRefresh = count;
  document.addEventListener('change', function (e) { if (e.target.classList && e.target.classList.contains('lc-check')) count(); });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-lc-delete]');
    if (!b) return;
    e.preventDefault(); e.stopPropagation();
    run({ ids: b.getAttribute('data-lc-delete') }, b);
  }, true); // capture: table rows stop clicks from bubbling (they open the application)
  if (\$('lcAge')) \$('lcAge').addEventListener('change', function () { \$('lcDateWrap').hidden = this.value !== 'date'; });
  if (\$('lcAll')) \$('lcAll').addEventListener('change', function () {
    var on = this.checked;
    document.querySelectorAll('.lc-check').forEach(function (c) { if (shown(c)) c.checked = on; });
    count();
  });
  if (\$('lcSel')) \$('lcSel').addEventListener('click', function () {
    var ids = picked().map(function (c) { return c.value; }).join(',');
    if (ids) run({ ids: ids }, this);
  });
  if (\$('lcOld')) \$('lcOld').addEventListener('click', function () {
    var age = \$('lcAge').value, before = \$('lcBefore').value;
    if (age === 'date' && !before) { toast('Choose the date first.', false); return; }
    run({ older_than: age, before: before }, this);
  });
  count();
})();
</script>
JS;
}
