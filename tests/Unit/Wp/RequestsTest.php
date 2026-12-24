<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Stored;
use Sessions\Wp\Cart;
use Sessions\Wp\Check;
use Sessions\Wp\History;
use Sessions\Wp\Ledger;
use Sessions\Wp\Orders;
use Sessions\Wp\Prices;
use Sessions\Wp\PricesPage;
use Sessions\Wp\Requests;
use Sessions\Wp\Timetable;

/** The class of six needs the word of staff. */
final class RequestsTest extends ShopTestCase
{
    private static bool $there = false;

    /** @var list<string> the subjects of what was mailed */
    private array $mailed = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$there) {
            self::$there = true;
            Requests::register();
            get_role('administrator')?->add_cap('manage_woocommerce');
        }
        wp_set_current_user(1);
        Requests::set($this->product, true);
        add_filter('pre_wp_mail', $this->note(...), 5, 2);
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail', 5);
        wp_set_current_user(0);
        $_POST = [];
    }

    public function testNothingIsPaidBeforeStaffSayYes(): void
    {
        $order = $this->order();
        self::assertSame(['on-hold', null, false], [$order->get_status(), $order->get_date_paid(), $order->needs_payment()]);
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class), 'the seats are theirs');
        self::assertStringContainsString("<option value=\"{$order->get_id()}\">", $this->page());

        $this->answer($order, 'yes');
        $order = self::again($order);
        self::assertSame(['pending', true], [$order->get_status(), $order->needs_payment()]);
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class));
        self::assertSame([], Check::differences());
        self::assertNotSame([], array_filter($this->mailed, static fn(string $subject): bool => str_contains($subject, $order->get_order_number())));
        self::assertStringNotContainsString('Waiting for your answer', $this->page());
        self::assertStringContainsString("Order {$order->get_order_number()} was confirmed", $this->page());

        $order->payment_complete();
        self::assertSame('processing', self::again($order)->get_status());
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class));
    }

    public function testStaffSayNo(): void
    {
        $order = $this->order();
        $this->answer($order, 'no');
        self::assertSame('cancelled', self::again($order)->get_status());
        self::assertSame([[], 6], [Ledger::orders($this->class), self::left($this->class)]);
        $notes = array_map(static fn(\stdClass $note): string => Stored::text($note->content), wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'customer']));
        self::assertStringContainsString('cannot confirm', implode("\n", $notes));
    }

    public function testThereIsTimeToPayButNotForever(): void
    {
        $order = $this->order();
        Orders::late($order->get_id());
        self::assertSame('on-hold', self::again($order)->get_status(), 'staff have all the time they need');
        self::assertTrue(Requests::late(true, $order));

        $this->answer($order, 'yes');
        Orders::late($order->get_id());
        $order = self::again($order);
        self::assertSame('pending', $order->get_status());
        self::assertSame([false, false], [Requests::late(true, $order), Requests::late(false, $order)]);

        $order->update_meta_data('_sessions_pay_until', '1');
        $order->save();
        self::assertTrue(Requests::late(true, $order));
        Orders::late($order->get_id());
        self::assertSame('cancelled', self::again($order)->get_status());
        self::assertSame([], Ledger::orders($this->class));
    }

    public function testFreeNeedsNoPayment(): void
    {
        $product = wc_get_product($this->product);
        self::assertInstanceOf(\WC_Product::class, $product);
        $product->set_regular_price('0');
        $product->save();
        self::assertSame('0', Prices::usual($this->product));
        $order = $this->order();
        self::assertSame(['on-hold', 0.0], [$order->get_status(), (float) $order->get_total()]);
        $this->answer($order, 'yes');
        self::assertSame('processing', self::again($order)->get_status());
    }

    public function testTheBlockCheckoutKnowsItEarly(): void
    {
        self::choose($this->class, 1);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->delete_meta_data('_sessions_waits');
        $order->set_status('checkout-draft');
        self::assertTrue($order->needs_payment());
        do_action('woocommerce_store_api_checkout_update_order_meta', $order);
        self::assertFalse($order->needs_payment());
    }

    public function testAnswersThatCannotBe(): void
    {
        $order = $this->order();
        $this->answer($order, 'maybe');
        $this->answer($order, 'yes', 987654);
        self::assertSame('on-hold', self::again($order)->get_status());
        $this->answer($order, 'yes');
        $this->answer($order, 'no');
        self::assertSame('pending', self::again($order)->get_status(), 'answered once');
    }

    public function testEverythingElseIsPaidAtOnce(): void
    {
        Requests::set($this->product, false);
        self::choose($this->class, 1);
        self::assertTrue(self::cart()->needs_payment());
        self::assertSame('', self::texts(false));
        $order = $this->order();
        self::assertSame('processing', $order->get_status());
        self::assertSame('', self::texts(false, $order));
    }

    public function testEverybodyIsTold(): void
    {
        self::choose($this->class, 1);
        self::assertFalse(self::cart()->needs_payment());
        self::assertStringContainsString('We confirm this booking first', (string) wp_json_encode(array_map(static fn(mixed $line): array => Cart::describe([], $line), array_values(self::cart()->get_cart()))));
        self::cart()->empty_cart();

        $order = $this->order();
        self::assertStringContainsString('We confirm this booking first', self::texts(false, $order));
        self::assertStringContainsString("session={$this->class}\">Bookings</a>", self::texts(true, $order));
        ob_start();
        Requests::mail($order, true, true);
        self::assertStringContainsString("session={$this->class}\n", (string) ob_get_clean());
    }

    public function testTheShopOwnerChooses(): void
    {
        self::assertStringContainsString('name="ask" value="1" checked', self::prices($this->product));
        Requests::set($this->product, false);
        self::assertStringNotContainsString('value="1" checked', self::prices($this->product));
    }

    /** What the page after the order and the email say. */
    private static function texts(bool $staff, ?\WC_Order $order = null): string
    {
        ob_start();
        Requests::say($order);
        Requests::mail($order, $staff);

        return (string) ob_get_clean();
    }

    private static function prices(int $product): string
    {
        ob_start();
        PricesPage::show($product);

        return (string) ob_get_clean();
    }

    /** What the page of the session has about it. */
    private function page(): string
    {
        $session = Timetable::session($this->class);
        self::assertNotNull($session);

        return Requests::form($session) . History::table($this->class);
    }

    private function answer(\WC_Order $order, string $answer, ?int $session = null): void
    {
        $_POST = ['_wpnonce' => wp_create_nonce('sessions_answer'), 'session' => (string) ($session ?? $this->class), 'order' => (string) $order->get_id(), 'answer' => $answer];
        do_action('admin_post_sessions_answer');
        $_POST = [];
    }

    /** Two seats, as the checkout without a payment does it. */
    private function order(): \WC_Order
    {
        self::choose($this->class, 2);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();
        wc_clear_notices();

        return self::again($order);
    }

    private static function again(\WC_Order $order): \WC_Order
    {
        $order = wc_get_order($order->get_id());
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }

    private function note(mixed $done, mixed $mail): mixed
    {
        $this->mailed[] = Stored::text(Stored::list($mail)['subject'] ?? '');

        return $done;
    }
}
