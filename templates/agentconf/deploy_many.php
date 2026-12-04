<?php /** Agent → Manage → select → Deploy configuration. @var list<array> $rows */
$ok = array_filter($rows, static fn ($r) => $r['problem'] === null);
?>
<div class="page-head">
  <div>
    <p class="crumbs"><a href="<?= e(url('/agentconf')) ?>">Agent</a> /</p>
    <h1>Deploy configuration <span class="muted">(<?= count($ok) ?> of <?= count($rows) ?> agent<?= count($rows) === 1 ? '' : 's' ?>)</span></h1>
  </div>
</div>
<p class="muted">Publishes the checks prepared in Bmon of each agent, with the scripts bundled with this Bmon-web, as with
  <em>Deploy configuration to host</em> on its page. Up to 25 agents are started at once through Monit httpd; the others
  install the new version at their next auto-update run.</p>
<form method="post" action="<?= e(url('/agentconf/deploy')) ?>" class="card">
  <?= csrf_field() ?>
  <table class="table">
    <thead><tr><th>Agent</th><th>Last contact of its auto-update</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $h = $r['host']; ?>
      <tr<?= $r['problem'] !== null ? ' class="row-off"' : '' ?>>
        <td><a class="strong" href="<?= e(url('/agentconf/' . $h['id'])) ?>"><?= e($h['hostname']) ?></a>
          <?php if ($h['offline_since'] !== null): ?><span class="status status-off">Offline</span><?php endif ?>
          <?php if ($r['problem'] === null): ?><input type="hidden" name="ids[]" value="<?= e($h['id']) ?>"><?php endif ?></td>
        <td class="small muted"><?= !empty($r['state']['last_poll_at']) ? e(since($r['state']['last_poll_at'])) . ' ago' : 'never' ?></td>
        <td class="small"><?= $r['problem'] !== null ? '<span class="muted">Skipped: ' . e($r['problem']) . '</span>' : '' ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php if ($ok): ?>
    <div class="form-actions">
      <button type="submit" class="btn btn-primary">Deploy <?= count($ok) ?> agent<?= count($ok) === 1 ? '' : 's' ?></button>
      <a class="btn" href="<?= e(url('/agentconf')) ?>">Cancel</a>
    </div>
  <?php else: ?>
    <p class="muted">None of the selected agents can be deployed. <a href="<?= e(url('/agentconf')) ?>">Back to the list</a></p>
  <?php endif ?>
</form>
