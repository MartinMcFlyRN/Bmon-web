<?php

declare(strict_types=1);

namespace Bmon\Web;

/**
 * Small line chart drawn as SVG on the server (no library, nothing inline to run: the hover layer
 * is in app.js and reads the data-* attributes). One series per chart, one y axis; an optional
 * dashed reference line (e.g. the size of the disk). Gaps in the data (null) break the line.
 */
final class LineChart
{
    private const W = 640;
    private const H = 180;
    private const L = 46;   // room for the y labels
    private const R = 10;
    private const T = 10;
    private const B = 24;   // room for the x labels

    /**
     * @param list<array{0:int,1:?float}> $points [unix time, value]
     * @param array{min?:float,max?:float,unit?:string,decimals?:int,ref?:?float,refLabel?:string,label:string,from:int,to:int} $o
     */
    public static function render(array $points, array $o): string
    {
        $unit = $o['unit'] ?? '';
        $dec = $o['decimals'] ?? 1;
        $vals = array_values(array_filter(array_column($points, 1), static fn ($v) => $v !== null));
        $min = $o['min'] ?? 0.0;
        $max = $o['max'] ?? max([1.0, ...$vals, ...(isset($o['ref']) && $o['ref'] !== null ? [$o['ref']] : [])]);
        if (!isset($o['max'])) {
            $max = self::niceCeil($max * 1.1);
        }
        $from = $o['from'];
        $to = $o['to'];
        $pw = self::W - self::L - self::R;
        $ph = self::H - self::T - self::B;
        $x = static fn (int $t): float => round(self::L + ($t - $from) / max(1, $to - $from) * $pw, 1);
        $y = static fn (float $v): float => round(self::T + $ph - ($v - $min) / max(1e-9, $max - $min) * $ph, 1);

        $svg = '';
        // grid and y labels: 4 recessive lines
        for ($i = 0; $i <= 4; $i++) {
            $v = $min + ($max - $min) * $i / 4;
            $yy = $y($v);
            $svg .= '<line class="ch-grid" x1="' . self::L . '" x2="' . (self::W - self::R) . '" y1="' . $yy . '" y2="' . $yy . '"/>';
            $svg .= '<text class="ch-axis" x="' . (self::L - 6) . '" y="' . ($yy + 4) . '" text-anchor="end">' . e(self::fmt($v, $unit, $dec > 0 && $max < 10 ? 1 : 0)) . '</text>';
        }
        // x labels: 5 ticks
        $span = $to - $from;
        $fmt = $span > 2 * 86400 ? 'd/m' : 'H:i';
        for ($i = 0; $i <= 4; $i++) {
            $t = (int) ($from + $span * $i / 4);
            $anchor = $i === 0 ? 'start' : ($i === 4 ? 'end' : 'middle');
            $svg .= '<text class="ch-axis" x="' . $x($t) . '" y="' . (self::H - 6) . '" text-anchor="' . $anchor . '">'
                . e(fmt_dt(gmdate('Y-m-d H:i:s', $t), $fmt)) . '</text>';
        }
        // reference line
        if (isset($o['ref']) && $o['ref'] !== null && $o['ref'] <= $max) {
            $ry = $y((float) $o['ref']);
            $svg .= '<line class="ch-ref" x1="' . self::L . '" x2="' . (self::W - self::R) . '" y1="' . $ry . '" y2="' . $ry . '"/>';
            if (($o['refLabel'] ?? '') !== '') {
                $svg .= '<text class="ch-ref-label" x="' . (self::W - self::R - 4) . '" y="' . ($ry - 5) . '" text-anchor="end">' . e($o['refLabel']) . '</text>';
            }
        }
        // the line (and a light area under it), broken where values are missing
        $d = '';
        $area = '';
        $seg = [];
        $flush = static function () use (&$seg, &$d, &$area, $y, $min): void {
            if (count($seg) >= 1) {
                $d .= 'M' . implode('L', array_map(static fn ($p) => $p[0] . ',' . $p[1], $seg));
                $base = $y($min);
                $area .= 'M' . $seg[0][0] . ',' . $base . 'L' . implode('L', array_map(static fn ($p) => $p[0] . ',' . $p[1], $seg))
                    . 'L' . $seg[count($seg) - 1][0] . ',' . $base . 'Z';
            }
            $seg = [];
        };
        foreach ($points as [$t, $v]) {
            if ($v === null) {
                $flush();
                continue;
            }
            $seg[] = [$x((int) $t), $y(max($min, min($max, (float) $v)))];
        }
        $flush();
        if ($d !== '') {
            $svg .= '<path class="ch-area" d="' . $area . '"/><path class="ch-line" d="' . $d . '"/>';
        } else {
            $svg .= '<text class="ch-empty" x="' . (self::L + $pw / 2) . '" y="' . (self::T + $ph / 2) . '" text-anchor="middle">No data yet</text>';
        }
        $svg .= '<line class="ch-cross" x1="0" x2="0" y1="' . self::T . '" y2="' . (self::T + $ph) . '"/><circle class="ch-dot" r="4" cx="0" cy="0"/>';

        $data = json_encode(array_map(static fn ($p) => [(int) $p[0], $p[1] === null ? null : round((float) $p[1], 2)], $points));
        return '<div class="chart" data-chart="' . e((string) $data) . '" data-unit="' . e($unit) . '" data-decimals="' . (int) $dec . '"'
            . ' data-geom="' . e(json_encode(['l' => self::L, 'r' => self::W - self::R, 't' => self::T, 'b' => self::T + $ph, 'w' => self::W,
                'from' => $from, 'to' => $to, 'min' => $min, 'max' => $max])) . '">'
            . '<svg viewBox="0 0 ' . self::W . ' ' . self::H . '" role="img" aria-label="' . e($o['label']) . '">'
            . $svg . '</svg><div class="ch-tip" hidden></div></div>';
    }

    public static function fmt(float $v, string $unit, int $dec): string
    {
        return number_format($v, $dec, '.', '') . $unit;
    }

    private static function niceCeil(float $v): float
    {
        if ($v <= 0) {
            return 1.0;
        }
        $p = 10 ** floor(log10($v));
        foreach ([1, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10] as $m) {
            if ($m * $p >= $v) {
                return $m * $p;
            }
        }
        return 10 * $p;
    }
}
