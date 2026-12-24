<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Wp\Attendees;
use Sessions\Wp\Tables;

final class AttendeesTest extends ShopTestCase
{
    private static bool $there = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$there) {
            self::$there = true;
            Attendees::register();
        }
    }

    public function testTheBuyerSaysWhoComes(): void
    {
        [$order, $item] = $this->order(2);
        $page = self::page($order);
        self::assertSame(2, substr_count($page, '<fieldset>'));
        self::assertStringContainsString('Person 2, 2100-01-05 09:00 – 12:00', $page);
        self::assertStringContainsString("name=\"sessions_attendees[{$item}][1][name]\" value=\"\"", $page);

        self::send($order, [$item => [['name' => 'Ann O\\\'Lee <b>', 'email' => 'ann@example.org'], ['name' => 'Bob', 'email' => 'nobody'], ['name' => 'Eve', 'email' => '']]]);
        self::assertSame([['name' => "Ann O'Lee", 'email' => 'ann@example.org', 'answers' => []], ['name' => 'Bob', 'email' => '', 'answers' => []]], Attendees::of($order, $this->class), 'nobody comes on a seat that was not booked');
        self::assertStringContainsString('value="Ann O&#039;Lee"', self::page($order));

        self::send($order, [$item => [1 => ['name' => 'Bill']]]);
        self::assertSame(["Ann O'Lee", 'Bill'], array_column(Attendees::of($order, $this->class), 'name'));
    }

    public function testOnlyWithTheKeyOfTheOrder(): void
    {
        [$order, $item] = $this->order(1);
        self::send($order, [$item => [['name' => 'Eve']]], 'wc_order_guess');
        self::send($order, [987654 => [['name' => 'Eve']]]);

        self::assertSame([['name' => '', 'email' => '', 'answers' => []]], Attendees::of($order, $this->class));
    }

    public function testOfASessionThatIsGone(): void
    {
        [$order, $item] = $this->order(1);
        Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('session'), $this->class);
        self::send($order, [$item => [['name' => 'Eve']]]);

        self::assertSame([], Attendees::known($item));
    }

    public function testWhoWasRefundedDoesNotCome(): void
    {
        [$order, $item] = $this->order(2);
        wc_create_refund(['order_id' => $order->get_id(), 'amount' => '10', 'line_items' => [$item => ['qty' => 1, 'refund_total' => 10]]]);
        $order = wc_get_order($order->get_id());
        self::assertInstanceOf(\WC_Order::class, $order);

        self::assertCount(1, Attendees::of($order, $this->class));
    }

    public function testNothingToAsk(): void
    {
        [$order] = $this->order(1);
        Tables::run('UPDATE %i SET start_at = 1, end_at = 2', Tables::name('meeting'));
        self::assertSame('', self::page($order), 'it is over');

        $order->update_status('cancelled');
        self::assertSame(['', ''], [self::page($order), self::mail($order)]);
    }

    public function testTheEmailAsksUntilEveryNameIsKnown(): void
    {
        [$order, $item] = $this->order(1);
        self::assertStringContainsString('#sessions_attendees">About the attendees</a>', self::mail($order));
        self::assertStringContainsString('Please tell us who comes: http', self::mail($order, false, true));
        self::assertSame('', self::mail($order, true), 'the shop owner sees it on the page of the session');

        self::send($order, [$item => [['name' => 'Ann']]]);
        self::assertSame('', self::mail($order));
    }

    public function testADeletedOrderIsForgotten(): void
    {
        [$order, $item] = $this->order(1);
        self::send($order, [$item => [['name' => 'Ann']]]);
        $order->delete(true);

        self::assertSame([], Tables::rows('SELECT * FROM %i', Tables::name('attendee')));
    }

    /** @return array{\WC_Order, int} the order and its only line */
    private function order(int $seats): array
    {
        self::choose($this->class, $seats);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();

        return [$order, (int) array_key_first($order->get_items())];
    }

    /** @param array<int, array<int, array<string, string>>> $people */
    private static function send(\WC_Order $order, array $people, ?string $key = null): void
    {
        $_POST = ['order' => (string) $order->get_id(), 'key' => $key ?? $order->get_order_key(), 'sessions_attendees' => $people];
        do_action('wp_loaded');
        $_POST = [];
    }

    private static function page(\WC_Order $order): string
    {
        ob_start();
        Attendees::show($order);

        return (string) ob_get_clean();
    }

    private static function mail(\WC_Order $order, bool $staff = false, bool $plain = false): string
    {
        ob_start();
        Attendees::remind($order, $staff, $plain);

        return (string) ob_get_clean();
    }
}
