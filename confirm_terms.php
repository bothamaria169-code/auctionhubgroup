<?php
// ============================================================
// AUCTION HUB GROUP — confirm_terms.php?t=TOKEN
// Step 3 of the pre-auction sequence: the client reads the commitment-fee
// letter (sent once the office approved their %) and confirms it. On
// confirmation the commitment-fee invoice is issued straight away at the
// approved % (paConfirmTerms → paIssueInvoice in finance_helper.php) and
// shown here; the invoice email waits in the Outbox for the office.
// ============================================================
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/finance_helper.php';
require_once __DIR__ . '/invoice_helper.php';

$app = finFind((string)($_GET['t'] ?? $_POST['t'] ?? ''));
if (!$app || $app['kind'] !== 'preauction') { http_response_code(404); exit('This page is not available.'); }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!finCsrfOk()) {
        $error = 'Your session expired. Please reload this page and confirm again.';
    } elseif (!paTermsConfirmed($app)) {
        $error = paConfirmTerms($app);
    }
    if ($error === '') {
        header('Location: ' . APP_URL . '/confirm_terms.php?t=' . urlencode((string)$app['token']) . '&done=1');
        exit;
    }
}

$app       = paSync($app);
$confirmed = paTermsConfirmed($app);
$letter    = paLetterSent($app);
$inv       = paInvoiceRow($app);
$invOpen   = $inv && in_array($inv['status'], ['pending', 'pop_uploaded'], true) && $app['status'] !== 'expired';
$pageTitle       = 'Confirm Your Commitment Fee — Auction Hub Group';
$pageDescription = 'Read and confirm the commitment-fee terms for your pre-auction purchase. Your invoice is issued as soon as you confirm.';
$bodyClass       = 'page-confirm-terms';
require_once __DIR__ . '/header.php';
require __DIR__ . '/fin_ui.php';   // .ap-section / .ap-card styles
?>
<section class="ap-section"><div class="ap-container" style="max-width:860px">
  <span class="ap-label"><i class="fas fa-file-signature"></i> Commitment fee</span>
  <h2 class="ap-title">Confirm your commitment fee</h2>

  <?php if ($error !== ''): ?><div class="alert alert-error" role="alert"><i class="fas fa-circle-xmark"></i><span><?= e($error) ?></span></div><?php endif; ?>

  <?php if ($confirmed): ?>
    <div class="ap-card"><div class="ap-card-body">
      <p><i class="fas fa-circle-check" style="color:#16a34a"></i> <strong>Thank you. You have confirmed the commitment-fee terms.</strong></p>
      <?php if ($invOpen): ?>
        <p class="ap-sub">Your commitment fee invoice <strong><?= e($inv['invoice_number']) ?></strong> for <strong><?= e(formatRand((float)$inv['commitment_fee_amount'])) ?></strong> is ready. It is valid until <strong><?= e(safeDate('l j F, H:i', $inv['expires_at'])) ?></strong>. If it is not paid in that time, the vehicle may be sold to another buyer.</p>
        <div class="ap-row">
          <a class="btn btn-primary" href="<?= e(invClientLink($inv)) ?>" target="_blank"><i class="fas fa-file-invoice-dollar"></i> View &amp; download my invoice</a>
          <a class="btn btn-outline" href="<?= e(paInvoiceLink($inv)) ?>"><i class="fas fa-upload"></i> Upload proof of payment</a>
        </div>
        <p class="ap-help" style="margin:1rem 0 0">Once the funds reflect in our account and are verified, you receive your Buyer Code and our team books your appointment. Follow each step on <a href="<?= e(finLink($app)) ?>">your request page</a>.</p>
      <?php else: ?>
        <p class="ap-sub" style="margin:0">Our team is sending your commitment fee invoice. It is valid for 24 hours, so watch your email. You can follow each step on <a href="<?= e(finLink($app)) ?>">your request page</a>.</p>
      <?php endif; ?>
    </div></div>
  <?php elseif (!$letter): ?>
    <div class="ap-card"><div class="ap-card-body">
      <p><i class="fas fa-hourglass-half" style="color:#0078d7"></i> <strong>Your commitment-fee offer is being reviewed.</strong></p>
      <p class="ap-sub" style="margin:0">Our office approves or adjusts your offer of <?= (int)($app['details']['offer_pct'] ?? 0) ?>% and then emails you a commitment-fee letter. Come back to this page with the link in that email to confirm it. Follow each step on <a href="<?= e(finLink($app)) ?>">your request page</a>.</p>
    </div></div>
  <?php else: ?>
    <div class="ap-card"><div class="ap-card-body">
      <?= paTermsLetterHtml($app) ?>
    </div></div>
    <form method="post" action="<?= e(APP_URL) ?>/confirm_terms.php" class="ap-card" style="margin-top:1.5rem">
      <div class="ap-card-body">
        <input type="hidden" name="csrf" value="<?= e(finCsrfToken()) ?>">
        <input type="hidden" name="t" value="<?= e($app['token']) ?>">
        <p class="ap-sub" style="margin:0 0 1rem">By confirming, you say you have read and understood the commitment fee, what it is for, and what it means for you. Your invoice is issued as soon as you confirm and is valid for 24 hours.</p>
        <div class="ap-row">
          <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Confirm and receive my invoice</button>
          <a class="btn btn-outline" href="<?= e(APP_URL) ?>/register-to-bid.php"><i class="fas fa-gavel"></i> Not ready? Register and bid instead</a>
        </div>
      </div>
    </form>
  <?php endif; ?>
</div></section>
<?php require_once __DIR__ . '/footer.php'; ?>
