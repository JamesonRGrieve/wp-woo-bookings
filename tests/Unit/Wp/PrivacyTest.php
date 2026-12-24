<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Wp\Ledger;
use Sessions\Wp\Privacy;
use Sessions\Wp\Tables;

final class PrivacyTest extends ShopTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Ledger::book(11, $this->class, [101 => 2], '');
        foreach ([[101, 0, 'Ann', 'ann@example.org'], [101, 1, 'Bob', 'bob@example.org'], [999, 0, 'Ann', 'ann@example.org'], [999, 1, 'Eve', '']] as [$item, $number, $name, $email]) {
            Tables::run('INSERT INTO %i (item, number, name, email) VALUES (%d, %d, %s, %s)', Tables::name('attendee'), $item, $number, $name, $email);
        }
    }

    public function testItIsInTheToolsOfWordPress(): void
    {
        Privacy::register();
        self::assertArrayHasKey('wp-woo-bookings', (array) apply_filters('wp_privacy_personal_data_exporters', []));
        self::assertArrayHasKey('wp-woo-bookings', (array) apply_filters('wp_privacy_personal_data_erasers', []));
    }

    public function testExport(): void
    {
        ['data' => $data] = Privacy::export('ann@example.org');

        self::assertSame(['attendee-101-0', 'attendee-999-0'], array_column($data, 'item_id'));
        self::assertSame([
            ['name' => 'Name', 'value' => 'Ann'],
            ['name' => 'Email', 'value' => 'ann@example.org'],
            ['name' => 'Date', 'value' => '2100-01-05 09:00 – 12:00'],
            ['name' => 'Place', 'value' => 'Hall'],
        ], $data[0]['data'] ?? []);
    }

    public function testErase(): void
    {
        self::assertSame(0, Privacy::erase('')['items_removed'], 'not everybody without an address');
        self::assertSame(2, Privacy::erase('ann@example.org')['items_removed']);
        self::assertSame(['Bob', 'Eve'], array_column(Tables::rows('SELECT name FROM %i ORDER BY name', Tables::name('attendee')), 'name'));
        self::assertSame(4, self::left($this->class), 'the seat stays booked');
    }

    public function testAnErasedOrder(): void
    {
        Privacy::register();
        self::choose($this->class, 1);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $item = (int) array_key_first($order->get_items());
        Tables::run('REPLACE INTO %i (item, number, name, email) VALUES (%d, 0, %s, %s)', Tables::name('attendee'), $item, 'Kim', 'kim@example.org');
        do_action('woocommerce_privacy_remove_order_personal_data', $order);

        self::assertSame([], Privacy::export('kim@example.org')['data']);
    }
}
