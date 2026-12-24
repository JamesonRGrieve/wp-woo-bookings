<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/** Seats in a cart. A line knows its session, and its quantity is the number of seats. */
final class Cart
{
    /** Both in the form that a visitor sends and in the line of the cart. */
    public const SESSION = 'sessions_session';
    public const SEATS = 'sessions_seats';

    /** In the form the seats of each kind, by session; in the line of the cart the kind it is for. */
    public const KINDS = 'sessions_kinds';
    public const KIND = 'sessions_kind';

    /** What the link to a private session knows. */
    public const SECRET = 'sessions_key';

    /** In the session of WooCommerce, which keeps it when a visitor signs in; its own number changes then. */
    private const TOKEN = 'sessions_cart';

    public static function register(): void
    {
        add_action('wp_loaded', self::take(...), 20);
        add_filter('woocommerce_add_to_cart_validation', self::onlyWithASession(...), 10, 4);
        add_action('woocommerce_remove_cart_item', self::remove(...), 10, 2);
        add_action('woocommerce_before_cart_emptied', self::removeAll(...), 10, 0);
        add_action('woocommerce_cart_item_restored', self::check(...), 10, 0);
        add_action('woocommerce_check_cart_items', self::check(...), 10, 0);
        add_action('woocommerce_before_calculate_totals', self::price(...));
        add_filter('woocommerce_get_item_data', self::describe(...), 10, 2);
    }

    /** How long seats stay in a cart, and with an order that isn't paid, in seconds. */
    public static function patience(bool $ordered): int
    {
        return $ordered
            ? max(60, Stored::number(apply_filters('sessions_order_seconds', 3600)))
            : max(60, Stored::number(apply_filters('sessions_cart_seconds', 900)));
    }

    /** Whose seats are whose. Empty when nobody is shopping, such as in a background task. */
    public static function token(): string
    {
        $session = self::session();
        if ($session === null) {
            return '';
        }
        $token = Stored::text($session->get(self::TOKEN));
        if ($token === '') {
            $token = wp_generate_password(32, false);
            $session->set(self::TOKEN, $token);
        }

        return $token;
    }

    /** Puts the session in the cart that a visitor chose, and shows the cart; or the dates again, with the reason why not. */
    public static function take(): void
    {
        $id = Stored::number($_POST[self::SESSION] ?? 0);
        $cart = self::current();
        if ($id === 0 || $cart === null) {
            return;
        }
        $kinds = Stored::list(Stored::list($_POST[self::KINDS] ?? null)[$id] ?? null);
        $seats = $kinds === [] ? [max(1, Stored::number($_POST[self::SEATS] ?? 1))] : array_filter(array_map(Stored::number(...), $kinds));
        $secret = Timetable::session($id)->secret ?? '';
        $may = $secret === '' || hash_equals($secret, Stored::text(wp_unslash($_POST[self::SECRET] ?? '')));
        if (!$may) {
            wc_add_notice(__('This date can only be booked with the link to it.', 'wp-woo-bookings'), 'error');
        }
        $added = $may && self::add($cart, $id, $seats);
        self::remember();
        $back = wp_get_referer();
        wp_safe_redirect($added || $back === false ? wc_get_cart_url() : $back) && exit;
    }

    /** WooCommerce forgets what it told a new visitor on the way to the next page, unless there is something in the cart. */
    public static function remember(): void
    {
        $session = self::session();
        if ($session instanceof \WC_Session_Handler && !$session->has_session()) {
            $session->set_customer_session_cookie(true);
        }
    }

    /** What WooCommerce has to tell, for pages where the theme doesn't show it. It doesn't have this while a page is saved. */
    public static function messages(): string
    {
        return function_exists('wc_print_notices') ? Stored::text(wc_print_notices(true)) : '';
    }

    /** Without a session, it would be a seat at no time in no place. */
    public static function onlyWithASession(mixed $allowed, mixed $product, mixed $quantity = 1, mixed $variation = 0): bool
    {
        if (!Timetable::sells(Stored::number($product)) && !Timetable::sells(Stored::number($variation))) {
            return $allowed === true;
        }
        wc_add_notice(__('Please choose a date first.', 'wp-woo-bookings'), 'error');

        return false;
    }

    public static function remove(mixed $key, mixed $cart): void
    {
        foreach ($cart instanceof \WC_Cart ? self::lines($cart) : [] as $id => $lines) {
            $seats = $lines[Stored::text($key)] ?? 0;
            if ($seats > 0) {
                self::keep($id, array_sum($lines) - $seats);
            }
        }
    }

    /** Also when an order is placed: its seats wait for the payment, and the next cart is somebody else to the ledger. */
    public static function removeAll(): void
    {
        $cart = self::current();
        foreach (array_keys($cart === null ? [] : self::lines($cart)) as $id) {
            Ledger::release(self::token(), $id);
        }
        self::session()?->set(self::TOKEN, null);
    }

    /**
     * Before the cart is shown and before it is ordered: seats whose time ran out are held again. What somebody else has by
     * now leaves the cart, and so does a session that has begun or is gone.
     */
    public static function check(): void
    {
        $cart = self::current();
        if ($cart === null) {
            return;
        }
        foreach (self::lines($cart) as $id => $lines) {
            $wanted = array_sum($lines);
            $session = Timetable::session($id);
            $offered = $session !== null && array_diff(self::kinds($cart, array_keys($lines)), array_keys(Prices::of($session))) === [];
            $left = $session !== null && $offered && self::open($session) && self::sold($cart, array_keys($lines)) === [$session->product] ? self::reserve($id, $wanted) : 0;
            if ($left >= $wanted) {
                continue;
            }
            $rest = $left;
            foreach ($lines as $key => $seats) {
                $cart->set_quantity($key, min($seats, $rest), false);
                $rest -= min($seats, $rest);
            }
            self::keep($id, $left);
            wc_add_notice($session === null || !$offered
                ? __('A date in your cart is no longer offered, so we took it out.', 'wp-woo-bookings')
                /* translators: %s: a date and time */
                : sprintf(__('There are not enough places left on %s, so we changed your cart.', 'wp-woo-bookings'), esc_html(Words::when($session))), 'error');
        }
    }

    /**
     * What the cart and the checkout say below the product.
     *
     * @return array<array-key, mixed>
     */
    public static function describe(mixed $data, mixed $line): array
    {
        $id = self::of($line);
        $session = $id === 0 ? null : Timetable::session($id);

        return [...Stored::list($data), ...($session === null ? [] : [...Words::describe($session), ...Words::whom(Prices::of($session)[self::kind($line)] ?? null), ...(Requests::asks($session->product) ? [['key' => __('Confirmation', 'wp-woo-bookings'), 'value' => Requests::text()]] : [])])];
    }

    /** A seat costs what its kind, its room and its session say. */
    public static function price(mixed $cart): void
    {
        foreach ($cart instanceof \WC_Cart ? array_map(Stored::list(...), $cart->get_cart()) : [] as $line) {
            $session = Timetable::session(self::of($line));
            $price = $session === null ? null : Prices::of($session)[self::kind($line)]->price ?? null;
            if ($price !== null) {
                self::charge($line['data'] ?? null, $price);
            }
        }
    }

    /** Not when it is the same, so that a discount by another plugin isn't counted twice. */
    private static function charge(mixed $product, string $price): void
    {
        if ($product instanceof \WC_Product && $price !== Prices::plain($product->get_price())) {
            $product->set_price($price);
        }
    }

    /** Who the seats of a line are for; 0 for anybody. */
    public static function kind(mixed $line): int
    {
        return Stored::number(Stored::list($line)[self::KIND] ?? 0);
    }

    /** The session of a line; 0 for any other product. */
    public static function of(mixed $line): int
    {
        return Stored::number(Stored::list($line)[self::SESSION] ?? 0);
    }

    /** @return array<int, non-empty-array<string, int>> the seats of each line, by session and by the key of the line */
    private static function lines(\WC_Cart $cart): array
    {
        $lines = [];
        foreach (array_map(Stored::list(...), $cart->get_cart()) as $key => $line) {
            if (self::of($line) > 0) {
                $lines[self::of($line)][(string) $key] = Stored::number($line['quantity'] ?? 0);
            }
        }

        return $lines;
    }

    /**
     * @param list<string> $keys
     *
     * @return list<int> the products of these lines
     */
    private static function sold(\WC_Cart $cart, array $keys): array
    {
        $lines = $cart->get_cart();

        return array_values(array_unique(array_map(static fn(string $key): int => Stored::number(Stored::list($lines[$key] ?? [])['product_id'] ?? 0), $keys)));
    }

    /**
     * @param list<string> $keys
     *
     * @return list<int> who these lines are for
     */
    private static function kinds(\WC_Cart $cart, array $keys): array
    {
        $lines = $cart->get_cart();

        return array_map(static fn(string $key): int => self::kind($lines[$key] ?? null), $keys);
    }

    /** WooCommerce has neither in a background task, whatever its own types say. */
    private static function current(): ?\WC_Cart
    {
        /** @var ?\WC_Cart $cart */
        $cart = WC()->cart;

        return $cart;
    }

    private static function session(): ?\WC_Session
    {
        /** @var ?\WC_Session $session */
        $session = WC()->session;

        return $session;
    }

    private static function open(Session $session): bool
    {
        return Rules::open($session);
    }

    /** @param array<array-key, int> $wanted the seats of each kind */
    private static function add(\WC_Cart $cart, int $id, array $wanted): bool
    {
        $session = Timetable::session($id);
        if ($session === null || !self::open($session)) {
            wc_add_notice(__('This date can no longer be booked.', 'wp-woo-bookings'), 'error');

            return false;
        }
        $seats = array_sum($wanted);
        if ($seats === 0 || array_diff_key($wanted, Prices::of($session)) !== []) {
            wc_add_notice(__('Please say how many places you want, and for whom.', 'wp-woo-bookings'), 'error');

            return false;
        }
        $before = array_sum(self::lines($cart)[$id] ?? []);
        $left = self::reserve($id, $before + $seats);
        if ($left < $before + $seats) {
            wc_add_notice($left === 0
                /* translators: %s: a date and time */
                ? sprintf(__('%s is full.', 'wp-woo-bookings'), esc_html(Words::when($session)))
                /* translators: 1: a number of places, 2: a date and time */
                : sprintf(_n('There is only %1$d place left on %2$s.', 'There are only %1$d places left on %2$s.', $left, 'wp-woo-bookings'), $left, esc_html(Words::when($session))), 'error');

            return false;
        }
        foreach ($wanted as $kind => $places) {
            if ($cart->add_to_cart($session->product, $places, 0, [], [self::SESSION => $id] + ($kind === 0 ? [] : [self::KIND => $kind])) === false) {
                self::keep($id, array_sum(self::lines($cart)[$id] ?? [])); // WooCommerce has said why

                return false;
            }
        }

        return true;
    }

    /**
     * Looking at a cart doesn't make it last longer, or one visitor could keep seats from everybody.
     *
     * @return int the seats that this cart can have, at most what it wants
     */
    private static function reserve(int $id, int $seats): int
    {
        if (Ledger::held(self::token(), $id) === $seats) {
            return $seats;
        }
        try {
            return Ledger::hold(self::token(), $id, $seats, self::patience(false))->left ?? $seats;
        } catch (\RuntimeException) {
            return 0; // better no seat than one that isn't there
        }
    }

    private static function keep(int $id, int $seats): void
    {
        if ($seats > 0) {
            self::reserve($id, $seats);
        } else {
            Ledger::release(self::token(), $id);
        }
    }
}
