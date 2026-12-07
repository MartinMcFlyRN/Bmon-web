<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Current state read from the bmon-collector database: totals, offline hosts,
 * hosts with failing services and failing services. Shared by the dashboard and
 * the Slack report, so both always show the same thing.
 *
 * Services of offline hosts are stale: they are counted apart, never as OK or failing.
 */
final class Overview
{
    public static function stats(): array
    {
        return Db::one(
            'SELECT COUNT(*) AS hosts,
                    COALESCE(SUM(offline_since IS NOT NULL), 0) AS hosts_offline,
                    COALESCE(SUM(offline_since IS NULL AND services_failed > 0), 0) AS hosts_failing,
                    COALESCE(SUM(IF(offline_since IS NULL, services_total, 0)), 0) AS services,
                    COALESCE(SUM(IF(offline_since IS NULL, services_failed, 0)), 0) AS services_failed,
                    COALESCE(SUM(IF(offline_since IS NOT NULL, services_total, 0)), 0) AS services_offline
               FROM ' . Db::collector('hosts')
        ) ?? [];
    }

    /**
     * Services of online hosts that Monit does not monitor (monitor = 0): all of them, and those that
     * are not failing (the failing ones are already counted as failing).
     * @return array{unmonitored:int, unmonitored_ok:int}
     */
    public static function unmonitored(): array
    {
        $r = Db::one(
            'SELECT COUNT(*) AS unmonitored, COALESCE(SUM(s.status = 0), 0) AS unmonitored_ok
               FROM ' . Db::collector('services') . ' s JOIN ' . Db::collector('hosts') . ' h ON h.id = s.host_id
              WHERE h.offline_since IS NULL AND s.monitor = 0'
        ) ?? [];
        return ['unmonitored' => (int) ($r['unmonitored'] ?? 0), 'unmonitored_ok' => (int) ($r['unmonitored_ok'] ?? 0)];
    }

    public static function offlineHosts(int $limit): array
    {
        return Db::all(
            'SELECT h.id, ' . Db::hostName() . ' AS hostname, h.remote_addr, h.last_seen, h.offline_since
               FROM ' . Db::collector('hosts') . ' h ' . Db::hostMetaJoin() . '
              WHERE h.offline_since IS NOT NULL
              ORDER BY h.offline_since, hostname
              LIMIT ' . max(1, $limit)
        );
    }

    public static function failingHosts(int $limit): array
    {
        return Db::all(
            'SELECT h.id, ' . Db::hostName() . ' AS hostname, h.remote_addr, h.services_failed, h.services_total, h.last_seen
               FROM ' . Db::collector('hosts') . ' h ' . Db::hostMetaJoin() . '
              WHERE h.offline_since IS NULL AND h.services_failed > 0
              ORDER BY h.services_failed DESC, hostname
              LIMIT ' . max(1, $limit)
        );
    }

    /** Failing services of online hosts, with the message of their last failure event. */
    public static function failingServices(int $limit): array
    {
        $events = Db::collector('events');
        return Db::all(
            'SELECT h.id AS host_id, ' . Db::hostName() . " AS hostname, h.remote_addr, s.name, s.type, s.status, s.status_changed_at,
                    (SELECT e.message FROM $events e
                      WHERE e.host_id = s.host_id AND e.service = s.name AND e.state = 1
                      ORDER BY e.collected_at DESC LIMIT 1) AS message,
                    sm.host_id IS NOT NULL AS muted, sm.until AS mute_until
               FROM " . Db::collector('services') . ' s
               JOIN ' . Db::collector('hosts') . ' h ON h.id = s.host_id ' . Db::hostMetaJoin() . '
               LEFT JOIN service_mutes sm ON sm.host_id = s.host_id AND sm.service = s.name
                     AND (sm.until IS NULL OR sm.until > UTC_TIMESTAMP(3))
              WHERE s.status <> 0 AND h.offline_since IS NULL
              ORDER BY hostname, s.name
              LIMIT ' . max(1, $limit)
        );
    }
}
