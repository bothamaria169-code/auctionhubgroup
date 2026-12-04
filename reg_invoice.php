<?php
// ============================================================
// AUCTION HUB GROUP — reg_invoice.php
// The registration-deposit invoice as a PDF document (same layout as the
// one attached to the welcome and banking-details emails).
//   Client: reg_invoice.php            → their own invoice
//   Admin:  reg_invoice.php?user=ID    → any client's invoice
// Add &dl=1 to download instead of opening it in the browser.
// ============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/email_helper.php';   // loads reg_invoice_pdf.php

$me = getPageUser();
if (!$me) { header('Location: ' . APP_URL . '/login.php'); exit; }

$userId = (int)$me['sub'];
if (($me['role'] ?? '') === 'admin' && !empty($_GET['user'])) $userId = (int)$_GET['user'];

$st = $pdo->prepare("SELECT id, full_name, email, phone FROM users WHERE id = ?");
$st->execute([$userId]);
$user = $st->fetch();
if (!$user) { http_response_code(404); exit('Client not found.'); }

$pdf  = regInvoicePdf($user, eftReference((int)$user['id']), getBankSettings());
$name = 'AHG-Registration-Invoice-REG-' . (int)$user['id'] . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: ' . (!empty($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $name . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
