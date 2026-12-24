<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Sessions\Wp\Cart;
use Sessions\Wp\Ledger;
use Sessions\Wp\Orders;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

final class OrdersTest extends ShopTestCase
{
    public function testFromTheCartToABooking(): void
    {
        $order = $this->order(4);
        self::assertSame(['2100-01-05 09:00 – 12:00', 'Hall'], array_map(static fn(string $key): mixed => array_values($order->get_items())[0]->get_meta($key), ['Date', 'Place']));
        self::cart()->empty_cart();
        self::assertSame(2, self::left($this->class), 'some payments take a while after the cart is empty');

        self::choose($this->class, 1);
        self::assertSame(1, self::left($this->class), 'the next cart of the same visitor is apart from the order');

        $order->payment_complete();
        self::assertSame('processing', $order->get_status());
        self::wait();
        self::assertSame(2, self::left($this->class));
    }

    public function testTheShopOwnerDoesNotSeeTheNumber(): void
    {
        self::assertSame(['_qty', '_sessions_session', '_sessions_kind', '_sessions_places', '_sessions_move_open'], apply_filters('woocommerce_hidden_order_itemmeta', ['_qty']));
    }

    public function testOtherProductsAreLeftAlone(): void
    {
        self::cart()->add_to_cart(self::product('Mug'));
        $order = self::placed();
        $order->payment_complete();

        self::assertSame([], Tables::rows('SELECT * FROM %i', Tables::name('booking')));
        self::assertSame('', $order->get_meta('_sessions_cart'));
    }

    public function testNothingIsPaidWhenOneOfTwoDatesIsFull(): void
    {
        $second = Timetable::addSession($this->product, $this->room, [self::meeting(7)]);
        self::choose($second, 2);
        self::choose($this->class, 2);
        self::wait();
        Ledger::hold('bob', $this->class, 5, 900);
        $refused = WC()->checkout()->create_order(['payment_method' => '']);

        self::assertInstanceOf(\WP_Error::class, $refused);
        self::assertStringContainsString('2100-01-05', $refused->get_error_message());
        self::assertStringNotContainsString('2100-01-12', $refused->get_error_message());
        self::assertSame(8, self::left($second), 'still in the cart');
        self::assertSame([], Tables::rows('SELECT * FROM %i WHERE order_id > 0', Tables::name('hold')));
    }

    public function testTheCheckoutBlock(): void
    {
        $order = $this->order(6);
        do_action('woocommerce_store_api_checkout_order_processed', $order);
        self::wait();
        Ledger::hold('bob', $this->class, 1, 900);

        $this->expectException(RouteException::class);
        do_action('woocommerce_store_api_checkout_order_processed', $order);
    }

    public function testAfterAFailedPaymentTheSameVisitorTriesAgain(): void
    {
        $order = $this->order(6);
        $order->update_status('failed');
        do_action('woocommerce_check_cart_items');
        self::assertSame([6], self::chosen());

        self::placed()->payment_complete();
        self::assertSame(0, self::left($this->class));
    }

    public function testPayingFromTheLink(): void
    {
        $order = $this->order(6);
        do_action('woocommerce_before_pay_action', $order);
        self::assertSame('', self::said());
        self::wait();
        Ledger::hold('bob', $this->class, 1, 900);
        do_action('woocommerce_before_pay_action', $order);

        self::assertStringContainsString('2100-01-05', self::said());
    }

    public function testAnOrderThatWaitsForATransferKeepsItsSeats(): void
    {
        $order = $this->order(5);
        $order->update_status('on-hold');
        Tables::run('UPDATE %i SET size = 2 WHERE id = %d', Tables::name('room'), $this->room);
        $order->update_status('pending');
        do_action('woocommerce_before_pay_action', $order);
        self::assertSame('', self::said(), 'they were promised before the room became smaller');

        $order->payment_complete();
        self::assertSame(5, $this->booked());
    }

    public function testAnOrderNobodyPays(): void
    {
        $order = $this->order(1);
        self::assertNotFalse(as_next_scheduled_action(Orders::LATE, [$order->get_id()]));
        do_action(Orders::LATE, $order->get_id());
        self::assertSame('pending', self::fresh($order)->get_status(), 'they tried again meanwhile');

        self::wait();
        do_action(Orders::LATE, $order->get_id());
        self::assertSame('cancelled', self::fresh($order)->get_status());
        self::assertSame([], Tables::rows('SELECT * FROM %i', Tables::name('hold')));
        do_action(Orders::LATE, 0);
    }

    public function testCancelledDeletedAndBack(): void
    {
        $order = $this->order(2);
        $order->payment_complete();
        $order->update_status('cancelled');
        self::assertSame(0, $this->booked());
        $order->update_status('processing');
        self::assertSame(2, $this->booked());

        do_action('woocommerce_trash_order', $order->get_id());
        self::assertSame(0, $this->booked());
        do_action('woocommerce_untrash_order', $order->get_id());
        self::assertSame(2, $this->booked());

        $order->delete(true);
        self::assertSame(0, $this->booked());
        do_action('woocommerce_untrash_order', 0);
        Orders::changed(0, 'pending', 'processing', null); // some plugins say so without the order
    }

    public function testSomeSeatsRefunded(): void
    {
        self::choose($this->class, 2);
        self::cart()->add_to_cart($this->product, 3, 0, [], [Cart::SESSION => $this->class, 'for' => 'children']);
        $order = self::placed();
        $order->payment_complete();
        self::assertSame(5, $this->booked());

        [$first, $second] = array_keys($order->get_items());
        $refund = wc_create_refund(['order_id' => $order->get_id(), 'amount' => '30', 'line_items' => [$first => ['qty' => 2, 'refund_total' => 20], $second => ['qty' => 1, 'refund_total' => 10]]]);
        self::assertInstanceOf(\WC_Order_Refund::class, $refund);
        self::assertSame(2, $this->booked());

        self::fresh($order)->update_status('completed');
        self::assertSame(2, $this->booked(), 'the rest of the order moves on without them');
    }

    public function testPaidWhenTheSeatsAreGone(): void
    {
        $order = $this->order(6);
        self::wait();
        Ledger::hold('bob', $this->class, 1, 900);
        self::assertSame(['A paid order without its places'], self::letters(static fn() => $order->payment_complete()));
        self::assertSame(0, $this->booked());
        $notes = array_map(static fn(\stdClass $note): mixed => $note->content, wc_get_order_notes(['order_id' => $order->get_id()]));
        self::assertCount(1, array_filter($notes, static fn(mixed $note): bool => is_string($note) && str_contains($note, 'could not be booked: 2100-01-05')));
    }

    public function testPaidForASessionThatIsGone(): void
    {
        $order = $this->order(1);
        Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('session'), $this->class);

        self::assertSame(['A paid order without its places'], self::letters(static fn() => $order->payment_complete()));
        self::assertSame('processing', $order->get_status());
    }

    /**
     * @param \Closure(): mixed $do
     *
     * @return list<mixed> the subjects of the letters to the owner about seats
     */
    private static function letters(\Closure $do): array
    {
        $letters = [];
        $catch = static function (mixed $sent, mixed $letter) use (&$letters): bool {
            $letters[] = is_array($letter) ? $letter['subject'] ?? '' : '';

            return true;
        };
        add_filter('pre_wp_mail', $catch, 5, 2);
        $do();
        remove_filter('pre_wp_mail', $catch, 5);

        return array_values(array_filter($letters, static fn(mixed $subject): bool => is_string($subject) && str_contains($subject, 'places')));
    }

    private function booked(): int
    {
        return array_sum(array_map(static fn(array $row): int => is_numeric($row['seats'] ?? null) ? (int) $row['seats'] : 0, Tables::rows('SELECT seats FROM %i WHERE session = %d', Tables::name('booking'), $this->class)));
    }

    private function order(int $seats): \WC_Order
    {
        self::choose($this->class, $seats);

        return self::placed();
    }

    private static function placed(): \WC_Order
    {
        $id = WC()->checkout()->create_order(['payment_method' => '']);
        self::assertIsInt($id);
        self::session()->set('order_awaiting_payment', $id);
        $order = wc_get_order($id);
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }

    private static function fresh(\WC_Order $order): \WC_Order
    {
        $order = wc_get_order($order->get_id());
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }
}
