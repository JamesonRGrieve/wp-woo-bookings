<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Kind;
use Sessions\Room;
use Sessions\Stored;

/** All prices of a product in one table: a row for each kind of person, a column for each room. */
final class PricesPage
{
    private const ACTION = 'sessions_prices';

    /** The row for a kind that isn't there yet. */
    private const NEW = 'new';

    public static function register(): void
    {
        Screen::answer(self::ACTION, self::save(...));
    }

    public static function show(int $id): void
    {
        $product = wc_get_product($id);
        if (!$product instanceof \WC_Product) {
            echo '<h1>' . esc_html__('This product is gone.', 'wp-woo-bookings') . '</h1>';

            return;
        }
        $rooms = Timetable::rooms();
        $given = array_map(static fn(Room $room): array => Prices::given($id, $room->id, 0), $rooms);
        $rows = [];
        foreach (Prices::kinds($id) ?: [new Kind(0, '', Prices::usual($id))] as $kind) {
            $row = $kind->id === 0
                ? [esc_html__('Everybody', 'wp-woo-bookings'), esc_html(wc_format_localized_price($kind->price))]
                : [self::name((string) $kind->id, $kind->name), self::price("price[{$kind->id}]", $kind->price, __('Price', 'wp-woo-bookings'))];
            foreach ($rooms as $room) {
                $row[] = self::price("room[{$room->id}][{$kind->id}]", $given[$room->id][$kind->id] ?? '', $room->name);
            }
            $rows[] = $row;
        }
        $rows[] = [self::name(self::NEW, ''), self::price('price[' . self::NEW . ']', '', __('Price', 'wp-woo-bookings')), ...array_fill(0, count($rooms), '')];
        $head = [__('For', 'wp-woo-bookings'), __('Price', 'wp-woo-bookings'), ...array_values(array_map(static fn(Room $room): string => $room->name, $rooms))];
        /* translators: %s: name of a product */
        echo '<h1>' . esc_html(sprintf(__('Prices of %s', 'wp-woo-bookings'), $product->get_name())) . '</h1><p>'
            . esc_html__('Fill in the last row to add a kind of person, such as Child; empty a name to remove it. As soon as there is one, only those can be booked. Leave a room empty for the usual price, or type - when this kind cannot come there. A single session can have other prices on its own page.', 'wp-woo-bookings') . '</p>'
            . Screen::form(self::ACTION, ['product' => $id], [
                __('What to ask about each person', 'wp-woo-bookings') => '<label><textarea name="questions" rows="4" cols="60">' . esc_textarea(Questions::text($id)) . '</textarea><br>' . esc_html__('One question on each line. Add * when it needs an answer, and choices after a |, for example: Shirt size* | S | M | L. The buyer answers them together with the names.', 'wp-woo-bookings') . '</label>',
                __('Staff confirm each booking first, and the customer pays after that', 'wp-woo-bookings') => '<input type="checkbox" name="ask" value="1"' . (Requests::asks($id) ? ' checked' : '') . '>',
            ], body: Screen::table($head, $rows, ''));
    }

    /**
     * The same fields for one session.
     *
     * @return array<string, string> by their label
     */
    public static function fields(int $product, int $session): array
    {
        $given = Prices::given($product, 0, $session);
        $fields = [];
        foreach (Prices::kinds($product) ?: [new Kind(0, '', '')] as $kind) {
            $label = $kind->id === 0
                ? __('Price (empty for the usual one)', 'wp-woo-bookings')
                /* translators: %s: a kind of person, such as Child */
                : sprintf(__('Price for %s (empty for the usual one, - if they cannot come)', 'wp-woo-bookings'), $kind->name);
            $fields[$label] = self::price("price[{$kind->id}]", $given[$kind->id] ?? '', $label);
        }

        return $fields;
    }

    /** @return ?array<int, string> what was typed for each kind; null when one of them is no price */
    public static function sent(mixed $fields): ?array
    {
        $prices = [];
        foreach (array_map(Stored::text(...), Stored::list($fields)) as $kind => $text) {
            $price = Prices::amount(sanitize_text_field(Stored::text(wp_unslash($text))));
            if ($price === null) {
                return null;
            }
            $prices[(int) $kind] = $price;
        }

        return $prices;
    }

    /** @return array<string, int|string> */
    private static function save(): array
    {
        $id = Stored::number($_POST['product'] ?? 0);
        $back = ['prices' => $id];
        $names = array_map(static fn(mixed $name): string => sanitize_text_field(Stored::text(wp_unslash($name))), Stored::list($_POST['name'] ?? null));
        $prices = Stored::list($_POST['price'] ?? null);
        $new = [$names[self::NEW] ?? '', self::sent([$prices[self::NEW] ?? ''])[0] ?? ''];
        unset($prices[self::NEW]);
        $prices = self::sent($prices);
        $rooms = [];
        foreach (array_map(Stored::list(...), Stored::list($_POST['room'] ?? null)) as $room => $fields) {
            $own = self::sent($fields);
            if ($own === null) {
                return $back + ['result' => 'wrong'];
            }
            $rooms[(int) $room] = $own;
        }
        $kinds = Prices::kinds($id);
        $stay = array_filter($kinds, static fn(Kind $kind): bool => ($names[$kind->id] ?? '') !== '');
        $wrong = array_filter($stay, static fn(Kind $kind): bool => in_array($prices[$kind->id] ?? '', ['', Prices::NOT], true));
        $product = wc_get_product($id);
        if (!$product instanceof \WC_Product || $prices === null || $wrong !== [] || ($new[0] === '') !== ($new[1] === '') || $new[1] === Prices::NOT) {
            return $back + ['result' => 'wrong'];
        }
        /* translators: %s: name of a product */
        $about = sprintf(__('Prices of %s', 'wp-woo-bookings'), $product->get_name());
        History::watch(0, $about, static fn(): array => self::all($id), static function () use ($id, $kinds, $stay, $names, $prices, $rooms, $new): void {
            self::store($id, $kinds, $stay, $names, $prices, $rooms, $new);
            Requests::set($id, isset($_POST['ask']));
            if (isset($_POST['questions'])) {
                Questions::set($id, sanitize_textarea_field(Stored::text(wp_unslash($_POST['questions']))));
            }
        });

        return $back + ['result' => 'saved'];
    }

    /** @return array<string, string> every price of a product, as the history names it */
    private static function all(int $product): array
    {
        $all = [__('Staff confirm first', 'wp-woo-bookings') => Requests::asks($product) ? '✓' : '', __('What to ask about each person', 'wp-woo-bookings') => Questions::text($product)];
        foreach (Prices::kinds($product) as $kind) {
            $all[$kind->name] = $kind->price;
        }
        foreach (Timetable::rooms() as $room) {
            foreach (self::known($product, $room->id, 0) as $name => $price) {
                $all["{$name}, {$room->name}"] = $price;
            }
        }

        return $all;
    }

    /** @return array<string, string> what was set for a room or a session, by the name of the kind */
    public static function known(int $product, int $room, int $session): array
    {
        $kinds = Prices::kinds($product);
        $known = [];
        foreach (Prices::given($product, $room, $session) as $kind => $price) {
            $known[$kinds[$kind]->name ?? __('Price', 'wp-woo-bookings')] = $price;
        }

        return $known;
    }

    /**
     * @param array<int, Kind> $kinds those there are
     * @param array<int, Kind> $stay those of them that keep a name
     * @param array<array-key, string> $names
     * @param array<int, string> $prices
     * @param array<int, array<int, string>> $rooms
     * @param array{string, string} $new the name and the price of another kind
     */
    private static function store(int $id, array $kinds, array $stay, array $names, array $prices, array $rooms, array $new): void
    {
        foreach ($kinds as $kind) {
            if (isset($stay[$kind->id])) {
                Prices::changeKind(new Kind($kind->id, $names[$kind->id] ?? '', $prices[$kind->id] ?? ''));
            } else {
                Prices::removeKind($kind->id);
            }
        }
        foreach ($rooms as $room => $own) {
            foreach (array_intersect_key($own, $stay ?: [0 => true]) as $kind => $price) {
                Prices::set($id, $room, 0, $kind, $price);
            }
        }
        if ($new[0] !== '') {
            Prices::addKind($id, $new[0], $new[1]);
        }
    }

    private static function name(string $kind, string $name): string
    {
        return Screen::input("name[{$kind}]", $name, 'maxlength="200" size="12" aria-label="' . esc_attr__('For', 'wp-woo-bookings') . '"');
    }

    private static function price(string $field, string $price, string $label): string
    {
        return Screen::input($field, $price === Prices::NOT ? $price : wc_format_localized_price($price), 'size="8" inputmode="decimal" aria-label="' . esc_attr($label) . '"');
    }
}
