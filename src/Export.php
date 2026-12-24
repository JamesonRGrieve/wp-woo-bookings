<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/**
 * The CSV file that WooCommerce Bookings exports. Its documentation names the fields but not every title of a column, so a
 * title is compared without its spaces and capitals, and a column that isn't there is named instead of guessed.
 */
final readonly class Export
{
    private const NEEDED = ['id', 'status', 'start', 'end', 'product_id', 'order_id', 'order_item_id'];

    /** Titles that aren't the name of the field. */
    private const TITLES = ['booking_id' => 'id', 'start_date' => 'start', 'end_date' => 'end', 'resource' => 'resource_name', 'persons' => 'persons_total', 'total_persons' => 'persons_total', 'person_count' => 'persons_total'];

    /**
     * @param list<string> $missing columns
     * @param list<array<string, string>> $rows by the name of the field
     */
    private function __construct(public array $missing, public array $rows) {}

    public static function of(string $text): self
    {
        $text = str_starts_with($text, "\u{FEFF}") ? substr($text, 3) : $text;
        $first = explode("\n", $text)[0];
        $mark = ',';
        foreach ([';', "\t"] as $other) {
            $mark = substr_count($first, $other) > substr_count($first, $mark) ? $other : $mark;
        }
        $lines = self::lines($text, $mark);
        $names = array_map(self::name(...), $lines[0] ?? []);
        $missing = array_values(array_diff(self::NEEDED, $names));
        $rows = [];
        foreach ($missing === [] ? array_slice($lines, 1) : [] as $line) {
            $row = [];
            foreach ($names as $at => $name) {
                $row[$name] = $line[$at] ?? '';
            }
            $rows[] = $row;
        }

        return new self($missing, $rows);
    }

    /** With its offset from UTC, as the file writes it; null for anything else, because it would be a guess. */
    public static function time(string $text): ?int
    {
        $time = preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(Z|[+-]\d\d:?\d\d)$/D', $text) === 1 ? strtotime($text) : false;

        return $time === false ? null : $time;
    }

    /**
     * How many people a booking is for.
     *
     * @param array<string, string> $row
     */
    public static function people(array $row): int
    {
        $counts = array_map(Stored::number(...), Stored::list(json_decode($row['person_counts'] ?? '', true)));

        return max(1, array_sum($counts), Stored::number($row['persons_total'] ?? ''));
    }

    /**
     * A note of a customer may have more than one line.
     *
     * @return list<list<string>>
     */
    private static function lines(string $text, string $mark): array
    {
        $file = new \SplTempFileObject();
        $file->fwrite($text);
        $file->rewind();
        $lines = [];
        while (!$file->eof()) {
            $line = array_map(static fn(mixed $cell): string => trim(Stored::text($cell)), Stored::list($file->fgetcsv($mark, '"', '')));
            if (implode('', $line) !== '') {
                $lines[] = array_values($line);
            }
        }

        return $lines;
    }

    private static function name(string $title): string
    {
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($title)), '_');

        return self::TITLES[$name] ?? $name;
    }
}
