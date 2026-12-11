<?php
/** @var array $host @var array $services @var array $groups @var array $events @var string $sort @var string $dir
 * @var array|null $osInfo
 * @var array $inventory @var bool $canEdit @var bool $canAct @var string|null $actionsNote
 * @var bool $canMute @var array $mutes */
use Bmon\Web\MonitClient;
use Bmon\Web\Monit;

$offline = $host['offline_since'] !== null;
$failed = array_filter($services, static fn ($s) => (int) $s['status'] !== 0);
$th = static fn (string $key, string $label, string $class = ''): string
    => sort_th('/status/' . $host['id'], $key, $label, $sort, $dir, $class);
?>
<div class="page-head">
  <div>
    <p class="crumbs"><a href="<?= e(url('/status')) ?>">Status</a> /</p>
    <h1 class="host-title">
      <?= e($host['hostname']) ?>
      <?php if ($offline): ?>
        <span class="status status-off">Offline for <?= e(since($host['offline_since'])) ?></span>
      <?php elseif ($failed): ?>
        <span class="status status-fail"><?= count($failed) ?> failing</span>
      <?php else: ?>
        <span class="status status-ok">OK</span>
      <?php endif ?>
    </h1>
  </div>
  <div class="head-actions">
    <?= autorefresh_control() ?>
    <?php if ($canEdit): ?>
      <a class="gear-link" href="<?= e(url('/agentconf/' . $host['id'])) ?>" title="Agent configuration (checks, deploy, auto-update)" aria-label="Agent configuration of <?= e($host['hostname']) ?>"><svg
        viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="3" fill="none" stroke="currentColor" stroke-width="2"/><path
        d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></a>
    <?php endif ?>
  </div>
</div>

<?php if ($offline): ?>
  <div class="alert alert-info offline-bar">
    <span>No report from Monit since <?= e(fmt_dt($host['last_seen'], 'Y-m-d H:i:s')) ?>. The values below are from the last report and may be out of date.</span>
    <?php if ($canEdit): ?>
      <button type="button" class="btn btn-danger" data-open-dialog="delete-host">Delete host</button>
    <?php endif ?>
  </div>
  <?php if ($canEdit): ?>
  <dialog id="delete-host" class="dialog" aria-labelledby="delete-host-title">
    <form method="dialog" class="dialog-close"><button type="submit" aria-label="Close">×</button></form>
    <form method="post" action="<?= e(url('/status/' . $host['id'] . '/delete')) ?>">
      <?= csrf_field() ?>
      <h2 id="delete-host-title">Delete <?= e($host['hostname']) ?>?</h2>
      <p>This removes the host from Bmon with everything about it: services, events and service groups
        reported by Monit, its name, notes and Monit address, inventory, AgentConf checks, published versions
        and download links. The audit log is kept. <strong>It cannot be undone.</strong></p>
      <p class="muted">If its Monit reports again, it comes back as a new host, without any of this.</p>
      <?php if (!\Bmon\Web\HostDelete::allowed()): ?>
        <p class="hint text-warn">Bmon-web may not delete hosts in the collector database yet. A database administrator must run:
          <code><?= e(\Bmon\Web\HostDelete::grantHint()) ?></code></p>
      <?php endif ?>
      <label for="confirm-name">Type <strong class="mono"><?= e($host['hostname']) ?></strong> to confirm</label>
      <input id="confirm-name" name="confirm_name" type="text" autocomplete="off" required>
      <div class="dialog-actions">
        <button type="submit" class="btn" formmethod="dialog" formnovalidate>Cancel</button>
        <button type="submit" class="btn btn-danger">Delete host</button>
      </div>
    </form>
  </dialog>
  <?php endif ?>
<?php endif ?>

<div class="host-grid">
  <section class="card host-card">
    <h2>Host</h2>
    <dl class="kv">
      <dt>Name</dt>
      <dd>
        <span class="strong"><?= e($host['hostname']) ?></span>
        <?php if ($host['display_name'] !== null && $host['display_name'] !== ''): ?>
          <span class="muted small">· set in Bmon<?= $host['name_updated_by'] !== '' ? ' by ' . e($host['name_updated_by']) : '' ?></span>
        <?php endif ?>
        <?php if ($canEdit): ?>
          <details class="inline-edit">
            <summary>Edit</summary>
            <form method="post" action="<?= e(url('/status/' . $host['id'] . '/name')) ?>" class="inline-form">
              <?= csrf_field() ?>
              <input type="text" name="display_name" maxlength="255" value="<?= e($host['display_name'] ?? '') ?>"
                     placeholder="<?= e($host['monit_hostname']) ?>" aria-label="Name shown in Bmon" spellcheck="false">
              <button type="submit" class="btn btn-sm">Save</button>
            </form>
            <p class="hint">Shown everywhere in Bmon instead of the name sent by Monit. Leave empty to use Monit's name.</p>
          </details>
        <?php endif ?>
      </dd>
      <?php if ($host['monit_hostname'] !== $host['hostname']): ?>
        <dt>Name in Monit</dt><dd class="mono"><?= e($host['monit_hostname']) ?></dd>
      <?php endif ?>
      <dt>Address</dt><dd class="mono"><?= e($host['remote_addr'] ?: '—') ?><?php if ($host['remote_addr'] !== ''): ?>
        <button type="button" class="copy-icon" data-copy-text="<?= e($host['remote_addr']) ?>" title="Copy the address" aria-label="Copy the address"><svg
          class="ic-copy" viewBox="0 0 24 24" width="15" height="15" aria-hidden="true" focusable="false"><rect x="9" y="9" width="11" height="11" rx="2" fill="none" stroke="currentColor" stroke-width="2"/><path d="M5 15V5a2 2 0 0 1 2-2h8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><svg
          class="ic-done" viewBox="0 0 24 24" width="15" height="15" aria-hidden="true" focusable="false"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg></button><?php endif ?></dd>
      <?php if ($osInfo !== null): ?>
        <dt>OS</dt><dd class="os-row"><?= \Bmon\Web\OsInfo::icon($osInfo, 'md') ?><span class="strong"><?= e($osInfo['pretty']) ?></span>
          <?php if ($osInfo['codename'] !== '' && !str_contains(strtolower($osInfo['pretty']), strtolower($osInfo['codename']))): ?><span class="muted">(<?= e($osInfo['codename']) ?>)</span><?php endif ?></dd>
      <?php endif ?>
      <dt><?= $osInfo !== null ? 'Kernel' : 'System' ?></dt><dd><?= e(trim($host['os_name'] . ' ' . $host['os_release']) ?: '—') ?> <span class="muted"><?= e($host['machine']) ?></span></dd>
      <dt>Kernel build</dt><dd class="small"><?= e($host['os_version'] ?: '—') ?></dd>
      <dt>CPUs</dt><dd><?= e($host['cpu_count'] ?: '—') ?></dd>
      <dt>Charts</dt><dd><?php if (array_filter($services, static fn ($s) => (int) $s['type'] === 5)): ?>
        <a class="charts-link" href="<?= e(url('/status/' . $host['id'] . '/charts')) ?>"><svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true" focusable="false"><path d="M3 3v18h18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="M7 15l4-5 3 3 5-7" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> CPU, load, memory, swap</a>
        <?php else: ?><span class="muted">— no system check</span><?php endif ?></dd>
      <dt>Memory</dt><dd><?= e(fmt_bytes((int) $host['memory_kb'] * 1024)) ?> <span class="muted">· swap <?= e(fmt_bytes((int) $host['swap_kb'] * 1024)) ?></span></dd>
    </dl>
  </section>
  <section class="card monit-card">
    <h2>Monit</h2>
    <dl class="kv">
      <dt>Version</dt><dd><?= e($host['monit_version']) ?></dd>
      <dt>Uptime</dt><dd><?= e(fmt_duration((int) $host['monit_uptime'])) ?></dd>
      <dt>Poll interval</dt><dd><?= e($host['poll_interval']) ?>s</dd>
      <dt>Last report</dt><dd><?= e(fmt_dt($host['last_seen'], 'Y-m-d H:i:s')) ?> <span class="muted">(<?= e(since($host['last_seen'])) ?> ago)</span></dd>
      <dt>First seen</dt><dd><?= e(fmt_dt($host['first_seen'])) ?></dd>
      <dt>Service monit</dt>
      <dd>
        <div class="monit-check" data-monit-check="<?= e(url('/status/' . $host['id'] . '/monit-check')) ?>">
          <span class="dot dot-unknown"></span> <span class="monit-check-label muted">Checking…</span>
        </div>
        <?php if (($host['monit_address'] ?? '') !== ''): ?>
          <span class="muted small">address set in Bmon<?= $host['addr_updated_by'] !== '' ? ' by ' . e($host['addr_updated_by']) : '' ?></span>
        <?php endif ?>
        <?php if ($canEdit && (int) $host['httpd_port'] > 0): ?>
          <details class="inline-edit">
            <summary>Edit address</summary>
            <form method="post" action="<?= e(url('/status/' . $host['id'] . '/monit-address')) ?>" class="inline-form">
              <?= csrf_field() ?>
              <input type="text" name="monit_address" maxlength="255" value="<?= e($host['monit_address'] ?? '') ?>"
                     placeholder="<?= e(\Bmon\Web\MonitClient::reportedAddress($host) ?: 'IP or host name') ?>" aria-label="Address of Monit httpd" spellcheck="false">
              <input type="text" name="monit_port" maxlength="5" inputmode="numeric" class="port-input" value="<?= e($host['monit_port'] ?? '') ?>"
                     placeholder="<?= e($host['httpd_port']) ?>" aria-label="Port of Monit httpd">
              <button type="submit" class="btn btn-sm">Save</button>
            </form>
            <p class="hint">Used for the actions and this check instead of the address Monit reports (e.g. the public IP instead of the private one).
              Port: leave empty for the reported one. Empty address = automatic.</p>
          </details>
        <?php endif ?>
      </dd>
      <dt>httpd <span class="muted small">(reported)</span></dt><dd class="mono"><?= $host['httpd_port'] ? e(($host['httpd_address'] ?: '*') . ':' . $host['httpd_port'] . ((int) $host['httpd_ssl'] ? ' (SSL)' : '')) : '—' ?></dd>
      <?php if ($host['remote_addr'] !== '' && $host['remote_addr'] !== $host['httpd_address']): ?>
        <dt>Reports from</dt><dd class="mono"><?= e($host['remote_addr']) ?></dd>
      <?php endif ?>
      <dt>Control file</dt><dd class="mono small"><?= e($host['control_file'] ?: '—') ?></dd>
      <dt>Monit ID</dt><dd class="mono small"><?= e($host['monit_id']) ?></dd>
    </dl>
  </section>
  <div class="host-side">
  <section class="card" id="inventory">
    <h2>Inventory</h2>
    <?php if ($inventory): ?>
      <ul class="inv-list">
        <?php foreach ($inventory as $it): ?>
          <li class="inv-chip" title="<?= e($it['description']) ?>"><a href="<?= e(url('/inventory/' . $it['id'])) ?>"><?= e($it['name']) ?></a></li>
        <?php endforeach ?>
      </ul>
    <?php else: ?>
      <p class="muted">No inventory items on this host.</p>
    <?php endif ?>
    <?php if ($canEdit): ?>
      <p class="hint">Items are added and removed in <a href="<?= e(url('/agentconf/' . $host['id'] . '#inventory')) ?>">Agent → Manage → <?= e($host['hostname']) ?></a>.</p>
    <?php endif ?>
  </section>

  <section class="card" id="notes">
    <h2>Notes</h2>
    <?php if ($canEdit): ?>
      <form method="post" action="<?= e(url('/status/' . $host['id'] . '/notes')) ?>">
        <?= csrf_field() ?>
        <textarea name="notes" rows="<?= max(3, min(16, substr_count((string) $host['notes'], "\n") + 2)) ?>" maxlength="10000"
                  aria-label="Notes about this host" placeholder="Anything useful about this host: customer, contacts, contract, location, special procedures…"><?= e($host['notes'] ?? '') ?></textarea>
        <button type="submit" class="btn btn-sm">Save notes</button>
      </form>
    <?php elseif (($host['notes'] ?? '') !== ''): ?>
      <p class="pre-line"><?= e($host['notes']) ?></p>
    <?php else: ?>
      <p class="muted">No notes.</p>
    <?php endif ?>
    <?php if ($host['notes_updated_at'] !== null): ?>
      <p class="hint">Updated <?= e(fmt_dt($host['notes_updated_at'])) ?><?= $host['notes_updated_by'] !== '' ? ' by ' . e($host['notes_updated_by']) : '' ?>.</p>
    <?php endif ?>
  </section>
  </div>
</div>

<section class="panel">
  <h2>Services <span class="muted">(<?= count($services) ?>)</span></h2>
  <?php if ($actionsNote !== null): ?><p class="hint"><?= e($actionsNote) ?></p><?php endif ?>
  <?php if (!$services): ?>
    <div class="card muted">No services reported.</div>
  <?php else: ?>
  <table class="table table-services">
    <thead><tr>
      <?= $th('status', 'Status') ?>
      <?= $th('service', 'Service') ?>
      <?= $th('type', 'Type / details') ?>
      <?= $th('since', 'Since') ?>
      <?= $th('checked', 'Checked') ?>
      <?php if ($canAct || $canMute): ?><th>Action</th><?php endif ?>
    </tr></thead>
    <tbody>
    <?php foreach ($services as $s):
        [$cls, $label] = Monit::serviceState($s);
        $summary = Monit::summary((int) $s['type'], $s['data']);
        $raw = Monit::flatten($s['data']); ?>
      <tr class="<?= $offline ? 'row-off' : '' ?>">
        <td class="svc-status"><span class="status status-<?= e($cls) ?>"><?= e($label) ?></span>
          <?php if (isset($mutes[$s['name']])): $mu = $mutes[$s['name']]; ?>
            <div class="muted-badge" title="Muted by <?= e($mu['muted_by']) ?> on <?= e(fmt_dt($mu['muted_at'])) ?>">No notify <?= e(\Bmon\Web\ServiceMutes::label($mu)) ?></div>
          <?php endif ?>
          <?php if ((int) $s['pending_action'] > 0): ?>
            <div class="muted small">pending: <?= e(Monit::ACTIONS[(int) $s['pending_action']] ?? $s['pending_action']) ?></div>
          <?php endif ?>
        </td>
        <td class="nowrap">
          <span class="strong"><?= e($s['name']) ?></span>
          <div class="muted small"><?= e(Monit::serviceType((int) $s['type'])) ?></div>
        </td>
        <td class="cell-trunc">
          <?php if ($summary): ?>
            <dl class="summary">
              <?php foreach ($summary as $k => $v): ?>
                <div><dt><?= e($k) ?></dt><dd><?= e($v) ?></dd></div>
              <?php endforeach ?>
            </dl>
          <?php endif ?>
          <?php if ($raw): ?>
            <details class="raw">
              <summary>All values</summary>
              <table class="table-raw">
                <?php foreach ($raw as $k => $v): ?>
                  <tr><th><?= e($k) ?></th><td><?= e($v) ?></td></tr>
                <?php endforeach ?>
              </table>
            </details>
          <?php endif ?>
        </td>
        <td class="nowrap" title="<?= e(fmt_dt($s['status_changed_at'], 'Y-m-d H:i:s')) ?>"><?= e(since($s['status_changed_at'])) ?></td>
        <td class="nowrap muted" title="<?= e(fmt_dt($s['collected_at'], 'Y-m-d H:i:s')) ?>"><?= e(since($s['collected_at'])) ?> ago</td>
        <?php if ($canAct || $canMute): ?>
        <td class="nowrap">
          <form method="post" action="<?= e(url('/status/' . $host['id'] . '/action')) ?>" class="action-form"
                data-confirm="Run the selected action on “<?= e($s['name']) ?>” of <?= e($host['hostname']) ?>?">
            <?= csrf_field() ?>
            <input type="hidden" name="service" value="<?= e($s['name']) ?>">
            <input type="hidden" name="sort" value="<?= e($sort) ?>">
            <input type="hidden" name="dir" value="<?= e($dir) ?>">
            <select name="action" required aria-label="Action for <?= e($s['name']) ?>">
              <option value="">Action…</option>
              <?php if ($canAct): ?>
              <optgroup label="Monit">
              <?php foreach (MonitClient::ACTIONS as $value => $name):
                  // offer only the monitoring toggle that changes something
                  if ($value === 'monitor' && (int) $s['monitor'] !== 0) continue;
                  if ($value === 'unmonitor' && (int) $s['monitor'] === 0) continue; ?>
                <option value="<?= e($value) ?>"><?= e($name) ?></option>
              <?php endforeach ?>
              </optgroup>
              <?php endif ?>
              <?php if ($canMute): ?>
              <optgroup label="Notifications">
                <?php if (isset($mutes[$s['name']])): ?><option value="unmute">Notify again</option><?php endif ?>
                <?php foreach (\Bmon\Web\ServiceMutes::DURATIONS as $value => [$name]): ?>
                  <option value="mute-<?= e($value) ?>"><?= e($name) ?></option>
                <?php endforeach ?>
              </optgroup>
              <?php endif ?>
            </select>
            <button type="submit" class="btn btn-sm">Run</button>
          </form>
        </td>
        <?php endif ?>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php endif ?>
</section>

<?php if ($groups): ?>
<section class="panel">
  <h2>Service groups</h2>
  <div class="groups">
    <?php foreach ($groups as $name => $members): ?>
      <div class="group"><span class="group-name"><?= e($name) ?></span>
        <?php foreach ($members as $m): ?><span class="chip"><?= e($m) ?></span><?php endforeach ?>
      </div>
    <?php endforeach ?>
  </div>
</section>
<?php endif ?>

<section class="panel">
  <h2>Recent events</h2>
  <?php if (!$events): ?>
    <div class="card muted">No events.</div>
  <?php else: ?>
  <table class="table table-compact">
    <thead><tr><th>Time</th><th>Service</th><th>Event</th><th>State</th><th>Message</th></tr></thead>
    <tbody>
    <?php foreach ($events as $ev):
        $state = (int) $ev['state'];
        $cls = $state === 1 ? 'fail' : ($state === 0 ? 'ok' : 'off'); ?>
      <tr>
        <td class="nowrap"><?= e(fmt_dt($ev['collected_at'], 'Y-m-d H:i:s')) ?></td>
        <td class="nowrap strong"><?= e($ev['service']) ?></td>
        <td class="nowrap"><?= e(Monit::eventName((int) $ev['event_id'])) ?></td>
        <td class="nowrap"><span class="status status-<?= e($cls) ?>"><?= e(Monit::EVENT_STATES[$state] ?? $state) ?></span></td>
        <td><?= e($ev['message']) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php endif ?>
</section>
