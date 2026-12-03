<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Agent → Monit versions: Monit binaries kept in the database, one per version and architecture,
 * used to update the Monit of the agents (see MonitUpdates). An upload is the monit binary or the
 * Monit tarball from mmonit.com (monit-X.Y.Z-linux-ARCH.tar.gz, bin/monit is taken from it).
 */
final class MonitBinaries
{
    public const MAX_SIZE = 15 * 1024 * 1024;          // a MEDIUMBLOB, below the usual max_allowed_packet
    public const MAX_UPLOAD = 40 * 1024 * 1024;        // a tarball

    /** ELF e_machine → architecture name used here. */
    private const ELF_ARCH = [0x3E => 'x86_64', 0x03 => 'i686', 0xB7 => 'aarch64', 0x28 => 'arm', 0xF3 => 'riscv64', 0x15 => 'ppc64le', 0x16 => 's390x'];

    /** @return list<array> without the binary, newest version first within each architecture */
    public static function all(): array
    {
        $rows = Db::all('SELECT id, version, arch, filename, info, size, sha256, notes, uploaded_by, uploaded_at,
                                (SELECT COUNT(*) FROM agent_monit_updates u WHERE u.binary_id = b.id AND u.status IN (\'pending\', \'sent\', \'installed\')) AS busy
                           FROM monit_binaries b');
        usort($rows, static fn ($a, $b) => [$a['arch'], self::versionKey($b['version'])] <=> [$b['arch'], self::versionKey($a['version'])]);
        return $rows;
    }

    /** @return array<string, list<array>> architecture => binaries, newest first */
    public static function byArch(): array
    {
        $out = [];
        foreach (self::all() as $b) {
            $out[$b['arch']][] = $b;
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT id, version, arch, filename, info, size, sha256, notes, uploaded_by, uploaded_at FROM monit_binaries WHERE id = ?', [$id]);
    }

    public static function data(int $id): string
    {
        return (string) (Db::one('SELECT binary_data FROM monit_binaries WHERE id = ?', [$id])['binary_data'] ?? '');
    }

    /** Sortable form of a version: 5.34.10 > 5.34.9. */
    public static function versionKey(string $v): array
    {
        return array_map('intval', explode('.', preg_replace('/[^0-9.]/', '', $v) ?: '0'));
    }

    public static function compare(string $a, string $b): int
    {
        return self::versionKey($a) <=> self::versionKey($b);
    }

    /** The architecture of an agent from what Monit reports (machine) or the OS information check, normalized. */
    public static function agentArch(array $host, ?array $os = null): string
    {
        foreach ([(string) ($host['machine'] ?? ''), (string) ($os['arch'] ?? '')] as $m) {
            if (($a = self::normalizeArch($m)) !== '') {
                return $a;
            }
        }
        return '';
    }

    public static function normalizeArch(string $m): string
    {
        $m = strtolower(trim($m));
        return match (true) {
            $m === '' => '',
            in_array($m, ['x86_64', 'amd64', 'x64', 'x86-64'], true) => 'x86_64',
            in_array($m, ['aarch64', 'arm64', 'armv8', 'armv8l'], true) => 'aarch64',
            (bool) preg_match('/^(i[3-6]86|x86)$/', $m) => 'i686',
            str_starts_with($m, 'arm') => 'arm',
            in_array($m, ['riscv64', 'ppc64le', 's390x'], true) => $m,
            default => $m,
        };
    }

    /**
     * Reads an upload: the monit binary, or a Monit tarball with bin/monit inside.
     * @return array{ok:bool,error?:string,bytes?:string,arch?:string,version?:string,info?:string}
     */
    public static function inspect(string $bytes, string $filename): array
    {
        if (str_starts_with($bytes, "\x1f\x8b")) {
            $tar = @gzdecode($bytes, 64 * 1024 * 1024);
            if ($tar === false) {
                return ['ok' => false, 'error' => 'The archive cannot be decompressed (gzip).'];
            }
            $bin = self::fromTar($tar);
            if ($bin === null) {
                return ['ok' => false, 'error' => 'No bin/monit in the archive: upload the Monit tarball from mmonit.com or the monit binary.'];
            }
            $bytes = $bin;
        }
        if (strlen($bytes) < 1024 || !str_starts_with($bytes, "\x7fELF")) {
            return ['ok' => false, 'error' => 'This is not a Linux executable (ELF) nor a Monit tarball (.tar.gz).'];
        }
        if (strlen($bytes) > self::MAX_SIZE) {
            return ['ok' => false, 'error' => 'The binary is larger than ' . (self::MAX_SIZE >> 20) . ' MB.'];
        }
        $little = ord($bytes[5]) === 1;
        $type = unpack($little ? 'v' : 'n', substr($bytes, 16, 2))[1];
        if (!in_array($type, [2, 3], true)) {
            return ['ok' => false, 'error' => 'This ELF file is not an executable.'];
        }
        $machine = unpack($little ? 'v' : 'n', substr($bytes, 18, 2))[1];
        $arch = self::ELF_ARCH[$machine] ?? '';
        if ($arch === '') {
            return ['ok' => false, 'error' => sprintf('Unknown architecture (ELF machine 0x%x).', $machine)];
        }
        if (!str_contains($bytes, 'This is Monit version')) {
            return ['ok' => false, 'error' => 'This executable does not look like Monit.'];
        }
        $version = '';
        if (preg_match('#>monit (\d+\.\d+(?:\.\d+)*)</a>#', $bytes, $m) || preg_match('/monit-(\d+\.\d+(?:\.\d+)*)/i', $filename, $m)) {
            $version = $m[1];
        }
        $info = 'ELF ' . (ord($bytes[4]) === 2 ? '64-bit' : '32-bit') . ' ' . $arch
            . (str_contains($bytes, '/lib64/ld-linux') || str_contains($bytes, '/lib/ld-linux') || str_contains($bytes, 'ld-linux-') ? ', dynamically linked' : ', static');
        return ['ok' => true, 'bytes' => $bytes, 'arch' => $arch, 'version' => $version, 'info' => $info];
    }

    /** bin/monit of a tar archive (ustar / GNU), or null. */
    private static function fromTar(string $tar): ?string
    {
        $pos = 0;
        $len = strlen($tar);
        $longName = null;
        while ($pos + 512 <= $len) {
            $h = substr($tar, $pos, 512);
            if (trim($h, "\0") === '') {
                break;
            }
            $name = rtrim(substr($h, 0, 100), "\0");
            $prefix = rtrim(substr($h, 345, 155), "\0");
            if (substr($h, 257, 5) === 'ustar' && $prefix !== '') {
                $name = $prefix . '/' . $name;
            }
            $size = octdec(trim(substr($h, 124, 12), "\0 ")) ?: 0;
            $type = $h[156];
            $data = $pos + 512;
            if ($type === 'L') {                       // GNU long name for the next entry
                $longName = rtrim(substr($tar, $data, (int) $size), "\0");
            } else {
                if ($longName !== null) {
                    $name = $longName;
                    $longName = null;
                }
                if (($type === '0' || $type === "\0") && preg_match('#(^|/)bin/monit$#', $name)) {
                    return substr($tar, $data, (int) $size);
                }
            }
            $pos = $data + (int) (ceil($size / 512) * 512);
        }
        return null;
    }

    /** @return int id; replaces the binary when this version and architecture already exist */
    public static function save(array $b, string $filename, string $version, string $notes, string $by): int
    {
        $existing = Db::one('SELECT id FROM monit_binaries WHERE version = ? AND arch = ?', [$version, $b['arch']]);
        $params = [mb_substr($filename, 0, 200), mb_substr($b['info'], 0, 255), strlen($b['bytes']), hash('sha256', $b['bytes']), $b['bytes'],
            mb_substr($notes, 0, 255), $by];
        if ($existing) {
            Db::exec('UPDATE monit_binaries SET filename = ?, info = ?, size = ?, sha256 = ?, binary_data = ?, notes = ?, uploaded_by = ?,
                             uploaded_at = CURRENT_TIMESTAMP(3) WHERE id = ?', [...$params, (int) $existing['id']]);
            return (int) $existing['id'];
        }
        Db::exec('INSERT INTO monit_binaries (filename, info, size, sha256, binary_data, notes, uploaded_by, version, arch)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [...$params, $version, $b['arch']]);
        return (int) Db::pdo()->lastInsertId();
    }

    public static function delete(int $id): void
    {
        Db::exec("UPDATE agent_monit_updates SET binary_id = NULL WHERE binary_id = ?", [$id]);
        Db::exec('DELETE FROM monit_binaries WHERE id = ?', [$id]);
    }
}
