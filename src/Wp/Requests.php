<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/**
 * A product that staff confirm first. Its order has its seats at once and nothing is paid. When staff say yes, the customer
 * gets a link to pay and some time to do so; when they say no, the order is cancelled and the seats are for sale again.
 */
final class Requests
{
    private const ACTION = 'sessions_answer';

    /** On a product. */
    private const ASKS = '_sessions_asks';

    /** On an order: nobody has answered yet. */
    private const WAITS = '_sessions_waits';

    /** On an order that staff confirmed: until when it can be paid. */
    private const UNTIL = '_sessions_pay_until';

    public static function register(): void
    {
        Screen::answer(self::ACTION, self::answer(...));
        add_filter('woocommerce_cart_needs_payment', self::cart(...), 10, 2);
        // As early as each checkout allows: the block checkout soon asks how the order will be paid.
        add_action('woocommerce_checkout_order_created', self::mark(...), 15);
        add_action('woocommerce_store_api_checkout_update_order_meta', self::mark(...));
        add_filter('woocommerce_order_needs_payment', self::needs(...), 10, 2);
        // An order without a payment counts as paid for WooCommerce. This one isn't: it waits.
        add_filter('woocommerce_valid_order_statuses_for_payment_complete', self::payable(...), 10, 2);
        add_action('woocommerce_payment_complete_order_status_pending', self::placed(...));
        add_filter('woocommerce_cancel_unpaid_order', self::late(...), 10, 2);
        add_action('woocommerce_order_details_before_order_table', self::say(...));
        add_action('woocommerce_email_before_order_table', self::mail(...), 10, 3);
    }

    public static function asks(int $product): bool
    {
        return get_post_meta($product, self::ASKS, true) === 'yes';
    }

    public static function set(int $product, bool $asks): void
    {
        update_post_meta($product, self::ASKS, $asks ? 'yes' : 'no');
    }

    public static function waits(\WC_Order $order): bool
    {
        return $order->get_meta(self::WAITS) === 'yes' && $order->has_status(['checkout-draft', 'pending', 'failed', 'on-hold']);
    }

    /** Whether staff confirmed it and it isn't paid yet. It keeps its seats meanwhile. */
    public static function confirmed(\WC_Order $order): bool
    {
        return self::until($order) > 0 && $order->has_status(['pending', 'failed']);
    }

    /** Whether there is still time to pay it. */
    public static function patient(\WC_Order $order): bool
    {
        return self::confirmed($order) && self::until($order) > time();
    }

    private static function until(\WC_Order $order): int
    {
        return Stored::number($order->get_meta(self::UNTIL));
    }

    /** One such product is enough: an order is paid as a whole. */
    public static function cart(mixed $needs, mixed $cart): bool
    {
        $asks = array_filter($cart instanceof \WC_Cart ? $cart->get_cart() : [], static fn(mixed $line): bool => self::session(Cart::of($line)));

        return $needs === true && $asks === [];
    }

    /** Orders that were tried before may have had something else in them. */
    public static function mark(mixed $order): void
    {
        if ($order instanceof \WC_Order) {
            $asks = array_filter(array_keys(Orders::seats($order)), self::session(...));
            $order->update_meta_data(self::WAITS, $asks === [] ? 'no' : 'yes');
            $order->save_meta_data();
        }
    }

    private static function session(int $id): bool
    {
        $session = $id === 0 ? null : Timetable::session($id);

        return $session !== null && self::asks($session->product);
    }

    public static function needs(mixed $needs, mixed $order): bool
    {
        return $needs === true && !($order instanceof \WC_Order && self::waits($order));
    }

    /** @return array<array-key, mixed> the states in which an order can become a paid one */
    public static function payable(mixed $states, mixed $order): array
    {
        return $order instanceof \WC_Order && self::waits($order) ? [] : Stored::list($states);
    }

    public static function placed(mixed $id): void
    {
        $order = wc_get_order(Stored::number($id));
        if ($order instanceof \WC_Order && self::waits($order)) {
            $order->update_status('on-hold', __('Staff have to confirm this booking. Nothing was paid.', 'wp-woo-bookings'));
        }
    }

    /** WooCommerce cancels unpaid orders after an hour, and that is too soon for somebody who has to read an email first. */
    public static function late(mixed $cancel, mixed $order): bool
    {
        return $cancel === true && !($order instanceof \WC_Order && self::patient($order));
    }

    public static function say(mixed $order): void
    {
        if ($order instanceof \WC_Order && self::waits($order)) {
            echo '<p class="sessions-waits">' . esc_html(self::text()) . '</p>';
        }
    }

    public static function mail(mixed $order, mixed $staff = false, mixed $plain = false): void
    {
        if (!$order instanceof \WC_Order || !self::waits($order)) {
            return;
        }
        $text = $staff === true ? __('This booking waits for you. Confirm or decline it here:', 'wp-woo-bookings') : self::text();
        $address = $staff === true ? Screen::address(['session' => (int) array_key_first(Orders::seats($order))]) : '';
        echo $plain === true
            ? trim("{$text} " . esc_url_raw($address)) . "\n\n"
            : '<p>' . esc_html($text) . ($address === '' ? '' : ' <a href="' . esc_url($address) . '">' . esc_html__('Bookings', 'wp-woo-bookings') . '</a>') . '</p>';
    }

    /** What a customer reads, in the cart too. */
    public static function text(): string
    {
        return __('We confirm this booking first. Your places are kept, and you pay after that.', 'wp-woo-bookings');
    }

    /** For the page of a session, when somebody waits. */
    public static function form(Session $session): string
    {
        $orders = '';
        foreach (array_keys(Ledger::orders($session->id)) as $number) {
            $order = wc_get_order($number);
            if ($order instanceof \WC_Order && self::waits($order)) {
                $orders .= "<option value=\"{$number}\">" . esc_html("{$order->get_order_number()}, {$order->get_formatted_billing_full_name()}") . '</option>';
            }
        }

        return $orders === '' ? '' : '<h2>' . esc_html__('Waiting for your answer', 'wp-woo-bookings') . '</h2><p>'
            . esc_html__('When you confirm, the customer gets an email with a link to pay. When you decline, the order is cancelled and its seats are for sale again.', 'wp-woo-bookings') . '</p>'
            . Screen::form(self::ACTION, ['session' => $session->id], [
                __('Order', 'wp-woo-bookings') => "<select name=\"order\" required>{$orders}</select>",
                __('Answer', 'wp-woo-bookings') => '<select name="answer" required><option value=""></option><option value="yes">' . esc_html__('Confirm', 'wp-woo-bookings') . '</option><option value="no">' . esc_html__('Decline', 'wp-woo-bookings') . '</option></select>',
            ]);
    }

    /** @return array<string, int|string> */
    private static function answer(): array
    {
        $session = Stored::number($_POST['session'] ?? 0);
        $order = wc_get_order(Stored::number($_POST['order'] ?? 0));
        $answer = Screen::sent('answer');
        if (!$order instanceof \WC_Order || !self::waits($order) || !isset(Orders::seats($order)[$session]) || !in_array($answer, ['yes', 'no'], true)) {
            return ['session' => $session, 'result' => 'wrong'];
        }
        $order->update_meta_data(self::WAITS, 'no');
        $order->save_meta_data();
        /* translators: %s: number of an order */
        History::note($session, sprintf($answer === 'yes' ? __('Order %s was confirmed.', 'wp-woo-bookings') : __('Order %s was declined.', 'wp-woo-bookings'), $order->get_order_number()));
        if ($answer === 'yes') {
            self::confirm($order);
        } else {
            $order->add_order_note(__('We are sorry, we cannot confirm your booking. Nothing was charged.', 'wp-woo-bookings'), 1, true);
            $order->update_status('cancelled');
        }

        return ['session' => $session, 'result' => 'saved'];
    }

    private static function confirm(\WC_Order $order): void
    {
        if ((float) $order->get_total() <= 0.0) {
            $order->payment_complete();

            return;
        }
        $until = time() + max(3600, Stored::number(apply_filters('sessions_confirmed_seconds', 172800)));
        $order->update_meta_data(self::UNTIL, (string) $until);
        $order->update_status('pending', __('Confirmed by staff, waiting for the payment.', 'wp-woo-bookings'));
        as_schedule_single_action($until + 1, Orders::LATE, [$order->get_id()], 'sessions');
        WC()->mailer()->customer_invoice($order); // has the link to pay
    }
}
