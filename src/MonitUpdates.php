<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Monit updates of the agents (Agent → Manage → select → Update Monit). One row per agent, the last
 * update asked. The binary goes through the Bmon auto-update script of the agent:
 *
 *   pending    asked; at its next request (or at once, through "start" via Monit httpd) the script
 *              gets X-Bmon-Tasks: monit
 *   sent       the script downloaded the binary (GET /agent/v1/monit)
 *   installed  the script replaced the binary and is restarting Monit (POST /agent/v1/monit-result)
 *   done       Monit reports the new version to the collector (or the agent already had it)
 *   failed     the script refused or rolled back (message says why)
 *   cancelled  cancelled while pending
 */
final class MonitUpdates
{
    public const CAP = 'monit';
    private const ACTIVE = ['pending', 'sent', 'installed'];

    /** The last update of an agent, with its status brought up to date. */
    public static function get(array $host): ?array
    {
        $row = Db::one('SELECT * FROM agent_monit_updates WHERE host_id = ?', [(int) $host['id']]);
        return $row === null ? null : self::refresh($row, (string) $host['monit_version']);
    }

    /** @return array<int, array> host id => last update (status brought up to date) */
    public static function overview(): array
    {
        $out = [];
        foreach (Db::all('SELECT u.*, h.monit_version AS host_monit_version FROM agent_monit_updates u
                            JOIN ' . Db::collector('hosts') . ' h ON h.id = u.host_id') as $r) {
            $out[(int) $r['host_id']] = self::refresh($r, (string) $r['host_monit_version']);
        }
        return $out;
    }

    /** sent/installed become done when Monit reports the target version. */
    private static function refresh(array $row, string $monitVersion): array
    {
        if (in_array($row['status'], ['sent', 'installed'], true) && $monitVersion !== ''
            && MonitBinaries::compare($monitVersion, $row['target_version']) === 0) {
            $row['message'] = trim(($row['message'] ?? '') . "\nMonit $monitVersion reports to Bmon.");
            self::set((int) $row['host_id'], 'done', $row['message']);
            $row['status'] = 'done';
        }
        return $row;
    }

    public static function request(array $host, array $binary, string $by): void
    {
        Db::exec(
            'REPLACE INTO agent_monit_updates (host_id, binary_id, target_version, target_arch, from_version, status, message, requested_by)
             VALUES (?, ?, ?, ?, ?, \'pending\', NULL, ?)',
            [(int) $host['id'], (int) $binary['id'], $binary['version'], $binary['arch'], (string) $host['monit_version'], $by]
        );
    }

    public static function cancel(int $hostId): bool
    {
        return Db::exec("UPDATE agent_monit_updates SET status = 'cancelled', updated_at = CURRENT_TIMESTAMP(3) WHERE host_id = ? AND status = 'pending'", [$hostId]) > 0;
    }

    public static function set(int $hostId, string $status, ?string $message = null): void
    {
        Db::exec('UPDATE agent_monit_updates SET status = ?, message = COALESCE(?, message), updated_at = CURRENT_TIMESTAMP(3) WHERE host_id = ?',
            [$status, $message === null ? null : mb_substr($message, 0, 20000), $hostId]);
    }

    /** Task for the auto-update script: an update is waiting. @return list<string> */
    public static function tasks(int $hostId): array
    {
        return Db::one("SELECT 1 FROM agent_monit_updates WHERE host_id = ? AND status = 'pending' AND binary_id IS NOT NULL", [$hostId]) ? [self::CAP] : [];
    }

    /** The binary waiting for an agent (row + binary), or null. */
    public static function pending(int $hostId): ?array
    {
        return Db::one("SELECT u.*, b.sha256, b.size FROM agent_monit_updates u JOIN monit_binaries b ON b.id = u.binary_id
                         WHERE u.host_id = ? AND u.status IN ('pending', 'sent')", [$hostId]);
    }

    public static function active(?array $u): bool
    {
        return $u !== null && in_array($u['status'], self::ACTIVE, true);
    }

    /** Badge of an update: [label, css class]. */
    public static function badge(?array $u): array
    {
        if ($u === null) {
            return ['', ''];
        }
        $v = $u['target_version'];
        return match ($u['status']) {
            'pending' => ["→ $v waiting", 'badge-warn'],
            'sent' => ["→ $v downloading", 'badge-warn'],
            'installed' => ["→ $v restarting", 'badge-warn'],
            'done' => ["updated to $v", 'badge-ok'],
            'failed' => ["→ $v failed", 'badge-fail'],
            default => ['', ''],
        };
    }

    /**
     * Where the agent writes the new binary: the --monit path of its Bmon auto-update check ('' = the
     * monit found in its PATH; null = unknown, the check is not prepared in Bmon).
     */
    public static function targetPath(int $hostId): ?string
    {
        foreach (AgentChecks::forHost($hostId) as $c) {
            if ($c['script_name'] === AgentUpdate::SCRIPT) {
                return preg_match('/--monit\s+"?([^\s"]+)/', $c['config'], $m) ? $m[1] : '';
            }
        }
        return null;
    }

    /** Whether the auto-update script of the agent takes Monit updates (it says so in its requests). */
    public static function scriptCapable(?array $state): bool
    {
        return $state !== null && in_array(self::CAP, explode(',', (string) ($state['caps'] ?? '')), true);
    }
}
