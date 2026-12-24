<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Kind;
use Sessions\Session;
use Sessions\Stored;

/**
 * What a seat costs. A product has one price, or one for each kind of person. A room can have others, and a session too: the
 * session goes before the room, the room before the product. There are no further rules, so everybody can see why.
 */
final class Prices
{
    /** Typed instead of a price: this kind can't come. */
    public const NOT = '-';

    /**
     * Who can book a session, and for how much.
     *
     * @return array<int, Kind> by id; empty when it can't be sold
     *
     * @phpstan-impure
     */
    public static function of(Session $session): array
    {
        return self::all([$session])[$session->id];
    }

    /**
     * The same for many sessions at once, with as many queries as for one.
     *
     * @param list<Session> $sessions
     *
     * @return array<int, array<int, Kind>> by session
     *
     * @phpstan-impure
     */
    public static function all(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $ids = array_map(static fn(Session $session): int => $session->id, $sessions);
        $given = [];
        foreach (Tables::rows('SELECT * FROM %i WHERE session = 0 OR session BETWEEN %d AND %d', Tables::name('price'), min($ids), max($ids)) as $row) {
            $given[self::key($row)][Stored::number($row['kind'] ?? 0)] = self::typed($row);
        }
        $kinds = [];
        foreach (Tables::rows('SELECT * FROM %i ORDER BY id', Tables::name('kind')) as $row) {
            $kinds[Stored::number($row['product'] ?? 0)][] = self::read($row);
        }
        $offers = [];
        foreach ($sessions as $session) {
            $offers[$session->id] = [];
            $here = ($given["{$session->product}|0|{$session->id}"] ?? []) + ($given["{$session->product}|{$session->room}|0"] ?? []);
            $kinds[$session->product] ??= [new Kind(0, '', self::usual($session->product))]; // looked up once
            foreach ($kinds[$session->product] as $kind) {
                $price = $here[$kind->id] ?? $kind->price;
                if ($price !== '' && $price !== self::NOT) {
                    $offers[$session->id][$kind->id] = new Kind($kind->id, $kind->name, $price);
                }
            }
        }

        return $offers;
    }

    /**
     * @return array<int, Kind> by id; empty when everybody pays the price of the product
     *
     * @phpstan-impure
     */
    public static function kinds(int $product): array
    {
        $kinds = [];
        foreach (Tables::rows('SELECT * FROM %i WHERE product = %d ORDER BY id', Tables::name('kind'), $product) as $row) {
            $kind = self::read($row);
            $kinds[$kind->id] = $kind;
        }

        return $kinds;
    }

    public static function addKind(int $product, string $name, string $price): int
    {
        Tables::run('INSERT INTO %i (product, name, amount) VALUES (%d, %s, %s)', Tables::name('kind'), $product, $name, $price);

        return Tables::database()->insert_id;
    }

    public static function changeKind(Kind $kind): void
    {
        Tables::run('UPDATE %i SET name = %s, amount = %s WHERE id = %d', Tables::name('kind'), $kind->name, $kind->price, $kind->id);
    }

    /** Orders keep its name; a cart with it says that it is no longer offered. */
    public static function removeKind(int $id): void
    {
        Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('kind'), $id);
        Tables::run('DELETE FROM %i WHERE kind = %d', Tables::name('price'), $id);
    }

    /**
     * Another price in a room or for a session; the other one of the two is 0.
     *
     * @param string $price empty for the usual one, `NOT` when this kind can't come
     */
    public static function set(int $product, int $room, int $session, int $kind, string $price): void
    {
        if ($price === '') {
            Tables::run('DELETE FROM %i WHERE product = %d AND room = %d AND session = %d AND kind = %d', Tables::name('price'), $product, $room, $session, $kind);
        } else {
            Tables::run('REPLACE INTO %i (product, room, session, kind, amount, offered) VALUES (%d, %d, %d, %d, %s, %d)', Tables::name('price'), $product, $room, $session, $kind, $price === self::NOT ? '0' : $price, (int) ($price !== self::NOT));
        }
    }

    /**
     * What was set, as it was typed.
     *
     * @return array<int, string> by kind
     *
     * @phpstan-impure
     */
    public static function given(int $product, int $room, int $session): array
    {
        $prices = [];
        foreach (Tables::rows('SELECT * FROM %i WHERE product = %d AND room = %d AND session = %d', Tables::name('price'), $product, $room, $session) as $row) {
            $prices[Stored::number($row['kind'] ?? 0)] = self::typed($row);
        }

        return $prices;
    }

    /** The price of the product itself, empty when it has none. */
    public static function usual(int $product): string
    {
        $product = wc_get_product($product);

        return $product instanceof \WC_Product ? self::plain($product->get_price()) : '';
    }

    /** What somebody typed, with the comma or point of their shop; null when it is no price. */
    public static function amount(string $text): ?string
    {
        $text = trim($text);
        if (in_array($text, ['', self::NOT], true)) {
            return $text;
        }
        $price = self::plain($text);

        return preg_match('/^\d+(\.\d+)?$/D', $price) === 1 ? $price : null;
    }

    /** Without zeros at the end, so that two of them can be compared. */
    public static function plain(string $price): string
    {
        return $price === '' ? '' : wc_format_decimal($price, false, true);
    }

    /** @param array<array-key, mixed> $row */
    private static function read(array $row): Kind
    {
        return new Kind(Stored::number($row['id'] ?? 0), Stored::text($row['name'] ?? ''), self::plain(Stored::text($row['amount'] ?? '')));
    }

    /** @param array<array-key, mixed> $row */
    private static function typed(array $row): string
    {
        return Stored::number($row['offered'] ?? 0) === 1 ? self::plain(Stored::text($row['amount'] ?? '')) : self::NOT;
    }

    /** @param array<array-key, mixed> $row */
    private static function key(array $row): string
    {
        return implode('|', array_map(static fn(string $part): int => Stored::number($row[$part] ?? 0), ['product', 'room', 'session']));
    }
}
