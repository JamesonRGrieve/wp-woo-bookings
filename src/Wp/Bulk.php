<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Room;
use Sessions\Schedule;
use Sessions\Stored;

/**
 * Many sessions at once: a list from a spreadsheet, or what is planned in another room. What is there already is not added
 * twice, so both can be sent again.
 */
final class Bulk
{
    private const LIST = 'sessions_list';
    private const COPY = 'sessions_copy';

    /** So that nobody has to paste a list with a mistake again. */
    private const KEPT = 'sessions_list_';

    public static function register(): void
    {
        Screen::answer(self::LIST, self::add(...));
        Screen::answer(self::COPY, self::copy(...));
    }

    public static function show(): void
    {
        $wrong = sanitize_text_field(Stored::text(wp_unslash($_GET['lines'] ?? '')));
        if ($wrong !== '') {
            /* translators: %s: numbers of lines, such as 3, 7 */
            wp_admin_notice(esc_html(sprintf(__('Nothing was added. Please check these lines: %s', 'wp-woo-bookings'), $wrong)), ['type' => 'error']);
        }
        $text = $wrong === '' ? '' : Stored::text(get_transient(self::KEPT . get_current_user_id()));
        $rooms = '';
        foreach (Timetable::rooms() as $room) {
            $rooms .= "<option value=\"{$room->id}\">" . esc_html($room->name) . '</option>';
        }
        echo '<h1>' . esc_html__('Add many sessions', 'wp-woo-bookings') . '</h1><h2>' . esc_html__('From a spreadsheet or a CSV file', 'wp-woo-bookings') . '</h2><p>'
            . esc_html__('Paste the rows here, one session in each: product (its name or SKU), room, day, time, length in minutes, and most people if that is less than the room.', 'wp-woo-bookings')
            . '</p><p><code>First aid, Hall, 2100-01-05, 09:00, 180, 12</code></p>'
            . Screen::form(self::LIST, [], [
                __('Sessions', 'wp-woo-bookings') => '<textarea name="list" rows="12" class="large-text code" required>' . esc_textarea($text) . '</textarea>',
            ])
            . '<h2>' . esc_html__('From another room', 'wp-woo-bookings') . '</h2><p>'
            . esc_html__('Copies the sessions that begin on these days, at the same time on the clock, with their limits and prices. Bookings are not copied. Where the new room has a price of its own, that one counts.', 'wp-woo-bookings') . '</p>'
            . Screen::form(self::COPY, [], [
                __('From', 'wp-woo-bookings') => "<select name=\"room\">{$rooms}</select>",
                __('To', 'wp-woo-bookings') => "<select name=\"to\">{$rooms}</select>",
                __('First day', 'wp-woo-bookings') => Screen::input('from', '', 'required', 'date'),
                __('Last day', 'wp-woo-bookings') => Screen::input('until', '', 'required', 'date'),
            ]);
    }

    /** @return array<string, int|string> */
    private static function add(): array
    {
        $text = sanitize_textarea_field(Stored::text(wp_unslash($_POST['list'] ?? '')));
        $rows = self::rows($text);
        $plans = [];
        $wrong = [];
        foreach ($rows as $line => $row) {
            $plan = self::plan($row);
            if ($plan === null) {
                $wrong[] = $line;
            } else {
                $plans[] = $plan;
            }
        }
        if ($wrong !== [] || $plans === []) {
            set_transient(self::KEPT . get_current_user_id(), $text, 3600);

            return ['bulk' => 1] + ($wrong === [] ? ['result' => 'wrong'] : ['lines' => implode(', ', array_slice($wrong, 0, 20))]);
        }
        delete_transient(self::KEPT . get_current_user_id());
        $made = [];
        foreach ($plans as [$product, $room, $schedule, $most]) {
            $made = [...$made, ...Timetable::plan($product, $room, $schedule, $most)];
        }

        return self::done($made, min(array_map(static fn(array $plan): string => $plan[2]->from, $plans)));
    }

    /** @return array<string, int|string> */
    private static function copy(): array
    {
        $from = Timetable::room(Stored::number($_POST['room'] ?? 0));
        $to = Timetable::room(Stored::number($_POST['to'] ?? 0));
        $zone = $from->zone ?? wp_timezone();
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', Screen::sent('from'), $zone);
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', Screen::sent('until'), $zone);
        if ($from === null || $to === null || $from->id === $to->id || $first === false || $last === false || $last < $first) {
            return ['bulk' => 1, 'result' => 'wrong'];
        }
        $made = Timetable::copy($from, $to, $first->getTimestamp(), $last->modify('+1 day')->getTimestamp());
        /* translators: 1: name of a room, 2: name of a room */
        History::note(0, sprintf(__('Sessions were copied from %1$s to %2$s.', 'wp-woo-bookings'), $from->name, $to->name));

        return self::done($made, $first->format('Y-m-d'));
    }

    /**
     * @param list<int> $made
     *
     * @return array<string, int|string>
     */
    private static function done(array $made, string $day): array
    {
        foreach ($made as $id) {
            History::note($id, __('Planned.', 'wp-woo-bookings'));
        }

        return ['month' => substr($day, 0, 7), 'result' => 'planned', 'count' => count($made)];
    }

    /**
     * What a spreadsheet copies has tabs, and its CSV file commas or semicolons.
     *
     * @return array<int, list<string>> by the number of the line; without empty ones, and without the names of the columns
     */
    private static function rows(string $text): array
    {
        $rows = [];
        foreach (explode("\n", str_replace("\r", '', $text)) as $number => $line) {
            $mark = match (true) {
                str_contains($line, "\t") => "\t",
                str_contains($line, ';') => ';',
                default => ',',
            };
            $row = array_map(static fn(?string $cell): string => trim((string) $cell), str_getcsv($line, $mark, '"', ''));
            if (implode('', $row) !== '' && ($number > 0 || preg_match('/\d/', implode('', array_slice($row, 2))) === 1)) {
                $rows[$number + 1] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param list<string> $row
     *
     * @return ?array{int, int, Schedule, ?int} null when something in it is wrong
     */
    private static function plan(array $row): ?array
    {
        $product = self::product($row[0] ?? '');
        $place = $row[1] ?? '';
        $day = $row[2] ?? '';
        $length = $row[4] ?? '';
        $most = $row[5] ?? '';
        $rooms = array_values(array_filter(Timetable::rooms(), static fn(Room $room): bool => $room->name === $place));
        if ($product === 0 || count($rooms) !== 1 || !ctype_digit($length) || ($most !== '' && !ctype_digit($most))) {
            return null;
        }
        try {
            // A spreadsheet writes 9:00, or 09:00:00.
            $clock = preg_match('/^(\d?\d:\d\d)(:00)?$/D', $row[3] ?? '', $part) === 1 ? str_pad($part[1], 5, '0', STR_PAD_LEFT) : '';
            $schedule = new Schedule([1, 2, 3, 4, 5, 6, 7], $clock, (int) $length, $day, $day);
            $schedule->meetings($rooms[0]->zone);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return [$product, $rooms[0]->id, $schedule, $most === '' ? null : (int) $most];
    }

    /** 0 when there is none, or more than one with that name. */
    private static function product(string $name): int
    {
        if ($name === '') {
            return 0;
        }
        $id = wc_get_product_id_by_sku($name);
        $found = $id > 0 ? [$id] : array_map(Stored::number(...), get_posts(['post_type' => 'product', 'post_status' => 'any', 'title' => $name, 'numberposts' => 2, 'fields' => 'ids']));

        return count($found) === 1 && wc_get_product($found[0]) instanceof \WC_Product_Simple ? $found[0] : 0;
    }
}
