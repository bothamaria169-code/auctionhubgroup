<?php
// ============================================================
// AUCTION HUB GROUP — admin_winners_tab.php
// Admin → Website Content → Winner Videos. Included by
// admin_dashboard.php (tab=winners). One card per buyer story:
// the handover video, its photos, the sold vehicle it belongs to,
// and the buyer's words. Saves through winner_stories_api.php.
// Styles: style.css (.ws-*, .wsa-*)
// ============================================================
require_once __DIR__ . '/winner_stories.php';

$wsList = wsStories(false);
$wsSold = [];
try {
    $wsSold = $pdo->query("SELECT id, item_name, sold_date FROM auctions WHERE is_sold = 1 ORDER BY sold_date DESC, id DESC LIMIT 300")->fetchAll();
} catch (PDOException $e) {}
// Keep a story's current vehicle in the list even when it is older than the 300 shown
$wsSoldIds = array_column($wsSold, 'id');
foreach ($wsList as $s) {
    if ($s['auction_id'] && !in_array($s['auction_id'], $wsSoldIds)) {
        $wsSold[] = ['id' => $s['auction_id'], 'item_name' => $s['item_name'] ?? ('Vehicle #' . $s['auction_id']), 'sold_date' => $s['sold_date'] ?? null];
    }
}
$wsLimit = ini_get('upload_max_filesize') . ' per file, ' . ini_get('post_max_size') . ' per save';

/** The fields shared by the "add" form and each story's edit form. */
$wsFields = function (array $s = []) use ($wsSold): void { ?>
    <div class="wsa-grid">
      <label>Sold vehicle
        <select name="auction_id" class="form-control">
          <option value="">— Not linked to a listing —</option>
          <?php foreach ($wsSold as $v): ?>
          <option value="<?= (int)$v['id'] ?>" <?= (int)($s['auction_id'] ?? 0) === (int)$v['id'] ? 'selected' : '' ?>>
            #<?= (int)$v['id'] ?> · <?= e($v['item_name']) ?><?= $v['sold_date'] ? ' · ' . e(safeDate('d M Y', $v['sold_date'])) : '' ?>
          </option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Title shown on the website
        <input name="title" class="form-control" maxlength="200" value="<?= e($s['title'] ?? '') ?>" placeholder="Empty = the sold vehicle's name">
      </label>
      <label>Buyer's first name <small>(only with their permission)</small>
        <input name="buyer_name" class="form-control" maxlength="100" value="<?= e($s['buyer_name'] ?? '') ?>" placeholder="e.g. Thabo">
      </label>
      <label>Buyer's town
        <input name="buyer_town" class="form-control" maxlength="100" value="<?= e($s['buyer_town'] ?? '') ?>" placeholder="e.g. Boksburg">
      </label>
      <label class="wsa-wide">What the buyer said <small>(their real words; leave empty if you have none)</small>
        <textarea name="quote" class="form-control" rows="2" maxlength="500"><?= e($s['quote'] ?? '') ?></textarea>
      </label>
      <label>Order <small>(lowest shows first)</small>
        <input name="sort_order" type="number" class="form-control" value="<?= (int)($s['sort_order'] ?? 0) ?>">
      </label>
      <label class="wsa-check">
        <input type="checkbox" name="is_published" value="1" <?= !$s || !empty($s['is_published']) ? 'checked' : '' ?>> Show on the website
      </label>
    </div>
<?php };
?>
<div class="dashboard-header">
  <div>
    <h1><i class="fas fa-film"></i> Winner Videos</h1>
    <p class="text-muted">Handover videos and photos of buyers with the vehicles they won. They play on the home page and the Sold Vehicles page.</p>
  </div>
  <div class="ld-head-actions">
    <a class="btn btn-sm btn-outline" href="index.php#driven-home" target="_blank" rel="noopener"><i class="fas fa-house"></i> Home page</a>
    <a class="btn btn-sm btn-outline" href="sold_vehicles.php#driven-home" target="_blank" rel="noopener"><i class="fas fa-tag"></i> Sold page</a>
  </div>
</div>

<div class="alert alert-info wsa-tip">
  <i class="fas fa-circle-info"></i>
  Export every video at the <strong>same frame size</strong> (landscape 1920×1080 works best) as MP4, under <?= WS_MAX_VIDEO_MB ?> MB.
  The server accepts <?= e($wsLimit) ?>. The cover image is what visitors see before they press play.
</div>

<!-- ── Add a story ─────────────────────────────────────────── -->
<details class="card wsa-add" <?= $wsList ? '' : 'open' ?>>
  <summary><i class="fas fa-plus-circle"></i> Add a winner video</summary>
  <form class="wsa-form" data-ws-form>
    <input type="hidden" name="action" value="save">
    <?php $wsFields(); ?>
    <div class="wsa-grid">
      <label>Handover video (MP4) <input type="file" name="video" accept="video/mp4,video/webm,video/quicktime" class="form-control" required></label>
      <label>Cover image <small>(optional)</small> <input type="file" name="poster" accept="image/jpeg,image/png,image/webp" class="form-control"></label>
      <label class="wsa-wide">Gallery photos of the handover <small>(optional, several at once)</small>
        <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple class="form-control"></label>
    </div>
    <div class="wsa-actions">
      <button type="submit" class="btn btn-primary"><i class="fas fa-upload"></i> Upload &amp; save</button>
      <div class="wsa-progress" hidden><span></span></div>
    </div>
  </form>
</details>

<!-- ── Existing stories ────────────────────────────────────── -->
<?php if (!$wsList): ?>
  <div class="card" style="padding:2rem;text-align:center;color:#667;">No winner videos yet. Add the first one above.</div>
<?php endif; ?>

<div class="wsa-list">
<?php foreach ($wsList as $s): ?>
  <article class="card wsa-card<?= $s['is_published'] ? '' : ' is-hidden' ?>" id="ws-<?= (int)$s['id'] ?>">
    <div class="wsa-media">
      <?= wsPlayer($s, 'wsa-player') ?>
      <div class="wsa-status">
        <?php if ($s['is_published']): ?>
          <span class="wsa-pill wsa-pill-live"><i class="fas fa-eye"></i> Live</span>
        <?php else: ?>
          <span class="wsa-pill wsa-pill-off"><i class="fas fa-eye-slash"></i> Hidden</span>
        <?php endif; ?>
        <?php if (strpos($s['video_path'], 'assets/') === 0): ?>
          <span class="wsa-pill wsa-pill-starter" title="Placeholder video that came with the website. Replace it with your own.">Starter video</span>
        <?php endif; ?>
      </div>
    </div>
    <div class="wsa-body">
      <h3><?= e($s['label']) ?></h3>
      <?php if ($s['auction_id']): ?>
        <p class="wsa-link"><i class="fas fa-link"></i> Sold listing <a href="auction.php?id=<?= (int)$s['auction_id'] ?>" target="_blank" rel="noopener">#<?= (int)$s['auction_id'] ?> <?= e($s['item_name'] ?? '') ?></a></p>
      <?php else: ?>
        <p class="wsa-link text-muted"><i class="fas fa-link-slash"></i> Not linked to a sold listing</p>
      <?php endif; ?>

      <form class="wsa-form" data-ws-form>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
        <?php $wsFields($s); ?>
        <div class="wsa-grid">
          <label>Replace the video <input type="file" name="video" accept="video/mp4,video/webm,video/quicktime" class="form-control"></label>
          <label>Replace the cover image <input type="file" name="poster" accept="image/jpeg,image/png,image/webp" class="form-control"></label>
          <label class="wsa-wide">Add gallery photos <input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple class="form-control"></label>
        </div>
        <div class="wsa-actions">
          <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-floppy-disk"></i> Save</button>
          <button type="button" class="btn btn-outline btn-sm" data-ws-publish="<?= $s['is_published'] ? 0 : 1 ?>">
            <i class="fas <?= $s['is_published'] ? 'fa-eye-slash' : 'fa-eye' ?>"></i> <?= $s['is_published'] ? 'Hide' : 'Show' ?>
          </button>
          <button type="button" class="btn btn-danger btn-sm" data-ws-delete><i class="fas fa-trash"></i> Delete</button>
          <div class="wsa-progress" hidden><span></span></div>
        </div>
      </form>

      <?php if ($s['photos'] || $s['poster_path']): ?>
      <div class="wsa-photos">
        <?php if ($s['poster_path'] && !in_array($s['poster_path'], $s['photos'], true)): ?>
          <figure><img src="<?= e(wsUrl($s['poster_path'])) ?>" alt="Cover" loading="lazy"><figcaption>Cover</figcaption>
            <button type="button" data-ws-remove-poster title="Remove the cover image" aria-label="Remove the cover image">&times;</button></figure>
        <?php endif; ?>
        <?php foreach ($s['photos'] as $p): ?>
          <figure><img src="<?= e(wsUrl($p)) ?>" alt="" loading="lazy"><?php if ($p === $s['poster_path']): ?><figcaption>Cover</figcaption><?php endif; ?>
            <button type="button" data-ws-remove-photo="<?= e($p) ?>" title="Remove this photo" aria-label="Remove this photo">&times;</button></figure>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </article>
<?php endforeach; ?>
</div>

<?= wsPlayerScript() ?>
<script>
(function () {
    const api = 'winner_stories_api.php';
    const toast = (m, t) => (window.showToast ? showToast(m, t) : alert(m));

    // Upload with a progress bar (videos can be large)
    function send(fd, bar) {
        return new Promise(resolve => {
            const x = new XMLHttpRequest();
            x.open('POST', api);
            x.withCredentials = true;
            if (bar) {
                bar.hidden = false;
                x.upload.onprogress = e => { if (e.lengthComputable) bar.firstElementChild.style.width = Math.round(e.loaded / e.total * 100) + '%'; };
            }
            x.onload = () => { let d; try { d = JSON.parse(x.responseText); } catch (e) { d = {success: false, message: 'The server did not answer properly (HTTP ' + x.status + ').'}; } resolve(d); };
            x.onerror = () => resolve({success: false, message: 'Upload failed. Check the connection and try again.'});
            x.send(fd);
        });
    }
    async function act(fd, btn, bar) {
        if (btn) { btn.disabled = true; btn.dataset.html = btn.innerHTML; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Working…'; }
        const d = await send(fd, bar);
        toast(d.message || (d.success ? 'Done.' : 'Something went wrong.'), d.success ? 'success' : 'error');
        if (d.success) { setTimeout(() => location.reload(), 700); return; }
        if (btn) { btn.disabled = false; btn.innerHTML = btn.dataset.html; }
        if (bar) bar.hidden = true;
    }

    document.querySelectorAll('[data-ws-form]').forEach(form => {
        form.addEventListener('submit', e => {
            e.preventDefault();
            act(new FormData(form), form.querySelector('button[type=submit]'), form.querySelector('.wsa-progress'));
        });
        const id = form.querySelector('[name=id]')?.value;
        if (!id) return;
        const card = form.closest('.wsa-card');
        const simple = (action, extra) => { const fd = new FormData(); fd.append('action', action); fd.append('id', id); for (const k in extra || {}) fd.append(k, extra[k]); return fd; };

        form.querySelector('[data-ws-publish]')?.addEventListener('click', ev => {
            const b = ev.currentTarget; act(simple('publish', {on: b.dataset.wsPublish}), b);
        });
        form.querySelector('[data-ws-delete]')?.addEventListener('click', ev => {
            if (!confirm('Delete this winner video, its cover and its uploaded photos? This cannot be undone.')) return;
            act(simple('delete'), ev.currentTarget);
        });
        card.querySelectorAll('[data-ws-remove-photo]').forEach(b => b.addEventListener('click', () => {
            if (confirm('Remove this photo from the story?')) act(simple('remove_photo', {path: b.dataset.wsRemovePhoto}), b);
        }));
        card.querySelector('[data-ws-remove-poster]')?.addEventListener('click', ev => act(simple('remove_poster'), ev.currentTarget));
    });
})();
</script>
