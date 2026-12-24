<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Meeting;
use Sessions\Schedule;
use Sessions\Session;
use Sessions\Stored;

/**
 * Another day, time or room for a session, or more days. Whoever booked it stays in it and hears about it. It only works
 * when everybody still fits, and then the orders say the new time too.
 */
final class Retime
{
    private const ACTION = 'sessions_retime';

    public static function register(): void
    {
        Screen::answer(self::ACTION, self::answer(...));
    }

    public static function form(Session $session): string
    {
        $rooms = '';
        foreach (Timetable::rooms() as $room) {
            $rooms .= "<option value=\"{$room->id}\"" . ($room->id === $session->room ? ' selected' : '') . '>' . esc_html($room->name) . '</option>';
        }
        $zone = Timetable::room($session->room)->zone ?? wp_timezone();
        $days = '';
        foreach ($session->meetings as $meeting) {
            $clock = Clocks::read($meeting->start, $zone); // such as 2100-01-05 09:00
            $days .= self::day(substr($clock, 0, 10), substr($clock, 11), (string) intdiv($meeting->end - $meeting->start, 60));
        }

        return '<h2>' . esc_html__('Change the time or the room', 'wp-woo-bookings') . '</h2><p>'
            . esc_html__('Everybody who booked stays in this session and gets an email. Empty a day to remove it; the last row is for one more day.', 'wp-woo-bookings') . '</p>'
            . Screen::form(self::ACTION, ['session' => $session->id], [
                __('Room', 'wp-woo-bookings') => "<select name=\"room\">{$rooms}</select>",
                __('Days', 'wp-woo-bookings') => $days . self::day('', '', ''),
            ]);
    }

    private static function day(string $day, string $time, string $length): string
    {
        return '<p><label>' . esc_html__('Day', 'wp-woo-bookings') . ' ' . Screen::input('day[]', $day, '', 'date') . '</label> '
            . '<label>' . esc_html__('Starts at', 'wp-woo-bookings') . ' ' . Screen::input('time[]', $time, '', 'time') . '</label> '
            . '<label>' . esc_html__('Length in minutes', 'wp-woo-bookings') . ' ' . Screen::input('length[]', $length, 'min="1" class="small-text"', 'number') . '</label></p>';
    }

    /** @return array<string, int|string> */
    private static function answer(): array
    {
        $session = Timetable::session(Stored::number($_POST['session'] ?? 0));
        $room = Timetable::room(Stored::number($_POST['room'] ?? 0));
        $meetings = $room === null ? [] : self::sent($room->zone);
        if ($session === null || $room === null || $meetings === []) {
            return ['session' => $session->id ?? 0, 'result' => 'wrong'];
        }
        $new = new Session($session->id, $session->product, $room->id, $session->most, $session->over, $meetings, $session->secret);
        $result = ['session' => $session->id, 'result' => 'saved'];
        if ($new->room === $session->room && self::times($new) === self::times($session)) {
            return $result;
        }
        $from = self::place($session);
        if (!Orders::try(static fn(): bool => Ledger::retime($new, $room->zone) === null)) {
            return ['result' => 'crowded'] + $result;
        }
        /* translators: 1: a date, time and place, 2: a date, time and place */
        History::note($session->id, sprintf(__('Changed from %1$s to %2$s.', 'wp-woo-bookings'), $from, self::place($new)));
        self::tell($session, $new, $from);

        return $result;
    }

    /** @return list<Meeting> in order; empty when there is none, or one that can't be */
    private static function sent(\DateTimeZone $zone): array
    {
        $times = Stored::list(wp_unslash($_POST['time'] ?? null));
        $lengths = Stored::list(wp_unslash($_POST['length'] ?? null));
        $meetings = [];
        try {
            foreach (array_filter(array_map(Stored::text(...), Stored::list(wp_unslash($_POST['day'] ?? null))), static fn(string $day): bool => $day !== '') as $row => $day) {
                $schedule = new Schedule([1, 2, 3, 4, 5, 6, 7], Stored::text($times[$row] ?? ''), Stored::number($lengths[$row] ?? 0), $day, $day);
                $meetings = [...$meetings, ...$schedule->meetings($zone)];
            }
        } catch (\InvalidArgumentException) {
            return [];
        }
        usort($meetings, static fn(Meeting $one, Meeting $other): int => $one->start <=> $other->start);
        foreach (array_slice($meetings, 1) as $before => $meeting) {
            if ($meeting->overlaps($meetings[$before])) {
                return [];
            }
        }

        return $meetings;
    }

    /** @return list<array{int, int}> */
    private static function times(Session $session): array
    {
        return array_map(static fn(Meeting $meeting): array => [$meeting->start, $meeting->end], $session->meetings);
    }

    private static function place(Session $session): string
    {
        return implode(', ', array_column(Words::describe($session), 'value'));
    }

    /** Every order with this session says the new time; whoever has seats in it gets an email. */
    private static function tell(Session $old, Session $new, string $from): void
    {
        $prefix = Tables::database()->prefix;
        $booked = Ledger::orders($new->id);
        foreach (Tables::rows('SELECT DISTINCT i.order_id FROM %i i JOIN %i m ON m.order_item_id = i.order_item_id WHERE m.meta_key = %s AND m.meta_value = %s', "{$prefix}woocommerce_order_items", "{$prefix}woocommerce_order_itemmeta", Orders::SESSION, (string) $new->id) as $row) {
            $order = wc_get_order(Stored::number($row['order_id'] ?? 0));
            if ($order instanceof \WC_Order) {
                self::correct($order, $old, $new, $from, isset($booked[$order->get_id()]));
            }
        }
    }

    private static function correct(\WC_Order $order, Session $old, Session $new, string $from, bool $booked): void
    {
        $name = '';
        foreach (array_keys(Orders::seats($order)[$new->id] ?? []) as $id) {
            $item = $order->get_item($id);
            if ($item instanceof \WC_Order_Item_Product) {
                $name = $item->get_name();
                Orders::put($item, $new, $old);
                $item->save();
            }
        }
        if ($booked) {
            /* translators: 1: name of a course, 2: a date, time and place, 3: a date, time and place */
            $order->add_order_note(sprintf(__('%1$s has changed from %2$s to %3$s. You keep your places. If you cannot come then, please contact us.', 'wp-woo-bookings'), $name, $from, self::place($new)), 1, true); // WooCommerce mails it to the customer
        }
    }
}
