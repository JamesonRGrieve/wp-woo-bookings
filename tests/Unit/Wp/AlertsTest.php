<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Stored;
use Sessions\Wp\Alerts;
use Sessions\Wp\Ledger;
use Sessions\Wp\Rules;
use Sessions\Wp\Timetable;

/** The class has six seats. */
final class AlertsTest extends ShopTestCase
{
    /** @var list<string> */
    private array $subjects = [];

    protected function setUp(): void
    {
        parent::setUp();
        Rules::set(Rules::ALERT, '2');
        add_filter('pre_wp_mail', $this->note(...), 5, 2);
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail', 5);
        Rules::set(Rules::ALERT, '');
    }

    public function testFewAndThenFull(): void
    {
        $this->book(1, 3);
        Ledger::hold('bob', $this->class, 3, 900);
        Alerts::look($this->class);
        self::assertSame([], $this->subjects, 'three left, and carts do not count');
        self::wait();
        $this->book(2, 1);
        $this->book(3, 1);
        self::assertSame(['Only 2 seats left: First aid, 2100-01-05 09:00 – 12:00, Hall'], $this->subjects, 'only once');
        $this->book(4, 1);
        self::assertStringStartsWith('Full: First aid', $this->subjects[1] ?? '');

        Ledger::giveBack(1);
        Alerts::look($this->class);
        $this->book(5, 3);
        self::assertCount(3, $this->subjects, 'full again');
    }

    public function testNotWithoutTheRule(): void
    {
        Rules::set(Rules::ALERT, '');
        $this->book(1, 6);
        self::assertSame([], $this->subjects);
    }

    public function testAfterAnOrder(): void
    {
        self::choose($this->class, 6);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        self::assertSame([], $this->subjects);
        $order->payment_complete();
        self::assertCount(1, $this->subjects);
        self::assertSame(0, Ledger::unsold(Timetable::session($this->class) ?? self::fail()));
    }

    private function book(int $order, int $seats): void
    {
        Ledger::book($order, $this->class, [$order => $seats], '');
        Alerts::look($this->class);
    }

    private function note(mixed $sent, mixed $mail): mixed
    {
        $subject = Stored::text(Stored::list($mail)['subject'] ?? '');
        if (str_contains($subject, 'First aid')) {
            $this->subjects[] = $subject;
        }

        return $sent;
    }
}
