<?php

namespace App\Services\Certificates;

/**
 * The drawn parts of a certificate: the page's frames and the seals. Each is
 * plain HTML/SVG that takes its colours from the sheet (--c1 main, --c2
 * accent, --c3 soft, --bg the paper) and its sizes from --u (one millimetre
 * of the page: 1mm when printed, less in a preview), so the same piece works
 * on every paper size and in the builder, which gets them as they are.
 */
final class CertificateArt
{
    public const FRAMES = [
        'none' => 'No frame',
        'line' => 'Thin line',
        'classic' => 'Classic',
        'double' => 'Double line',
        'gold' => 'Gold ornate',
        'deco' => 'Art deco',
        'guilloche' => 'Banknote',
        'band' => 'Side band',
        'ribbon' => 'Corner ribbons',
        'waves' => 'Waves',
        'geometric' => 'Geometric',
        'stars' => 'Stars',
    ];

    public const SEALS = [
        'rosette' => 'Rosette',
        'burst' => 'Starburst',
        'stamp' => 'Stamp',
        'laurel' => 'Laurel',
        'shield' => 'Shield',
        'medal' => 'Medal',
    ];

    /** Where each seal's words go: the middle of its circle and the circle's radius, in the drawing's 0-100 units. */
    public const SEAL_TEXT = [
        'rosette' => [50, 42, 20],
        'burst' => [50, 50, 30],
        'stamp' => [50, 50, 33],
        'laurel' => [50, 48, 23],
        'shield' => [50, 58, 24],
        'medal' => [50, 64, 25],
    ];

    /** The frame's layers, drawn under every element. */
    public static function frame(string $key): string
    {
        $u = fn (float $mm) => 'calc(var(--u)*'.$mm.')';
        $box = fn (string $style) => '<div style="position:absolute;'.$style.'"></div>';

        return match ($key) {
            'line' => $box('inset:'.$u(8).';border:'.$u(0.6).' solid var(--c1)'),
            'classic' => $box('inset:'.$u(7).';border:'.$u(2.2).' solid var(--c1)')
                .$box('inset:'.$u(11).';border:'.$u(0.5).' solid var(--c2)'),
            'double' => $box('inset:'.$u(7).';border:'.$u(2.6).' double var(--c1)')
                .$box('inset:'.$u(12.5).';border:'.$u(0.35).' solid var(--c2)')
                .self::corners('square', $u(10.2), $u(5)),
            'gold' => $box('inset:'.$u(6).';background:linear-gradient(135deg,var(--c2),#f8e9b0 30%,var(--c2) 50%,#f8e9b0 70%,var(--c2))')
                .$box('inset:'.$u(8.6).';background:var(--bg)')
                .$box('inset:'.$u(11).';border:'.$u(0.4).' solid var(--c2)')
                .self::corners('flourish', $u(12), $u(26)),
            'deco' => $box('inset:'.$u(7).';border:'.$u(1.4).' solid var(--c1)')
                .$box('inset:'.$u(10).';border:'.$u(0.4).' solid var(--c2)')
                .$box('inset:'.$u(12).';border:'.$u(0.4).' solid var(--c2)')
                .self::corners('deco', $u(6.3), $u(22)),
            'guilloche' => $box('inset:'.$u(6).';background:repeating-radial-gradient(circle at 0 0,transparent 0 '.$u(1.1).',var(--c1) '.$u(1.1).' '.$u(1.35).'),repeating-radial-gradient(circle at 100% 100%,transparent 0 '.$u(1.1).',var(--c2) '.$u(1.1).' '.$u(1.35).');background-color:var(--c3);opacity:.9')
                .$box('inset:'.$u(15).';background:var(--bg);box-shadow:0 0 0 '.$u(0.8).' var(--c1)'),
            'band' => $box('left:0;top:0;bottom:0;width:18%;background:var(--c1)')
                .$box('left:18%;top:0;bottom:0;width:'.$u(2.4).';background:var(--c2)')
                .$box('right:0;bottom:0;width:34%;height:26%;background:var(--c2);opacity:.18;clip-path:polygon(100% 0,100% 100%,0 100%)')
                .$box('right:0;bottom:0;width:22%;height:17%;background:var(--c1);clip-path:polygon(100% 0,100% 100%,0 100%)'),
            'ribbon' => $box('left:-6%;top:-6%;width:34%;height:34%;background:linear-gradient(135deg,var(--c1) 0 46%,var(--c2) 46% 54%,transparent 54%)')
                .$box('right:-6%;bottom:-6%;width:34%;height:34%;background:linear-gradient(315deg,var(--c1) 0 46%,var(--c2) 46% 54%,transparent 54%)')
                .$box('inset:'.$u(9).';border:'.$u(0.5).' solid var(--c1);opacity:.5'),
            'waves' => self::wave('top').self::wave('bottom'),
            'geometric' => $box('left:0;top:0;width:30%;height:42%;background:var(--c1);clip-path:polygon(0 0,100% 0,0 100%)')
                .$box('left:0;top:0;width:20%;height:58%;background:var(--c2);opacity:.85;clip-path:polygon(0 0,100% 0,0 100%)')
                .$box('right:0;bottom:0;width:30%;height:42%;background:var(--c1);clip-path:polygon(100% 0,100% 100%,0 100%)')
                .$box('right:0;bottom:0;width:20%;height:58%;background:var(--c2);opacity:.85;clip-path:polygon(100% 0,100% 100%,0 100%)')
                .$box('right:6%;top:8%;width:'.$u(9).';height:'.$u(9).';background:var(--c3);clip-path:polygon(50% 0,100% 100%,0 100%)')
                .$box('left:8%;bottom:8%;width:'.$u(7).';height:'.$u(7).';border:'.$u(0.8).' solid var(--c2);border-radius:50%'),
            'stars' => $box('inset:'.$u(7).';border:'.$u(1.6).' dashed var(--c1);border-radius:'.$u(8))
                .self::stars(),
            default => '',
        };
    }

    /** The seal's drawing (fills its box, keeping its shape). */
    public static function seal(string $key): string
    {
        $svg = fn (string $body) => '<svg viewBox="0 0 100 100" preserveAspectRatio="xMidYMid meet" style="position:absolute;inset:0;width:100%;height:100%;overflow:visible">'.$body.'</svg>';

        return match ($key) {
            'rosette' => $svg(
                '<path d="M34 58 L22 96 L34 88 L40 99 L50 62 Z" fill="var(--c1)"/><path d="M66 58 L78 96 L66 88 L60 99 L50 62 Z" fill="var(--c1)"/>'
                .'<polygon points="'.self::burst(50, 42, 36, 31, 28).'" fill="var(--c2)"/>'
                .'<circle cx="50" cy="42" r="25" fill="none" stroke="#ffffff" stroke-opacity=".7" stroke-width="1.2"/>'
                .'<circle cx="50" cy="42" r="21" fill="var(--c1)"/>'
            ),
            'burst' => $svg(
                '<polygon points="'.self::burst(50, 50, 48, 40, 32).'" fill="var(--c2)"/>'
                .'<circle cx="50" cy="50" r="36" fill="none" stroke="#ffffff" stroke-opacity=".75" stroke-width="1.4" stroke-dasharray="2 2"/>'
                .'<circle cx="50" cy="50" r="31" fill="var(--c1)"/>'
            ),
            'stamp' => $svg(
                '<circle cx="50" cy="50" r="47" fill="none" stroke="var(--c1)" stroke-width="3"/>'
                .'<circle cx="50" cy="50" r="41" fill="none" stroke="var(--c1)" stroke-width="1" stroke-dasharray="3 2.2"/>'
                .'<circle cx="50" cy="50" r="34" fill="var(--c1)" fill-opacity=".1" stroke="var(--c1)" stroke-width="1.5"/>'
                .'<polygon points="'.self::star(50, 15, 4.5).'" fill="var(--c2)"/><polygon points="'.self::star(50, 85, 4.5).'" fill="var(--c2)"/>'
            ),
            'laurel' => $svg(self::laurel().'<circle cx="50" cy="48" r="24" fill="var(--c1)"/><circle cx="50" cy="48" r="20" fill="none" stroke="var(--c2)" stroke-width="1.2"/>'),
            'shield' => $svg(
                '<path d="M50 3 L90 16 L90 46 C90 72 72 89 50 97 C28 89 10 72 10 46 L10 16 Z" fill="var(--c1)"/>'
                .'<path d="M50 10 L83 21 L83 46 C83 67 68 82 50 89 C32 82 17 67 17 46 L17 21 Z" fill="none" stroke="var(--c2)" stroke-width="2"/>'
                .'<polygon points="'.self::star(50, 30, 9).'" fill="var(--c2)"/>'
            ),
            'medal' => $svg(
                '<path d="M30 0 L44 40 L56 40 L42 0 Z" fill="var(--c1)"/><path d="M70 0 L56 40 L44 40 L58 0 Z" fill="var(--c2)"/>'
                .'<circle cx="50" cy="64" r="32" fill="var(--c2)"/><circle cx="50" cy="64" r="26" fill="none" stroke="#ffffff" stroke-opacity=".75" stroke-width="1.5"/>'
                .'<polygon points="'.self::star(50, 64, 15).'" fill="#ffffff" fill-opacity=".92"/>'
            ),
            default => '',
        };
    }

    /**
     * Every frame and seal at once (the builder draws with them).
     *
     * @return array{frames: array<string, string>, seals: array<string, string>}
     */
    public static function all(): array
    {
        return [
            'frames' => array_map(fn (string $k) => self::frame($k), array_combine(array_keys(self::FRAMES), array_keys(self::FRAMES))),
            'seals' => array_map(fn (string $k) => self::seal($k), array_combine(array_keys(self::SEALS), array_keys(self::SEALS))),
        ];
    }

    // ------------------------------------------------------------------

    /** A star-shaped polygon: $points tips between radius $outer and $inner. */
    private static function burst(float $cx, float $cy, float $outer, float $inner, int $points): string
    {
        $out = [];
        for ($i = 0; $i < $points * 2; $i++) {
            $r = $i % 2 === 0 ? $outer : $inner;
            $a = M_PI * $i / $points - M_PI / 2;
            $out[] = round($cx + $r * cos($a), 2).','.round($cy + $r * sin($a), 2);
        }

        return implode(' ', $out);
    }

    private static function star(float $cx, float $cy, float $r): string
    {
        return self::burst($cx, $cy, $r, $r * 0.42, 5);
    }

    /** Two branches of leaves around the centre. */
    private static function laurel(): string
    {
        $leaves = '';
        foreach ([-1, 1] as $side) {
            for ($i = 0; $i < 9; $i++) {
                $deg = 104 + $i * 17;
                $a = deg2rad($deg);
                $x = 50 + $side * -38 * cos($a);
                $y = 50 + 38 * sin($a);
                $rot = $side < 0 ? $deg : -$deg;
                $leaves .= '<ellipse cx="'.round($x, 2).'" cy="'.round($y, 2).'" rx="4.2" ry="9" fill="var(--c2)" transform="rotate('.$rot.' '.round($x, 2).' '.round($y, 2).')"/>';
            }
        }

        return $leaves.'<path d="M40 92 Q50 84 60 92" fill="none" stroke="var(--c2)" stroke-width="2.5"/>';
    }

    /** Four corner pieces: $inset from the edges, $size wide. */
    private static function corners(string $kind, string $inset, string $size): string
    {
        $art = match ($kind) {
            'square' => '<rect x="0" y="0" width="100" height="100" fill="var(--c1)"/><rect x="22" y="22" width="56" height="56" fill="var(--bg)"/><rect x="38" y="38" width="24" height="24" fill="var(--c2)"/>',
            'flourish' => '<path d="M4 4 L96 4 M4 4 L4 96" stroke="var(--c2)" stroke-width="3" fill="none"/>'
                .'<path d="M14 14 C40 14 52 30 46 46 C40 60 22 52 28 40 C32 32 42 36 40 42" stroke="var(--c2)" stroke-width="2.4" fill="none" stroke-linecap="round"/>'
                .'<path d="M14 14 L70 14 M14 14 L14 70" stroke="var(--c2)" stroke-width="1.2" fill="none"/>'
                .'<circle cx="14" cy="14" r="5" fill="var(--c2)"/><circle cx="78" cy="14" r="2.6" fill="var(--c2)"/><circle cx="14" cy="78" r="2.6" fill="var(--c2)"/>',
            'deco' => '<path d="M0 0 H100 V8 H8 V100 H0 Z" fill="var(--c1)"/><path d="M16 16 H70 V20 H20 V70 H16 Z" fill="var(--c2)"/><rect x="26" y="26" width="10" height="10" fill="var(--c1)" transform="rotate(45 31 31)"/>',
            default => '',
        };
        $out = '';
        foreach ([['left', 'top', ''], ['right', 'top', 'scaleX(-1)'], ['left', 'bottom', 'scaleY(-1)'], ['right', 'bottom', 'scale(-1,-1)']] as [$h, $v, $flip]) {
            $out .= '<svg viewBox="0 0 100 100" style="position:absolute;'.$h.':'.$inset.';'.$v.':'.$inset.';width:'.$size.';height:'.$size.($flip ? ';transform:'.$flip : '').'">'.$art.'</svg>';
        }

        return $out;
    }

    private static function wave(string $edge): string
    {
        $flip = $edge === 'bottom' ? 'transform:scaleY(-1);' : '';

        return '<svg viewBox="0 0 1000 120" preserveAspectRatio="none" style="position:absolute;left:0;'.$edge.':0;width:100%;height:16%;'.$flip.'">'
            .'<path d="M0 0 H1000 V58 C820 118 640 18 470 66 C300 112 150 44 0 86 Z" fill="var(--c1)"/>'
            .'<path d="M0 86 C150 44 300 112 470 66 C640 18 820 118 1000 58 V74 C820 132 640 34 470 82 C300 126 150 60 0 102 Z" fill="var(--c2)"/>'
            .'</svg>';
    }

    private static function stars(): string
    {
        $out = '';
        foreach ([[6, 8, 5, 'c2'], [14, 18, 3, 'c1'], [90, 10, 4.5, 'c1'], [82, 20, 2.6, 'c2'], [8, 86, 3.4, 'c1'], [18, 92, 2.4, 'c2'], [92, 84, 5.2, 'c2'], [84, 93, 2.8, 'c1'], [50, 5, 2.2, 'c2'], [50, 95, 2.2, 'c1']] as [$x, $y, $r, $c]) {
            $out .= '<svg viewBox="0 0 100 100" style="position:absolute;left:calc('.$x.'% - var(--u)*'.$r.');top:calc('.$y.'% - var(--u)*'.$r.');width:calc(var(--u)*'.($r * 2).');height:calc(var(--u)*'.($r * 2).')"><polygon points="'.self::star(50, 50, 48).'" fill="var(--'.$c.')"/></svg>';
        }

        return $out;
    }
}
