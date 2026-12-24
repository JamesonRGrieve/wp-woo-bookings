<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/**
 * A customer moves or cancels what they booked, on the page of the order, so without an account. Only as long before the
 * session as the shop owner allows, and not at all until they do. Money is never sent back by itself: staff decide that.
 */
final class Changes
{
    /** How many hours before the session it ends; empty when customers may not do it. */
    public const MOVE = 'sessions_move_hours';
    public const CANCEL = 'sessions_cancel_hours';

    private const PLACE = 'sessions_changes';
    private const LINE = 'sessions_line';
    private const TO = 'sessions_to';

    /** The dates to choose from are those of the next year. */
    private const AHEAD = 31536000;

    public static function register(): void
    {
        add_action('wp_loaded', self::take(...), 20);
        // Below the names of the attendees.
        add_action('woocommerce_order_details_after_order_table', self::show(...), 20);
        add_action('woocommerce_email_after_order_table', self::mention(...), 20, 3);
    }

    /** @param self::MOVE|self::CANCEL $what */
    public static function allow(string $what, string $hours): void
    {
        update_option($what, $hours === '' ? '' : (string) max(0, Stored::number($hours)));
    }

    /** @param self::MOVE|self::CANCEL $what */
    public static function hours(string $what): string
    {
        return Stored::text(get_option($what, ''));
    }

    public static function show(mixed $order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }
        $html = Cart::messages();
        foreach (self::lines($order) as $item => $session) {
            $html .= self::form($order, $item, $session);
        }
        if ($html !== '') {
            Calendar::style();
            echo '<section class="sessions-changes" id="' . self::PLACE . "\">{$html}</section>";
        }
    }

    /** Only to the customer, and only while there is something they can change. */
    public static function mention(mixed $order, mixed $staff = false, mixed $plain = false): void
    {
        if (!$order instanceof \WC_Order || $staff === true || self::lines($order) === []) {
            return;
        }
        $address = $order->get_checkout_order_received_url() . '#' . self::PLACE;
        $text = __('Can you not come?', 'wp-woo-bookings');
        echo $plain === true ? "\n{$text} " . esc_url_raw($address) . "\n" : '<p>' . esc_html($text) . ' <a href="' . esc_url($address) . '">' . esc_html__('Change your booking', 'wp-woo-bookings') . '</a></p>';
    }

    /** The key of the order is the permission, as it is for the names. */
    public static function take(): void
    {
        $id = Stored::number($_POST[self::LINE] ?? 0);
        $order = $id === 0 ? null : wc_get_order(Stored::number($_POST['order'] ?? 0));
        if (!$order instanceof \WC_Order || !$order->key_is_valid(Stored::text(wp_unslash($_POST['key'] ?? '')))) {
            return;
        }
        $session = self::lines($order)[$id] ?? null;
        $item = $order->get_item($id);
        $to = isset($_POST[self::TO]) ? Stored::number($_POST[self::TO]) : null; // a date that is empty must not cancel
        $may = $session !== null && $item instanceof \WC_Order_Item_Product && self::may($to === null ? self::CANCEL : self::MOVE, $session);
        if (!$may) {
            wc_add_notice(__('This booking can no longer be changed here. Please contact us.', 'wp-woo-bookings'), 'error');
        } elseif ($to === null) {
            self::cancel($order, $item, $session);
        } else {
            self::move($order, $item, $session, $to);
        }
        Cart::remember();
        wp_safe_redirect($order->get_checkout_order_received_url() . '#' . self::PLACE) && exit;
    }

    private static function move(\WC_Order $order, \WC_Order_Item_Product $item, Session $from, int $to): void
    {
        $session = self::others($order, $item->get_id(), $from)[$to] ?? null;
        if ($session === null || !self::moved($item->get_id(), $to)) {
            wc_add_notice(__('There are not enough places left on that date, so nothing was changed. Please choose another one.', 'wp-woo-bookings'), 'error');

            return;
        }
        Orders::put($item, $session, $from);
        $item->save();
        /* translators: 1: name of a course, 2: a date and time, 3: a date and time */
        self::tell($order, sprintf(__('%1$s was moved from %2$s to %3$s.', 'wp-woo-bookings'), $item->get_name(), Words::when($from), Words::when($session)), __('A customer moved a booking', 'wp-woo-bookings'), '');
    }

    private static function moved(int $item, int $to): bool
    {
        try {
            return Ledger::move($item, $to) === null;
        } catch (\RuntimeException) {
            return false; // it was removed or cancelled in the same moment
        }
    }

    /** The order says so first: it is what books the seats again when its status changes. */
    private static function cancel(\WC_Order $order, \WC_Order_Item_Product $item, Session $session): void
    {
        Orders::drop($item);
        $item->save();
        Ledger::reduce($item->get_id(), 0);
        Attendees::forgetLine($item->get_id());
        /* translators: 1: name of a course, 2: a date and time */
        self::tell($order, sprintf(__('%1$s on %2$s was cancelled.', 'wp-woo-bookings'), $item->get_name(), Words::when($session)), __('A customer cancelled a booking', 'wp-woo-bookings'), __('Nothing was refunded. If a refund is due, make it in the order.', 'wp-woo-bookings'));
    }

    /** WooCommerce mails a note for the customer to them. */
    private static function tell(\WC_Order $order, string $text, string $subject, string $more): void
    {
        $order->add_order_note($text, 1);
        wc_add_notice(esc_html($text));
        /* translators: %s: number of an order */
        $lines = [sprintf(__('Order %s', 'wp-woo-bookings'), $order->get_order_number()), $text, $more, $order->get_edit_order_url()];
        wp_mail(Stored::text(get_option('admin_email')), $subject, implode("\n\n", array_filter($lines, static fn(string $line): bool => $line !== '')));
    }

    /** @param self::MOVE|self::CANCEL $what */
    private static function may(string $what, Session $session): bool
    {
        $hours = self::hours($what);

        return $hours !== '' && $session->start() - 3600 * Stored::number($hours) > time();
    }

    /** @return array<int, Session> what the customer may still move or cancel, by the id of the line */
    private static function lines(\WC_Order $order): array
    {
        $lines = [];
        foreach (self::hours(self::MOVE) . self::hours(self::CANCEL) === '' ? [] : Orders::seats($order) as $id => $items) {
            $session = Timetable::session($id);
            if ($session === null || (!self::may(self::MOVE, $session) && !self::may(self::CANCEL, $session))) {
                continue;
            }
            foreach (array_keys($items) as $item) {
                if (Ledger::line($item) > 0) {
                    $lines[$item] = $session;
                }
            }
        }

        return $lines;
    }

    private static function form(\WC_Order $order, int $item, Session $session): string
    {
        $head = '<form method="post"><input type="hidden" name="order" value="' . $order->get_id() . '"><input type="hidden" name="key" value="' . esc_attr($order->get_order_key()) . '"><input type="hidden" name="' . self::LINE . "\" value=\"{$item}\">";
        $dates = self::may(self::MOVE, $session) ? self::dates(self::others($order, $item, $session)) : '';
        $html = $dates === '' ? '' : $head . '<p><label>' . esc_html__('Another date', 'wp-woo-bookings') . ' <select name="' . self::TO . "\" required><option value=\"\"></option>{$dates}</select></label> " . self::button(__('Move', 'wp-woo-bookings')) . '</p></form>';
        // Two steps, so that nobody cancels by accident.
        $html .= self::may(self::CANCEL, $session) ? '<details><summary>' . esc_html__('Cancel this booking', 'wp-woo-bookings') . "</summary>{$head}<p>" . esc_html__('Your places go to somebody else. We will contact you about a refund if one is due.', 'wp-woo-bookings') . '</p><p>' . self::button(__('Yes, cancel it', 'wp-woo-bookings')) . '</p></form></details>' : '';

        /* translators: %s: a date and time */
        return $html === '' ? '' : '<h2>' . esc_html(sprintf(__('Change your booking of %s', 'wp-woo-bookings'), Words::when($session))) . "</h2>{$html}";
    }

    /** @return array<int, Session> the other dates of the same product with enough places, for the same price, by id */
    private static function others(\WC_Order $order, int $item, Session $session): array
    {
        $others = array_values(array_filter(Timetable::between(time(), time() + self::AHEAD, $session->product), static fn(Session $other): bool => $other->id !== $session->id && $other->start() > time()));
        $left = Ledger::all($others);
        $seats = Ledger::line($item);
        $kind = Orders::kind($order, $item);
        $price = Prices::of($session)[$kind]->price ?? null;
        $prices = Prices::all($others);
        $dates = [];
        foreach ($others as $other) {
            if ($price !== null && ($left[$other->id]->left ?? 0) >= $seats && ($prices[$other->id][$kind]->price ?? null) === $price) {
                $dates[$other->id] = $other;
            }
        }

        return $dates;
    }

    /** @param array<int, Session> $sessions */
    private static function dates(array $sessions): string
    {
        $rooms = Timetable::rooms();
        $html = '';
        foreach ($sessions as $session) {
            $room = $rooms[$session->room] ?? null;
            $html .= "<option value=\"{$session->id}\">" . esc_html(Words::at($session, $room) . ($room === null ? '' : ", {$room->name}")) . '</option>';
        }

        return $html;
    }

    private static function button(string $text): string
    {
        return '<button type="submit" class="button wp-element-button">' . esc_html($text) . '</button>';
    }
}
