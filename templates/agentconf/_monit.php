<?php /** Monit panel of the agent page (also served alone, refreshed). @var array $host @var array|null $monitJob @var string $monitArch */
use Bmon\Web\MonitUpdates;
[$jl, $jc] = MonitUpdates::badge($monitJob);
?>
<p class="monit-now">Monit <strong class="mono"><?= e($host['monit_version']) ?></strong>
  · architecture <span class="mono"><?= $monitArch !== '' ? e($monitArch) : 'unknown' ?></span>
  <?php if ($jc !== ''): ?>· <span class="badge <?= e($jc) ?>"><?= e($jl) ?></span><?php endif ?></p>
<?php if ($monitJob !== null && $monitJob['status'] !== 'cancelled'): ?>
  <p class="small muted">Asked by <?= e($monitJob['requested_by']) ?> on <?= e(fmt_dt($monitJob['requested_at'], 'Y-m-d H:i')) ?>:
    <?= e($monitJob['from_version'] !== '' ? $monitJob['from_version'] : '?') ?> → <?= e($monitJob['target_version']) ?> (<?= e($monitJob['target_arch']) ?>),
    last change <?= e(fmt_dt($monitJob['updated_at'], 'Y-m-d H:i:s')) ?>.
    <?php if ($monitJob['status'] === 'pending'): ?>Waiting for the auto-update check of the agent.<?php endif ?>
    <?php if ($monitJob['status'] === 'installed'): ?>Binary replaced, Monit restarting: done when it reports the new version.<?php endif ?></p>
  <?php if (trim((string) $monitJob['message']) !== ''): ?>
    <pre class="config-preview monit-msg"><?= e(trim((string) $monitJob['message'])) ?></pre>
  <?php endif ?>
<?php endif ?>
