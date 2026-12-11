<?php /** @var array $agents @var array $counts @var bool $all @var int $offlineCount @var string $q @var string $sort @var string $dir @var array $updates @var bool $adv @var array $advFields @var array $unmanaged @var array $monitUpdates @var array $withSystem @var array $reported @var bool $noSystem @var int $noSystemCount */
$th = static fn (string $key, string $label, string $class = ''): string
    => sort_th('/agentconf', $key, $label, $sort, $dir, $class);
?>
<div class="page-head">
  <h1>Agent</h1>
  <div class="head-actions">
  <?php if ($noSystemCount > 0 || $noSystem): ?>
  <a class="btn<?= $noSystem ? ' btn-active' : '' ?>" href="<?= e(url('/agentconf') . query_with(['nosystem' => $noSystem ? null : '1'])) ?>"
     title="Agents whose Monit does not report a system check: they have no charts in Status"<?= $noSystem ? ' aria-pressed="true"' : '' ?>>
    <?= $noSystem ? 'Show all agents' : 'Without system check (' . e($noSystemCount) . ')' ?>
  </a>
  <?php endif ?>
  <?php if ($offlineCount > 0 || !$all): ?>
  <a class="btn" href="<?= e(url('/agentconf') . query_with(['active' => $all ? '1' : null])) ?>">
    <?= $all ? 'Hide offline agents (' . e($offlineCount) . ')' : 'Show also offline agents (' . e($offlineCount) . ')' ?>
  </a>
  <?php endif ?>
  </div>
</div>
<?php if ($noSystem): ?>
  <div class="alert alert-info">Agents whose Monit does not report a system check (template “System”): no CPU, load, memory and swap charts.
    Add the check (Agent → the agent → Add check → System) and deploy it.</div>
<?php endif ?>
<p class="muted">Prepare the Monit checks of each agent from templates, edit them, and download them as a tar.gz to install in <code><?= e(\Bmon\Web\AgentChecks::monitDir()) ?>/</code>.</p>

<?php $advActive = $adv && implode('', $advFields) !== ''; ?>
<div class="toolbar">
  <form method="get" action="<?= e(url('/agentconf')) ?>" class="search search-adv<?= $adv ? ' adv-open' : '' ?>" role="search" data-adv-search>
    <?php foreach (['active', 'sort', 'dir', 'nosystem'] as $keep): if (!empty($_GET[$keep]) && is_string($_GET[$keep])): ?>
      <input type="hidden" name="<?= e($keep) ?>" value="<?= e($_GET[$keep]) ?>">
    <?php endif; endforeach ?>
    <div class="search-row">
      <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search agent, address, OS, Monit version" aria-label="Search agents">
      <button type="submit" class="btn">Search</button>
      <?php if ($q !== '' || $advActive): ?><a class="btn" href="<?= e(url('/agentconf') . query_with(array_fill_keys(array_merge(['q', 'adv'], array_keys($advFields)), null))) ?>">Clear</a><?php endif ?>
      <label class="check-inline"><input type="checkbox" name="adv" value="1" data-adv-toggle<?= $adv ? ' checked' : '' ?>> Advanced search</label>
    </div>
    <fieldset class="adv-fields"<?= $adv ? '' : ' hidden' ?>>
      <legend class="sr-only">Advanced search: every filled field must match, also partially</legend>
      <?php foreach (\Bmon\Web\Controllers\AgentConfController::ADVANCED as $f => [$label, $ph]): ?>
        <label><span><?= e($label) ?></span>
          <input type="search" name="<?= e($f) ?>" value="<?= e($advFields[$f]) ?>" placeholder="<?= e($ph) ?>"<?= $adv ? '' : ' disabled' ?>></label>
      <?php endforeach ?>
      <p class="hint">Every filled field must match (also part of the text). OS: name, version or codename from the OS information check;
        Inventory: item name; Check: a check prepared in Bmon or a service reported by Monit.</p>
    </fieldset>
  </form>
</div>

<?php if (!$agents): ?>
  <div class="card muted"><?= $q !== '' || $advActive ? 'No agents match the search.' : 'No ' . ($all ? '' : 'active ') . 'agents.' ?></div>
<?php else: ?>
<form method="get" action="<?= e(url('/agentconf/monit-update')) ?>" id="bulk" class="bulk-bar" data-bulk>
  <button type="submit" class="btn" formaction="<?= e(url('/agentconf/deploy')) ?>" data-bulk-submit disabled>Deploy configuration <span data-bulk-count>(0)</span></button>
  <button type="submit" class="btn" data-bulk-submit disabled>Update Monit <span data-bulk-count>(0)</span></button>
  <button type="submit" class="btn btn-danger" formaction="<?= e(url('/agentconf/delete')) ?>" data-bulk-submit data-bulk-only="offline" disabled
          title="Only offline agents are deleted: an agent still reporting would come back at its next report">Delete offline agents <span data-bulk-count>(0)</span></button>
  <span class="muted small">Select agents to deploy their configuration, update their Monit binary or delete the offline ones.</span>
</form>
<table class="table">
  <thead><tr><th class="col-check"><input type="checkbox" data-bulk-all form="bulk" aria-label="Select all agents in the list" title="Select all agents in the list"></th><?= $th('agent', 'Agent') . $th('address', 'Address') . $th('monit', 'Monit') . $th('services', 'Reported services', 'num')
    . $th('checks', 'Bmon checks', 'num') . '<th class="col-icon" title="System check (bmon-system.conf): CPU, load, memory and swap charts">Charts</th>' . $th('update', 'Auto-update') . $th('seen', 'Last report') ?></tr></thead>
  <tbody>
  <?php foreach ($agents as $a):
      $c = $counts[(int) $a['id']] ?? null; ?>
    <tr class="<?= $a['offline_since'] !== null ? 'row-off' : '' ?>">
      <td class="col-check">
        <input type="checkbox" name="ids[]" value="<?= e($a['id']) ?>" form="bulk" data-bulk-item<?= $a['offline_since'] !== null ? ' data-offline' : '' ?> aria-label="Select <?= e($a['hostname']) ?>">
      </td>
      <td>
        <?php if ($a['offline_since'] !== null): ?><span class="dot dot-off" title="Offline"></span><?php else: ?><span class="dot dot-ok" title="Active"></span><?php endif ?>
        <a class="strong" href="<?= e(url('/agentconf/' . $a['id'])) ?>"><?= e($a['hostname']) ?></a>
        <?php $os = \Bmon\Web\OsInfo::parse($a['os_info']); ?>
        <div class="muted small"><?= e($os && $os['pretty'] !== '' ? $os['pretty'] . ' · ' . $a['os_release'] : trim($a['os_name'] . ' ' . $a['os_release'])) ?></div>
      </td>
      <td class="mono"><?= e($a['remote_addr']) ?></td>
      <td class="nowrap"><?= e($a['monit_version']) ?>
        <?php [$ml, $mc] = \Bmon\Web\MonitUpdates::badge($monitUpdates[(int) $a['id']] ?? null);
              if ($mc !== '' && $mc !== 'badge-ok'): ?>
          <a class="badge <?= e($mc) ?>" href="<?= e(url('/agentconf/' . $a['id'] . '#monit')) ?>"><?= e($ml) ?></a><?php endif ?></td>
      <td class="num"><?= e($a['services_total']) ?></td>
      <td class="num">
        <?php if (isset($unmanaged[(int) $a['id']])): ?><span class="badge badge-unmanaged" title="Checks written by hand on the host">Unmanaged</span>
        <?php elseif ($c === null): ?><span class="muted">—</span>
        <?php else: ?><?= e($c['enabled']) ?><?php if ((int) $c['n'] !== (int) $c['enabled']): ?> <span class="muted small">(+<?= (int) $c['n'] - (int) $c['enabled'] ?> disabled)</span><?php endif ?><?php endif ?>
      </td>
      <td class="col-icon">
        <?php if (isset($withSystem[(int) $a['id']])): ?>
          <?php if (isset($reported[(int) $a['id']])): ?><a class="chart-icon" href="<?= e(url('/status/' . $a['id'] . '/charts')) ?>" title="System check present: open the charts" aria-label="Charts of <?= e($a['hostname']) ?>"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 3v18h18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M7 15l4-5 3 3 5-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
          <?php else: ?><span class="chart-icon" title="System check prepared, not reported by Monit yet: deploy it"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 3v18h18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M7 15l4-5 3 3 5-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span><?php endif ?>
        <?php elseif (isset($unmanaged[(int) $a['id']])): ?>
          <span class="chart-icon chart-missing" title="No system check (bmon-system.conf): add it on the host, checks are written by hand"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 3v18h18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M7 15l4-5 3 3 5-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 4l16 16" stroke="#d93a3a" stroke-width="2.6" stroke-linecap="round"/></svg></span>
        <?php else: ?>
          <a class="chart-icon chart-missing" href="<?= e(url('/agentconf/' . $a['id'] . '/new?template=system')) ?>" title="No system check (bmon-system.conf): add it" aria-label="Add the system check to <?= e($a['hostname']) ?>"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 3v18h18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M7 15l4-5 3 3 5-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 4l16 16" stroke="#d93a3a" stroke-width="2.6" stroke-linecap="round"/></svg></a>
        <?php endif ?>
      </td>
      <td><?php [, $ul, $uc] = isset($unmanaged[(int) $a['id']]) ? [0, '', ''] : \Bmon\Web\Controllers\AgentConfController::updateBadge($updates[(int) $a['id']] ?? null); ?>
        <?= $uc !== '' ? '<span class="badge ' . e($uc) . '">' . e($ul) . '</span>' : '<span class="muted">—</span>' ?></td>
      <td class="nowrap muted"><?= e(since($a['last_seen'])) ?> ago
        <?php if ($a['offline_since'] !== null): ?><span class="status status-off">Offline</span><?php endif ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<div class="list-foot">
  <p class="muted small"><?= count($agents) ?> agent<?= count($agents) === 1 ? '' : 's' ?>.</p>
  <a class="btn" href="<?= e(url('/agentconf/export') . query_with([])) ?>" download
     title="Agent name, kernel and public IP of the <?= count($agents) ?> agents listed (same search and order)">Export CSV</a>
</div>
<?php endif ?>
