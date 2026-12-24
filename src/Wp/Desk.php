<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Kind;
use Sessions\Session;
use Sessions\Stored;

/** Staff book for somebody who calls or stands at the desk. It becomes an ordinary order, so everything else works the same. */
final class Desk
{
    private const ACTION = 'sessions_book';
    private const MOVE = 'sessions_move';

    public static function register(): void
    {
        Screen::answer(self::ACTION, self::take(...));
        Screen::answer(self::MOVE, self::move(...));
    }

    /** Also for a session that customers can no longer book, but not for one with nobody it is offered to. */
    public static function form(Session $session): string
    {
        $fields = [
            __('First name', 'wp-woo-bookings') => Screen::input('first', '', 'required class="regular-text"'),
            __('Last name', 'wp-woo-bookings') => Screen::input('last', '', 'class="regular-text"'),
            __('Email', 'wp-woo-bookings') => Screen::input('email', '', 'class="regular-text"', 'email'),
        ];
        $kinds = Prices::of($session);
        foreach ($kinds as $kind) {
            $label = $kind->id === 0
                ? __('Seats', 'wp-woo-bookings')
                /* translators: %s: a kind of person, such as Child */
                : sprintf(__('Seats for %s', 'wp-woo-bookings'), $kind->name);
            $fields[$label] = Screen::input("seats[{$kind->id}]", $kind->id === 0 ? '1' : '0', 'min="0" class="small-text"', 'number');
        }
        $fields[__('Already paid', 'wp-woo-bookings')] = '<input type="checkbox" name="paid" value="1">';

        return $kinds === [] ? '' : '<h2>' . esc_html__('Book for somebody', 'wp-woo-bookings') . '</h2>' . Screen::form(self::ACTION, ['session' => $session->id], $fields);
    }

    /** Staff may move a booking at any time and to any price. */
    public static function moves(Session $session): string
    {
        $dates = Changes::dates(self::others($session));
        $lines = '';
        foreach (self::lines($session) as $id => [$order, $item]) {
            $whom = implode('', array_map(static fn(array $one): string => ", {$one['value']}", Words::whom(Prices::kinds($session->product)[Orders::kind($order, $id)] ?? null)));
            $name = "{$order->get_order_number()}, {$order->get_formatted_billing_full_name()}{$whom}: ";
            $seats = Ledger::line($id);
            $lines .= "<option value=\"{$id}\">" . esc_html($name . $seats) . '</option>';
            $known = Attendees::known($id);
            for ($number = 0; $number < (Split::can($order, $item) ? $seats : 0); ++$number) {
                /* translators: 1: a name, 2: 1 for the first place of a booking, 2 for the second */
                $lines .= "<option value=\"{$id}-{$number}\">" . esc_html($name . sprintf(__('only %1$s (place %2$d)', 'wp-woo-bookings'), $known[$number]['name'] ?? '', $number + 1)) . '</option>';
            }
        }

        return $dates === '' || $lines === '' ? '' : '<h2>' . esc_html__('Move a booking to another date', 'wp-woo-bookings') . '</h2><p>'
            . esc_html__('The customer gets an email with the new date. The amount of the order stays as it is; charge or refund a difference in the order.', 'wp-woo-bookings') . '</p>'
            . Screen::form(self::MOVE, ['session' => $session->id], [
                __('Order and seats', 'wp-woo-bookings') => "<select name=\"line\" required><option value=\"\"></option>{$lines}</select>",
                __('New date', 'wp-woo-bookings') => "<select name=\"to\" required><option value=\"\"></option>{$dates}</select>",
            ]);
    }

    /** @return array<string, int|string> */
    private static function move(): array
    {
        $session = Timetable::session(Stored::number($_POST['session'] ?? 0));
        $sent = explode('-', Screen::sent('line')); // a line, or one person of it
        $to = $session === null ? null : self::others($session)[Stored::number($_POST['to'] ?? 0)] ?? null;
        $line = $session === null ? null : self::lines($session)[Stored::number($sent[0])] ?? null;
        if ($session === null || $to === null || $line === null) {
            return ['session' => $session->id ?? 0, 'result' => 'wrong'];
        }
        [$order, $item] = $line;
        $part = Split::off($order, $item, isset($sent[1]) ? [Stored::number($sent[1])] : range(0, Ledger::line($item->get_id()) - 1));
        /* translators: %s: number of an order */
        $text = $part === null ? '' : Orders::move($part, $session, $to, sprintf(__('Order %s was moved by staff.', 'wp-woo-bookings'), $order->get_order_number()));
        if ($text !== '') {
            $order->add_order_note($text, 1, true); // WooCommerce mails it to the customer
        }

        return ['session' => $session->id, 'result' => $text === '' ? 'full' : 'saved'];
    }

    /** @return array<int, Session> sessions of the same product that aren't over and have a seat left, by id */
    private static function others(Session $session): array
    {
        $sessions = Timetable::between(time(), time() + Changes::AHEAD, $session->product);
        $left = Ledger::all($sessions);
        $others = [];
        foreach ($sessions as $other) {
            if ($other->id !== $session->id && ($left[$other->id]->left ?? 0) > 0) {
                $others[$other->id] = $other;
            }
        }

        return $others;
    }

    /** @return array<int, array{\WC_Order, \WC_Order_Item_Product}> what is booked in a session, by the id of the line */
    private static function lines(Session $session): array
    {
        $lines = [];
        foreach (array_keys(Ledger::orders($session->id)) as $number) {
            $order = wc_get_order($number);
            if (!$order instanceof \WC_Order) {
                continue;
            }
            foreach (array_keys(Orders::seats($order)[$session->id] ?? []) as $id) {
                $item = $order->get_item($id);
                if ($item instanceof \WC_Order_Item_Product && Ledger::line($id) > 0) {
                    $lines[$id] = [$order, $item];
                }
            }
        }

        return $lines;
    }

    /** @return array<string, int|string> */
    private static function take(): array
    {
        $session = Timetable::session(Stored::number($_POST['session'] ?? 0));
        $seats = array_filter(array_map(Stored::number(...), Stored::list($_POST['seats'] ?? null)));
        $kinds = $session === null ? [] : Prices::of($session);
        $email = sanitize_email(Screen::sent('email'));
        if ($session === null || $seats === [] || array_diff_key($seats, $kinds) !== [] || Screen::sent('first') === '' || ($email === '') !== (Screen::sent('email') === '')) {
            return ['session' => $session->id ?? 0, 'result' => 'wrong'];
        }
        $order = self::order($session, $kinds, $seats);
        $order->set_billing_first_name(Screen::sent('first'));
        $order->set_billing_last_name(Screen::sent('last'));
        $order->set_billing_email($email);
        $order->save();
        if (!Orders::reserve($order)) {
            $order->delete(true);

            return ['session' => $session->id, 'result' => 'full'];
        }
        if (isset($_POST['paid'])) {
            $order->payment_complete();
        } else {
            $order->update_status('on-hold', __('Booked by staff, not paid yet.', 'wp-woo-bookings'));
        }

        /* translators: %s: number of an order */
        History::note($session->id, sprintf(__('Booked by staff: order %s.', 'wp-woo-bookings'), $order->get_order_number()));

        return ['session' => $session->id, 'result' => 'saved'];
    }

    /**
     * @param array<int, Kind> $kinds
     * @param array<array-key, int> $seats of each kind
     */
    private static function order(Session $session, array $kinds, array $seats): \WC_Order
    {
        $order = new \WC_Order();
        $order->set_created_via('admin');
        foreach (array_intersect_key($kinds, $seats) as $kind) {
            $places = $seats[$kind->id] ?? 0;
            $product = wc_get_product($session->product);
            $item = new \WC_Order_Item_Product();
            if ($product instanceof \WC_Product) {
                $item->set_product($product);
                $total = (string) wc_get_price_excluding_tax($product, ['qty' => $places, 'price' => $kind->price]);
                $item->set_subtotal($total);
                $item->set_total($total);
            }
            $item->set_quantity($places);
            Orders::put($item, $session);
            Orders::label($item, $kind);
            $order->add_item($item);
        }
        $order->calculate_totals();

        return $order;
    }
}
