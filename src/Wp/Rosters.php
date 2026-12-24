<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/**
 * Who comes, by email to whoever teaches: some hours before the session, and again when something in it changed after that.
 * It has names and no prices.
 */
final class Rosters
{
    /** Runs every hour with the reminders, so that ten changes in a row make one email. */
    public static function send(): void
    {
        $hours = Rules::get(Rules::ROSTER);
        if ($hours === '') {
            return;
        }
        foreach (Tables::rows('SELECT t.session, t.instructor, t.roster, i.name, i.email FROM %i t JOIN %i i ON i.id = t.instructor JOIN %i m ON m.session = t.session GROUP BY t.session, t.instructor, t.roster, i.name, i.email HAVING MIN(m.start_at) > %d AND (MIN(m.start_at) <= %d OR t.roster <> %s) ORDER BY MIN(m.start_at)', Tables::name('teaches'), Tables::name('instructor'), Tables::name('meeting'), time(), time() + 3600 * Stored::number($hours), '') as $row) {
            $session = Timetable::session(Stored::number($row['session'] ?? 0));
            if ($session !== null) {
                self::write($session, Stored::number($row['instructor'] ?? 0), Stored::text($row['roster'] ?? ''), Stored::text($row['name'] ?? ''), Stored::text($row['email'] ?? ''));
            }
        }
    }

    private static function write(Session $session, int $instructor, string $before, string $name, string $email): void
    {
        $title = Stored::text(get_post_field('post_title', $session->product));
        $list = '<p><strong>' . esc_html($title) . '</strong><br>' . esc_html(implode(', ', array_column(Words::describe($session), 'value'))) . '</p>' . self::people($session);
        $now = md5($list);
        // Marked before it is sent, by one of two that run at once.
        if ($now === $before || Tables::run('UPDATE %i SET roster = %s WHERE session = %d AND instructor = %d AND roster = %s', Tables::name('teaches'), $now, $session->id, $instructor, $before) === 0) {
            return;
        }
        $subject = $before === ''
            /* translators: %s: name of a course */
            ? sprintf(__('Who comes: %s', 'wp-woo-bookings'), $title)
            /* translators: %s: name of a course */
            : sprintf(__('Changed, who comes: %s', 'wp-woo-bookings'), $title);
        /* translators: %s: name of a person */
        $hello = sprintf(__('Hello %s,', 'wp-woo-bookings'), $name);
        $mailer = WC()->mailer();
        $sent = $mailer->send($email, $subject, $mailer->wrap_message($subject, '<p>' . esc_html($hello) . "</p>{$list}<p><a href=\"" . esc_url(Reminders::address($session->id)) . '">' . esc_html__('Add it to your calendar', 'wp-woo-bookings') . '</a></p>'));
        /* translators: %s: name of an instructor */
        History::note($session->id, sprintf($sent ? __('The list of who comes was sent to %s.', 'wp-woo-bookings') : __('The list of who comes could not be sent to %s.', 'wp-woo-bookings'), $name));
    }

    private static function people(Session $session): string
    {
        $rows = '';
        $count = 0;
        foreach (Ledger::orders($session->id) as $number => $seats) {
            $order = wc_get_order($number);
            $buyer = $order instanceof \WC_Order ? $order->get_formatted_billing_full_name() : '';
            $names = $order instanceof \WC_Order ? array_filter(array_column(Attendees::of($order, $session->id), 'name'), static fn(string $name): bool => $name !== '') : [];
            $missing = $seats - count($names);
            /* translators: 1: a number of people, 2: name of a buyer */
            $unknown = $missing > 0 ? [sprintf(_n('%1$d person without a name yet, booked by %2$s', '%1$d people without a name yet, booked by %2$s', $missing, 'wp-woo-bookings'), $missing, $buyer)] : [];
            foreach ([...$names, ...$unknown] as $line) {
                $rows .= '<li>' . esc_html($line) . '</li>';
            }
            $count += $seats;
        }

        /* translators: %d: a number of people */
        return '<p>' . esc_html(sprintf(_n('%d person', '%d people', $count, 'wp-woo-bookings'), $count)) . '</p>' . ($rows === '' ? '' : "<ul>{$rows}</ul>");
    }
}
