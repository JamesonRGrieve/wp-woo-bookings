<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Room;
use Sessions\Seats;
use Sessions\Session;
use Sessions\Stored;

/**
 * The dates that visitors choose from, a month at a time: on the page of a product, and wherever `[sessions]` stands. Plain
 * radio buttons and links, so that it works with a keyboard, a screen reader and without any script. What it shows can be
 * out of date a moment later; `Cart` decides.
 */
final class Calendar
{
    private const SHORTCODE = 'sessions';
    private const STYLE = 'sessions';

    /** In the address of the page, such as 2100-01. */
    private const MONTH = 'sessions_month';

    public static function register(): void
    {
        add_shortcode(self::SHORTCODE, self::show(...));
        // Before WooCommerce shows its own form, at 30.
        add_action('woocommerce_simple_add_to_cart', self::onProduct(...), 5, 0);
        add_filter('woocommerce_product_supports', self::supports(...), 10, 3);
        add_filter('woocommerce_product_add_to_cart_url', self::link(...), 10, 2);
        add_filter('woocommerce_product_add_to_cart_text', self::word(...), 10, 2);
    }

    /** `[sessions]` has every date, `[sessions product=12 room=3]` only those. */
    public static function show(mixed $attributes): string
    {
        $attributes = Stored::list($attributes);

        return self::page(Stored::number($attributes['product'] ?? 0), Stored::number($attributes['room'] ?? 0));
    }

    /** Instead of WooCommerce's button, which can't ask for a date. */
    public static function onProduct(): void
    {
        global $product;
        $own = $product instanceof \WC_Product && Timetable::sells($product->get_id());
        if ($own) {
            remove_action('woocommerce_simple_add_to_cart', 'woocommerce_simple_add_to_cart', 30);
            echo self::page($product->get_id(), 0); // phpcs:ignore -- escaped where it is made
        } elseif (has_action('woocommerce_simple_add_to_cart', 'woocommerce_simple_add_to_cart') === false) {
            add_action('woocommerce_simple_add_to_cart', 'woocommerce_simple_add_to_cart', 30);
        }
    }

    /** No button in a list of products that adds it at once. */
    public static function supports(mixed $supports, mixed $feature, mixed $product): bool
    {
        return $supports === true && !($feature === 'ajax_add_to_cart' && self::own($product));
    }

    public static function link(mixed $url, mixed $product): string
    {
        return $product instanceof \WC_Product && self::own($product) ? $product->get_permalink() : Stored::text($url);
    }

    public static function word(mixed $text, mixed $product): string
    {
        return self::own($product) ? __('Choose a date', 'wp-woo-bookings') : Stored::text($text);
    }

    private static function own(mixed $product): bool
    {
        return $product instanceof \WC_Product && Timetable::sells($product->get_id());
    }

    private static function page(int $product, int $room): string
    {
        self::style();
        $next = Timetable::next($product, $room, time());
        if ($next === null) {
            return '<p class="sessions-none">' . esc_html__('There are no dates at the moment.', 'wp-woo-bookings') . '</p>';
        }
        $month = self::month($next);
        $end = $month->modify('+1 month');
        $all = array_values(array_filter(Timetable::between($month->getTimestamp(), $end->getTimestamp(), $product, $room), static fn(Session $session): bool => $session->start() > time() && $session->start() >= $month->getTimestamp()));
        $products = self::products($all);
        $seats = Ledger::all($all, Cart::token());
        $rooms = Timetable::rooms();
        $lines = '';
        $open = 0;
        foreach ($all as $session) {
            if (isset($products[$session->product], $seats[$session->id])) {
                $open += $seats[$session->id]->left > 0 ? 1 : 0;
                $lines .= self::line($session, $seats[$session->id], $products[$session->product], $rooms[$session->room] ?? null, $product === 0);
            }
        }
        $before = Timetable::next($product, $room, time(), $month->getTimestamp()) !== null;
        $after = Timetable::next($product, $room, $end->getTimestamp() - 1) !== null;

        return '<form class="sessions" method="post" action="' . esc_url(home_url('/')) . '">' . self::head($month, $before, $after)
            . ($lines === '' ? '<p class="sessions-none">' . esc_html__('There are no dates in this month.', 'wp-woo-bookings') . '</p>' : "<ul class=\"sessions-dates\">{$lines}</ul>")
            . ($open === 0 ? '' : self::button()) . '</form>';
    }

    /** The one in the address, or that of the next date, so that nobody has to look for it. */
    private static function month(Session $next): \DateTimeImmutable
    {
        $asked = \DateTimeImmutable::createFromFormat('!Y-m', Stored::text($_GET[self::MONTH] ?? ''), wp_timezone());

        return $asked === false ? (new \DateTimeImmutable("@{$next->start()}"))->setTimezone(wp_timezone())->modify('first day of this month midnight') : $asked;
    }

    private static function head(\DateTimeImmutable $month, bool $before, bool $after): string
    {
        $name = esc_html((string) wp_date('F Y', $month->getTimestamp()));

        return '<div class="sessions-head">'
            . ($before ? self::turn($month->modify('-1 month'), 'prev') : '') . "<h3 aria-live=\"polite\">{$name}</h3>"
            . ($after ? self::turn($month->modify('+1 month'), 'next') : '') . '</div>';
    }

    /** @param 'next'|'prev' $rel */
    private static function turn(\DateTimeImmutable $month, string $rel): string
    {
        return '<a rel="nofollow ' . $rel . '" href="' . esc_url(add_query_arg(self::MONTH, $month->format('Y-m'))) . '">' . esc_html((string) wp_date('F', $month->getTimestamp())) . '</a>';
    }

    private static function line(Session $session, Seats $seats, \WC_Product $product, ?Room $room, bool $named): string
    {
        $left = match (true) {
            $seats->left === 0 => __('Full', 'wp-woo-bookings'),
            /* translators: %d: a number of places */
            default => sprintf(_n('%d place left', '%d places left', $seats->left, 'wp-woo-bookings'), $seats->left),
        };
        $parts = [
            'when' => esc_html(Words::when($session)),
            'what' => $named ? esc_html($product->get_name()) : '',
            'where' => $room === null ? '' : esc_html(implode(', ', array_filter([$room->name, $room->address], static fn(string $part): bool => $part !== ''))),
            'price' => wp_kses_post($product->get_price_html()),
            'left' => esc_html($left),
        ];
        $text = '';
        foreach (array_filter($parts, static fn(string $part): bool => $part !== '') as $class => $part) {
            $text .= " <span class=\"sessions-{$class}\">{$part}</span>";
        }

        return '<li' . ($seats->left === 0 ? ' class="sessions-full"' : '') . '><label><input type="radio" required name="' . Cart::SESSION . '" value="' . $session->id . '"' . ($seats->left === 0 ? ' disabled' : '') . ">{$text}</label></li>";
    }

    private static function button(): string
    {
        return '<p class="sessions-order"><label>' . esc_html__('Places', 'wp-woo-bookings') . ' <input type="number" name="' . Cart::SEATS . '" value="1" min="1" required></label> '
            . '<button type="submit" class="button wp-element-button">' . esc_html__('Add to cart', 'wp-woo-bookings') . '</button></p>';
    }

    /**
     * @param list<Session> $sessions
     *
     * @return array<int, \WC_Product> what can be bought now, by its id
     */
    private static function products(array $sessions): array
    {
        $products = [];
        foreach (array_unique(array_map(static fn(Session $session): int => $session->product, $sessions)) as $id) {
            $product = wc_get_product($id);
            if ($product instanceof \WC_Product && $product->is_purchasable() && $product->is_in_stock() && $product->get_status() === 'publish') {
                $products[$id] = $product;
            }
        }

        return $products;
    }

    private static function style(): void
    {
        $plugin = dirname(__DIR__, 2);
        wp_enqueue_style(self::STYLE, plugins_url('assets/css/sessions.css', "{$plugin}/wp-woo-bookings.php"), [], (string) filemtime("{$plugin}/assets/css/sessions.css"));
    }
}
