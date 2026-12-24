<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Stored;
use Sessions\Wp\Attendees;
use Sessions\Wp\Changes;
use Sessions\Wp\Ledger;
use Sessions\Wp\Prices;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

/** The class and the other date are within the year, unlike those of the other tests. */
final class ChangesTest extends ShopTestCase
{
    private static bool $there = false;

    private int $later = 0;

    /** @var list<string> the subjects of what was mailed to the shop owner */
    private array $mailed = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$there) {
            self::$there = true;
            Changes::register();
        }
        $this->class = Timetable::addSession($this->product, $this->room, [self::soon(10)], 6);
        $this->later = Timetable::addSession($this->product, $this->room, [self::soon(20)], 6);
        Changes::allow(Changes::MOVE, '48');
        Changes::allow(Changes::CANCEL, '72');
        add_filter('pre_wp_mail', $this->note(...), 5, 2);
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail', 5);
        Changes::allow(Changes::MOVE, '');
        Changes::allow(Changes::CANCEL, '');
    }

    public function testNotUnlessTheShopOwnerAllowsIt(): void
    {
        Changes::allow(Changes::MOVE, '');
        Changes::allow(Changes::CANCEL, '');
        [$order, $item] = $this->order(2);
        self::assertSame(['', ''], [self::page($order), self::mail($order)]);

        self::send($order, $item, $this->later);
        self::assertStringContainsString('can no longer be changed', self::said());
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class));
    }

    public function testMovingToAnotherDate(): void
    {
        [$order, $item] = $this->order(2);
        $page = self::page($order);
        self::assertStringContainsString("<option value=\"{$this->later}\">", $page);
        self::assertStringNotContainsString("<option value=\"{$this->class}\">", $page);
        self::assertStringContainsString('Yes, cancel it', $page);

        self::send($order, $item, $this->later);
        self::assertSame([[], [$order->get_id() => 2]], [Ledger::orders($this->class), Ledger::orders($this->later)]);
        self::assertStringContainsString('was moved from', self::page($order), 'the page says so');
        $order = self::again($order);
        $line = $order->get_item($item);
        self::assertInstanceOf(\WC_Order_Item_Product::class, $line);
        self::assertSame(wp_date('Y-m-d H:i', self::soon(20)->start), substr(Stored::text($line->get_meta('Date')), 0, 16));
        self::assertCount(1, Stored::list($line->get_meta('Date', false)));
        self::assertContains('A customer moved a booking', $this->mailed);

        $order->update_status('completed');
        self::assertSame([[], [$order->get_id() => 2]], [Ledger::orders($this->class), Ledger::orders($this->later)], 'the order knows it too');
    }

    public function testADateThatCannotBe(): void
    {
        [$order, $item] = $this->order(3);
        $mug = Timetable::addSession(self::product('Mug'), $this->room, [self::soon(20)]);
        $begun = Timetable::addSession($this->product, $this->room, [new Meeting(time() - 60, time() + 3600)]);
        Ledger::hold('bob', $this->later, 4, 900);
        self::assertStringNotContainsString('<option value="' . $this->later, self::page($order));
        foreach ([$this->later, $this->class, $mug, $begun, 987654, 0] as $to) {
            self::send($order, $item, $to);
            self::assertStringContainsString('nothing was changed', self::said());
        }
        self::assertSame([$order->get_id() => 3], Ledger::orders($this->class));
        self::assertSame([], $this->mailed);
    }

    public function testOnlyToADateForTheSamePrice(): void
    {
        $child = Prices::addKind($this->product, 'Child', '8');
        Prices::addKind($this->product, 'Adult', '20');
        $_POST = ['sessions_session' => (string) $this->class, 'sessions_kinds' => [$this->class => [$child => '2']]];
        do_action('wp_loaded');
        [$order, $item] = $this->order(0);
        Prices::set($this->product, 0, $this->later, $child, '9');
        self::assertStringNotContainsString('Another date', self::page($order));
        self::send($order, $item, $this->later);
        self::assertStringContainsString('nothing was changed', self::said());

        Prices::set($this->product, 0, $this->later, $child, '');
        self::send($order, $item, $this->later);
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->later));
    }

    public function testADateThatIsRemovedInTheSameMoment(): void
    {
        [$order, $item] = $this->order(1);
        $gone = static function (mixed $query): string {
            $query = Stored::text($query);

            return str_starts_with($query, 'UPDATE') && str_contains($query, 'SET seats = 0') ? 'broken' : $query;
        };
        Tables::database()->suppress_errors();
        add_filter('query', $gone);
        self::send($order, $item, $this->later);
        remove_filter('query', $gone);
        Tables::database()->suppress_errors(false);

        self::assertStringContainsString('nothing was changed', self::said());
        self::assertSame([$order->get_id() => 1], Ledger::orders($this->class));
    }

    public function testCancelling(): void
    {
        [$order, $item] = $this->order(2);
        Tables::run('REPLACE INTO %i (item, number, name, email) VALUES (%d, 0, %s, %s)', Tables::name('attendee'), $item, 'Bo', '');
        self::send($order, $item);
        self::assertSame(6, self::left($this->class));
        self::assertSame([], Tables::rows('SELECT * FROM %i', Tables::name('attendee')));
        self::assertContains('A customer cancelled a booking', $this->mailed);
        $order = self::again($order);
        self::assertSame(0.0, (float) $order->get_total_refunded(), 'staff decide about the money');
        self::assertSame([], Attendees::of($order, $this->class));

        $order->update_status('completed');
        self::assertSame(6, self::left($this->class), 'it is not booked again');
        self::assertStringContainsString('was cancelled', self::page($order));
        self::assertSame('', self::page($order));
        self::send($order, $item);
        self::assertStringContainsString('can no longer be changed', self::said());
    }

    public function testNotTooLate(): void
    {
        [$order] = $this->order(1);
        Tables::run('UPDATE %i SET start_at = %d WHERE session = %d', Tables::name('meeting'), time() + 60 * 3600, $this->class);
        $page = self::page($order);
        self::assertStringContainsString('Another date', $page);
        self::assertStringNotContainsString('Yes, cancel it', $page);

        Ledger::hold('bob', $this->later, 6, 900);
        self::assertSame('', self::page($order), 'there is no other date, and it is too late to cancel');
        Tables::run('UPDATE %i SET start_at = %d WHERE session = %d', Tables::name('meeting'), time() + 40 * 3600, $this->class);
        self::assertSame('', self::mail($order));
    }

    public function testOnlyWithTheKeyOfTheOrder(): void
    {
        [$order, $item] = $this->order(1);
        self::send($order, $item, null, 'wc_order_guess');
        self::assertSame(5, self::left($this->class));
    }

    public function testNoOrderNoForm(): void
    {
        $this->expectOutputString('');
        Changes::show(null);
    }

    public function testTheEmailSaysWhere(): void
    {
        [$order] = $this->order(1);
        self::assertStringContainsString('#sessions_changes">Change your booking</a>', self::mail($order));
        self::assertStringContainsString('Can you not come? http', self::mail($order, false, true));
        self::assertSame('', self::mail($order, true));
    }

    private static function soon(int $days): Meeting
    {
        $start = intdiv(time(), 3600) * 3600 + $days * 86400;

        return new Meeting($start, $start + 7200);
    }

    private function note(mixed $sent, mixed $mail): mixed
    {
        $mail = Stored::list($mail);
        if (Stored::text($mail['to'] ?? '') === Stored::text(get_option('admin_email')) && str_starts_with(Stored::text($mail['subject'] ?? ''), 'A customer')) {
            $this->mailed[] = Stored::text($mail['subject'] ?? '');
        }

        return $sent;
    }

    /** @return array{\WC_Order, int} the order and its only line */
    private function order(int $seats): array
    {
        if ($seats > 0) { // else they are in the cart already
            self::choose($this->class, $seats);
        }
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();
        wc_clear_notices();

        return [$order, (int) array_key_first($order->get_items())];
    }

    private static function again(\WC_Order $order): \WC_Order
    {
        $order = wc_get_order($order->get_id());
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }

    private static function send(\WC_Order $order, int $item, ?int $to = null, ?string $key = null): void
    {
        $_POST = ['order' => (string) $order->get_id(), 'key' => $key ?? $order->get_order_key(), 'sessions_line' => (string) $item] + ($to === null ? [] : ['sessions_to' => (string) $to]);
        do_action('wp_loaded');
        $_POST = [];
    }

    private static function page(\WC_Order $order): string
    {
        ob_start();
        Changes::show(self::again($order));

        return (string) ob_get_clean();
    }

    private static function mail(\WC_Order $order, bool $staff = false, bool $plain = false): string
    {
        ob_start();
        Changes::mention($order, $staff, $plain);

        return (string) ob_get_clean();
    }
}
