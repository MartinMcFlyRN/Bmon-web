<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Services whose notifications are muted (Status → host → Action → No notify). Bmon-collector reads
 * the table (BMON_MUTES_TABLE) and sends no Slack notification for their failures and recoveries;
 * Bmon-web keeps recording and showing their events. Times are UTC; until NULL = no end.
 */
final class ServiceMutes
{
    /** Choices of the Action menu: value => [label, seconds or null for no end]. */
    public const DURATIONS = [
        '1h' => ['No notify for 1 hour', 3600],
        '4h' => ['No notify for 4 hours', 14400],
        '24h' => ['No notify for 24 hours', 86400],
        '7d' => ['No notify for 7 days', 604800],
        'forever' => ['No notify until enabled again', null],
    ];

    private const ACTIVE = '(until IS NULL OR until > UTC_TIMESTAMP(3))';

    /** @return array<string, array> service name => mute, for one host (active only) */
    public static function forHost(int $hostId): array
    {
        $out = [];
        foreach (Db::all('SELECT service, until, muted_by, muted_at FROM service_mutes WHERE host_id = ? AND ' . self::ACTIVE, [$hostId]) as $r) {
            $out[$r['service']] = $r;
        }
        return $out;
    }

    /** @return list<array> active mutes of every host, with the host name */
    public static function all(): array
    {
        return Db::all(
            'SELECT m.host_id, m.service, m.until, m.muted_by, m.muted_at, ' . Db::hostName() . ' AS hostname, h.offline_since
               FROM service_mutes m JOIN ' . Db::collector('hosts') . ' h ON h.id = m.host_id ' . Db::hostMetaJoin() . '
              WHERE ' . self::ACTIVE . ' ORDER BY hostname, m.service'
        );
    }

    public static function count(): int
    {
        return (int) Db::value('SELECT COUNT(*) FROM service_mutes WHERE ' . self::ACTIVE);
    }

    /** @return string|null the end (UTC) or null for no end */
    public static function mute(int $hostId, string $service, string $duration, string $by): ?string
    {
        $secs = self::DURATIONS[$duration][1] ?? null;
        $until = $secs === null ? null : gmdate('Y-m-d H:i:s', time() + $secs);
        Db::exec('DELETE FROM service_mutes WHERE until IS NOT NULL AND until <= UTC_TIMESTAMP(3)');   // expired ones
        Db::exec('REPLACE INTO service_mutes (host_id, service, until, muted_by) VALUES (?, ?, ?, ?)', [$hostId, $service, $until, $by]);
        return $until;
    }

    public static function unmute(int $hostId, string $service): bool
    {
        return Db::exec('DELETE FROM service_mutes WHERE host_id = ? AND service = ?', [$hostId, $service]) > 0;
    }

    /** "until 2026-12-08 15:10" / "until enabled again", in the configured time zone. */
    public static function label(array $m): string
    {
        return $m['until'] === null ? 'until enabled again' : 'until ' . fmt_dt($m['until'], 'Y-m-d H:i');
    }
}
