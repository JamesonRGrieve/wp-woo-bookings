<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use PHPUnit\Framework\TestCase;
use Sessions\Meeting;
use Sessions\Stored;
use Sessions\Wp\Cart;
use Sessions\Wp\Ledger;
use Sessions\Wp\Orders;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

/** Each test starts with an empty cart, a course for 10 and a class of six in a hall for ten: 5 January 2100, 09:00 to 12:00. */
abstract class ShopTestCase extends TestCase
{
    protected const START = 4102822800;

    private static bool $started = false;

    protected int $product = 0;
    protected int $room = 0;
    protected int $class = 0;

    protected function setUp(): void
    {
        if (!self::$started) {
            self::$started = true;
            Cart::register();
            Orders::register();
            add_filter('wp_redirect', '__return_false');
            add_filter('woocommerce_set_cookie_enabled', '__return_false');
            add_filter('woocommerce_persistent_cart_enabled', '__return_false'); // or somebody signed in has the cart of the test before
            update_option('date_format', 'Y-m-d');
            update_option('time_format', 'H:i');
        }
        self::clear();
        $_POST = [];
        self::cart()->empty_cart();
        self::session()->set('sessions_cart', 'ann');
        self::session()->set('order_awaiting_payment', null);
        wc_clear_notices();
        $this->product = self::product('First aid');
        $this->room = Timetable::addRoom('Hall', 10);
        $this->class = Timetable::addSession($this->product, $this->room, [self::meeting()], 6);
    }

    public static function clear(): void
    {
        Tables::install();
        foreach (['room', 'session', 'meeting', 'hold', 'booking', 'attendee', 'kind', 'price', 'history', 'instructor', 'teaches', 'waiting', 'arrival'] as $table) {
            Tables::run('DELETE FROM %i', Tables::name($table));
        }
    }

    protected static function meeting(int $days = 0): Meeting
    {
        return new Meeting(self::START + $days * 86400, self::START + $days * 86400 + 10800);
    }

    protected static function choose(int $session, int $seats): void
    {
        $_POST = [Cart::SESSION => (string) $session, Cart::SEATS => (string) $seats];
        do_action('wp_loaded');
        $_POST = [];
    }

    /** @return list<int> the seats of each line in the cart */
    protected static function chosen(): array
    {
        return array_values(array_map(static fn(mixed $line): int => Stored::number(Stored::list($line)['quantity'] ?? 0), self::cart()->get_cart()));
    }

    /** What is left for somebody else. */
    protected static function left(int $session): int
    {
        $found = Timetable::session($session);
        self::assertNotNull($found);

        return Ledger::seats($found)->left;
    }

    /** As if the time of every hold had run out. */
    protected static function wait(): void
    {
        Tables::run('UPDATE %i SET until = 1', Tables::name('hold'));
    }

    /** What WooCommerce tells the visitor. */
    protected static function said(): string
    {
        $said = '';
        foreach (wc_get_notices('error') as $notice) {
            $said .= Stored::text(Stored::list($notice)['notice'] ?? '') . "\n";
        }
        wc_clear_notices();

        return $said;
    }

    protected static function product(string $name): int
    {
        $product = new \WC_Product_Simple();
        $product->set_name($name);
        $product->set_regular_price('10');

        return $product->save();
    }

    protected static function cart(): \WC_Cart
    {
        $cart = WC()->cart;
        self::assertInstanceOf(\WC_Cart::class, $cart);

        return $cart;
    }

    protected static function session(): \WC_Session
    {
        $session = WC()->session;
        self::assertInstanceOf(\WC_Session::class, $session);

        return $session;
    }
}
