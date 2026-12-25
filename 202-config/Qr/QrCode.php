<?php

declare(strict_types=1);

namespace Prosper202\Qr;

/**
 * A QR code (ISO/IEC 18004) of a byte string at error correction level M,
 * drawn here so that what it holds, such as an authenticator secret, is sent
 * to no other service. Versions 1 to 20, so up to 666 bytes.
 */
final class QrCode
{
    public const int MAX_BYTES = 666;
    private const int QUIET_ZONE = 4;
    /** The format bits of level M. */
    private const int LEVEL_BITS = 0;

    /** Per version from 1, at level M: error correction codewords a block, and blocks. */
    private const array CORRECTION = [10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26];
    private const array BLOCKS = [1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16];

    private readonly int $size;
    /** @var list<list<bool>> row by row, true for dark */
    private array $modules;
    /** @var list<list<bool>> the modules that carry no data */
    private array $reserved;

    private function __construct(private readonly int $version)
    {
        $this->size = 17 + 4 * $version;
        $this->modules = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->reserved = $this->modules;
    }

    /** @throws \LengthException for more than MAX_BYTES */
    public static function of(#[\SensitiveParameter] string $bytes): self
    {
        $version = self::versionFor(strlen($bytes));
        $code = new self($version);
        $code->drawFunctionPatterns();
        $code->drawData(self::withCorrection(self::dataCodewords($bytes, $version), $version));
        $code->applyBestMask();

        return $code;
    }

    /** The modules row by row, true for dark, without the quiet zone. */
    public function modules(): array
    {
        return $this->modules;
    }

    /** An inline SVG, dark on white whatever the page's theme: a scanner needs it that way round. */
    public function svg(int $pixels, string $label): string
    {
        $path = '';
        foreach ($this->modules as $y => $row) {
            for ($x = 0; $x < $this->size; $x++) {
                if (!$row[$x]) {
                    continue;
                }
                $run = 1;
                while ($x + $run < $this->size && $row[$x + $run]) {
                    $run++;
                }
                $path .= 'M' . ($x + self::QUIET_ZONE) . ' ' . ($y + self::QUIET_ZONE) . "h{$run}v1h-{$run}z";
                $x += $run;
            }
        }
        $side = $this->size + 2 * self::QUIET_ZONE;

        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $pixels . '" height="' . $pixels . '" viewBox="0 0 '
            . $side . ' ' . $side . '" shape-rendering="crispEdges" role="img" aria-label="'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"><rect width="' . $side . '" height="' . $side
            . '" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
    }

    private static function versionFor(int $length): int
    {
        for ($version = 1; $version <= count(self::BLOCKS); $version++) {
            if (4 + self::countBits($version) + 8 * $length <= 8 * self::dataCapacity($version)) {
                return $version;
            }
        }
        throw new \LengthException($length . ' bytes do not fit a QR code here; the most is ' . self::MAX_BYTES);
    }

    private static function countBits(int $version): int
    {
        return $version < 10 ? 8 : 16;
    }

    private static function totalCodewords(int $version): int
    {
        $modules = (16 * $version + 128) * $version + 64;
        if ($version >= 2) {
            $alignments = intdiv($version, 7) + 2;
            $modules -= (25 * $alignments - 10) * $alignments - 55;
            if ($version >= 7) {
                $modules -= 36;
            }
        }

        return intdiv($modules, 8);
    }

    private static function dataCapacity(int $version): int
    {
        return self::totalCodewords($version) - self::CORRECTION[$version - 1] * self::BLOCKS[$version - 1];
    }

    /** @return list<int> */
    private static function dataCodewords(#[\SensitiveParameter] string $bytes, int $version): array
    {
        $bits = '0100' . str_pad(decbin(strlen($bytes)), self::countBits($version), '0', STR_PAD_LEFT);
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }
        $capacity = self::dataCapacity($version);
        $bits .= str_repeat('0', min(4, 8 * $capacity - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $codewords = array_map(static fn (string $byte): int => (int) bindec($byte), str_split($bits, 8));
        for ($pad = 0xEC; count($codewords) < $capacity; $pad ^= 0xEC ^ 0x11) {
            $codewords[] = $pad;
        }

        return $codewords;
    }

    /**
     * The data split into blocks, each with its error correction, interleaved.
     *
     * @param list<int> $data
     * @return list<int>
     */
    private static function withCorrection(array $data, int $version): array
    {
        $blocks = self::BLOCKS[$version - 1];
        $correction = self::CORRECTION[$version - 1];
        $total = self::totalCodewords($version);
        $short = $blocks - $total % $blocks;
        $shortLength = intdiv($total, $blocks) - $correction;
        $divisor = self::divisor($correction);

        $dataBlocks = [];
        $correctionBlocks = [];
        for ($i = 0, $at = 0; $i < $blocks; $i++) {
            $length = $shortLength + ($i < $short ? 0 : 1);
            $block = array_slice($data, $at, $length);
            $at += $length;
            $dataBlocks[] = $block;
            $correctionBlocks[] = self::remainder($block, $divisor);
        }

        $out = [];
        for ($i = 0; $i <= $shortLength; $i++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$i])) {
                    $out[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $correction; $i++) {
            foreach ($correctionBlocks as $block) {
                $out[] = $block[$i];
            }
        }

        return $out;
    }

    /** @return list<int> the Reed-Solomon generator polynomial's coefficients, the leading 1 left out */
    private static function divisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::multiply($result[$j], $root) ^ ($result[$j + 1] ?? 0);
            }
            $root = self::multiply($root, 2);
        }

        return $result;
    }

    /**
     * @param list<int> $data
     * @param list<int> $divisor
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

    /** In GF(2^8) modulo 0x11D. */
    private static function multiply(int $a, int $b): int
    {
        $product = 0;
        for ($i = 7; $i >= 0; $i--) {
            $product = ($product << 1) ^ (($product >> 7) * 0x11D);
            $product ^= (($b >> $i) & 1) * $a;
        }

        return $product;
    }

    private function reserve(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->reserved[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->reserve(6, $i, $i % 2 === 0);
            $this->reserve($i, 6, $i % 2 === 0);
        }
        $this->drawFinder(3, 3);
        $this->drawFinder($this->size - 4, 3);
        $this->drawFinder(3, $this->size - 4);

        $centres = $this->alignmentCentres();
        $last = count($centres) - 1;
        foreach ($centres as $i => $x) {
            foreach ($centres as $j => $y) {
                $onFinder = ($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0);
                if (!$onFinder) {
                    $this->drawAlignment($x, $y);
                }
            }
        }
        $this->drawFormat(0);
        $this->drawVersion();
    }

    private function drawFinder(int $cx, int $cy): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx;
                $y = $cy + $dy;
                if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                    $ring = max(abs($dx), abs($dy));
                    $this->reserve($x, $y, $ring !== 2 && $ring !== 4);
                }
            }
        }
    }

    private function drawAlignment(int $cx, int $cy): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $this->reserve($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
    }

    /** @return list<int> */
    private function alignmentCentres(): array
    {
        if ($this->version === 1) {
            return [];
        }
        $count = intdiv($this->version, 7) + 2;
        $step = intdiv($this->version * 4 + $count * 2 + 1, $count * 2 - 2) * 2;
        $centres = [6];
        for ($i = $count - 2; $i >= 0; $i--) {
            $centres[] = $this->size - 7 - $i * $step;
        }

        return $centres;
    }

    private function drawFormat(int $mask): void
    {
        $data = self::LEVEL_BITS << 3 | $mask;
        $rest = $data;
        for ($i = 0; $i < 10; $i++) {
            $rest = ($rest << 1) ^ (($rest >> 9) * 0x537);
        }
        $bits = ($data << 10 | $rest) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $this->reserve(8, $i, $bit($i));
        }
        $this->reserve(8, 7, $bit(6));
        $this->reserve(8, 8, $bit(7));
        $this->reserve(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->reserve(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->reserve($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->reserve(8, $this->size - 15 + $i, $bit($i));
        }
        $this->reserve(8, $this->size - 8, true);
    }

    private function drawVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $rest = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $rest = ($rest << 1) ^ (($rest >> 11) * 0x1F25);
        }
        $bits = $this->version << 12 | $rest;
        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            $a = $this->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->reserve($a, $b, $dark);
            $this->reserve($b, $a, $dark);
        }
    }

    /** @param list<int> $codewords */
    private function drawData(array $codewords): void
    {
        $i = 0;
        $bits = 8 * count($codewords);
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            $upward = (($right + 1) & 2) === 0;
            for ($vertical = 0; $vertical < $this->size; $vertical++) {
                $y = $upward ? $this->size - 1 - $vertical : $vertical;
                foreach ([$right, $right - 1] as $x) {
                    if (!$this->reserved[$y][$x] && $i < $bits) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyBestMask(): void
    {
        $best = 0;
        $least = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormat($mask);
            $penalty = $this->penalty();
            if ($penalty < $least) {
                $best = $mask;
                $least = $penalty;
            }
            $this->applyMask($mask);
        }
        $this->applyMask($best);
        $this->drawFormat($best);
    }

    /** Applying a mask twice undoes it. */
    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $flip = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($flip && !$this->reserved[$y][$x]) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /** The standard's four measures of how hard the pattern is to scan. */
    private function penalty(): int
    {
        $penalty = 0;
        $dark = 0;
        $lines = [];
        for ($i = 0; $i < $this->size; $i++) {
            $row = '';
            $column = '';
            for ($j = 0; $j < $this->size; $j++) {
                $row .= $this->modules[$i][$j] ? '1' : '0';
                $column .= $this->modules[$j][$i] ? '1' : '0';
            }
            $dark += substr_count($row, '1');
            $lines[] = $row;
            $lines[] = $column;
        }
        foreach ($lines as $line) {
            preg_match_all('/0{5,}|1{5,}/', $line, $runs);
            foreach ($runs[0] as $run) {
                $penalty += strlen($run) - 2;
            }
            $quiet = '0000' . $line . '0000';
            $penalty += 40 * (preg_match_all('/(?=10111010000)/', $quiet) + preg_match_all('/(?=00001011101)/', $quiet));
        }
        for ($y = 0; $y < $this->size - 1; $y++) {
            for ($x = 0; $x < $this->size - 1; $x++) {
                $colour = $this->modules[$y][$x];
                if (
                    $colour === $this->modules[$y][$x + 1] && $colour === $this->modules[$y + 1][$x]
                    && $colour === $this->modules[$y + 1][$x + 1]
                ) {
                    $penalty += 3;
                }
            }
        }

        return $penalty + 10 * intdiv(abs(20 * $dark - 10 * $this->size ** 2), $this->size ** 2);
    }
}
