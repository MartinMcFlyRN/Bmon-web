<?php /** @var array $byArch @var array $errors @var array $old */
use Bmon\Web\MonitBinaries;
$trash = '<svg class="icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6M10 11v6M14 11v6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
?>
<div class="page-head">
  <div>
    <p class="crumbs"><a href="<?= e(url('/agentconf')) ?>">Agent</a> /</p>
    <h1>Monit versions</h1>
  </div>
</div>
<p class="muted">Monit binaries the agents can be updated to, one per version and architecture. Select agents in
  <a href="<?= e(url('/agentconf')) ?>">Manage</a> and press <em>Update Monit</em>: each agent gets the binary of its architecture,
  through its Bmon auto-update check.</p>

<form method="post" action="<?= e(url('/agentconf/monit-versions')) ?>" enctype="multipart/form-data" class="card form monit-upload">
  <?= csrf_field() ?>
  <h2>Add a version</h2>
  <div class="monit-upload-grid">
    <label for="binary">Monit tarball or binary
      <input id="binary" name="binary" type="file" required<?= isset($errors['binary']) ? ' aria-invalid="true" aria-describedby="binary-err"' : '' ?>></label>
    <label for="version">Version <span class="muted small">(read from the file when empty)</span>
      <input id="version" name="version" type="text" value="<?= e($old['version'] ?? '') ?>" placeholder="e.g. 5.34.4" size="12"></label>
    <label for="notes">Notes
      <input id="notes" name="notes" type="text" value="<?= e($old['notes'] ?? '') ?>" maxlength="255" placeholder="e.g. static build from mmonit.com"></label>
    <button type="submit" class="btn btn-primary">Upload</button>
  </div>
  <?php if (isset($errors['binary'])): ?><p class="field-error" id="binary-err"><?= e($errors['binary']) ?></p><?php endif ?>
  <p class="hint">The tarball from <span class="mono">mmonit.com/monit/dist/binary/</span> (e.g. <span class="mono">monit-5.34.4-linux-x64.tar.gz</span>:
    its <span class="mono">bin/monit</span> is taken) or the <span class="mono">monit</span> executable itself. The architecture comes from the executable;
    uploading the same version and architecture again replaces the binary. Max <?= MonitBinaries::MAX_SIZE >> 20 ?> MB per binary.</p>
</form>

<?php if (!$byArch): ?>
  <div class="card muted">No Monit versions yet.</div>
<?php else: foreach ($byArch as $arch => $bins): ?>
  <section class="panel">
    <h2><span class="mono"><?= e($arch) ?></span> <span class="muted">(<?= count($bins) ?>)</span></h2>
    <table class="table">
      <thead><tr><th>Version</th><th>Binary</th><th>File</th><th>SHA-256</th><th>Notes</th><th>Uploaded</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($bins as $i => $b): ?>
        <tr>
          <td class="strong nowrap"><?= e($b['version']) ?><?= $i === 0 ? ' <span class="badge badge-ok">newest</span>' : '' ?></td>
          <td class="small"><?= e($b['info']) ?> · <?= e(number_format((int) $b['size'] / 1048576, 1)) ?> MB</td>
          <td class="mono small"><?= e($b['filename']) ?></td>
          <td class="mono small" title="<?= e($b['sha256']) ?>"><?= e(substr($b['sha256'], 0, 12)) ?>…</td>
          <td class="small"><?= e($b['notes']) ?></td>
          <td class="nowrap muted small"><?= e(fmt_dt($b['uploaded_at'], 'Y-m-d H:i')) ?><?= $b['uploaded_by'] !== '' ? ' · ' . e($b['uploaded_by']) : '' ?></td>
          <td class="nowrap">
            <?php if ((int) $b['busy'] > 0): ?>
              <span class="muted small">installing on <?= (int) $b['busy'] ?></span>
            <?php else: ?>
            <form method="post" action="<?= e(url('/agentconf/monit-versions/' . $b['id'] . '/delete')) ?>"
                  data-confirm="Delete Monit <?= e($b['version']) ?> for <?= e($arch) ?>? Agents already updated keep it.">
              <?= csrf_field() ?>
              <button type="submit" class="icon-btn icon-danger" title="Delete" aria-label="Delete Monit <?= e($b['version']) ?> <?= e($arch) ?>"><?= $trash ?></button>
            </form>
            <?php endif ?>
          </td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table>
  </section>
<?php endforeach; endif ?>
