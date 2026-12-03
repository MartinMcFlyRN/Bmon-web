<?php /** Agent → Manage → select → Update Monit. @var list<array> $rows */
use Bmon\Web\MonitBinaries;
$ok = array_filter($rows, static fn ($r) => $r['problem'] === null);
?>
<div class="page-head">
  <div>
    <p class="crumbs"><a href="<?= e(url('/agentconf')) ?>">Agent</a> /</p>
    <h1>Update Monit <span class="muted">(<?= count($rows) ?> agent<?= count($rows) === 1 ? '' : 's' ?>)</span></h1>
  </div>
  <a class="btn" href="<?= e(url('/agentconf/monit-versions')) ?>">Monit versions</a>
</div>
<p class="muted">Each agent gets a binary of its own architecture, through its Bmon auto-update check: the agent checks the signature
  and the SHA-256, runs <span class="mono">monit -V</span> and <span class="mono">monit -t</span> with the new binary, keeps the old one,
  replaces it and restarts Monit; if the new Monit does not answer within a minute it puts the old one back. The newest version above
  the current one is preselected.</p>
<p class="card monit-target">The new binary is written at the path of <span class="mono">--monit</span> in the Bmon auto-update check of the agent
  (column <em>Installed as</em>; it comes from <a href="<?= e(url('/admin/config')) ?>">Configuration</a> → Monit binary on the agents when the check
  is created), the previous one is kept next to it as <span class="mono">….previous</span>, the temporary files stay in that directory,
  and Monit is restarted with the new binary.</p>

<form method="post" action="<?= e(url('/agentconf/monit-update')) ?>" class="card">
  <?= csrf_field() ?>
  <table class="table">
    <thead><tr><th>Agent</th><th>Architecture</th><th>Monit now</th><th>Installed as</th><th>Update to</th><th>Last update</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $h = $r['host']; $job = $r['job']; [$jl, $jc] = \Bmon\Web\MonitUpdates::badge($job); ?>
      <tr<?= $r['problem'] !== null ? ' class="row-off"' : '' ?>>
        <td><a class="strong" href="<?= e(url('/agentconf/' . $h['id'])) ?>"><?= e($h['hostname']) ?></a>
          <?php if ($h['offline_since'] !== null): ?><span class="status status-off">Offline</span><?php endif ?>
          <?php if ($r['unmanaged']): ?><span class="badge badge-unmanaged">Unmanaged</span><?php endif ?></td>
        <td class="mono"><?= $r['arch'] !== '' ? e($r['arch']) : '<span class="muted">unknown</span>' ?></td>
        <td class="mono"><?= e($h['monit_version']) ?></td>
        <td class="mono small"><?= $r['target'] === null ? '<span class="muted">its --monit path</span>' : ($r['target'] === '' ? '<span class="muted">monit in its PATH</span>' : e($r['target'])) ?></td>
        <td>
          <?php if ($r['problem'] !== null): ?>
            <span class="small muted"><?= e($r['problem']) ?></span>
          <?php else: ?>
            <select name="bin[<?= e($h['id']) ?>]" aria-label="Monit version for <?= e($h['hostname']) ?>">
              <option value="">— leave as it is</option>
              <?php foreach ($r['bins'] as $b): $cmp = MonitBinaries::compare($b['version'], (string) $h['monit_version']); ?>
                <option value="<?= e($b['id']) ?>"<?= (int) $b['id'] === (int) $r['default'] ? ' selected' : '' ?>><?= e($b['version']) ?><?= $cmp === 0 ? ' (current, reinstall)' : ($cmp < 0 ? ' (older: downgrade)' : '') ?></option>
              <?php endforeach ?>
            </select>
            <?php if ($r['default'] === null): ?><div class="small muted">Already at the newest version uploaded.</div><?php endif ?>
          <?php endif ?>
        </td>
        <td class="small"><?php if ($jc !== ''): ?><span class="badge <?= e($jc) ?>"><?= e($jl) ?></span>
          <span class="muted"><?= e(fmt_dt($job['updated_at'], 'Y-m-d H:i')) ?></span><?php else: ?><span class="muted">—</span><?php endif ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php if ($ok): ?>
    <div class="form-actions">
      <button type="submit" class="btn btn-primary">Update Monit</button>
      <a class="btn" href="<?= e(url('/agentconf')) ?>">Cancel</a>
    </div>
    <p class="hint">Agents that are offline or cannot be reached now take the update at their next auto-update run.
      An update asked again replaces the previous one if the agent has not taken it yet.</p>
  <?php else: ?>
    <p class="muted">None of the selected agents can be updated now. <a href="<?= e(url('/agentconf')) ?>">Back to the list</a></p>
  <?php endif ?>
</form>
