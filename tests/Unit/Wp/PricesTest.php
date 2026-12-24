<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Kind;
use Sessions\Wp\Calendar;
use Sessions\Wp\Ledger;
use Sessions\Wp\Prices;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

/** First aid costs 10, for anybody. */
final class PricesTest extends ShopTestCase
{
    public function testTheSessionGoesBeforeTheRoomAndTheRoomBeforeTheProduct(): void
    {
        self::assertSame([0 => '10'], $this->offered());
        Prices::set($this->product, $this->room, 0, 0, '12.5');
        self::assertSame([0 => '12.5'], $this->offered());
        Prices::set($this->product, 0, $this->class, 0, '15');
        self::assertSame([0 => '15'], $this->offered());
        Prices::set($this->product, 0, $this->class, 0, '');
        self::assertSame([0 => '12.5'], $this->offered());
        Prices::set($this->product, $this->room, 0, 0, Prices::NOT);
        self::assertSame([], $this->offered());
        self::assertSame([], Prices::all([]));
    }

    public function testEachKindHasItsPriceAndASessionCanRefuseIt(): void
    {
        $adult = Prices::addKind($this->product, 'Adult', '20');
        $child = Prices::addKind($this->product, 'Child', '0');
        self::assertSame([$adult => '20', $child => '0'], $this->offered(), 'and nobody else');

        Prices::set($this->product, 0, $this->class, $child, Prices::NOT);
        self::assertSame([$adult => '20'], $this->offered());
        Prices::changeKind(new Kind($adult, 'Grown-up', '21'));
        self::assertSame([$adult => '21'], $this->offered());
        Prices::removeKind($adult);
        Prices::removeKind($child);
        self::assertSame([0 => '10'], $this->offered());
        self::assertSame([], Tables::rows('SELECT * FROM %i', Tables::name('price')));
    }

    public function testWhatSomebodyTypes(): void
    {
        self::assertSame(['', '-', '12.5', '0', null, null], array_map(Prices::amount(...), [' ', '-', '12.50', '0', '-5', 'free']));
        self::assertSame('', Prices::usual(987654));
    }

    public function testTheCartAndTheOrderHaveThePriceOfTheSession(): void
    {
        Prices::set($this->product, 0, $this->class, 0, '15');
        self::choose($this->class, 2);
        self::assertSame(30.0, (float) self::cart()->get_total('edit'));
        Prices::set($this->product, 0, $this->class, 0, '16');
        self::cart()->calculate_totals();
        self::assertSame(32.0, (float) self::cart()->get_total('edit'), 'what it costs now');
    }

    public function testSeatsForSeveralKinds(): void
    {
        $adult = Prices::addKind($this->product, 'Adult', '20');
        $child = Prices::addKind($this->product, 'Child', '8');
        self::kinds($this->class, [$adult => '1', $child => '2']);
        self::kinds($this->class, [$adult => '0', $child => '1']);
        self::assertSame([[1, 3], 2, 44.0], [self::chosen(), self::left($this->class), (float) self::cart()->get_total('edit')]);
        $line = array_values(self::cart()->get_cart())[1] ?? [];
        self::assertContains(['key' => 'For', 'value' => 'Child'], (array) apply_filters('woocommerce_get_item_data', [], $line));

        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '']));
        self::assertInstanceOf(\WC_Order::class, $order);
        self::assertSame(['Adult', 'Child'], array_values(array_map(static fn(\WC_Order_Item $item): mixed => $item->get_meta('For'), $order->get_items())));
        $order->payment_complete();
        self::assertSame([$order->get_id() => 4], Ledger::orders($this->class));
    }

    public function testNobodyIsBookedForNothing(): void
    {
        self::choose($this->class, 1);
        $adult = Prices::addKind($this->product, 'Adult', '20');
        do_action('woocommerce_check_cart_items');
        self::assertSame([], self::chosen());
        self::assertStringContainsString('no longer offered', self::said());

        self::choose($this->class, 1);
        self::kinds($this->class, [$adult => '0']);
        self::kinds($this->class, [987654 => '1']);
        self::assertSame(3, substr_count(self::said(), 'how many places you want, and for whom'));
        self::assertSame([[], 6], [self::chosen(), self::left($this->class)]);
    }

    public function testTheListOfDates(): void
    {
        $page = Calendar::show([]);
        self::assertStringContainsString('10.00', $page);
        self::assertStringContainsString('name="sessions_seats"', $page);
        Prices::set($this->product, 0, $this->class, 0, '15');
        self::assertStringContainsString('15.00', Calendar::show([]));

        $adult = Prices::addKind($this->product, 'Adult', '20');
        $child = Prices::addKind($this->product, 'Child', '8');
        $page = Calendar::show([]);
        self::assertMatchesRegularExpression('/from <span[^>]*>.*8\.00/', $page);
        self::assertStringContainsString("name=\"sessions_kinds[{$this->class}][{$child}]\"", $page);
        self::assertStringNotContainsString('name="sessions_seats"', $page);

        $product = wc_get_product($this->product);
        self::assertInstanceOf(\WC_Product::class, $product);
        self::assertStringContainsString('8.00', Calendar::lowest('10.00', $product));
        self::assertSame('10.00', Calendar::lowest('10.00', null));
        self::assertSame('10.00', Calendar::lowest('10.00', wc_get_product(self::product('Mug'))));

        Prices::set($this->product, 0, $this->class, $adult, Prices::NOT);
        Prices::set($this->product, 0, $this->class, $child, Prices::NOT);
        self::assertStringNotContainsString('type="radio"', Calendar::show([]), 'nobody can come');
    }

    public function testASessionTakesItsPricesAlong(): void
    {
        Prices::set($this->product, 0, $this->class, 0, '15');
        self::assertTrue(Ledger::remove($this->class));
        self::assertSame([], Tables::rows('SELECT * FROM %i', Tables::name('price')));
    }

    /** @return array<int, string> the price of each kind that can book the class */
    private function offered(): array
    {
        $session = Timetable::session($this->class);
        self::assertNotNull($session);

        return array_map(static fn(Kind $kind): string => $kind->price, Prices::of($session));
    }

    /** @param array<int, string> $seats */
    private static function kinds(int $session, array $seats): void
    {
        $_POST = ['sessions_session' => (string) $session, 'sessions_kinds' => [$session => $seats]];
        do_action('wp_loaded');
        $_POST = [];
    }
}
