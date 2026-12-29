<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/**
 * Whether the orders and the seats still agree, for every session that isn't over. They always should. When they don't,
 * something outside this plugin changed one of them, and a person has to look.
 */
final class Check
{
    /**
     * @return list<array{order: int, session: int, ordered: int, booked: int}> only where they differ
     *
     * @phpstan-impure
     */
    public static function differences(): array
    {
        $found = [];
        foreach (Tables::rows('SELECT b.order_id, b.session, SUM(b.seats) AS seats FROM %i b WHERE b.session IN (SELECT session FROM %i WHERE end_at > %d) GROUP BY b.order_id, b.session', Tables::name('booking'), Tables::name('meeting'), time()) as $row) {
            $found[Stored::number($row['order_id'] ?? 0)][Stored::number($row['session'] ?? 0)] = Stored::number($row['seats'] ?? 0);
        }
        $prefix = Tables::database()->prefix;
        foreach (Tables::rows('SELECT DISTINCT i.order_id, m.meta_value AS session FROM %i i JOIN %i m ON m.order_item_id = i.order_item_id WHERE m.meta_key = %s AND m.meta_value IN (SELECT session FROM %i WHERE end_at > %d)', "{$prefix}woocommerce_order_items", "{$prefix}woocommerce_order_itemmeta", Orders::SESSION, Tables::name('meeting'), time()) as $row) {
            $found[Stored::number($row['order_id'] ?? 0)][Stored::number($row['session'] ?? 0)] ??= 0;
        }
        $differences = [];
        foreach ($found as $id => $sessions) {
            $order = wc_get_order($id);
            $ordered = $order instanceof \WC_Order && Orders::books($order) ? array_map(static fn(array $items): int => array_sum($items), Orders::seats($order)) : [];
            foreach ($sessions as $session => $booked) {
                if (($ordered[$session] ?? 0) !== $booked) {
                    $differences[] = ['order' => $id, 'session' => $session, 'ordered' => $ordered[$session] ?? 0, 'booked' => $booked];
                }
            }
        }

        return $differences;
    }

    public static function show(): void
    {
        $rows = [];
        foreach (self::differences() as $one) {
            $order = wc_get_order($one['order']);
            $session = Timetable::session($one['session']);
            $rows[] = [
                $order instanceof \WC_Order ? '<a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html($order->get_order_number()) . '</a>' : (string) $one['order'],
                $session instanceof Session ? Screen::link(['session' => $session->id], Words::when($session), '') : '',
                (string) $one['ordered'],
                (string) $one['booked'],
            ];
        }
        echo '<h1>' . esc_html__('Orders and seats', 'wp-woo-bookings') . '</h1><p>'
            . esc_html__('Every order that is paid or on hold should have as many seats as it says. Here are those that do not, for all sessions that are not over.', 'wp-woo-bookings') . '</p>'
            . Screen::table([__('Order', 'wp-woo-bookings'), __('Date', 'wp-woo-bookings'), __('Seats in the order', 'wp-woo-bookings'), __('Seats booked', 'wp-woo-bookings')], $rows, __('They all agree.', 'wp-woo-bookings'));
    }
}
