<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/**
 * A QR code (ISO/IEC 18004) of up to 180 bytes, which is enough for an address. Always in bytes, with error correction M,
 * so that a creased ticket still works, and with the first mask: every reader takes any of the eight.
 */
final readonly class QrCode
{
    /** For each version: the error correction in each block, and the data in each block. */
    private const BLOCKS = [
        1 => [10, [16]],
        2 => [16, [28]],
        3 => [26, [44]],
        4 => [18, [32, 32]],
        5 => [24, [43, 43]],
        6 => [16, [27, 27, 27, 27]],
        7 => [18, [31, 31, 31, 31]],
        8 => [22, [38, 38, 39, 39]],
        9 => [22, [36, 36, 36, 37, 37]],
    ];

    /** Where the small squares are, across and down. */
    private const SQUARES = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46]];

    /** Error correction M with the first mask, and the version for those that need it, both with their own correction. */
    private const FORMAT = 0b101010000010010;
    private const VERSION = [7 => 0b000111110010010100, 8 => 0b001000010110111100, 9 => 0b001001101010011001];

    /** @param list<string> $rows of 1 for dark and 0 for light, from the top */
    private function __construct(public array $rows) {}

    /** Null for a text that is too long. */
    public static function of(string $text): ?self
    {
        foreach (self::BLOCKS as $version => [$correction, $blocks]) {
            if (strlen($text) + 2 <= array_sum($blocks)) {
                return new self(self::draw($version, self::words($text, $correction, $blocks)));
            }
        }

        return null;
    }

    /** With the empty border that readers need. */
    public function svg(string $label): string
    {
        $path = '';
        foreach ($this->rows as $y => $row) {
            foreach (str_split($row) as $x => $dark) {
                $path .= $dark === '1' ? 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z' : '';
            }
        }
        $size = count($this->rows) + 8;

        return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {$size} {$size}\" role=\"img\" aria-label=\"" . htmlspecialchars($label, ENT_QUOTES) . "\" shape-rendering=\"crispEdges\"><path fill=\"#fff\" d=\"M0 0h{$size}v{$size}H0z\"/><path d=\"{$path}\"/></svg>";
    }

    /**
     * The data and its correction, in the order in which they are drawn.
     *
     * @param list<int> $blocks
     *
     * @return string of 0 and 1
     */
    private static function words(string $text, int $correction, array $blocks): string
    {
        $bits = '0100' . sprintf('%08b', strlen($text));
        foreach (str_split($text) as $byte) {
            $bits .= sprintf('%08b', ord($byte));
        }
        $data = array_map(static fn(string $word): int => (int) bindec($word), str_split($bits . '0000', 8));
        for ($fill = 0; count($data) < array_sum($blocks); ++$fill) {
            $data[] = $fill % 2 === 0 ? 236 : 17;
        }
        $parts = [];
        $checks = [];
        $from = 0;
        foreach ($blocks as $size) {
            $part = array_slice($data, $from, $size);
            $from += $size;
            $parts[] = $part;
            $checks[] = self::correct($part, $correction);
        }
        $words = '';
        foreach ([[$parts, max([0, ...$blocks])], [$checks, $correction]] as [$lists, $length]) {
            for ($at = 0; $at < $length; ++$at) {
                foreach ($lists as $list) {
                    $words .= isset($list[$at]) ? sprintf('%08b', $list[$at]) : '';
                }
            }
        }

        return $words;
    }

    /**
     * What is left of the data divided by the generator, in the field of 256 numbers (Reed and Solomon).
     *
     * @param list<int> $data
     *
     * @return list<int>
     */
    private static function correct(array $data, int $length): array
    {
        $generator = [1];
        $root = 1;
        for ($degree = 0; $degree < $length; ++$degree) {
            $next = [...$generator, 0];
            foreach ($generator as $at => $factor) {
                $next[$at + 1] = ($next[$at + 1] ?? 0) ^ self::times($factor, $root);
            }
            $generator = $next;
            $root = self::times($root, 2);
        }
        $rest = array_fill(0, $length, 0);
        foreach ($data as $word) {
            $factor = $word ^ $rest[0];
            $rest = [...array_slice($rest, 1), 0];
            foreach (array_slice($generator, 1) as $at => $part) {
                $rest[$at] = ($rest[$at] ?? 0) ^ self::times($part, $factor);
            }
        }

        return array_values($rest);
    }

    private static function times(int $one, int $other): int
    {
        $product = 0;
        for (; $other > 0; $other >>= 1) {
            $product ^= $other % 2 === 1 ? $one : 0;
            $one = $one << 1 ^ ($one > 127 ? 285 : 0);
        }

        return $product;
    }

    /**
     * @param string $words of 0 and 1
     *
     * @return list<string>
     */
    private static function draw(int $version, string $words): array
    {
        $size = 17 + 4 * $version;
        $fixed = self::frame($version, $size);
        $rows = array_fill(0, $size, array_fill(0, $size, '0'));
        foreach ($fixed as $y => $row) {
            foreach ($row as $x => $dark) {
                $rows[$y][$x] = $dark ? '1' : '0';
            }
        }
        // In pairs of columns from the right, up and down in turns, around what is fixed.
        $next = 0;
        $up = true;
        for ($right = $size - 1; $right > 0; $right -= 2) {
            $right -= $right === 6 ? 1 : 0;
            for ($step = 0; $step < $size; ++$step) {
                $y = $up ? $size - 1 - $step : $step;
                foreach ([$right, $right - 1] as $x) {
                    if (!isset($fixed[$y][$x])) {
                        $dark = ($words[$next] ?? '0') === '1';
                        $rows[$y][$x] = $dark !== (($x + $y) % 2 === 0) ? '1' : '0';
                        ++$next;
                    }
                }
            }
            $up = !$up;
        }

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = implode('', $row);
        }

        return $lines;
    }

    /** @return array<int, array<int, bool>> whether it is dark, by row and column: all that isn't data */
    private static function frame(int $version, int $size): array
    {
        $fixed = [];
        for ($at = 8; $at < $size - 8; ++$at) {
            $fixed[6][$at] = $fixed[$at][6] = $at % 2 === 0;
        }
        // The three big squares with their white edge.
        foreach ([[3, 3], [3, $size - 4], [$size - 4, 3]] as [$middle, $centre]) {
            for ($y = max(0, $middle - 4); $y <= min($size - 1, $middle + 4); ++$y) {
                for ($x = max(0, $centre - 4); $x <= min($size - 1, $centre + 4); ++$x) {
                    $fixed[$y][$x] = !in_array(max(abs($y - $middle), abs($x - $centre)), [2, 4], true);
                }
            }
        }
        $squares = self::SQUARES[$version] ?? [];
        $last = $size - 7;
        foreach ($squares as $middle) {
            foreach ($squares as $centre) {
                if (in_array([$middle, $centre], [[6, 6], [6, $last], [$last, 6]], true)) {
                    continue; // a big one is there
                }
                for ($y = $middle - 2; $y <= $middle + 2; ++$y) {
                    for ($x = $centre - 2; $x <= $centre + 2; ++$x) {
                        $fixed[$y][$x] = max(abs($y - $middle), abs($x - $centre)) !== 1;
                    }
                }
            }
        }
        // Each of these is there twice, in case one is damaged.
        for ($bit = 0; $bit < 15; ++$bit) {
            $dark = (self::FORMAT >> $bit & 1) === 1;
            $fixed[$bit < 6 ? $bit : ($bit < 8 ? $bit + 1 : $size - 15 + $bit)][8] = $dark;
            $fixed[8][$bit < 8 ? $size - 1 - $bit : ($bit === 8 ? 7 : 14 - $bit)] = $dark;
        }
        $fixed[$size - 8][8] = true;
        for ($bit = 0; $bit < (isset(self::VERSION[$version]) ? 18 : 0); ++$bit) {
            $fixed[intdiv($bit, 3)][$size - 11 + $bit % 3] = $fixed[$size - 11 + $bit % 3][intdiv($bit, 3)] = ((self::VERSION[$version] ?? 0) >> $bit & 1) === 1;
        }

        return $fixed;
    }
}
