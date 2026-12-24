<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Stored;

/**
 * Tells the shop owner when a session has few seats left, and when it is full. Only seats that are booked count, so nobody
 * hears about a cart that is given up a minute later. Each is said once, and again only after seats came back.
 */
final class Alerts
{
    private const FEW = 1;
    private const FULL = 2;

    /** After somebody booked. A payment never fails because of it. */
    public static function look(int $id): void
    {
        Orders::try(static function () use ($id): bool {
            self::tell($id);

            return true;
        });
    }

    private static function tell(int $id): void
    {
        $few = Rules::get(Rules::ALERT);
        $session = $few === '' ? null : Timetable::session($id);
        if ($session === null) {
            return;
        }
        $left = Ledger::unsold($session);
        $state = match (true) {
            $left === 0 => self::FULL,
            $left <= Stored::number($few) => self::FEW,
            default => 0,
        };
        // Whoever changes the row says it, so that two orders at once don't both do.
        $news = Tables::run('UPDATE %i SET told = %d WHERE id = %d AND told < %d', Tables::name('session'), $state, $id, $state) > 0;
        Tables::run('UPDATE %i SET told = %d WHERE id = %d AND told > %d', Tables::name('session'), $state, $id, $state);
        if ($news) {
            /* translators: %d: a number of seats */
            $what = $left === 0 ? __('Full', 'wp-woo-bookings') : sprintf(_n('Only %d seat left', 'Only %d seats left', $left, 'wp-woo-bookings'), $left);
            $text = Stored::text(get_post_field('post_title', $session->product)) . ', ' . implode(', ', array_column(Words::describe($session), 'value'));
            wp_mail(Stored::text(get_option('admin_email')), "{$what}: {$text}", "{$what}.\n\n{$text}\n\n" . Screen::address(['session' => $id]));
        }
    }
}
