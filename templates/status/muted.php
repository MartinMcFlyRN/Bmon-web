<?php /** Status → services with notifications off. @var list<array> $mutes */
use Bmon\Web\Auth;
use Bmon\Web\ServiceMutes;
?>
<div class="page-head">
  <div>
    <p class="crumbs"><a href="<?= e(url('/status')) ?>">Status</a> /</p>
    <h1>Muted services <span class="muted">(<?= count($mutes) ?>)</span></h1>
  </div>
</div>
<p class="muted">No Slack notification is sent for the failures and recoveries of these services; their events are still
  recorded and shown in Bmon. Set from Status → host → Action → <em>No notify</em>.</p>
<?php if (!$mutes): ?>
  <div class="card muted">No muted services.</div>
<?php else: ?>
<table class="table">
  <thead><tr><th>Host</th><th>Service</th><th>Muted</th><th>By</th><th>Since</th><?php if (Auth::isAdmin()): ?><th></th><?php endif ?></tr></thead>
  <tbody>
  <?php foreach ($mutes as $m): ?>
    <tr<?= $m['offline_since'] !== null ? ' class="row-off"' : '' ?>>
      <td><a class="strong" href="<?= e(url('/status/' . $m['host_id'])) ?>"><?= e($m['hostname']) ?></a></td>
      <td class="mono"><?= e($m['service']) ?></td>
      <td><?= e(ServiceMutes::label($m)) ?></td>
      <td class="muted"><?= e($m['muted_by']) ?></td>
      <td class="nowrap muted"><?= e(fmt_dt($m['muted_at'])) ?></td>
      <?php if (Auth::isAdmin()): ?>
      <td><form method="post" action="<?= e(url('/status/muted/unmute')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="host_id" value="<?= e($m['host_id']) ?>">
        <input type="hidden" name="service" value="<?= e($m['service']) ?>">
        <button type="submit" class="btn btn-sm">Notify again</button>
      </form></td>
      <?php endif ?>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php endif ?>
