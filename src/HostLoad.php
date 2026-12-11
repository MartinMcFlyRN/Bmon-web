<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Load of the agents (CPU, load, memory, swap) over time, from the system check that Monit
 * reports to the collector: the collector keeps only the current values, so bin/bmon-web sample
 * (cron, every minute) copies them here with one INSERT … SELECT (one row per agent with a fresh
 * system check). Every 15 minutes the averages of the last 15 minutes are written and what is
 * too old is dropped (minutes after 2 days, quarters after 90 days), as for ServerLoad.
 */
final class HostLoad
{
    private const KEEP_MINUTES = 2;      // days
    private const KEEP_QUARTERS = 90;    // days
    private const POINTS = 360;          // at most, per chart
    /** A system check older than this many poll intervals (at least 3 minutes) is not sampled. */
    private const FRESH_CYCLES = 3;

    /** CPU busy % of the JSON data of a system service (everything but idle), as Monit::cpuBusy. */
    private static function cpuSql(string $col): string
    {
        return 'LEAST(100, ' . implode(' + ', array_map(
            static fn ($k) => "COALESCE(JSON_EXTRACT($col, '$.system.cpu.$k'), 0)",
            ['user', 'system', 'nice', 'wait', 'hardirq', 'softirq', 'steal']
        )) . ')';
    }

    /** Takes one sample of every agent (now). @return int rows written */
    public static function sample(?int $now = null): int
    {
        $now ??= time();
        $ts = gmdate('Y-m-d H:i:00', $now);
        $n = Db::exec(
            'INSERT IGNORE INTO host_samples (host_id, ts, cpu_pct, load1, mem_pct, swap_pct)
             SELECT s.host_id, ?, ' . self::cpuSql('s.data') . ",
                    JSON_EXTRACT(s.data, '$.system.load.avg01'), JSON_EXTRACT(s.data, '$.system.memory.percent'),
                    JSON_EXTRACT(s.data, '$.system.swap.percent')
               FROM " . Db::collector('services') . ' s JOIN ' . Db::collector('hosts') . ' h ON h.id = s.host_id
              WHERE s.type = 5 AND s.monitor = 1 AND h.offline_since IS NULL
                AND s.collected_at >= ? - INTERVAL GREATEST(180, ' . self::FRESH_CYCLES . ' * h.poll_interval) SECOND',
            [$ts, gmdate('Y-m-d H:i:s', $now)]
        );
        if ((int) gmdate('i', $now) % 15 === 0) {
            self::rollUp($now);
        }
        return $n;
    }

    /** Averages of the 15 minutes before $now, and the clean-up. */
    public static function rollUp(int $now): void
    {
        $end = gmdate('Y-m-d H:i:00', $now - ((int) gmdate('i', $now) % 15) * 60);
        $start = gmdate('Y-m-d H:i:00', strtotime($end . ' UTC') - 900);
        Db::exec('REPLACE INTO host_samples_15m (host_id, ts, cpu_pct, cpu_max, load1, mem_pct, swap_pct)
                  SELECT host_id, ?, AVG(cpu_pct), MAX(cpu_pct), AVG(load1), AVG(mem_pct), AVG(swap_pct)
                    FROM host_samples WHERE ts >= ? AND ts < ? GROUP BY host_id', [$start, $start, $end]);
        Db::exec('DELETE FROM host_samples WHERE ts < ?', [gmdate('Y-m-d H:i:s', $now - self::KEEP_MINUTES * 86400)]);
        Db::exec('DELETE FROM host_samples_15m WHERE ts < ?', [gmdate('Y-m-d H:i:s', $now - self::KEEP_QUARTERS * 86400)]);
    }

    /**
     * Series of a host for a period (ServerLoad::RANGES), at most POINTS points.
     * @return array{points: list<array>, last: ?array, from: int, to: int, bucket: int}
     */
    public static function series(int $hostId, string $range): array
    {
        $secs = ServerLoad::RANGES[$range][1] ?? 21600;
        $to = time();
        $from = $to - $secs;
        $table = $secs <= 86400 ? 'host_samples' : 'host_samples_15m';
        $bucket = max($secs <= 86400 ? 60 : 900, (int) ceil($secs / self::POINTS));
        $cpuMax = $table === 'host_samples' ? 'MAX(cpu_pct)' : 'MAX(cpu_max)';
        $rows = Db::all(
            "SELECT FLOOR(UNIX_TIMESTAMP(ts) / $bucket) * $bucket AS t,   -- session time zone is UTC (Db)
                    AVG(cpu_pct) AS cpu, $cpuMax AS cpu_max, AVG(load1) AS load1, AVG(mem_pct) AS mem, AVG(swap_pct) AS swap
               FROM $table WHERE host_id = ? AND ts >= ? GROUP BY t ORDER BY t",
            [$hostId, gmdate('Y-m-d H:i:s', $from)]
        );
        // missing buckets inside the data (host offline, check stopped) become gaps in the lines
        $points = [];
        if ($rows) {
            $byT = array_column($rows, null, 't');
            $empty = ['cpu' => null, 'cpu_max' => null, 'load1' => null, 'mem' => null, 'swap' => null];
            for ($t = (int) $rows[0]['t'], $end = (int) end($rows)['t']; $t <= $end; $t += $bucket) {
                $points[] = $byT[$t] ?? ['t' => $t] + $empty;
            }
        }
        $last = Db::one('SELECT ts, cpu_pct, load1, mem_pct, swap_pct FROM host_samples WHERE host_id = ? ORDER BY ts DESC LIMIT 1', [$hostId]);
        return ['points' => $points, 'last' => $last, 'from' => $from, 'to' => $to, 'bucket' => $bucket];
    }

    /** Ids of the hosts whose Monit reports a system check (the ones that can have charts). @return array<int,true> */
    public static function hostsWithSystem(): array
    {
        $ids = Db::all('SELECT DISTINCT host_id FROM ' . Db::collector('services') . ' WHERE type = 5');
        return array_fill_keys(array_map('intval', array_column($ids, 'host_id')), true);
    }
}
