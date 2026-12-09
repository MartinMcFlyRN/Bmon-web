<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Load of the server running Bmon-web, for the charts of the dashboard. bin/bmon-web sample (cron,
 * every minute) reads /proc and the filesystem of / and writes one row: a few microseconds of work
 * and one INSERT. Every 15 minutes it also writes the averages of the last 15 minutes and drops
 * what is too old (minutes after 2 days, quarters after 90 days).
 */
final class ServerLoad
{
    public const RANGES = ['6h' => ['6 hours', 6 * 3600], '24h' => ['24 hours', 86400], '7d' => ['7 days', 7 * 86400], '30d' => ['30 days', 30 * 86400]];
    private const KEEP_MINUTES = 2;      // days
    private const KEEP_QUARTERS = 90;    // days
    private const POINTS = 360;          // at most, per chart

    /** Takes one sample (now). @return array the row written */
    public static function sample(?int $now = null): array
    {
        $now ??= time();
        $ts = gmdate('Y-m-d H:i:00', $now);
        [$busy, $total] = self::cpuCounters();
        $prev = Db::one('SELECT ts, cpu_busy, cpu_total FROM server_samples WHERE ts < ? ORDER BY ts DESC LIMIT 1', [$ts]);
        $cpu = null;
        if ($prev !== null && $total > (int) $prev['cpu_total'] && $busy >= (int) $prev['cpu_busy']
            && strtotime($ts . ' UTC') - strtotime($prev['ts'] . ' UTC') <= 600) {
            $cpu = round(100 * ($busy - (int) $prev['cpu_busy']) / ($total - (int) $prev['cpu_total']), 2);
        }
        $load = (float) (explode(' ', (string) @file_get_contents('/proc/loadavg'))[0] ?? 0);
        $mem = self::memPct();
        $dt = (float) @disk_total_space('/');
        $df = (float) @disk_free_space('/');
        $row = ['ts' => $ts, 'cpu_busy' => $busy, 'cpu_total' => $total, 'cpu_pct' => $cpu, 'load1' => $load,
            'mem_pct' => $mem, 'disk_used' => (int) max(0, $dt - $df), 'disk_total' => (int) $dt];
        Db::exec('REPLACE INTO server_samples (ts, cpu_busy, cpu_total, cpu_pct, load1, mem_pct, disk_used, disk_total)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?)', array_values($row));
        if ((int) gmdate('i', $now) % 15 === 0) {
            self::rollUp($now);
        }
        return $row;
    }

    /** Averages of the 15 minutes before $now, and the clean-up. */
    public static function rollUp(int $now): void
    {
        $end = gmdate('Y-m-d H:i:00', $now - ((int) gmdate('i', $now) % 15) * 60);
        $start = gmdate('Y-m-d H:i:00', strtotime($end . ' UTC') - 900);
        Db::exec('REPLACE INTO server_samples_15m (ts, cpu_pct, cpu_max, load1, mem_pct, disk_used, disk_total)
                  SELECT ?, AVG(cpu_pct), MAX(cpu_pct), AVG(load1), AVG(mem_pct), MAX(disk_used), MAX(disk_total)
                    FROM server_samples WHERE ts >= ? AND ts < ? HAVING COUNT(*) > 0', [$start, $start, $end]);
        Db::exec('DELETE FROM server_samples WHERE ts < ?', [gmdate('Y-m-d H:i:s', $now - self::KEEP_MINUTES * 86400)]);
        Db::exec('DELETE FROM server_samples_15m WHERE ts < ?', [gmdate('Y-m-d H:i:s', $now - self::KEEP_QUARTERS * 86400)]);
    }

    /** @return array{0:int,1:int} busy and total jiffies of all CPUs */
    private static function cpuCounters(): array
    {
        $line = strtok((string) @file_get_contents('/proc/stat'), "\n");
        $f = array_map('intval', array_slice(preg_split('/\s+/', trim((string) $line)), 1));
        if (count($f) < 4) {
            return [0, 0];
        }
        $total = array_sum(array_slice($f, 0, 8));            // user nice system idle iowait irq softirq steal
        $idle = $f[3] + ($f[4] ?? 0);                         // idle + iowait
        return [$total - $idle, $total];
    }

    private static function memPct(): float
    {
        $m = [];
        foreach (explode("\n", (string) @file_get_contents('/proc/meminfo')) as $l) {
            if (preg_match('/^(MemTotal|MemAvailable):\s+(\d+)/', $l, $x)) {
                $m[$x[1]] = (int) $x[2];
            }
        }
        return isset($m['MemTotal'], $m['MemAvailable']) && $m['MemTotal'] > 0
            ? round(100 * ($m['MemTotal'] - $m['MemAvailable']) / $m['MemTotal'], 2) : 0.0;
    }

    /**
     * Series of a period, at most POINTS points (averages of buckets).
     * @return array{points: list<array>, last: ?array, from: int, to: int}
     */
    public static function series(string $range): array
    {
        $secs = self::RANGES[$range][1] ?? 21600;
        $to = time();
        $from = $to - $secs;
        $table = $secs <= 86400 ? 'server_samples' : 'server_samples_15m';
        $bucket = max($secs <= 86400 ? 60 : 900, (int) ceil($secs / self::POINTS));
        $cpuMax = $table === 'server_samples' ? 'MAX(cpu_pct)' : 'MAX(cpu_max)';
        $points = Db::all(
            "SELECT FLOOR(UNIX_TIMESTAMP(ts) / $bucket) * $bucket AS t,   -- session time zone is UTC (Db)
                    AVG(cpu_pct) AS cpu, $cpuMax AS cpu_max, AVG(load1) AS load1, AVG(mem_pct) AS mem,
                    MAX(disk_used) AS disk_used, MAX(disk_total) AS disk_total
               FROM $table WHERE ts >= ? GROUP BY t ORDER BY t",
            [gmdate('Y-m-d H:i:s', $from)]
        );
        // missing buckets inside the data (cron or server stopped) become gaps in the lines
        if ($points) {
            $byT = [];
            foreach ($points as $p) {
                $byT[(int) $p['t']] = $p;
            }
            $points = [];
            $first = (int) array_key_first($byT);
            $lastT = (int) array_key_last($byT);
            $empty = ['cpu' => null, 'cpu_max' => null, 'load1' => null, 'mem' => null, 'disk_used' => null, 'disk_total' => null];
            for ($t = $first; $t <= $lastT; $t += $bucket) {
                $points[] = $byT[$t] ?? ['t' => $t] + $empty;
            }
        }
        $last = Db::one('SELECT ts, cpu_pct, load1, mem_pct, disk_used, disk_total FROM server_samples ORDER BY ts DESC LIMIT 1');
        return ['points' => $points, 'last' => $last, 'from' => $from, 'to' => $to, 'bucket' => $bucket];
    }

    /** Whether samples arrive (the cron job runs): the last one is at most 5 minutes old. */
    public static function fresh(?array $last): bool
    {
        return $last !== null && time() - strtotime($last['ts'] . ' UTC') <= 300;
    }
}
