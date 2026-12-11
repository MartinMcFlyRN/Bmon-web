<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Agent → Monit Installer: packages to set up Monit on a new server. A package holds
 * the Monit binary and the HTTPS certificate (monit.pem, key + certificate);
 * its permanent link /pkg/<token> gives a tar.gz to extract in the install
 * directory (e.g. /usr/local/monit):
 *
 *   bin/monit                    the uploaded binary
 *   conf/monitrc                 set ssl (CA file of the package, if any), daemon, log, pid/state files, id file <dir>/monit.id,
 *                                event queue, include conf.d
 *   conf/monit.pem               the uploaded certificate
 *   conf.d/bmon-00-bmon.conf     Reporting to Bmon (set mmonit + set httpd with ssl)
 *   conf.d/bmon-bmon-update.conf Bmon auto-update
 *   conf.d/bmon-os-info.conf     OS information
 *   script/bmon-update.sh, script/bmon-osinfo.sh
 *
 * The checks are rendered at download time from the required templates, with
 * the paths of the install directory, so they always follow the current
 * templates and Configuration. The private key and the httpd password are
 * stored encrypted with monit.credentials_key.
 */
final class AgentPackages
{
    public const MAX_BINARY = 32 * 1024 * 1024;

    public static function all(): array
    {
        return Db::all('SELECT id, name, base_dir, monit_bin_name, LENGTH(monit_bin) AS monit_bin_size, monit_bin_sha256, monit_bin_info,
                               pem_info, httpd_user, httpd_port, ca_file, token, downloads, last_download_at, last_download_ip, updated_at, updated_by
                          FROM agent_packages ORDER BY name');
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM agent_packages WHERE id = ?', [$id]);
    }

    public static function byToken(string $token): ?array
    {
        return Db::one('SELECT * FROM agent_packages WHERE token = ?', [$token]);
    }

    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    // --- uploaded files -------------------------------------------------------------

    /**
     * Checks the Monit binary: an ELF executable.
     * @return array{ok:bool,error?:string,info?:string}
     */
    public static function checkBinary(string $bytes): array
    {
        if (strlen($bytes) < 1024 || !str_starts_with($bytes, "\x7fELF")) {
            return ['ok' => false, 'error' => 'This is not a Linux executable (ELF): upload the monit binary, e.g. from the bin directory of the Monit tarball.'];
        }
        $class = ord($bytes[4]) === 2 ? '64-bit' : '32-bit';
        $little = ord($bytes[5]) === 1;
        $machine = unpack($little ? 'v' : 'n', substr($bytes, 18, 2))[1];
        $arch = [0x3E => 'x86-64', 0x03 => 'x86', 0xB7 => 'aarch64', 0x28 => 'arm', 0xF3 => 'riscv', 0x15 => 'ppc64'][$machine] ?? sprintf('machine 0x%x', $machine);
        $type = unpack($little ? 'v' : 'n', substr($bytes, 16, 2))[1];
        if (!in_array($type, [2, 3], true)) {
            return ['ok' => false, 'error' => 'This ELF file is not an executable.'];
        }
        return ['ok' => true, 'info' => "ELF $class $arch"];
    }

    /**
     * Checks monit.pem: one private key and its certificate (plus any chain).
     * @return array{ok:bool,error?:string,info?:string}
     */
    public static function checkPem(string $pem): array
    {
        $pem = str_replace("\r\n", "\n", $pem);
        if (!preg_match('/-----BEGIN (?:RSA |EC |ENCRYPTED )?PRIVATE KEY-----.+?-----END (?:RSA |EC |ENCRYPTED )?PRIVATE KEY-----/s', $pem, $k)) {
            return ['ok' => false, 'error' => 'No private key in the file: monit.pem must contain the key and the certificate (cat host.key host.crt > monit.pem).'];
        }
        if (str_contains($k[0], 'ENCRYPTED')) {
            return ['ok' => false, 'error' => 'The private key is protected by a passphrase: Monit cannot use it. Export it without passphrase (openssl rsa -in key -out key).'];
        }
        if (!preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $c)) {
            return ['ok' => false, 'error' => 'No certificate in the file: monit.pem must contain the key and the certificate.'];
        }
        $cert = @openssl_x509_read($c[0]);
        $key = @openssl_pkey_get_private($k[0]);
        if ($cert === false || $key === false) {
            return ['ok' => false, 'error' => 'The key or the certificate cannot be read.'];
        }
        if (!openssl_x509_check_private_key($cert, $key)) {
            return ['ok' => false, 'error' => 'The private key does not belong to the (first) certificate of the file.'];
        }
        $info = openssl_x509_parse($cert);
        $cn = $info['subject']['CN'] ?? '?';
        $issuer = $info['issuer']['CN'] ?? ($info['issuer']['O'] ?? '?');
        $until = (int) $info['validTo_time_t'];
        return ['ok' => true, 'info' => 'CN=' . (is_array($cn) ? implode(', ', $cn) : $cn) . ' · issued by ' . (is_array($issuer) ? implode(', ', $issuer) : $issuer)
            . ' · valid until ' . gmdate('Y-m-d', $until) . ($until < time() ? ' (EXPIRED)' : '')
            . (!empty($info['extensions']['subjectAltName']) ? ' · ' . $info['extensions']['subjectAltName'] : '')];
    }

    // --- secrets (see Secrets) ---------------------------------------------------------

    public static function seal(string $plain, string $context): string
    {
        return Secrets::seal($plain, $context);
    }

    public static function open(string $stored, string $context): string
    {
        return Secrets::open($stored, $context);
    }

    public static function encrypted(): bool
    {
        return Secrets::available();
    }

    // --- the archive ----------------------------------------------------------------------

    /** Paths inside the install directory. */
    public static function layout(string $base): array
    {
        return [
            'monit' => "$base/bin/monit", 'monitrc' => "$base/conf/monitrc", 'pem' => "$base/conf/monit.pem",
            'conf_dir' => "$base/conf.d", 'script_dir' => "$base/script", 'rc_dir' => "$base/conf",
        ];
    }

    /** Settings of Admin → Configuration that do not match the layout of a package (they drive later updates). */
    public static function mismatches(string $base): array
    {
        $l = self::layout($base);
        $want = [
            'agentconf.monit_dir' => ['Monit include directory on the agents', $l['conf_dir']],
            'agentconf.script_dir' => ['Script directory on the agents', $l['script_dir']],
            'agentconf.monitrc_dir' => ['Monit directory on the agents', $l['rc_dir']],
            'agentconf.agent_monit' => ['Monit binary on the agents', $l['monit']],
        ];
        $out = [];
        foreach ($want as $k => [$label, $v]) {
            if (rtrim((string) Config::get($k, ''), '/') !== $v) {
                $out[$k] = [$label, $v, (string) Config::get($k, '')];
            }
        }
        return $out;
    }

    public static function monitrc(string $base, string $caFile = ''): string
    {
        return "# Generated by Bmon-web (Agent → Monit Installer)\n"
            . ($caFile !== '' ? "set ssl {\n    cacertificatefile: $caFile\n}\n" : '')
            . "set daemon  60\n"
            . "set log syslog\n"
            . "set pidfile /var/run/monit.pid\n"
            . "set statefile $base/.monit.state\n"
            . "set idfile $base/monit.id\n"
            . "set mailserver localhost\n"
            . "set eventqueue\n"
            . "     basedir $base\n"
            . "     slots 100\n"
            . "include $base/conf.d/*.conf\n";
    }

    /** The generated monitrc of a package (from its directory and CA file). */
    public static function monitrcGenerated(array $pkg): string
    {
        return self::monitrc($pkg['base_dir'], (string) ($pkg['ca_file'] ?? ''));
    }

    /** The monitrc that goes in the package: edited by hand, else the generated one. */
    public static function monitrcOf(array $pkg): string
    {
        return ($pkg['monitrc_custom'] ?? null) !== null ? (string) $pkg['monitrc_custom'] : self::monitrcGenerated($pkg);
    }

    /** Edited monitrc whose generated version changed since the edit (directory, CA file, new Bmon-web). */
    public static function monitrcOutdated(array $pkg): bool
    {
        return ($pkg['monitrc_custom'] ?? null) !== null && (string) ($pkg['monitrc_generated'] ?? '') !== self::monitrcGenerated($pkg);
    }

    /** "include <dir>/conf.d/*.conf" is there: without it the checks (and the auto-update) are not loaded. */
    public static function monitrcIncludesChecks(string $rc, string $base): bool
    {
        $d = preg_quote($base . '/conf.d/', '/');
        return (bool) preg_match('/^\s*include\s+"?' . $d . '\*(\.conf)?"?\s*$/mi', $rc);
    }

    /**
     * Checks a monitrc written by hand for a package: errors (empty = valid).
     * @return list<string>
     */
    public static function validateMonitrc(array $pkg, string $rc): array
    {
        $e = [];
        if (trim($rc) === '') {
            return ['The monitrc is empty: use "Restore generated" to go back to the generated one.'];
        }
        if (strlen($rc) > 65536) {
            $e[] = 'Too long (max 64 KB).';
        }
        if (str_contains($rc, "\0")) {
            $e[] = 'Binary characters are not allowed.';
        }
        if (!self::monitrcIncludesChecks($rc, $pkg['base_dir'])) {
            $e[] = "The line \"include {$pkg['base_dir']}/conf.d/*.conf\" is required: it loads the checks of the package and the ones deployed later.";
        }
        if ($e) {
            return $e;
        }
        $c = self::checks($pkg);
        if ($c['errors']) {
            return [];   // the checks cannot be rendered: shown on the page, monitrc not checkable
        }
        $syntax = AgentChecks::syntaxCheck(array_column($c['checks'], 'config', 'name'), $rc, $pkg['base_dir']);
        if ($syntax['ok'] === false) {
            $e[] = 'monit -t rejects it: ' . $syntax['output'];
        }
        return $e;
    }

    /** Saves a monitrc written by hand, or null to go back to the generated one. */
    public static function saveMonitrc(int $id, ?string $rc, string $by): void
    {
        $pkg = self::find($id) ?? throw new \RuntimeException('Package not found.');
        if ($rc === null) {
            Db::exec('UPDATE agent_packages SET monitrc_custom = NULL, monitrc_generated = NULL, monitrc_custom_at = NULL, monitrc_custom_by = NULL,
                             updated_at = ?, updated_by = ? WHERE id = ?', [now_utc(), $by, $id]);
            return;
        }
        Db::exec('UPDATE agent_packages SET monitrc_custom = ?, monitrc_generated = ?, monitrc_custom_at = ?, monitrc_custom_by = ?,
                         updated_at = ?, updated_by = ? WHERE id = ?',
            [$rc, self::monitrcGenerated($pkg), now_utc(), $by, now_utc(), $by, $id]);
    }

    /** Normalized text of a monitrc from a textarea. */
    public static function normalizeMonitrc(string $rc): string
    {
        $rc = str_replace(["\r\n", "\r"], "\n", $rc);
        return rtrim($rc) . "\n";
    }

    /**
     * Copy of a package (new link, no downloads): everything else the same, also
     * the monitrc edited by hand. The secrets are bound to the id: sealed again.
     */
    public static function duplicate(int $id, string $by): int
    {
        $p = self::find($id) ?? throw new \RuntimeException('Package not found.');
        $base = mb_substr($p['name'], 0, 56);
        $name = "$base (copy)";
        for ($n = 2; Db::one('SELECT id FROM agent_packages WHERE name = ?', [$name]) !== null; $n++) {
            $name = "$base (copy $n)";
        }
        // decrypted first: if the key changed, nothing is created
        $pem = self::open($p['pem'], 'pkg-pem-' . $p['id']);
        $password = self::open($p['httpd_password'], 'pkg-httpd-' . $p['id']);
        $now = now_utc();
        $new = Db::insert(
            'INSERT INTO agent_packages (name, base_dir, monit_bin, monit_bin_name, monit_bin_sha256, monit_bin_info, pem, pem_info,
                                         httpd_user, httpd_password, httpd_port, ca_file, monitrc_custom, monitrc_generated,
                                         monitrc_custom_at, monitrc_custom_by, token, created_at, updated_at, updated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$name, $p['base_dir'], $p['monit_bin'], $p['monit_bin_name'], $p['monit_bin_sha256'], $p['monit_bin_info'], '', $p['pem_info'],
                $p['httpd_user'], '', $p['httpd_port'], $p['ca_file'], $p['monitrc_custom'], $p['monitrc_generated'],
                $p['monitrc_custom_at'], $p['monitrc_custom_by'], self::newToken(), $now, $now, $by]
        );
        Db::exec('UPDATE agent_packages SET pem = ?, httpd_password = ? WHERE id = ?', [
            self::seal($pem, "pkg-pem-$new"),
            self::seal($password, "pkg-httpd-$new"),
            $new,
        ]);
        return $new;
    }

    /**
     * The three required checks rendered for the install directory.
     * @return array{checks:list<array{file:string,config:string}>,scripts:list<array{name:string,content:string}>,errors:list<string>}
     */
    public static function checks(array $pkg): array
    {
        $l = self::layout($pkg['base_dir']);
        $override = [
            'agentconf.monit_dir' => $l['conf_dir'], 'agentconf.script_dir' => $l['script_dir'],
            'agentconf.monitrc_dir' => $l['rc_dir'], 'agentconf.agent_monit' => $l['monit'],
        ];
        $saved = [];
        foreach ($override as $k => $v) {
            $saved[$k] = Config::get($k);
            Config::set($k, $v);
        }
        try {
            $templates = AgentTemplates::fresh();
            $values = [
                'monit-bmon' => ['user' => $pkg['httpd_user'], 'password' => self::open($pkg['httpd_password'], 'pkg-httpd-' . $pkg['id']),
                    'port' => (string) $pkg['httpd_port'], 'pemfile' => $l['pem']],   // CA file: in conf/monitrc
                'bmon-update' => [],
                'os-info' => [],
            ];
            $out = ['checks' => [], 'scripts' => [], 'errors' => []];
            foreach (AgentRequired::TEMPLATES as $key) {
                $tpl = $templates[$key];
                $input = [];
                foreach ($tpl['fields'] as $f) {
                    $input[$f['key']] = (string) $f['default'];
                }
                $input = array_merge($input, $values[$key] ?? []);
                [$v, $errors] = AgentTemplates::values($tpl, $input);
                if ($errors) {
                    $out['errors'][] = '“' . $tpl['label'] . '”: ' . implode('; ', array_map(static fn ($k, $e) => "$k: $e", array_keys($errors), $errors));
                    continue;
                }
                $config = AgentTemplates::render($tpl, AgentTemplates::derive($key, $v));
                $name = $v['name'] ?? ($tpl['filename'] ?? $key);
                $out['checks'][] = ['file' => AgentChecks::fileName($name), 'name' => $name, 'config' => $config];
                if ($script = AgentTemplates::script($tpl)) {
                    $out['scripts'][] = $script;
                }
            }
            return $out;
        } finally {
            foreach ($saved as $k => $v) {
                Config::set($k, $v);
            }
        }
    }

    /** The archive (tar.gz, extracted with tar: no unzip needed): paths relative to the install directory. */
    public static function archive(array $pkg): string
    {
        $c = self::checks($pkg);
        if ($c['errors']) {
            throw new \RuntimeException('The package cannot be built: ' . implode(' ', $c['errors']));
        }
        $tar = new TarWriter();
        $tar->add('bin/monit', (string) $pkg['monit_bin'], null, 0755);
        $tar->add('conf/monitrc', self::monitrcOf($pkg), null, 0600);
        $tar->add('conf/monit.pem', self::open($pkg['pem'], 'pkg-pem-' . $pkg['id']), null, 0600);
        foreach ($c['checks'] as $ch) {
            $tar->add('conf.d/' . $ch['file'], "# Generated by Bmon-web (Agent → Monit Installer, package {$pkg['name']})\n\n" . $ch['config'], null, 0600);
        }
        foreach ($c['scripts'] as $s) {
            $tar->add('script/' . $s['name'], AgentChecks::normalizeScript($s['content']), null, 0755);
        }
        return $tar->bytes();
    }

    /** Commands to install a package on a new server. */
    public static function installCommands(array $pkg, string $url): string
    {
        $b = $pkg['base_dir'];
        return "# as root on the new server\n"
            . "mkdir -p $b\n"
            . "chmod 700 $b\n"
            . "cd $b && wget -q -O bmon-pkg.tar.gz '$url' && tar -xzf bmon-pkg.tar.gz && rm -f bmon-pkg.tar.gz\n"
            . "chmod 600 $b/conf/monitrc $b/conf/monit.pem\n"
            . "$b/bin/monit -c $b/conf/monitrc -t\n"
            . "$b/bin/monit -c $b/conf/monitrc\n"
            . "(crontab -l 2>/dev/null | grep -vF '$b/bin/monit -c $b/conf/monitrc'; echo '@reboot $b/bin/monit -c $b/conf/monitrc > /dev/null 2>&1') | crontab -\n";
    }

    public static function save(?int $id, array $f, ?string $binary, ?string $binName, ?string $binInfo, ?string $pem, ?string $pemInfo, string $by): int
    {
        $now = now_utc();
        if ($id === null) {
            $id = Db::insert(
                'INSERT INTO agent_packages (name, base_dir, monit_bin, monit_bin_name, monit_bin_sha256, monit_bin_info, pem, pem_info,
                                             httpd_user, httpd_password, httpd_port, ca_file, token, created_at, updated_at, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$f['name'], $f['base_dir'], $binary, $binName, hash('sha256', (string) $binary), $binInfo, '', $pemInfo,
                    $f['httpd_user'], '', $f['httpd_port'], $f['ca_file'], self::newToken(), $now, $now, $by]
            );
        } else {
            Db::exec('UPDATE agent_packages SET name = ?, base_dir = ?, httpd_user = ?, httpd_port = ?, ca_file = ?, updated_at = ?, updated_by = ? WHERE id = ?',
                [$f['name'], $f['base_dir'], $f['httpd_user'], $f['httpd_port'], $f['ca_file'], $now, $by, $id]);
            if ($binary !== null) {
                Db::exec('UPDATE agent_packages SET monit_bin = ?, monit_bin_name = ?, monit_bin_sha256 = ?, monit_bin_info = ? WHERE id = ?',
                    [$binary, $binName, hash('sha256', $binary), $binInfo, $id]);
            }
            if ($pem !== null) {
                Db::exec('UPDATE agent_packages SET pem_info = ? WHERE id = ?', [$pemInfo, $id]);
            }
        }
        // secrets are bound to the package id
        if ($pem !== null) {
            Db::exec('UPDATE agent_packages SET pem = ? WHERE id = ?', [self::seal($pem, "pkg-pem-$id"), $id]);
        }
        if ($f['httpd_password'] !== '') {
            Db::exec('UPDATE agent_packages SET httpd_password = ? WHERE id = ?', [self::seal($f['httpd_password'], "pkg-httpd-$id"), $id]);
        }
        return $id;
    }
}
