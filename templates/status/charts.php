<?php
/** Status → host → charts. @var array $host @var array|null $load @var string $range @var bool $hasSystem */
use Bmon\Web\LineChart;
use Bmon\Web\ServerLoad;

$pts = $load['points'] ?? [];
$last = $load['last'] ?? null;
$series = static fn (string $k): array => array_map(static fn ($p) => [(int) $p['t'], $p[$k] === null ? null : (float) $p[$k]], $pts);
$cpus = (int) $host['cpu_count'];
$common = $load !== null ? ['from' => $load['from'], 'to' => $load['to']] : [];
$avg = $load !== null && $load['bucket'] > 60 ? ' of ' . intdiv($load['bucket'], 60) . ' min' : '';
?>
<div class="page-head">
  <div>
    <p class="crumbs"><a href="<?= e(url('/status')) ?>">Status</a> / <a href="<?= e(url('/status/' . $host['id'])) ?>"><?= e($host['hostname']) ?></a> /</p>
    <h1>Charts</h1>
  </div>
  <?= autorefresh_control() ?>
</div>

<section class="panel server-load" id="charts">
  <div class="panel-head">
    <h2><?= e($host['hostname']) ?><?= $cpus > 0 ? ' <span class="muted small">· ' . e($cpus) . ' CPUs</span>' : '' ?></h2>
    <nav class="segmented" aria-label="Period of the charts">
      <?php foreach (ServerLoad::RANGES as $key => [$label]): ?>
        <a class="seg<?= $key === $range ? ' active' : '' ?>" href="<?= e(url('/status/' . $host['id'] . '/charts') . '?range=' . $key) ?>"<?= $key === $range ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
      <?php endforeach ?>
    </nav>
  </div>

  <?php if ($load === null): ?>
    <div class="alert alert-info">The charts need the tables of Bmon-web 0.44.0: run <span class="mono">bin/bmon-web migrate</span>.</div>
  <?php elseif (!$hasSystem): ?>
    <div class="alert alert-info">Monit on this host does not report a system check (template “System”): add it in Agent → Manage to get the charts.</div>
  <?php elseif ($last === null): ?>
    <div class="alert alert-info">No samples yet. They are taken every minute by <span class="mono">bin/bmon-web sample</span> (cron), from the system check of the host.</div>
  <?php elseif (time() - strtotime($last['ts'] . ' UTC') > 600): ?>
    <div class="alert alert-info">The last sample is from <?= e(since($last['ts'])) ?> ago (host offline, system check not monitored, or the cron job of <span class="mono">bin/bmon-web sample</span> stopped).</div>
  <?php endif ?>

  <?php if ($last !== null): ?>
    <p class="load-now">Last: CPU <strong><?= $last['cpu_pct'] !== null ? e(number_format((float) $last['cpu_pct'], 1)) . '%' : '—' ?></strong>
      · load <strong><?= $last['load1'] !== null ? e(number_format((float) $last['load1'], 2)) : '—' ?></strong>
      · memory <strong><?= $last['mem_pct'] !== null ? e(number_format((float) $last['mem_pct'], 1)) . '%' : '—' ?></strong>
      · swap <strong><?= $last['swap_pct'] !== null ? e(number_format((float) $last['swap_pct'], 1)) . '%' : '—' ?></strong>
      <span class="muted small">(<?= e(fmt_dt($last['ts'], 'Y-m-d H:i')) ?>)</span></p>
  <?php endif ?>

  <?php if ($pts): ?>
  <div class="charts">
    <figure class="card chart-card">
      <figcaption>CPU usage <span class="muted small">(average<?= e($avg) ?>)</span></figcaption>
      <?= LineChart::render($series('cpu'), $common + ['label' => 'CPU usage, percent', 'min' => 0.0, 'max' => 100.0, 'unit' => '%', 'decimals' => 1]) ?>
    </figure>
    <figure class="card chart-card">
      <figcaption>Load average <span class="muted small">(1 minute)</span></figcaption>
      <?= LineChart::render($series('load1'), $common + ['label' => 'Load average, 1 minute', 'unit' => '', 'decimals' => 2,
          'ref' => $cpus ? (float) $cpus : null, 'refLabel' => $cpus ? $cpus . ' CPUs' : '']) ?>
    </figure>
    <figure class="card chart-card">
      <figcaption>Memory used</figcaption>
      <?= LineChart::render($series('mem'), $common + ['label' => 'Memory used, percent', 'min' => 0.0, 'max' => 100.0, 'unit' => '%', 'decimals' => 1]) ?>
    </figure>
    <figure class="card chart-card">
      <figcaption>Swap used</figcaption>
      <?= LineChart::render($series('swap'), $common + ['label' => 'Swap used, percent', 'min' => 0.0, 'max' => 100.0, 'unit' => '%', 'decimals' => 1]) ?>
    </figure>
  </div>
  <?php elseif ($last !== null): ?>
    <div class="card muted">No samples in this period.</div>
  <?php endif ?>
</section>
