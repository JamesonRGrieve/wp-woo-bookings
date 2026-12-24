<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Stored;

/** Who changed what, and what it was before. What happens to an order is in the notes of that order. */
final class History
{
    private const SHOWN = 200;

    /** @param int $session 0 when it isn't about one session */
    public static function note(int $session, string $text): void
    {
        Tables::run('INSERT INTO %i (at, person, session, what) VALUES (%d, %d, %d, %s)', Tables::name('history'), time(), get_current_user_id(), $session, $text);
    }

    /**
     * Does something, and writes down what is different after it.
     *
     * @param \Closure(): array<string, string> $state what there is, by its name
     * @param \Closure(): void $do
     */
    public static function watch(int $session, string $about, \Closure $state, \Closure $do): void
    {
        $before = $state();
        $do();
        $after = $state();
        $changes = [];
        foreach (array_keys($before + $after) as $name) {
            [$old, $new] = [$before[$name] ?? '', $after[$name] ?? ''];
            if ($old !== $new) {
                $changes[] = "{$name}: " . ($old === '' ? '∅' : $old) . ' → ' . ($new === '' ? '∅' : $new);
            }
        }
        if ($changes !== []) {
            self::note($session, "{$about}: " . implode('; ', $changes));
        }
    }

    /** The latest first, of one session or of everything. */
    public static function table(int $session = 0): string
    {
        $rows = [];
        foreach (Tables::rows('SELECT * FROM %i WHERE %d IN (0, session) ORDER BY id DESC LIMIT %d', Tables::name('history'), $session, self::SHOWN) as $row) {
            $person = get_userdata(Stored::number($row['person'] ?? 0));
            $rows[] = [
                esc_html((string) wp_date(Stored::text(get_option('date_format')) . ' ' . Stored::text(get_option('time_format')), Stored::number($row['at'] ?? 0))),
                esc_html($person instanceof \WP_User ? $person->display_name : __('Customer', 'wp-woo-bookings')),
                esc_html(Stored::text($row['what'] ?? '')),
            ];
        }

        return Screen::table([__('When', 'wp-woo-bookings'), __('Who', 'wp-woo-bookings'), __('What', 'wp-woo-bookings')], $rows, __('Nothing was changed yet.', 'wp-woo-bookings'));
    }
}
