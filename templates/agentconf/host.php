<?php
/**
 * @var array $host @var array $checks @var array $managed @var array $reported
 * @var array $syntax @var bool $monitAvailable @var array $missingScripts
 * @var array|null $link @var array|null $newLink @var array $groupsByCheck @var array $update @var array $requiredMissing
 * @var int $enabledCount @var bool $hasGroups @var array $varsMissing @var array|null $ports
 * @var array $inventory @var array $allItems @var array|null $unmanaged @var array|null $monitJob @var string $monitArch
 */
use Bmon\Web\AgentChecks;
use Bmon\Web\AgentTemplates;
use Bmon\Web\Monit;

?>
<?php if (($cfgProblem = \Bmon\Web\AgentChecks::configProblem()) !== null): ?>
  <div class="alert alert-error"><?= e($cfgProblem) ?></div>
<?php endif ?>
<div class="page-head">
  <div>
    <p class="crumbs"><a href="<?= e(url('/agentconf')) ?>">Agent</a> /</p>
    <h1 class="host-title"><?= e($host['hostname']) ?>
      <?php if ($host['offline_since'] !== null): ?><span class="status status-off">Offline</span><?php endif ?>
      <?php if ($unmanaged !== null): ?><span class="badge badge-unmanaged">Unmanaged</span><?php endif ?>
    </h1>
    <p class="muted small"><?= e($host['remote_addr']) ?> · Monit <?= e($host['monit_version']) ?>
      · <a href="<?= e(url('/status/' . $host['id'])) ?>">Status page</a></p>
  </div>
  <div class="head-actions">
    <?php if ($unmanaged !== null): ?>
      <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/manage')) ?>"
            data-confirm="Manage the checks of <?= e($host['hostname']) ?> from Bmon again? The next deploy replaces the files written by hand on the host with the checks prepared here.">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-primary">Manage from Bmon</button>
      </form>
    <?php else: ?>
    <a class="btn" href="<?= e(url('/agentconf/' . $host['id'] . '/new')) ?>">Add check</a>
    <a class="btn" href="<?= e(url('/agentconf/' . $host['id'] . '/add-group')) ?>"<?= $hasGroups ? '' : ' title="No Group Checks defined yet"' ?>>Add group checks</a>
    <?php if ($enabledCount && !$requiredMissing && !$varsMissing): ?>
      <a class="btn btn-primary" href="#download-dialog" data-open-dialog="download-dialog">Download tar.gz (<?= $enabledCount ?>)</a>
    <?php else: ?>
      <span class="btn btn-primary btn-disabled" title="<?= e($requiredMissing ? 'Required checks missing' : 'No enabled checks') ?>">Download tar.gz</span>
    <?php endif ?>
      <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/unmanage')) ?>"
            data-confirm="Unmanage <?= e($host['hostname']) ?>? Bmon stops preparing and deploying its checks: you write them by hand on the host. The checks prepared here are kept, hidden, and the download link is revoked.">
        <?= csrf_field() ?>
        <button type="submit" class="btn" title="Checks written by hand on the host, not deployed from Bmon">Unmanage</button>
      </form>
    <?php endif ?>
  </div>
</div>

<?php if ($unmanaged !== null): ?>
  <div class="alert alert-info unmanaged-note">
    <strong>Unmanaged</strong> since <?= e(fmt_dt($unmanaged['since'])) ?><?= $unmanaged['set_by'] !== '' ? ' (' . e($unmanaged['set_by']) . ')' : '' ?>:
    Bmon does not prepare or deploy the checks of this agent. Write them by hand as files in
    <span class="mono"><?= e(AgentChecks::monitDir()) ?></span> on the host and reload Monit; below you see what Monit reports.
    <?php if ($checks): ?><?= count($checks) ?> check<?= count($checks) === 1 ? '' : 's' ?> prepared in Bmon before are kept, hidden, for when it is managed again.<?php endif ?>
  </div>
<?php else: ?>
<?php if ($varsMissing && !$requiredMissing): ?>
  <div class="alert alert-error">Some variables have no value for this agent, so the configuration cannot be downloaded or deployed:
    <?php foreach ($varsMissing as $cn => $vs): ?><br>· <span class="mono"><?= e(AgentChecks::fileName($cn)) ?></span> uses
      <span class="mono"><?= e(implode(', ', array_map(static fn ($n) => '{{' . $n . '}}', $vs))) ?></span><?php endforeach ?>
    <br>Change those checks, or (for the IP addresses) make sure the OS information check reports them.</div>
<?php endif ?>
<?php if ($requiredMissing): ?>
  <div class="alert alert-error required-bar">
    <span>Required checks missing or disabled: <?= e(\Bmon\Web\AgentRequired::labels($requiredMissing)) ?>.
      Every agent needs them (reporting, auto-update, OS information): until they are back the configuration cannot be downloaded or published.</span>
    <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/required')) ?>">
      <?= csrf_field() ?>
      <button type="submit" class="btn">Add the required checks</button>
    </form>
  </div>
<?php endif ?>

<?php endif /* managed */ ?>

<section class="panel" id="inventory">
  <h2>Inventory <span class="muted">(<?= count($inventory) ?>)</span></h2>
  <div class="card">
    <?php if ($inventory): ?>
      <ul class="inv-list">
        <?php foreach ($inventory as $it): ?>
          <li class="inv-chip" title="<?= e($it['description']) ?>">
            <a href="<?= e(url('/inventory/' . $it['id'])) ?>"><?= e($it['name']) ?></a>
            <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/inventory/' . $it['id'] . '/delete')) ?>">
              <?= csrf_field() ?>
              <button type="submit" class="chip-remove" title="Remove <?= e($it['name']) ?>" aria-label="Remove <?= e($it['name']) ?> from the inventory">×</button>
            </form>
          </li>
        <?php endforeach ?>
      </ul>
    <?php else: ?>
      <p class="muted">No inventory items on this agent.</p>
    <?php endif ?>
    <?php $assigned = array_column($inventory, 'id');
          $available = array_filter($allItems, static fn ($it) => !in_array($it['id'], $assigned, true)); ?>
    <?php if ($available): ?>
      <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/inventory')) ?>" class="combo" data-combo>
        <?= csrf_field() ?>
        <input type="search" class="combo-input" placeholder="Search and add an item…" autocomplete="off"
               role="combobox" aria-expanded="false" aria-controls="inv-options" aria-autocomplete="list" aria-label="Search an inventory item to add">
        <ul class="combo-list" id="inv-options" role="listbox" aria-label="Inventory items to add">
          <?php foreach ($available as $it): ?>
            <li role="presentation"><button type="submit" name="item_id" value="<?= e($it['id']) ?>" class="combo-opt" role="option" tabindex="-1"
                data-text="<?= e(mb_strtolower($it['name'] . ' ' . $it['description'])) ?>">
              <span class="strong"><?= e($it['name']) ?></span><?php if ($it['description'] !== ''): ?> <span class="muted small"><?= e(mb_strimwidth(str_replace("\n", ' ', $it['description']), 0, 70, '…')) ?></span><?php endif ?>
            </button></li>
          <?php endforeach ?>
          <li class="combo-empty muted small" hidden>No items match.</li>
        </ul>
      </form>
    <?php elseif (!$allItems): ?>
      <p class="hint">The inventory is empty: <a href="<?= e(url('/inventory/new')) ?>">create an item</a>.</p>
    <?php else: ?>
      <p class="hint">All inventory items are already on this agent. <a href="<?= e(url('/inventory/new')) ?>">New item</a></p>
    <?php endif ?>
    <p class="hint">Shown, read-only, on the <a href="<?= e(url('/status/' . $host['id'])) ?>">status page</a> of the host. Items are defined in Agent → Inventory.</p>
  </div>
</section>

<?php if ($unmanaged === null): ?>
<section class="panel">
  <h2>Checks prepared in Bmon <span class="muted">(<?= count($checks) ?>)</span></h2>
  <?php if ($checks): ?>
    <?php if ($syntax['ok'] === true): ?>
      <p class="syntax syntax-ok"><span class="dot dot-ok"></span> monit -t: the enabled checks together are valid.</p>
    <?php elseif ($syntax['ok'] === false): ?>
      <div class="syntax syntax-fail"><span class="dot dot-fail"></span> monit -t: the enabled checks together are <strong>not valid</strong>; fix them before installing the configuration.
        <pre><?= e($syntax['output']) ?></pre></div>
    <?php elseif (!$monitAvailable): ?>
      <p class="hint">Syntax not checked: monit is not installed on this server (see agentconf.monit_binary).</p>
    <?php endif ?>
    <?php foreach ($missingScripts as $checkName => $paths): ?>
      <div class="syntax syntax-fail"><span class="dot dot-fail"></span>
        <span><span class="mono"><?= e(AgentChecks::fileName($checkName)) ?></span> uses <span class="mono"><?= e(implode(', ', $paths)) ?></span>,
        but no enabled check of this agent attaches it: Monit on the agent would refuse the configuration.</span></div>
    <?php endforeach ?>
  <?php endif ?>

  <?php if (!$checks): ?>
    <div class="card muted">No checks yet. <a href="<?= e(url('/agentconf/' . $host['id'] . '/new')) ?>">Add the first one from a template</a>,
      or create one from a service Monit already reports, below.</div>
  <?php else: ?>
  <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/checks/delete')) ?>" id="bulk-checks" class="bulk-bar" data-bulk
        data-confirm-template="Delete {n} check(s) of this agent? They go away from the host with the next deploy.">
    <?= csrf_field() ?>
    <button type="submit" class="btn btn-danger" data-bulk-submit disabled>Delete selected checks <span data-bulk-count>(0)</span></button>
  </form>
  <table class="table">
    <thead><tr><th class="col-check"><input type="checkbox" data-bulk-all form="bulk-checks" aria-label="Select all checks" title="Select all checks"></th><th>File</th><th>Defines</th><th>Groups</th><th>Script</th><th>Created from</th><th>Status</th><th>Updated</th></tr></thead>
    <tbody>
    <?php foreach ($checks as $c):
        $tpl = AgentTemplates::get($c['template']); ?>
      <tr class="<?= (int) $c['enabled'] ? '' : 'row-off' ?>">
        <td class="col-check"><input type="checkbox" name="ids[]" value="<?= e($c['id']) ?>" form="bulk-checks" data-bulk-item aria-label="Select <?= e(AgentChecks::fileName($c['name'])) ?>"></td>
        <td class="nowrap"><a class="strong mono" href="<?= e(url('/agentconf/' . $host['id'] . '/checks/' . $c['id'])) ?>"><?= e(AgentChecks::fileName($c['name'])) ?></a></td>
        <td><?php foreach ($c['services'] as $s): ?><span class="chip"><?= e($s) ?></span> <?php endforeach ?>
          <?php if (!$c['services']): ?><span class="muted small">Monit settings</span><?php endif ?></td>
        <td><?php foreach ($groupsByCheck[(int) $c['id']] ?? [] as $gn): ?><span class="chip chip-group"><?= e($gn) ?></span> <?php endforeach ?>
          <?php if (empty($groupsByCheck[(int) $c['id']])): ?><span class="muted">—</span><?php endif ?></td>
        <td><?= $c['script_name'] !== '' ? '<span class="mono small">' . e(AgentChecks::SCRIPTS_SUBDIR . '/' . $c['script_name']) . '</span>' : '<span class="muted">—</span>' ?></td>
        <td class="muted"><?= e($tpl['label'] ?? $c['template']) ?></td>
        <td><?= (int) $c['enabled'] ? '<span class="badge badge-ok">Enabled</span>' : '<span class="badge badge-off">Disabled</span>' ?></td>
        <td class="nowrap muted"><?= e(fmt_dt($c['updated_at'])) ?> <?= $c['updated_by'] !== '' ? '· ' . e($c['updated_by']) : '' ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <p class="hint">Each check is a copy made from a template when it was created: editing a check changes only that check.</p>
  <?php endif ?>
</section>

<?php $rel = $update['release']; ?>
<section class="panel" id="auto-update">
  <h2>Auto-update <span class="muted small" data-update-age>· refreshed every 5 s</span></h2>
  <div class="card update-card">
    <div data-update-status="<?= e(url('/agentconf/' . $host['id'] . '/update-status')) ?>">
      <?= \Bmon\Web\View::render('agentconf/_update_status', ['update' => $update, 'enabledCount' => $enabledCount], null) ?>
    </div>
    <?php foreach ($update['warnings'] as $w): ?><p class="hint text-warn"><?= e($w) ?></p><?php endforeach ?>
    <?php $installed = (string) ($update['state']['installed_version'] ?? '');
          $canDeploy = !$requiredMissing && !$varsMissing && $enabledCount && ($update['changed'] || ($rel !== null && $installed !== $rel['version'])); ?>
    <div class="dialog-actions">
      <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/deploy')) ?>"
            data-confirm="Deploy the enabled checks to <?= e($host['hostname']) ?>? The agent replaces its whole Bmon configuration with them.">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-primary"<?= $canDeploy ? '' : ' disabled title="' . e($requiredMissing ? 'Required checks missing' : ($varsMissing ? 'Some variables have no value for this agent' : 'The agent already runs the current configuration')) . '"' ?>>Deploy configuration to host</button>
      </form>
    </div>
    <p class="hint"><strong>Deploy configuration to host</strong> publishes the enabled checks and asks the agent to install them now
      (if it cannot be reached, it takes them at its next auto-update run). The "Bmon auto-update" check downloads them
      (signed with the httpd password), replaces the whole content of
      <span class="mono"><?= e(AgentChecks::monitDir()) ?></span> and <span class="mono"><?= e(AgentChecks::scriptDir()) ?></span>,
      runs <span class="mono">monit -t</span> (restoring the previous files if it fails) and reloads Monit.</p>
  </div>
</section>
<?php endif /* managed: checks, auto-update */ ?>

<section class="panel" id="monit">
  <h2>Monit binary <span class="muted small" data-update-age>· refreshed every 5 s</span></h2>
  <div class="card">
    <div data-update-status="<?= e(url('/agentconf/' . $host['id'] . '/monit-status')) ?>">
      <?= \Bmon\Web\View::render('agentconf/_monit', ['host' => $host, 'monitJob' => $monitJob, 'monitArch' => $monitArch], null) ?>
    </div>
    <div class="form-actions">
      <a class="btn" href="<?= e(url('/agentconf/monit-update') . '?' . http_build_query(['ids' => [$host['id']]])) ?>">Update Monit…</a>
      <?php if ($monitJob !== null && $monitJob['status'] === 'pending'): ?>
        <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/monit-update/cancel')) ?>">
          <?= csrf_field() ?><button type="submit" class="btn">Cancel the update</button>
        </form>
      <?php endif ?>
    </div>
  </div>
</section>

<section class="panel" id="ports">
  <h2>Listening ports <span class="muted small" data-update-age>· refreshed every 5 s</span></h2>
  <div class="card">
    <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/ports')) ?>" class="ports-scan">
      <?= csrf_field() ?>
      <button type="submit" class="btn"<?= $update['service'] === null ? ' disabled title="Needs the Bmon auto-update check"' : '' ?>>Scan listening ports</button>
      <span class="hint">TCP and UDP sockets with something listening, and the process behind them. Only when you ask: the auto-update
        check of the agent runs <span class="mono">ss -tulpn</span> (or netstat) and sends the list.</span>
    </form>
    <div class="ports-box" data-ports-active="port" data-ports-open="0" data-update-status="<?= e(url('/agentconf/' . $host['id'] . '/ports-status')) ?>">
      <?= \Bmon\Web\View::render('agentconf/_ports', ['ports' => $ports], null) ?>
    </div>
  </div>
</section>

<section class="panel">
  <h2>Checks currently on the agent <span class="muted">(<?= count($reported) ?>, from Monit's reports)</span></h2>
  <?php if (!$reported): ?>
    <div class="card muted">Monit reports no services for this agent.</div>
  <?php else: ?>
  <table class="table table-compact">
    <thead><tr><th>Service</th><th>Type</th><th>State</th><th>In Bmon</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($reported as $r):
        [$cls, $label] = Monit::serviceState($r);
        $m = $managed[$r['name']] ?? null; ?>
      <tr>
        <td class="strong"><?= e($r['name']) ?></td>
        <td class="muted"><?= e(Monit::serviceType((int) $r['type'])) ?></td>
        <td><span class="status status-<?= e($cls) ?>"><?= e($label) ?></span></td>
        <td>
          <?php if ($m !== null): ?>
            <a class="mono small" href="<?= e(url($m['url'])) ?>"><?= e(AgentChecks::fileName($m['name'])) ?></a>
          <?php else: ?><span class="muted small"><?= $unmanaged !== null ? 'by hand' : 'not managed' ?></span><?php endif ?>
        </td>
        <td class="nowrap">
          <?php if ($m === null && $unmanaged === null): ?>
            <a class="btn btn-sm" href="<?= e(url('/agentconf/' . $host['id'] . '/new') . '?' . http_build_query([
                'template' => AgentTemplates::suggest((int) $r['type'], $r['name']), 'name' => $r['name']])) ?>">Create check</a>
          <?php endif ?>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <p class="hint">These are the services Monit runs now, from any configuration file on the host. Bmon knows their names and types, not their configuration<?= $unmanaged === null ? ':
    "Create check" starts from the closest template' : '' ?>.</p>
  <?php endif ?>
</section>

<?php if ($enabledCount && $unmanaged === null): ?>
<dialog id="download-dialog" class="dialog"<?= $newLink !== null ? ' open' : '' ?> aria-labelledby="download-title">
  <form method="dialog" class="dialog-close"><button type="submit" aria-label="Close">×</button></form>
  <h2 id="download-title">Download the configuration of <?= e($host['hostname']) ?></h2>

  <p><a class="btn" href="<?= e(url('/agentconf/' . $host['id'] . '/download')) ?>">Download tar.gz now</a>
    <span class="muted small">to this computer, with your session</span></p>

  <h3>Link for the server</h3>
  <p class="hint">A link that works <strong>without signing in</strong>, to download the tar.gz directly on the agent, e.g. with curl.
    It expires after <?= e((int) \Bmon\Web\Config::get('agentconf.link_ttl_hours', 24)) ?> hours, and creating a new one disables the previous one.
    The tar.gz always contains the checks as they are at download time. For security the link is shown only once, now.</p>

  <div data-link-result>
    <?php if ($newLink !== null): require __DIR__ . '/_new_link.php'; endif ?>
  </div>

  <?php if ($link !== null && $newLink === null): ?>
    <div class="link-status" data-link-status>
      <span class="dot dot-ok"></span>
      <span>An active link exists, created <?= e(fmt_dt($link['created_at'])) ?><?= $link['created_by'] !== '' ? ' by ' . e($link['created_by']) : '' ?>,
        expiring <?= e(fmt_dt($link['expires_at'])) ?>;
        <?= (int) $link['uses'] ? 'used ' . e($link['uses']) . ' time' . ((int) $link['uses'] === 1 ? '' : 's') . ', last from ' . e($link['last_used_ip']) . ' at ' . e(fmt_dt($link['last_used_at'])) : 'not used yet' ?>.
        Its address cannot be shown again: create a new link if you need it.</span>
    </div>
  <?php endif ?>

  <div class="dialog-actions">
    <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/link')) ?>" data-link-form>
      <?= csrf_field() ?>
      <button type="submit" class="btn btn-primary"><?= $link !== null || $newLink !== null ? 'Create a new link' : 'Create link' ?></button>
    </form>
    <?php if ($link !== null || $newLink !== null): ?>
      <form method="post" action="<?= e(url('/agentconf/' . $host['id'] . '/link/revoke')) ?>" data-revoke-form
            data-confirm="Revoke the download link? It stops working immediately.">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-danger">Revoke link</button>
      </form>
    <?php endif ?>
  </div>
</dialog>
<?php endif ?>
