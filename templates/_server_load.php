<?php
/** Dashboard: load of the server running Bmon-web. @var array|null $load @var string $range */
use Bmon\Web\LineChart;
use Bmon\Web\ServerLoad;

if ($load === null) {
    return;
}
$pts = $load['points'];
$last = $load['last'];
$series = static fn (string $k, float $div = 1.0): array => array_map(
    static fn ($p) => [(int) $p['t'], $p[$k] === null ? null : (float) $p[$k] / $div], $pts);
$gb = 1e9;
$total = $last !== null ? (float) $last['disk_total'] / $gb : null;
$cpus = preg_match_all('/^processor\s*:/m', (string) @file_get_contents('/proc/cpuinfo'));
$common = ['from' => $load['from'], 'to' => $load['to']];
?>
<section class="panel server-load" id="server-load">
  <div class="panel-head">
    <h2>Monitoring server <span class="muted small">· <?= e(php_uname('n')) ?></span></h2>
    <nav class="segmented" aria-label="Period of the charts">
      <?php foreach (ServerLoad::RANGES as $key => [$label]): ?>
        <a class="seg<?= $key === $range ? ' active' : '' ?>" href="<?= e(url('/') . '?range=' . $key . '#server-load') ?>"<?= $key === $range ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
      <?php endforeach ?>
    </nav>
  </div>
  <?php if (!ServerLoad::fresh($last)): ?>
    <div class="alert alert-info">
      <?= $last === null ? 'No samples yet.' : 'The last sample is from ' . e(since($last['ts'])) . ' ago.' ?>
      The charts are fed by <span class="mono">bin/bmon-web sample</span>, run every minute from cron, e.g. in
      <span class="mono">/etc/cron.d/bmon-web</span>:
      <pre class="mono small">* * * * *  bmon-web  BMON_WEB_CONFIG=/etc/bmon-web/config.php php /opt/bmon-web/bin/bmon-web sample</pre>
    </div>
  <?php endif ?>
  <?php if ($last !== null): ?>
    <p class="load-now">Now: CPU <strong><?= $last['cpu_pct'] !== null ? e(number_format((float) $last['cpu_pct'], 1)) . '%' : '—' ?></strong>
      · load <strong><?= e(number_format((float) $last['load1'], 2)) ?></strong><?= $cpus ? ' <span class="muted">(' . e($cpus) . ' CPUs)</span>' : '' ?>
      · memory <strong><?= e(number_format((float) $last['mem_pct'], 1)) ?>%</strong>
      · disk / <strong><?= e(number_format((float) $last['disk_used'] / $gb, 1)) ?> GB</strong> used of <?= e(number_format($total, 1)) ?> GB
      (<strong><?= e(number_format($total - (float) $last['disk_used'] / $gb, 1)) ?> GB free</strong>)</p>
  <?php endif ?>
  <div class="charts">
    <figure class="card chart-card">
      <figcaption>CPU usage <span class="muted small">(average<?= $load['bucket'] > 60 ? ' of ' . e(intdiv($load['bucket'], 60)) . ' min' : '' ?>)</span></figcaption>
      <?= LineChart::render($series('cpu'), $common + ['label' => 'CPU usage, percent', 'min' => 0.0, 'max' => 100.0, 'unit' => '%', 'decimals' => 1]) ?>
    </figure>
    <figure class="card chart-card">
      <figcaption>Load average <span class="muted small">(1 minute)</span></figcaption>
      <?= LineChart::render($series('load1'), $common + ['label' => 'Load average, 1 minute', 'unit' => '', 'decimals' => 2,
          'ref' => $cpus ?: null, 'refLabel' => $cpus ? $cpus . ' CPUs' : '']) ?>
    </figure>
    <figure class="card chart-card">
      <figcaption>Memory used</figcaption>
      <?= LineChart::render($series('mem'), $common + ['label' => 'Memory used, percent', 'min' => 0.0, 'max' => 100.0, 'unit' => '%', 'decimals' => 1]) ?>
    </figure>
    <figure class="card chart-card">
      <figcaption>Disk / used <span class="muted small">(GB)</span></figcaption>
      <?= LineChart::render($series('disk_used', $gb), $common + ['label' => 'Disk of / used, GB', 'unit' => ' GB', 'decimals' => 1, 'min' => 0.0,
          'ref' => $total, 'refLabel' => $total !== null ? 'size ' . number_format($total, 1) . ' GB' : '']) ?>
    </figure>
  </div>
</section>
