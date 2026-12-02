<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Unmanaged agents: Bmon-web does not publish their checks. The checks are files written by hand in
 * the Monit directory of the host; Bmon-web only shows what Monit reports. The checks prepared in
 * Bmon-web are kept (hidden), so that the agent can be managed again.
 */
final class AgentUnmanaged
{
    /** @return array{host_id:int,since:string,set_by:string}|null */
    public static function get(int $hostId): ?array
    {
        return Db::one('SELECT host_id, since, set_by FROM agent_unmanaged WHERE host_id = ?', [$hostId]);
    }

    public static function is(int $hostId): bool
    {
        return self::get($hostId) !== null;
    }

    /** @return array<int,true> host ids */
    public static function all(): array
    {
        $ids = [];
        foreach (Db::all('SELECT host_id FROM agent_unmanaged') as $r) {
            $ids[(int) $r['host_id']] = true;
        }
        return $ids;
    }

    public static function set(int $hostId, string $by): void
    {
        Db::exec('INSERT IGNORE INTO agent_unmanaged (host_id, set_by) VALUES (?, ?)', [$hostId, $by]);
    }

    public static function clear(int $hostId): void
    {
        Db::exec('DELETE FROM agent_unmanaged WHERE host_id = ?', [$hostId]);
    }
}
