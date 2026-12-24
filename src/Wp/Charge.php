<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/**
 * Moving a booking that costs something: a small order of its own. It holds the places on the new date while the customer
 * pays, and the booking moves when that is done. Until then, and when it is never paid, nothing changes.
 */
final class Charge
{
    /** On the line that is to be moved, the order that waits for the money. */
    public const OPEN = '_sessions_move_open';

    private const ORDER = '_sessions_move_order';
    private const LINE = '_sessions_move_line';
    private const FROM = '_sessions_move_from';
    private const TO = '_sessions_move_to';
    private const PEOPLE = '_sessions_move_people';
    private const DONE = '_sessions_move_done';

    public static function register(): void
    {
        add_action('woocommerce_before_pay_action', self::again(...));
        // After the seats of a cancelled order were given back.
        add_action('woocommerce_order_status_changed', self::paid(...), 20, 4);
    }

    /**
     * @param list<int> $people who moves, by their numbers in the line
     *
     * @return string where to pay, or nothing when there are not enough places
     */
    public static function ask(\WC_Order $order, \WC_Order_Item_Product $item, Session $from, Session $to, float $due, array $people): string
    {
        $extra = new \WC_Order();
        $extra->set_created_via('sessions');
        $extra->set_currency($order->get_currency());
        $extra->set_customer_id($order->get_customer_id());
        $extra->set_address($order->get_address(), 'billing');
        foreach ([self::ORDER => $order->get_id(), self::LINE => $item->get_id(), self::FROM => $from->id, self::TO => $to->id, self::PEOPLE => implode(',', $people)] as $name => $value) {
            $extra->update_meta_data($name, (string) $value);
        }
        $product = wc_get_product($to->product);
        $fee = new \WC_Order_Item_Fee();
        /* translators: 1: name of a course and number of places, 2: number of an order, 3: a date and time */
        $fee->set_name(sprintf(__('Moving %1$s of order %2$s to %3$s', 'wp-woo-bookings'), $item->get_name() . ' × ' . count($people), $order->get_order_number(), Words::when($to)));
        if ($product instanceof \WC_Product) {
            $fee->set_tax_status($product->get_tax_status());
            $fee->set_tax_class($product->get_tax_class());
            $fee->set_total((string) wc_get_price_excluding_tax($product, ['qty' => 1, 'price' => $due]));
        }
        $extra->add_item($fee);
        $extra->calculate_totals();
        if (!self::keep($extra, $to)) {
            $extra->delete(true);

            return '';
        }
        $item->update_meta_data(self::OPEN, (string) $extra->get_id());
        $item->save();

        return $extra->get_checkout_payment_url();
    }

    /** Somebody who chooses again, or cancels, no longer wants what they didn't pay. */
    public static function forget(\WC_Order_Item_Product $item): void
    {
        $extra = wc_get_order(Stored::number($item->get_meta(self::OPEN)));
        if ($extra instanceof \WC_Order && $extra->has_status(['pending', 'failed'])) {
            $extra->update_status('cancelled', __('The customer chose something else.', 'wp-woo-bookings'));
        }
    }

    /** The last moment before the payment: the places may be gone, or the booking may have changed since. */
    public static function again(mixed $extra): void
    {
        if (!$extra instanceof \WC_Order || $extra->get_meta(self::TO) === '') {
            return;
        }
        $to = self::to($extra);
        if (self::item($extra) === null || $to === null || $to->start() <= time() || !self::keep($extra, $to)) {
            wc_add_notice(__('Your booking can no longer be moved to that date. Nothing was charged, and your booking stays as it is.', 'wp-woo-bookings'), 'error');
        }
    }

    public static function paid(mixed $id, mixed $before, mixed $now, mixed $extra): void
    {
        if (!$extra instanceof \WC_Order || $extra->get_meta(self::TO) === '' || $extra->get_meta(self::DONE) !== '' || !Orders::books($extra)) {
            return;
        }
        $extra->update_meta_data(self::DONE, 'yes'); // an order can be paid, and then be completed
        $extra->save_meta_data();
        $order = self::order($extra);
        $item = self::item($extra);
        $from = Timetable::session(Stored::number($extra->get_meta(self::FROM)));
        $to = self::to($extra);
        /* translators: 1: number of an order, 2: number of another order */
        $history = sprintf(__('Order %1$s was moved by the customer, who paid order %2$s for it.', 'wp-woo-bookings'), $order?->get_order_number() ?? '', $extra->get_order_number());
        $text = '';
        if ($order !== null && $item !== null && $from !== null && $to !== null) {
            $part = Split::off($order, $item, self::people($extra));
            $text = $part === null ? '' : Orders::move($part, $from, $to, $history, self::owner($extra));
        }
        if ($order !== null && $text !== '') {
            Changes::tell($order, $text, __('A customer moved a booking', 'wp-woo-bookings'), $history);

            return;
        }
        /* translators: %s: number of an order */
        $text = sprintf(__('Order %s was paid to move a booking, but it could not be moved. Offer the customer another date or a refund.', 'wp-woo-bookings'), $extra->get_order_number());
        $extra->add_order_note($text);
        wp_mail(Stored::text(get_option('admin_email')), __('A booking that was paid for, but not moved', 'wp-woo-bookings'), $text . "\n\n" . $extra->get_edit_order_url());
    }

    /** Holds the places on the new date for as long as the payment may take. */
    private static function keep(\WC_Order $extra, Session $to): bool
    {
        $seconds = Cart::patience(true);
        $held = Orders::try(static fn(): bool => Ledger::hold(self::owner($extra), $to->id, count(self::people($extra)), $seconds, $extra->get_id()) === null);
        if ($held) {
            as_schedule_single_action(time() + $seconds + 1, Orders::LATE, [$extra->get_id()], 'sessions');
        }

        return $held;
    }

    /** @return non-empty-list<int> who moves, by their numbers in the line */
    private static function people(\WC_Order $extra): array
    {
        return array_map(Stored::number(...), explode(',', Stored::text($extra->get_meta(self::PEOPLE))));
    }

    private static function owner(\WC_Order $extra): string
    {
        return 'order-' . $extra->get_id();
    }

    private static function to(\WC_Order $extra): ?Session
    {
        return Timetable::session(Stored::number($extra->get_meta(self::TO)));
    }

    private static function order(\WC_Order $extra): ?\WC_Order
    {
        $order = wc_get_order(Stored::number($extra->get_meta(self::ORDER)));

        return $order instanceof \WC_Order ? $order : null;
    }

    /** The line to move, as long as it is still booked for the date it was then, and has these people. */
    private static function item(\WC_Order $extra): ?\WC_Order_Item_Product
    {
        $item = self::order($extra)?->get_item(Stored::number($extra->get_meta(self::LINE)));
        $same = $item instanceof \WC_Order_Item_Product && Stored::text($item->get_meta(Orders::SESSION)) === Stored::text($extra->get_meta(self::FROM));

        return $same && Ledger::line($item->get_id()) > max(self::people($extra)) ? $item : null;
    }
}
