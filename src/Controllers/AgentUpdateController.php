<?php

declare(strict_types=1);

namespace Bmon\Web\Controllers;

use Bmon\Web\AgentUpdate;
use Bmon\Web\Audit;
use Bmon\Web\MonitBinaries;
use Bmon\Web\MonitUpdates;
use Bmon\Web\HttpException;

/**
 * Endpoints of bmon-update.sh (no session: every request is signed, see
 * AgentUpdate). Plain-text answers, read by the script and shown in Monit.
 */
final class AgentUpdateController
{
    /**
     * GET /agent/v1/config?id=&user=&ts=&have=&sig=
     * 200 + zip, or tar.gz with caps "tar" (X-Bmon-Version, X-Bmon-Signature, X-Bmon-Format), 204 already installed,
     * 404 nothing published, 400/403 refused.
     */
    public function config(): never
    {
        $this->plain(function (): void {
            $in = $_GET;
            [$host, $key] = AgentUpdate::authenticate($in, AgentUpdate::configData($in));
            $id = (int) $host['id'];
            $have = is_string($in['have'] ?? null) ? $in['have'] : '';
            AgentUpdate::recordPoll($id, $have, is_string($in['caps'] ?? null) ? $in['caps'] : '');
            if ($tasks = array_merge(\Bmon\Web\AgentPorts::tasks($id), MonitUpdates::tasks($id))) {
                header('X-Bmon-Tasks: ' . implode(',', $tasks));
            }

            if (\Bmon\Web\AgentUnmanaged::is($id)) {
                http_response_code(204);    // unmanaged: checks written by hand, nothing to install
                return;
            }
            $release = AgentUpdate::latest($id);
            if ($release === null) {
                throw new HttpException(404, 'Nothing deployed for this agent yet: Agent → Manage → the agent → Deploy configuration to host.');
            }
            header('X-Bmon-Version: ' . $release['version']);
            if (hash_equals($release['version'], $have)) {
                http_response_code(204);
                return;
            }
            $zip = AgentUpdate::zipOf((int) $release['id']);
            $caps = explode(',', is_string($in['caps'] ?? null) ? $in['caps'] : '');
            if (in_array('tar', $caps, true)) {
                // bmon-update.sh 0.42+: tar.gz, extracted with tar (no unzip on the agent)
                $zip = \Bmon\Web\TarWriter::fromZip($zip, strtotime($release['created_at'] . ' UTC') ?: null);
                header('X-Bmon-Format: tgz');
                header('X-Bmon-Signature: ' . AgentUpdate::tgzSignature($key, (string) $in['id'], (string) $in['ts'],
                    $release['version'], hash('sha256', $zip)));
                header('Content-Type: application/gzip');
            } else {
                header('X-Bmon-Signature: ' . AgentUpdate::zipSignature($key, (string) $in['id'], (string) $in['ts'], $release['version']));
                header('Content-Type: application/zip');
            }
            header('Content-Length: ' . strlen($zip));
            Audit::log('agentconf.update_download', "{$host['hostname']} (id $id) version " . substr($release['version'], 0, 12) . ' from ' . client_ip(),
                ['id' => null, 'username' => 'agent']);
            echo $zip;
        });
    }

    /** POST /agent/v1/result: id, user, ts, version, status, message, sig. */
    public function result(): never
    {
        $this->plain(function (): void {
            $in = array_map(static fn ($v) => is_string($v) ? $v : '', $_POST);
            $in['message'] = str_replace("\r\n", "\n", $in['message'] ?? '');
            [$host] = AgentUpdate::authenticate($in, AgentUpdate::resultData($in));
            $status = $in['status'] ?? '';
            $version = $in['version'] ?? '';
            if (!in_array($status, ['installed', 'rolled_back', 'failed'], true) || !preg_match('/^([0-9a-f]{64})?$/', $version)) {
                throw new HttpException(400, 'Malformed result.');
            }
            AgentUpdate::recordResult((int) $host['id'], $version, $status, $in['message']);
            Audit::log('agentconf.update_' . $status, "{$host['hostname']} (id {$host['id']}) version " . substr($version, 0, 12)
                . ($status !== 'installed' ? ': ' . strtok($in['message'], "\n") : ''), ['id' => null, 'username' => 'agent']);
            echo "ok\n";
        });
    }

    /** POST /agent/v1/ports: id, user, ts, output (ss / netstat), sig. */
    public function ports(): never
    {
        $this->plain(function (): void {
            $in = array_map(static fn ($v) => is_string($v) ? $v : '', $_POST);
            $data = AgentUpdate::PROTO . '|ports|' . ($in['id'] ?? '') . '|' . ($in['ts'] ?? '') . "\n" . ($in['output'] ?? '');
            [$host] = AgentUpdate::authenticate($in, $data);
            \Bmon\Web\AgentPorts::store((int) $host['id'], $in['output'] ?? '');
            Audit::log('agentconf.ports_scanned', "{$host['hostname']} (id {$host['id']})", ['id' => null, 'username' => 'agent']);
            echo "ok\n";
        });
    }

    /**
     * GET /agent/v1/monit: id, user, ts, sig (PROTO|monit|id|ts). The Monit binary waiting for this
     * agent, with X-Bmon-Monit-Version, X-Bmon-Monit-Sha256 and X-Bmon-Signature
     * (PROTO|monit-bin|id|ts|sha256|version, keyed with the httpd password).
     */
    public function monit(): never
    {
        $this->plain(function (): void {
            $in = array_map(static fn ($v) => is_string($v) ? $v : '', $_GET);
            [$host, $key] = AgentUpdate::authenticate($in, AgentUpdate::PROTO . '|monit|' . ($in['id'] ?? '') . '|' . ($in['ts'] ?? ''));
            $id = (int) $host['id'];
            $job = MonitUpdates::pending($id) ?? throw new HttpException(404, 'No Monit update waiting for this agent.');
            $bin = MonitBinaries::data((int) $job['binary_id']);
            if (!hash_equals($job['sha256'], hash('sha256', $bin))) {
                throw new HttpException(500, 'The stored binary is damaged: upload it again.');
            }
            MonitUpdates::set($id, 'sent', 'Binary downloaded by the agent at ' . now_utc() . ' UTC.');
            header('X-Bmon-Monit-Version: ' . $job['target_version']);
            header('X-Bmon-Monit-Sha256: ' . $job['sha256']);
            header('X-Bmon-Signature: ' . AgentUpdate::sign($key, AgentUpdate::PROTO . '|monit-bin|' . $in['id'] . '|' . $in['ts'] . '|'
                . $job['sha256'] . '|' . $job['target_version']));
            header('Content-Type: application/octet-stream');
            header('Content-Length: ' . strlen($bin));
            Audit::log('agentconf.monit_download', "{$host['hostname']} (id $id) Monit {$job['target_version']} {$job['target_arch']} from " . client_ip(),
                ['id' => null, 'username' => 'agent']);
            echo $bin;
        });
    }

    /** POST /agent/v1/monit-result: id, user, ts, status, version, message, sig (PROTO|monit-result|id|ts|version|status\nmessage). */
    public function monitResult(): never
    {
        $this->plain(function (): void {
            $in = array_map(static fn ($v) => is_string($v) ? $v : '', $_POST);
            $in['message'] = str_replace("\r\n", "\n", $in['message'] ?? '');
            $status = $in['status'] ?? '';
            $version = $in['version'] ?? '';
            [$host] = AgentUpdate::authenticate($in, AgentUpdate::PROTO . '|monit-result|' . ($in['id'] ?? '') . '|' . ($in['ts'] ?? '')
                . '|' . $version . '|' . $status . "\n" . $in['message']);
            if (!in_array($status, ['installed', 'same', 'failed', 'rolled_back'], true) || !preg_match('/^[0-9.]{0,32}$/', $version)) {
                throw new HttpException(400, 'Malformed result.');
            }
            $id = (int) $host['id'];
            MonitUpdates::set($id, match ($status) { 'installed' => 'installed', 'same' => 'done', default => 'failed' }, $in['message']);
            Audit::log('agentconf.monit_' . $status, "{$host['hostname']} (id $id) Monit $version: " . strtok($in['message'], "\n"),
                ['id' => null, 'username' => 'agent']);
            echo "ok\n";
        });
    }

    private function plain(callable $fn): never
    {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        ob_start();
        try {
            $fn();
            ob_end_flush();
        } catch (HttpException $e) {
            ob_end_clean();
            http_response_code($e->status);
            header('Content-Type: text/plain; charset=utf-8');
            echo $e->getMessage(), "\n";
        }
        exit;
    }
}
