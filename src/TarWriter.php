<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Minimal tar.gz writer (POSIX ustar, gzip), so that the agents need only
 * `tar` and `gzip` instead of `unzip`. Regular files only; owner root (0/0),
 * the parent directories are created by tar.
 */
final class TarWriter
{
    /** @var list<array{name:string,data:string,time:int,mode:int}> */
    private array $files = [];

    /** $mode: Unix permissions (e.g. 0755 for scripts, 0600 for secrets). */
    public function add(string $name, string $data, ?int $mtime = null, int $mode = 0644): void
    {
        $name = ltrim(str_replace('\\', '/', $name), '/');
        if ($name === '' || strlen($name) > 255 || str_contains("/$name/", '/../')) {
            throw new \InvalidArgumentException("Invalid name in the tar: $name");
        }
        $this->files[] = ['name' => $name, 'data' => $data, 'time' => $mtime ?? time(), 'mode' => $mode & 0777];
    }

    /** The uncompressed tar. */
    public function tar(): string
    {
        $out = '';
        foreach ($this->files as $f) {
            [$prefix, $name] = self::split($f['name']);
            $size = strlen($f['data']);
            $h = str_pad($name, 100, "\0")
                . sprintf('%07o', $f['mode']) . "\0"
                . sprintf('%07o', 0) . "\0" . sprintf('%07o', 0) . "\0"
                . sprintf('%011o', $size) . "\0"
                . sprintf('%011o', max(0, $f['time'])) . "\0"
                . str_repeat(' ', 8)                       // checksum, computed below
                . '0'                                      // regular file
                . str_repeat("\0", 100)                    // link name
                . "ustar\0" . '00'
                . str_pad('root', 32, "\0") . str_pad('root', 32, "\0")
                . str_repeat("\0", 16)                     // device major/minor
                . str_pad($prefix, 155, "\0");
            $h = str_pad($h, 512, "\0");
            $sum = array_sum(array_map('ord', str_split($h)));
            $h = substr_replace($h, sprintf('%06o', $sum) . "\0 ", 148, 8);
            $out .= $h . $f['data'] . str_repeat("\0", (512 - $size % 512) % 512);
        }
        return $out . str_repeat("\0", 1024);
    }

    /** The tar, gzip-compressed (.tar.gz). */
    public function bytes(): string
    {
        $gz = gzencode($this->tar(), 9);
        if ($gz === false) {
            throw new \RuntimeException('Cannot compress the tar.');
        }
        return $gz;
    }

    /**
     * Files of a zip made by ZipWriter (stored or deflated, no zip64), with their
     * Unix permissions: to give as a tar what is stored as a zip.
     *
     * @return list<array{name:string,data:string,mode:int}>
     */
    public static function zipEntries(string $zip): array
    {
        $eocd = strrpos($zip, "PK\x05\x06");
        if ($eocd === false || strlen($zip) < $eocd + 22) {
            throw new \RuntimeException('Not a zip.');
        }
        $e = unpack('vdisk/vcdisk/ventries/vtotal/Vsize/Voffset', substr($zip, $eocd + 4, 16));
        $pos = $e['offset'];
        $files = [];
        for ($i = 0; $i < $e['total']; $i++) {
            $c = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen/vclen/vdisk/vint/Vext/Voffset',
                substr($zip, $pos, 46));
            if ($c === false || $c['sig'] !== 0x02014b50) {
                throw new \RuntimeException('Damaged zip (central directory).');
            }
            $name = substr($zip, $pos + 46, $c['nlen']);
            $pos += 46 + $c['nlen'] + $c['xlen'] + $c['clen'];
            $l = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen', substr($zip, $c['offset'], 30));
            if ($l === false || $l['sig'] !== 0x04034b50) {
                throw new \RuntimeException('Damaged zip (local header).');
            }
            $payload = substr($zip, $c['offset'] + 30 + $l['nlen'] + $l['xlen'], $c['csize']);
            $data = match ($c['method']) {
                0 => $payload,
                8 => gzinflate($payload),
                default => false,
            };
            if ($data === false || crc32($data) !== $c['crc']) {
                throw new \RuntimeException("Damaged zip ($name).");
            }
            if (str_ends_with($name, '/')) {
                continue;   // directories: tar creates them
            }
            $mode = ($c['ext'] >> 16) & 0777;
            $files[] = ['name' => $name, 'data' => $data, 'mode' => $mode ?: 0644];
        }
        return $files;
    }

    /** A zip of ZipWriter as tar.gz. */
    public static function fromZip(string $zip, ?int $mtime = null): string
    {
        $t = new self();
        foreach (self::zipEntries($zip) as $f) {
            $t->add($f['name'], $f['data'], $mtime, $f['mode']);
        }
        return $t->bytes();
    }

    /** @return array{0:string,1:string} ustar prefix and name. */
    private static function split(string $path): array
    {
        if (strlen($path) <= 100) {
            return ['', $path];
        }
        $cut = strrpos(substr($path, 0, 156), '/');
        if ($cut === false || strlen($path) - $cut - 1 > 100) {
            throw new \InvalidArgumentException("Name too long for the tar: $path");
        }
        return [substr($path, 0, $cut), substr($path, $cut + 1)];
    }
}
