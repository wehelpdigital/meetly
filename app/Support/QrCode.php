<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * A QR code for a short text (the authenticator app's otpauth:// link), drawn
 * as an SVG, so no package is needed. Byte mode, error correction level M,
 * versions 1 to 10 (up to 213 bytes); the mask with the lowest penalty is used.
 * It follows ISO/IEC 18004 the way Project Nayuki's reference generator does.
 *
 *   QrCode::svg('otpauth://totp/…', 5)   an <svg> with 5 px modules and the 4-module quiet zone
 *   QrCode::matrix('…')                  the modules, true = dark (rows of columns)
 */
final class QrCode
{
    /** Per version (1-10) at level M: [all codewords, error correction codewords per block, blocks]. */
    private const VERSIONS = [
        1 => [26, 10, 1], 2 => [44, 16, 1], 3 => [70, 26, 1], 4 => [100, 18, 2], 5 => [134, 24, 2],
        6 => [172, 16, 4], 7 => [196, 18, 4], 8 => [242, 22, 4], 9 => [292, 22, 5], 10 => [346, 26, 5],
    ];

    /** Where the alignment patterns' centres go, per version. */
    private const ALIGN = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** @var array<int, array<int, bool>> */
    private array $modules = [];

    /** @var array<int, array<int, bool>> */
    private array $function = [];

    private int $size;

    private function __construct(private int $version)
    {
        $this->size = $version * 4 + 17;
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->function = array_fill(0, $this->size, $row);
    }

    public static function svg(string $text, int $module = 5, string $dark = '#0F1024', string $light = '#FFFFFF'): string
    {
        $matrix = self::matrix($text);
        $count = count($matrix);
        $full = ($count + 8) * $module;
        $path = '';
        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    $path .= 'M'.(($x + 4) * $module).' '.(($y + 4) * $module).'h'.$module.'v'.$module.'h-'.$module.'z';
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$full.' '.$full.'" width="'.$full.'" height="'.$full.'" shape-rendering="crispEdges" role="img" aria-label="QR code">'
            .'<rect width="100%" height="100%" fill="'.e($light).'"/><path fill="'.e($dark).'" d="'.$path.'"/></svg>';
    }

    /** @return array<int, array<int, bool>> */
    public static function matrix(string $text): array
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        foreach (self::VERSIONS as $version => [$total, $ecc, $blocks]) {
            $capacity = ($total - $ecc * $blocks) * 8;
            $needed = 4 + ($version < 10 ? 8 : 16) + count($bytes) * 8;
            if ($needed <= $capacity) {
                $qr = new self($version);
                $qr->build($bytes, $capacity);

                return $qr->modules;
            }
        }

        throw new InvalidArgumentException('That text is too long for a QR code here.');
    }

    /** @param  list<int>  $bytes */
    private function build(array $bytes, int $capacity): void
    {
        // The data: byte mode, the length, the bytes, then the end and the padding.
        $bits = [];
        $put = function (int $value, int $length) use (&$bits): void {
            for ($i = $length - 1; $i >= 0; $i--) {
                $bits[] = ($value >> $i) & 1;
            }
        };
        $put(0b0100, 4);
        $put(count($bytes), $this->version < 10 ? 8 : 16);
        foreach ($bytes as $byte) {
            $put($byte, 8);
        }
        $put(0, min(4, $capacity - count($bits)));
        $put(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $capacity; $pad ^= 0xEC ^ 0x11) {
            $put($pad, 8);
        }
        $data = [];
        foreach (array_chunk($bits, 8) as $chunk) {
            $data[] = (int) bindec(implode('', $chunk));
        }

        $this->drawFunctionPatterns();
        $this->drawCodewords($this->withErrorCorrection($data));

        $best = 0;
        $lowest = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormat($mask);
            $penalty = $this->penalty();
            if ($penalty < $lowest) {
                $best = $mask;
                $lowest = $penalty;
            }
            $this->applyMask($mask); // undoes it (XOR)
        }
        $this->applyMask($best);
        $this->drawFormat($best);
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->function[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                        $distance = max(abs($dx), abs($dy));
                        $this->set($x, $y, $distance !== 2 && $distance !== 4);
                    }
                }
            }
        }
        $align = self::ALIGN[$this->version];
        $last = count($align) - 1;
        foreach ($align as $i => $ax) {
            foreach ($align as $j => $ay) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($ax + $dx, $ay + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormat(0); // reserves the cells; drawn for real once the mask is chosen
        if ($this->version >= 7) {
            $rem = $this->version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($this->version << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $this->size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $dark);
                $this->set($b, $a, $dark);
            }
        }
    }

    private function drawFormat(int $mask): void
    {
        $data = (0 << 3) | $mask; // level M is 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn (int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $this->size - 15 + $i, $bit($i));
        }
        $this->set(8, $this->size - 8, true);
    }

    /**
     * The data split into blocks, each with its error correction, interleaved.
     *
     * @param  list<int>  $data
     * @return list<int>
     */
    private function withErrorCorrection(array $data): array
    {
        [$total, $eccLength, $blockCount] = self::VERSIONS[$this->version];
        $shortBlocks = $blockCount - $total % $blockCount;
        $shortLength = intdiv($total, $blockCount);
        $divisor = self::divisor($eccLength);

        $blocks = [];
        $offset = 0;
        for ($i = 0; $i < $blockCount; $i++) {
            $length = $shortLength - $eccLength + ($i < $shortBlocks ? 0 : 1);
            $block = array_slice($data, $offset, $length);
            $offset += $length;
            $ecc = self::remainder($block, $divisor);
            if ($i < $shortBlocks) {
                $block[] = 0;
            }
            $blocks[] = array_merge($block, $ecc);
        }

        $out = [];
        $width = count($blocks[0]);
        for ($i = 0; $i < $width; $i++) {
            foreach ($blocks as $j => $block) {
                if ($i !== $shortLength - $eccLength || $j >= $shortBlocks) {
                    $out[] = $block[$i];
                }
            }
        }

        return $out;
    }

    /** @return list<int> */
    private static function divisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::multiply($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::multiply($root, 0x02);
        }

        return $result;
    }

    /**
     * @param  list<int>  $data
     * @param  list<int>  $divisor
     * @return list<int>
     */
    private static function remainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coefficient) {
                $result[$i] ^= self::multiply($coefficient, $factor);
            }
        }

        return $result;
    }

    private static function multiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z;
    }

    /** @param  list<int>  $codewords */
    private function drawCodewords(array $codewords): void
    {
        $i = 0;
        $length = count($codewords) * 8;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vertical = 0; $vertical < $this->size; $vertical++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vertical : $vertical;
                    if (! $this->function[$y][$x] && $i < $length) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->function[$y][$x]) {
                    continue;
                }
                $flip = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    default => ((($x + $y) % 2) + ($x * $y) % 3) % 2 === 0,
                };
                if ($flip) {
                    $this->modules[$y][$x] = ! $this->modules[$y][$x];
                }
            }
        }
    }

    /** How hard the code is to read (lower is better): runs, blocks, finder look-alikes and balance. */
    private function penalty(): int
    {
        $score = 0;
        $n = $this->size;
        $lines = [];
        for ($i = 0; $i < $n; $i++) {
            $lines[] = $this->modules[$i];
            $lines[] = array_column($this->modules, $i);
        }
        foreach ($lines as $line) {
            $run = 1;
            for ($i = 1; $i <= $n; $i++) {
                if ($i < $n && $line[$i] === $line[$i - 1]) {
                    $run++;

                    continue;
                }
                if ($run >= 5) {
                    $score += 3 + ($run - 5);
                }
                $run = 1;
            }
            $text = implode('', array_map(fn (bool $on) => $on ? '1' : '0', $line));
            $score += 40 * (substr_count('0000'.$text.'0000', '00001011101') + substr_count('0000'.$text.'0000', '10111010000'));
        }
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $c = $this->modules[$y][$x];
                if ($c === $this->modules[$y][$x + 1] && $c === $this->modules[$y + 1][$x] && $c === $this->modules[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        $dark = 0;
        foreach ($this->modules as $row) {
            $dark += count(array_filter($row));
        }
        $total = $n * $n;

        return $score + max(0, intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1) * 10;
    }
}
