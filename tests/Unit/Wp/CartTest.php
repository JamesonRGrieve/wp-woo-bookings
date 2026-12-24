<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Wp\Cart;
use Sessions\Wp\Ledger;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

final class CartTest extends ShopTestCase
{
    public function testSeatsGoIntoTheCart(): void
    {
        self::choose($this->class, 2);
        self::choose($this->class, 1);

        self::assertSame([3], self::chosen());
        self::assertSame(30.0, (float) self::cart()->get_total('edit'));
        self::assertSame(3, self::left($this->class));
        self::assertSame('', self::said());
    }

    public function testNothingChosen(): void
    {
        do_action('wp_loaded');

        self::assertSame([], self::chosen());
    }

    public function testNotMoreThanThereAre(): void
    {
        Ledger::hold('bob', $this->class, 4, 900);
        self::choose($this->class, 3);
        self::assertStringContainsString('There are only 2 places left on 2100-01-05 09:00 – 12:00.', self::said());
        self::assertSame([], self::chosen());
        self::assertSame(2, self::left($this->class));

        Ledger::hold('bob', $this->class, 6, 900);
        self::choose($this->class, 1);
        self::assertStringContainsString('2100-01-05 09:00 – 12:00 is full.', self::said());
    }

    public function testANewVisitorIsToldWhyOnThePageOfTheDates(): void
    {
        $session = self::session();
        self::assertInstanceOf(\WC_Session_Handler::class, $session);
        (new \ReflectionProperty($session, '_has_cookie'))->setValue($session, false);
        self::assertFalse($session->has_session());
        $to = [];
        $follow = static function (mixed $address) use (&$to): string {
            $to[] = $address;

            return '';
        };
        add_filter('wp_redirect', $follow, 5);
        $_SERVER['HTTP_REFERER'] = home_url('/courses/');
        self::choose($this->class, 7);
        $page = Cart::messages();
        self::choose($this->class, 1);
        unset($_SERVER['HTTP_REFERER']);
        remove_filter('wp_redirect', $follow, 5);

        self::assertSame([home_url('/courses/'), wc_get_cart_url()], $to);
        self::assertTrue($session->has_session(), 'or the reason is lost on the way');
        self::assertStringContainsString('There are only 6 places left', $page);
        self::assertSame('', Cart::messages(), 'it is said once');
    }

    public function testWhatHasBegunOrIsGone(): void
    {
        $begun = Timetable::addSession($this->product, $this->room, [new Meeting(9000, 12000), self::meeting()]);
        self::choose($begun, 1);
        self::choose(999999, 1);

        self::assertSame(2, substr_count(self::said(), 'can no longer be booked'));
        self::assertSame([], self::chosen());
    }

    public function testSeatsThatWooCommerceRefusesAreFreeAgain(): void
    {
        $product = wc_get_product($this->product);
        self::assertInstanceOf(\WC_Product::class, $product);
        $product->set_stock_status('outofstock');
        $product->save();
        self::choose($this->class, 1);

        self::assertSame([], self::chosen());
        self::assertNotSame('', self::said());
        self::assertSame(6, self::left($this->class));
    }

    public function testACourseIsNotSoldWithoutADate(): void
    {
        self::assertFalse(apply_filters('woocommerce_add_to_cart_validation', true, $this->product, 1));
        self::assertStringContainsString('choose a date', self::said());
        self::assertTrue(apply_filters('woocommerce_add_to_cart_validation', true, self::product('Mug'), 1));
        self::assertFalse(apply_filters('woocommerce_add_to_cart_validation', false, self::product('Mug'), 1));
    }

    public function testAnotherNumberOfSeats(): void
    {
        self::cart()->add_to_cart(self::product('Mug'));
        self::choose($this->class, 2);
        $key = (string) array_key_last(self::cart()->get_cart());
        self::cart()->set_quantity($key, 5);
        do_action('woocommerce_check_cart_items');
        self::assertSame([[1, 5], 1, ''], [self::chosen(), self::left($this->class), self::said()]);

        self::cart()->set_quantity($key, 9);
        do_action('woocommerce_check_cart_items');
        self::assertSame([[1, 6], 0], [self::chosen(), self::left($this->class)]);
        self::assertStringContainsString('not enough places left on 2100-01-05', self::said());

        self::cart()->set_quantity($key, 1);
        do_action('woocommerce_check_cart_items');
        self::assertSame([[1, 1], 5], [self::chosen(), self::left($this->class)]);
    }

    public function testTwoLinesForOneDateShareItsSeats(): void
    {
        self::choose($this->class, 2);
        self::cart()->add_to_cart($this->product, 3, 0, [], [Cart::SESSION => $this->class, 'for' => 'children']);
        do_action('woocommerce_check_cart_items');
        self::assertSame([[2, 3], 1], [self::chosen(), self::left($this->class)]);

        self::cart()->remove_cart_item((string) array_key_first(self::cart()->get_cart()));
        self::assertSame([[3], 3], [self::chosen(), self::left($this->class)]);
    }

    public function testOutOfTheCartAndBack(): void
    {
        self::choose($this->class, 2);
        $key = (string) array_key_first(self::cart()->get_cart());
        self::cart()->remove_cart_item($key);
        self::assertSame(6, self::left($this->class));

        self::cart()->restore_cart_item($key);
        self::assertSame(4, self::left($this->class));

        self::cart()->empty_cart();
        self::assertSame(6, self::left($this->class));
    }

    public function testAfterALongTime(): void
    {
        self::choose($this->class, 3);
        self::wait();
        do_action('woocommerce_check_cart_items');
        self::assertSame([[3], 3, ''], [self::chosen(), self::left($this->class), self::said()], 'nobody else wanted them');

        self::wait();
        Ledger::hold('bob', $this->class, 4, 900);
        do_action('woocommerce_check_cart_items');
        self::assertSame([[2], 0], [self::chosen(), self::left($this->class)]);

        self::wait();
        Ledger::hold('bob', $this->class, 6, 900);
        do_action('woocommerce_check_cart_items');
        self::assertSame([], self::chosen());
    }

    public function testTheTimetableChangedMeanwhile(): void
    {
        self::choose($this->class, 1);
        Tables::run('UPDATE %i SET product = %d WHERE id = %d', Tables::name('session'), self::product('Course for teachers'), $this->class);
        do_action('woocommerce_check_cart_items');
        self::assertSame([], self::chosen(), 'not for the price of another course');
        self::said();

        Tables::run('UPDATE %i SET product = %d WHERE id = %d', Tables::name('session'), $this->product, $this->class);
        self::choose($this->class, 1);
        Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('session'), $this->class);
        do_action('woocommerce_check_cart_items');
        self::assertSame([], self::chosen());
        self::assertStringContainsString('no longer offered', self::said());
    }

    public function testASessionThatDisappearsInTheSameMoment(): void
    {
        $class = $this->class;
        $gone = static function (string $query) use ($class): string {
            if (str_contains($query, 'sessions_room') && str_contains($query, 'FOR UPDATE')) {
                Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('session'), $class);
            }

            return $query;
        };
        add_filter('query', $gone);
        self::choose($class, 1);
        remove_filter('query', $gone);

        self::assertSame([], self::chosen());
        self::assertStringContainsString('is full', self::said());
    }

    public function testWhatTheCartSays(): void
    {
        $course = Timetable::addSession($this->product, $this->room, [self::meeting(), new Meeting(self::START + 86400, self::START + 2 * 86400)]);
        self::choose($course, 1);
        $line = array_values(self::cart()->get_cart())[0] ?? [];

        self::assertSame([
            ['key' => 'Old', 'value' => 'x'],
            ['key' => 'Date', 'value' => '2100-01-05 09:00 – 12:00; 2100-01-06 09:00 – 2100-01-07 09:00'],
            ['key' => 'Place', 'value' => 'Hall'],
        ], apply_filters('woocommerce_get_item_data', [['key' => 'Old', 'value' => 'x']], $line));
        self::assertSame([], apply_filters('woocommerce_get_item_data', [], []));
    }

    public function testEachVisitorHasATokenAndABackgroundTaskHasNone(): void
    {
        self::session()->set('sessions_cart', null);
        $token = Cart::token();
        self::assertSame(32, strlen($token));
        self::assertSame($token, Cart::token());

        $kept = ['session' => WC()->session, 'cart' => WC()->cart];
        foreach (array_keys($kept) as $part) {
            (new \ReflectionProperty(\WooCommerce::class, $part))->setValue(WC(), null);
        }
        try {
            self::assertSame('', Cart::token());
            Cart::check();
            Cart::removeAll();
        } finally {
            foreach ($kept as $part => $value) {
                (new \ReflectionProperty(\WooCommerce::class, $part))->setValue(WC(), $value);
            }
        }
    }
}
