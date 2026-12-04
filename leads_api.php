<?php
// ============================================================
// AUCTION HUB GROUP — leads_api.php
// Admin-only actions for Admin → Leads and Admin → Templates.
//   POST status        key, stage?, outcome?, note?, call_back_at?, called?
//   POST email         key, to, name, template, subject, body
//   POST wa_log        key, template, to
//   POST preview       subject, body, key?
//   POST save_template channel(email|wa), tpl, subject?, body
//   POST reset_template channel, tpl
//   POST settings      agent_name
//   POST enquiry_read  id
//   POST cleanup       what (enquiries|applications), step (preview|delete), csrf,
//                      ids (comma list) OR older_than (30|60|90|180|date) + before (Y-m-d),
//                      topic (Leads desk) / kind (finance|preauction)
//   GET  export        range, from, to, topic (or the old days=)  → CSV download
// ============================================================
ob_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/email_helper.php';
require_once __DIR__ . '/leads_helper.php';
require_once __DIR__ . '/lead_cleanup_helper.php';

function leadsOut(bool $ok, string $message = '', array $extra = []): void {
    ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode(['success' => $ok, 'message' => $message] + $extra);
    exit;
}

$admin = requireAuth(); // dies with 401 JSON when not logged in / session revoked
if (($admin['role'] ?? '') !== 'admin') {
    http_response_code(403);
    leadsOut(false, 'Admin access required.');
}
$by = (string)($admin['full_name'] ?? 'Admin');
ahgSchemaReady();

$action = $_REQUEST['action'] ?? '';

// CSV export is a plain GET download.
if ($action === 'export') {
    $r = leadRangeFromRequest($_GET, '30', LEAD_RANGES_LEADS);
    $topic = isset(LEAD_TOPICS[$_GET['topic'] ?? '']) ? $_GET['topic'] : '';
    $people = array_values(array_filter(leadPeople(0, $r['start']),
        fn($p) => $p['at'] >= $r['start'] && $p['at'] < $r['end'] && ($topic === '' || $p['topic'] === $topic)));
    if ($r['sort'] === 'oldest') $people = array_reverse($people);
    ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ahg-leads-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // Excel reads UTF-8
    fputcsv($out, ['Name', 'Phone', 'WhatsApp', 'Email', 'Lead type', 'Detail', 'Stage', 'Outcome', 'Call back', 'Calls', 'Note', 'Last activity', 'First seen']);
    foreach ($people as $p) {
        fputcsv($out, [$p['name'], $p['phone'], $p['wa'], $p['email'], LEAD_TYPES[$p['type']][0], $p['detail'],
            LEAD_STAGES[$p['stage']] ?? $p['stage'], $p['outcome'] ? LEAD_OUTCOMES[$p['outcome']][0] : '',
            $p['call_back_at'], $p['calls'], $p['note'], $p['at'], $p['first_at']]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') leadsOut(false, 'POST required.');

$key = trim((string)($_POST['key'] ?? ''));
$validKey = fn(string $k) => (bool)preg_match('/^[epx]:.{1,195}$/', $k);

switch ($action) {
    case 'status': {
        if (!$validKey($key)) leadsOut(false, 'Unknown lead.');
        $fields = [];
        foreach (['stage', 'outcome', 'note', 'call_back_at'] as $f) if (array_key_exists($f, $_POST)) $fields[$f] = $_POST[$f];
        if (!empty($_POST['called'])) $fields['called'] = true;
        if (isset($fields['stage']) && !isset(LEAD_STAGES[$fields['stage']])) leadsOut(false, 'Unknown stage.');
        leadSaveStatus($key, $fields, $by);
        leadsOut(true, 'Saved.');
    }

    case 'email': {
        if (!$validKey($key)) leadsOut(false, 'Unknown lead.');
        $to = trim((string)($_POST['to'] ?? ''));
        $person = ['name' => $_POST['name'] ?? '', 'user_id' => (int)($_POST['user_id'] ?? 0) ?: null];
        [$ok, $msg] = leadSendEmail($to, (string)($_POST['name'] ?? ''), trim((string)($_POST['subject'] ?? '')), (string)($_POST['body'] ?? ''), $person);
        leadLogMessage($key, 'email', substr((string)($_POST['template'] ?? ''), 0, 40) ?: null, $to, (string)($_POST['subject'] ?? ''), $ok, $by);
        if ($ok) leadSaveStatus($key, ['emailed' => true], $by);
        leadsOut($ok, $msg);
    }

    case 'wa_log': {
        if (!$validKey($key)) leadsOut(false, 'Unknown lead.');
        leadLogMessage($key, 'whatsapp', substr((string)($_POST['template'] ?? ''), 0, 40) ?: null, substr((string)($_POST['to'] ?? ''), 0, 30), null, true, $by);
        leadSaveStatus($key, ['emailed' => true], $by); // first contact made: New → Contacted
        leadsOut(true, 'Logged.');
    }

    case 'preview': {
        $subject = trim((string)($_POST['subject'] ?? 'Preview'));
        $body = (string)($_POST['body'] ?? '');
        $vars = leadCommonVars();
        unset($vars['{bank_details}']); // rendered as a table by leadEmailHtml
        $sample = leadPersonVars(['name' => $_POST['name'] ?? 'Thabo Mokoena', 'vehicle' => $_POST['vehicle'] ?? '2019 Toyota Hilux 2.4 GD-6', 'criteria' => 'Bakkies under R250,000']);
        $text = leadFill($body, $vars + $sample);
        leadsOut(true, '', ['html' => leadEmailHtml(leadFill($subject, $vars + $sample), $text, ['user_id' => (int)($_POST['user_id'] ?? 0) ?: null])]);
    }

    case 'save_template':
    case 'reset_template': {
        $channel = ($_POST['channel'] ?? '') === 'wa' ? 'wa' : 'email';
        $tpl = (string)($_POST['tpl'] ?? '');
        $defaults = $channel === 'wa' ? leadWaDefaults() : leadEmailDefaults();
        if (!isset($defaults[$tpl])) leadsOut(false, 'Unknown template.');
        if ($channel === 'wa') {
            leadSaveSetting('tpl_wa_' . $tpl, $action === 'reset_template' ? null : mb_substr((string)$_POST['body'], 0, 4000));
        } else {
            $reset = $action === 'reset_template';
            leadSaveSetting('tpl_email_' . $tpl . '_subject', $reset ? null : mb_substr(trim((string)($_POST['subject'] ?? '')), 0, 255));
            leadSaveSetting('tpl_email_' . $tpl . '_body',    $reset ? null : mb_substr((string)($_POST['body'] ?? ''), 0, 10000));
        }
        $fresh = leadTemplates($channel)[$tpl];
        leadsOut(true, $action === 'reset_template' ? 'Back to the original wording.' : 'Template saved.', ['template' => $fresh]);
    }

    case 'settings': {
        $name = trim(mb_substr((string)($_POST['agent_name'] ?? ''), 0, 100));
        leadSaveSetting('lead_agent_name', $name !== '' ? $name : null);
        leadsOut(true, 'Saved.');
    }

    case 'cleanup': {
        if (!leadCsrfOk()) leadsOut(false, 'Your session has expired. Reload the page and try again.');
        $apps = ($_POST['what'] ?? '') === 'applications';
        $scope = [];
        if (trim((string)($_POST['ids'] ?? '')) !== '') {
            $scope['ids'] = array_slice(array_map('intval', explode(',', (string)$_POST['ids'])), 0, 2000);
        } else {
            $age = (string)($_POST['older_than'] ?? '');
            if (in_array((int)$age, LEAD_CLEANUP_AGES, true)) {
                $scope['before'] = date('Y-m-d 00:00:00', strtotime('-' . (int)$age . ' days'));
            } elseif ($age === 'date' && ($d = leadValidDate($_POST['before'] ?? null))) {
                if ($d > date('Y-m-d')) leadsOut(false, 'Choose a date that is not in the future.');
                $scope['before'] = $d . ' 00:00:00';
            } else {
                leadsOut(false, 'Choose how old the ' . ($apps ? 'applications' : 'enquiries') . ' must be.');
            }
            if ($apps) $scope['kind'] = (string)($_POST['kind'] ?? '');
            else       $scope['topic'] = (string)($_POST['topic'] ?? '');
        }
        $plan = $apps ? leadAppCleanupPlan($scope) : leadEnquiryCleanupPlan($scope);
        $noun = $apps ? 'application' : 'enquiry';
        $plural = fn(int $n) => $n === 1 ? $noun : ($apps ? 'applications' : 'enquiries');
        $summary = function (bool $done, int $n = 0) use ($plan, $plural, $apps) {
            if ($plan['found'] === 0) return 'There are no ' . ($apps ? 'applications' : 'enquiries') . ' in this selection.';
            if (!$done && !$plan['delete']) return 'Nothing can be deleted. ' . $plan['found'] . ' ' . $plural($plan['found']) . ' found, but '
                . ($plan['found'] === 1 ? 'it is' : 'all are') . ' linked to an invoice, commitment fee or payment'
                . ($apps ? ', or ' . ($plan['found'] === 1 ? 'has' : 'have') . ' documents uploaded' : '') . ', so ' . ($plan['found'] === 1 ? 'it stays' : 'they stay') . '.';
            $c = $done ? $n : count($plan['delete']);
            $s = $done ? 'Deleted ' . $c . ' ' . $plural($c) . '.' : $c . ' ' . $plural($c) . ' will be deleted.';
            if ($plan['skipped']) $s .= ' ' . $plan['skipped'] . ' ' . $plural($plan['skipped']) . ($done ? ' were' : ' will be')
                . ' skipped because ' . ($plan['skipped'] === 1 ? 'it is' : 'they are') . ' linked to an invoice, commitment fee or payment'
                . ($apps ? ', or ' . ($plan['skipped'] === 1 ? 'has' : 'have') . ' documents uploaded' : '') . '.';
            return $s;
        };
        $info = ['count' => count($plan['delete']), 'skipped' => $plan['skipped'], 'found' => $plan['found']];
        if (($_POST['step'] ?? '') !== 'delete') leadsOut(true, $summary(false), $info);

        if (!$plan['delete']) leadsOut(false, $summary(false), $info);
        try {
            $n = $apps ? leadAppCleanupRun($plan, $by) : leadEnquiryCleanupRun($plan, $by);
        } catch (Throwable $e) {
            error_log('[AHG lead cleanup] ' . $e->getMessage());
            leadsOut(false, 'Nothing was deleted: the database reported an error. Please try again.');
        }
        $msg = $summary(true, $n);
        leadCleanupLog($admin, $apps ? 'applications_deleted' : 'leads_deleted', $msg);
        leadsOut(true, $msg, ['deleted' => $n] + $info);
    }

    case 'enquiry_read': {
        $pdo->prepare("UPDATE enquiries SET status = 'read' WHERE id = ? AND status = 'new'")->execute([(int)($_POST['id'] ?? 0)]);
        leadsOut(true);
    }
}

leadsOut(false, 'Unknown action.');
