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

    public static function register(): void
    {
        Screen::answer(self::ACTION, self::take(...));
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
