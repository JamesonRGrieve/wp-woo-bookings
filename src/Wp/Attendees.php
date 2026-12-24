<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Stored;

/**
 * Who comes, apart from who pays. The buyer says so on the page after the order, and later through the link in the email:
 * that works with every checkout, needs no account, and a missing name never stops a payment.
 */
final class Attendees
{
    private const FORM = 'sessions_attendees';

    public static function register(): void
    {
        add_action('wp_loaded', self::take(...), 20);
        // On the page after the order, and on that of an order in somebody's account.
        add_action('woocommerce_order_details_after_order_table', self::show(...));
        add_action('woocommerce_email_after_order_table', self::remind(...), 10, 3);
        add_action('woocommerce_before_delete_order', self::forget(...));
    }

    /**
     * The people of one session, an empty name where the buyer hasn't said who comes.
     *
     * @return list<array{name: string, email: string}>
     */
    public static function of(\WC_Order $order, int $session): array
    {
        $people = [];
        foreach (Orders::seats($order)[$session] ?? [] as $item => $seats) {
            $known = self::known($item);
            for ($number = 0; $number < $seats; ++$number) {
                $people[] = $known[$number] ?? ['name' => '', 'email' => ''];
            }
        }

        return $people;
    }

    public static function show(mixed $order): void
    {
        if (!$order instanceof \WC_Order || !self::comes($order)) {
            return;
        }
        $fields = '';
        foreach (Orders::seats($order) as $id => $items) {
            $session = Timetable::session($id);
            if ($session === null || $session->end() < time()) {
                continue;
            }
            foreach ($items as $item => $seats) {
                $known = self::known($item);
                for ($number = 0; $number < $seats; ++$number) {
                    $fields .= self::person($item, $number, $known[$number] ?? ['name' => '', 'email' => ''], Words::when($session));
                }
            }
        }
        if ($fields !== '') {
            Calendar::style();
            echo '<section class="sessions-people" id="' . self::FORM . '">' . Cart::messages() . '<h2>' . esc_html__('Who comes?', 'wp-woo-bookings') . '</h2><form method="post">'
                . '<input type="hidden" name="order" value="' . $order->get_id() . '"><input type="hidden" name="key" value="' . esc_attr($order->get_order_key()) . '">'
                . $fields . '<p><button type="submit" class="button wp-element-button">' . esc_html__('Save', 'wp-woo-bookings') . '</button></p></form></section>';
        }
    }

    /** The key of the order is the permission, as it is for WooCommerce's own page after an order. */
    public static function take(): void
    {
        $sent = Stored::list($_POST[self::FORM] ?? null);
        $order = $sent === [] ? null : wc_get_order(Stored::number($_POST['order'] ?? 0));
        if (!$order instanceof \WC_Order || !self::comes($order) || !$order->key_is_valid(Stored::text(wp_unslash($_POST['key'] ?? '')))) {
            return;
        }
        foreach (Orders::seats($order) as $items) {
            foreach ($items as $item => $seats) {
                $people = Stored::list($sent[$item] ?? null);
                for ($number = 0; $number < $seats; ++$number) {
                    if (isset($people[$number])) {
                        self::save($item, $number, Stored::list(wp_unslash($people[$number])));
                    }
                }
            }
        }
        wc_add_notice(__('Thank you, we know who comes.', 'wp-woo-bookings'));
        Cart::remember();
        wp_safe_redirect($order->get_checkout_order_received_url() . '#' . self::FORM) && exit;
    }

    /** Only to the customer, and only while somebody's name is missing. */
    public static function remind(mixed $order, mixed $staff = false, mixed $plain = false): void
    {
        if (!$order instanceof \WC_Order || $staff === true || !self::comes($order) || !self::missing($order)) {
            return;
        }
        $address = $order->get_checkout_order_received_url() . '#' . self::FORM;
        $text = __('Please tell us who comes:', 'wp-woo-bookings');
        echo $plain === true ? "\n{$text} " . esc_url_raw($address) . "\n" : '<p>' . esc_html($text) . ' <a href="' . esc_url($address) . '">' . esc_html__('Names of the attendees', 'wp-woo-bookings') . '</a></p>';
    }

    public static function forget(mixed $id): void
    {
        $order = wc_get_order(Stored::number($id));
        foreach ($order instanceof \WC_Order ? array_keys($order->get_items()) : [] as $item) {
            self::forgetLine((int) $item);
        }
    }

    public static function forgetLine(int $item): void
    {
        Tables::run('DELETE FROM %i WHERE item = %d', Tables::name('attendee'), $item);
    }

    /**
     * Some of the people of a line go to another one. In both they are counted from 0 again.
     *
     * @param list<int> $numbers
     */
    public static function part(int $from, int $to, array $numbers, int $seats): void
    {
        $known = self::known($from);
        self::forgetLine($from);
        $next = [$from => 0, $to => 0];
        for ($number = 0; $number < $seats; ++$number) {
            $line = in_array($number, $numbers, true) ? $to : $from;
            if (isset($known[$number])) {
                self::save($line, $next[$line], $known[$number]);
            }
            ++$next[$line];
        }
    }

    private static function missing(\WC_Order $order): bool
    {
        foreach (array_keys(Orders::seats($order)) as $session) {
            if (in_array('', array_column(self::of($order, $session), 'name'), true)) {
                return true;
            }
        }

        return false;
    }

    /** An order that is over, or was never placed, brings nobody. */
    private static function comes(\WC_Order $order): bool
    {
        return !$order->has_status(['checkout-draft', 'cancelled', 'refunded', 'failed', 'trash']);
    }

    /** @return array<int, array{name: string, email: string}> by their number in the line */
    public static function known(int $item): array
    {
        $people = [];
        foreach (Tables::rows('SELECT * FROM %i WHERE item = %d', Tables::name('attendee'), $item) as $row) {
            $people[Stored::number($row['number'] ?? 0)] = ['name' => Stored::text($row['name'] ?? ''), 'email' => Stored::text($row['email'] ?? '')];
        }

        return $people;
    }

    /** @param array<array-key, mixed> $person */
    private static function save(int $item, int $number, array $person): void
    {
        $name = mb_substr(sanitize_text_field(Stored::text($person['name'] ?? '')), 0, 200);
        $email = mb_substr(sanitize_email(Stored::text($person['email'] ?? '')), 0, 200);
        Tables::run('REPLACE INTO %i (item, number, name, email) VALUES (%d, %d, %s, %s)', Tables::name('attendee'), $item, $number, $name, $email);
    }

    /** @param array{name: string, email: string} $person */
    private static function person(int $item, int $number, array $person, string $when): string
    {
        $field = self::FORM . "[{$item}][{$number}]";

        /* translators: 1: a number, 2: a date and time */
        return '<fieldset><legend>' . esc_html(sprintf(__('Person %1$d, %2$s', 'wp-woo-bookings'), $number + 1, $when)) . '</legend>'
            . '<label>' . esc_html__('Name', 'wp-woo-bookings') . " <input type=\"text\" name=\"{$field}[name]\" value=\"" . esc_attr($person['name']) . '" maxlength="200" required></label> '
            . '<label>' . esc_html__('Email (optional)', 'wp-woo-bookings') . " <input type=\"email\" name=\"{$field}[email]\" value=\"" . esc_attr($person['email']) . '" maxlength="200"></label></fieldset>';
    }
}
