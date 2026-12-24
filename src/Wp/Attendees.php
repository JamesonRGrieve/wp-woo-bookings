<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/**
 * Who comes, apart from who pays. The buyer says so on the page after the order, and later through the link in the email:
 * that works with every checkout, needs no account, and a missing name never stops a payment.
 */
final class Attendees
{
    private const FORM = 'sessions_attendees';
    private const NOBODY = ['name' => '', 'email' => '', 'answers' => []];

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
     * @return list<array{name: string, email: string, answers: array<array-key, string>}>
     */
    public static function of(\WC_Order $order, int $session): array
    {
        $people = [];
        foreach (Orders::seats($order)[$session] ?? [] as $item => $seats) {
            $known = self::known($item);
            for ($number = 0; $number < $seats; ++$number) {
                $people[] = $known[$number] ?? self::NOBODY;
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
                    $fields .= self::person($item, $number, $known[$number] ?? self::NOBODY, $session);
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
        foreach (Orders::seats($order) as $id => $items) {
            $session = Timetable::session($id);
            if ($session === null) {
                continue;
            }
            foreach ($items as $item => $seats) {
                $known = self::known($item);
                $people = Stored::list($sent[$item] ?? null);
                for ($number = 0; $number < $seats; ++$number) {
                    if (isset($people[$number])) {
                        $person = self::read($session->product, Stored::list(wp_unslash($people[$number])), $known[$number] ?? self::NOBODY);
                        self::save($item, $number, $person);
                        Reminders::welcome($order, $session, $person, $known[$number]['email'] ?? '');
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
        echo $plain === true ? "\n{$text} " . esc_url_raw($address) . "\n" : '<p>' . esc_html($text) . ' <a href="' . esc_url($address) . '">' . esc_html__('About the attendees', 'wp-woo-bookings') . '</a></p>';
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
        foreach (array_keys(Orders::seats($order)) as $id) {
            $product = Timetable::session($id)->product ?? 0;
            foreach (self::of($order, $id) as $person) {
                if (Questions::missing($product, $person) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** An order that is over, or was never placed, brings nobody. */
    private static function comes(\WC_Order $order): bool
    {
        return !$order->has_status(['checkout-draft', 'cancelled', 'refunded', 'failed', 'trash']);
    }

    /** @return array<int, array{name: string, email: string, answers: array<array-key, string>}> by their number in the line */
    public static function known(int $item): array
    {
        $people = [];
        foreach (Tables::rows('SELECT * FROM %i WHERE item = %d', Tables::name('attendee'), $item) as $row) {
            $people[Stored::number($row['number'] ?? 0)] = ['name' => Stored::text($row['name'] ?? ''), 'email' => Stored::text($row['email'] ?? ''), 'answers' => self::answers($row['answers'] ?? '')];
        }

        return $people;
    }

    /** @return array<array-key, string> as they are stored, by their question */
    public static function answers(mixed $stored): array
    {
        return array_map(Stored::text(...), Stored::list(json_decode(Stored::text($stored), true)));
    }

    /**
     * What was sent about somebody.
     *
     * @param array<array-key, mixed> $sent
     * @param array{name: string, email: string, answers: array<array-key, string>} $known
     *
     * @return array{name: string, email: string, answers: array<array-key, string>}
     */
    private static function read(int $product, array $sent, array $known): array
    {
        return [
            'name' => mb_substr(sanitize_text_field(Stored::text($sent['name'] ?? '')), 0, 200),
            'email' => mb_substr(sanitize_email(Stored::text($sent['email'] ?? '')), 0, 200),
            'answers' => Questions::read($product, Stored::list($sent['answers'] ?? null), $known['answers']),
        ];
    }

    /** @param array{name: string, email: string, answers: array<array-key, string>} $person */
    private static function save(int $item, int $number, array $person): void
    {
        Tables::run('REPLACE INTO %i (item, number, name, email, answers) VALUES (%d, %d, %s, %s, %s)', Tables::name('attendee'), $item, $number, $person['name'], $person['email'], Stored::text(wp_json_encode($person['answers'])));
    }

    /** @param array{name: string, email: string, answers: array<array-key, string>} $person */
    private static function person(int $item, int $number, array $person, Session $session): string
    {
        $field = self::FORM . "[{$item}][{$number}]";

        /* translators: 1: a number, 2: a date and time */
        return '<fieldset><legend>' . esc_html(sprintf(__('Person %1$d, %2$s', 'wp-woo-bookings'), $number + 1, Words::when($session))) . '</legend>'
            . '<label>' . esc_html__('Name', 'wp-woo-bookings') . " <input type=\"text\" name=\"{$field}[name]\" value=\"" . esc_attr($person['name']) . '" maxlength="200" required></label> '
            . '<label>' . esc_html__('Email (optional)', 'wp-woo-bookings') . " <input type=\"email\" name=\"{$field}[email]\" value=\"" . esc_attr($person['email']) . '" maxlength="200"></label>'
            . Questions::fields($session->product, $person['answers'], "{$field}[answers]") . '</fieldset>';
    }
}
