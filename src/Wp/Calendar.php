<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Kind;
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
        add_filter('woocommerce_get_price_html', self::lowest(...), 10, 2);
        add_filter('wp_robots', self::robots(...));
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
            echo self::page($product->get_id(), 0);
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

    /** Where the product stands without a date: what the cheapest kind costs. The shop owner's own list keeps the price they typed. */
    public static function lowest(mixed $html, mixed $product): string
    {
        if (!$product instanceof \WC_Product || is_admin()) {
            return Stored::text($html);
        }
        $kinds = Prices::kinds($product->get_id());

        return $kinds === [] ? Stored::text($html) : self::price($product, $kinds, '');
    }

    private static function own(mixed $product): bool
    {
        return $product instanceof \WC_Product && Timetable::sells($product->get_id());
    }

    /**
     * Search engines don't list the link to a private session.
     *
     * @return array<array-key, mixed>
     */
    public static function robots(mixed $rules): array
    {
        return (isset($_GET[Cart::SECRET]) ? ['noindex' => true] : []) + Stored::list($rules);
    }

    /** The address that shows a private session, and nothing else. */
    public static function address(Session $session): string
    {
        return add_query_arg(Cart::SECRET, $session->secret, (string) get_permalink($session->product));
    }

    /** The page where a session can be chosen, whether it is private or not. */
    public static function date(Session $session): string
    {
        return $session->secret === ''
            ? add_query_arg(self::MONTH, (string) wp_date('Y-m', $session->start()), (string) get_permalink($session->product))
            : self::address($session);
    }

    private static function page(int $product, int $room): string
    {
        self::style();
        $only = Timetable::behind(Stored::text(wp_unslash($_GET[Cart::SECRET] ?? '')));
        if ($only !== null && in_array($product, [0, $only->product], true) && in_array($room, [0, $only->room], true)) {
            return self::form([$only], $product === 0, '', __('This date can no longer be booked.', 'wp-woo-bookings'));
        }
        [$from, $until] = [Rules::from(), Rules::until()];
        $next = Timetable::next($product, $room, $from, $until);
        if ($next === null) {
            return Cart::messages() . '<p class="sessions-none">' . esc_html__('There are no dates at the moment.', 'wp-woo-bookings') . '</p>';
        }
        $month = self::month($next);
        $end = $month->modify('+1 month');
        $all = array_values(array_filter(Timetable::between($month->getTimestamp(), $end->getTimestamp(), $product, $room), static fn(Session $session): bool => $session->secret === '' && $session->start() >= $month->getTimestamp()));
        $before = Timetable::next($product, $room, $from, $until === 0 ? $month->getTimestamp() : min($until, $month->getTimestamp())) !== null;
        $after = Timetable::next($product, $room, max($from, $end->getTimestamp() - 1), $until) !== null;

        return self::form($all, $product === 0, self::head($month, $before, $after), __('There are no dates in this month.', 'wp-woo-bookings'));
    }

    /**
     * @param list<Session> $sessions
     * @param bool $named with the name of each product
     * @param string $none what to say when none of them can be booked
     */
    private static function form(array $sessions, bool $named, string $head, string $none): string
    {
        $all = array_values(array_filter($sessions, Rules::open(...)));
        $products = self::products($all);
        $usual = array_map(static fn(\WC_Product $product): string => $product->get_price_html(), $products); // once, because it asks the database
        $seats = Ledger::all($all, Cart::token());
        $rooms = Timetable::rooms();
        $prices = Prices::all($all);
        $places = false;
        $lines = '';
        $open = count(array_filter($all, static fn(Session $session): bool => ($prices[$session->id] ?? []) !== [] && isset($products[$session->product]) && ($seats[$session->id]->left ?? 0) > 0));
        $full = [];
        foreach ($all as $session) {
            $kinds = $prices[$session->id] ?? [];
            if ($kinds !== [] && isset($products[$session->product], $seats[$session->id])) {
                $places = $places || isset($kinds[0]);
                if ($seats[$session->id]->left === 0) {
                    $full[$session->id] = Words::at($session, $rooms[$session->room] ?? null) . ($named ? ', ' . $products[$session->product]->get_name() : '');
                }
                $lines .= self::line($session, $seats[$session->id], $products[$session->product], $rooms[$session->room] ?? null, $kinds, $named, $usual[$session->product] ?? '', $open === 1);
            }
        }
        $secret = $head === '' ? $sessions[0]->secret ?? '' : '';

        return Cart::messages() . '<form class="sessions" method="post" action="' . esc_url(home_url('/')) . '">' . $head
            . ($secret === '' ? '' : '<input type="hidden" name="' . Cart::SECRET . '" value="' . esc_attr($secret) . '">')
            . ($lines === '' ? '<p class="sessions-none">' . esc_html($none) . '</p>' : "<ul class=\"sessions-dates\">{$lines}</ul>")
            . ($open === 0 ? '' : self::button($places)) . '</form>' . Waiting::form($full, $secret);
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

    /**
     * @param non-empty-array<int, Kind> $kinds
     * @param bool $alone whether only one date can be booked, which is chosen from the start then
     */
    private static function line(Session $session, Seats $seats, \WC_Product $product, ?Room $room, array $kinds, bool $named, string $usual, bool $alone): string
    {
        $left = match (true) {
            $seats->left === 0 => __('Full', 'wp-woo-bookings'),
            /* translators: %d: a number of places */
            default => sprintf(_n('%d place left', '%d places left', $seats->left, 'wp-woo-bookings'), $seats->left),
        };
        $parts = [
            'when' => esc_html(Words::at($session, $room)),
            'what' => $named ? esc_html($product->get_name()) : '',
            'where' => $room === null ? '' : esc_html($room->place()),
            'price' => wp_kses_post(self::price($product, $kinds, $usual)),
            'left' => esc_html($left),
        ];
        $text = '';
        foreach (array_filter($parts, static fn(string $part): bool => $part !== '') as $class => $part) {
            $text .= " <span class=\"sessions-{$class}\">{$part}</span>";
        }

        $class = match (true) {
            $seats->left === 0 => ' class="sessions-full"',
            isset($kinds[0]) => '',
            default => ' class="sessions-with-kinds"',
        };

        return "<li{$class}>" . '<label><input type="radio" required name="' . Cart::SESSION . '" value="' . $session->id . '"' . ($seats->left === 0 ? ' disabled' : ($alone ? ' checked' : '')) . ">{$text}</label>" . ($seats->left === 0 ? '' : self::whom($session, $product, $kinds)) . '</li>';
    }

    /**
     * WooCommerce's own words when it is the product's own price, with what it was before a sale.
     *
     * @param non-empty-array<int, Kind> $kinds
     * @param string $usual those words
     */
    private static function price(\WC_Product $product, array $kinds, string $usual): string
    {
        $prices = array_map(static fn(Kind $kind): float => (float) $kind->price, $kinds);
        if (isset($kinds[0]) && $kinds[0]->price === Prices::plain($product->get_price())) {
            return $usual;
        }
        $least = self::money($product, (string) min($prices));

        /* translators: %s: the lowest price */
        return min($prices) === max($prices) ? $least : sprintf(__('from %s', 'wp-woo-bookings'), $least);
    }

    /** With or without tax, as the shop shows its prices. */
    private static function money(\WC_Product $product, string $price): string
    {
        return wc_price((float) wc_get_price_to_display($product, ['price' => $price]));
    }

    /**
     * How many of each kind. The style shows it only for the date that was chosen.
     *
     * @param array<int, Kind> $kinds
     */
    private static function whom(Session $session, \WC_Product $product, array $kinds): string
    {
        $html = '';
        foreach (isset($kinds[0]) ? [] : $kinds as $kind) {
            $html .= '<label><input type="number" name="' . Cart::KINDS . "[{$session->id}][{$kind->id}]\" value=\"0\" min=\"0\"> " . esc_html($kind->name) . ' ' . wp_kses_post(self::money($product, $kind->price)) . '</label> ';
        }

        return $html === '' ? '' : "<div class=\"sessions-kinds\">{$html}</div>";
    }

    /** @param bool $places whether a date is shown that doesn't ask for each kind */
    private static function button(bool $places): string
    {
        return '<p class="sessions-order">' . ($places ? '<label>' . esc_html__('Places', 'wp-woo-bookings') . ' <input type="number" name="' . Cart::SEATS . '" value="1" min="1" required></label> ' : '')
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

    public static function style(): void
    {
        $plugin = dirname(__DIR__, 2);
        wp_enqueue_style(self::STYLE, plugins_url('assets/css/sessions.css', "{$plugin}/wp-woo-bookings.php"), [], (string) filemtime("{$plugin}/assets/css/sessions.css"));
    }
}
