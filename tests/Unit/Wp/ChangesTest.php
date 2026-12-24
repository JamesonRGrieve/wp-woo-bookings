<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Stored;
use Sessions\Wp\Attendees;
use Sessions\Wp\Changes;
use Sessions\Wp\Charge;
use Sessions\Wp\Check;
use Sessions\Wp\Ledger;
use Sessions\Wp\Prices;
use Sessions\Wp\Rules;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

/** The class and the other date are within the year, unlike those of the other tests. */
final class ChangesTest extends ShopTestCase
{
    private static bool $there = false;

    private int $later = 0;

    /** @var list<string> the subjects of what was mailed to the shop owner */
    private array $mailed = [];

    /** The last text that was mailed to the shop owner. */
    private string $last = '';

    /** Where the customer was sent. */
    private string $target = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$there) {
            self::$there = true;
            Changes::register();
            Charge::register();
        }
        $this->class = Timetable::addSession($this->product, $this->room, [self::soon(10)], 6);
        $this->later = Timetable::addSession($this->product, $this->room, [self::soon(20)], 6);
        Rules::set(Rules::MOVE, '48');
        Rules::set(Rules::CANCEL, '72');
        add_filter('pre_wp_mail', $this->note(...), 5, 2);
        add_filter('wp_redirect', $this->follow(...), 5);
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail', 5);
        remove_all_filters('wp_redirect', 5);
        Rules::set(Rules::MOVE, '');
        Rules::set(Rules::CANCEL, '');
        Rules::set(Rules::PRICES, '');
        Rules::set(Rules::FEE, '');
        Rules::set(Rules::FEE_HOURS, '');
    }

    public function testNotUnlessTheShopOwnerAllowsIt(): void
    {
        Rules::set(Rules::MOVE, '');
        Rules::set(Rules::CANCEL, '');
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

    public function testNobodyMovesToAPrivateDate(): void
    {
        [$order, $item] = $this->order(1);
        Timetable::hide($this->later, true);
        self::assertStringNotContainsString('Another date', self::page($order));
        self::send($order, $item, $this->later);
        self::assertStringContainsString('nothing was changed', self::said());
    }

    public function testADateThatCannotBe(): void
    {
        [$order, $item] = $this->order(3);
        $mug = Timetable::addSession(self::product('Mug'), $this->room, [self::soon(20)]);
        $begun = Timetable::addSession($this->product, $this->room, [new Meeting(time() - 60, time() + 3600)]);
        Ledger::hold('bob', $this->later, 4, 900);
        self::assertStringContainsString('Hall, only 2 left</option>', self::page($order));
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

    public function testOnlySomeOfThemMove(): void
    {
        [$order, $item] = $this->order(3);
        $this->names($item);
        $line = self::line($order, $item);
        $line->set_total('25');
        $line->set_taxes(['total' => [7 => '1.00'], 'subtotal' => [7 => '1.20']]);
        $line->update_meta_data('_reduced_stock', '3');
        $line->update_meta_data('other', ['a' => 'b']);
        $line->save();
        self::assertMatchesRegularExpression('/value="1" checked> Cy</', self::page($order));

        self::send($order, $item, $this->later, null, ['', '1']);
        self::assertStringContainsString('First aid × 1 was moved from', self::page($order));
        $order = self::again($order);
        self::assertSame([[$order->get_id() => 2], [$order->get_id() => 1]], [Ledger::orders($this->class), Ledger::orders($this->later)]);
        $new = (int) array_key_last($order->get_items());
        self::assertSame([['Bo', 'Di'], ['Cy']], [array_column(Attendees::known($item), 'name'), array_column(Attendees::known($new), 'name')]);
        [$old, $new] = [self::line($order, $item), self::line($order, $new)];
        self::assertSame([2, 1], [$old->get_quantity(), $new->get_quantity()]);
        self::assertSame([16.67, 8.33, 20.0, 10.0], array_map(floatval(...), [$old->get_total(), $new->get_total(), $old->get_subtotal(), $new->get_subtotal()]));
        self::assertSame([0.67, 0.33], array_map(floatval(...), [$old->get_total_tax(), $new->get_total_tax()]));
        self::assertSame(['2', '1', ['a' => 'b']], [$old->get_meta('_reduced_stock'), $new->get_meta('_reduced_stock'), $new->get_meta('other')]);
        self::assertSame([], Check::differences());
    }

    public function testNobodyMoves(): void
    {
        [$order, $item] = $this->order(2);
        self::send($order, $item, $this->later, null, ['', '7']);
        self::assertStringContainsString('choose who moves', self::said());
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class));
    }

    public function testSomeOfThemPayToMove(): void
    {
        Rules::set(Rules::FEE, '4');
        [$order, $item] = $this->order(3);
        $this->names($item);
        self::send($order, $item, $this->later, null, ['0', '2']);
        $extra = $this->extra($order, $item);
        self::assertSame([4.0, 4], [(float) $extra->get_total(), self::left($this->later)], 'one fee, two places held');
        $extra->payment_complete();
        self::assertSame([[$order->get_id() => 1], [$order->get_id() => 2]], [Ledger::orders($this->class), Ledger::orders($this->later)]);
        self::assertSame(['Cy'], array_column(Attendees::known($item), 'name'));
        self::assertSame([], Check::differences());
    }

    public function testAfterARefundTheyMoveTogether(): void
    {
        [$order, $item] = $this->order(3);
        wc_create_refund(['order_id' => $order->get_id(), 'amount' => '10', 'line_items' => [$item => ['qty' => 1, 'refund_total' => 10]]]);
        self::assertStringNotContainsString('Who moves?', self::page($order));
        self::send($order, $item, $this->later, null, ['0']);
        self::assertStringContainsString('nothing was changed', self::said());
        self::send($order, $item, $this->later);
        self::assertSame([[], [$order->get_id() => 2]], [Ledger::orders($this->class), Ledger::orders($this->later)]);
    }

    public function testTwoChangesInTheSameMoment(): void
    {
        [$order, $item] = $this->order(3);
        $other = static function (mixed $query) use ($item): string {
            $query = Stored::text($query);

            return str_starts_with($query, 'SELECT seats') && str_contains($query, "item = {$item} FOR UPDATE") ? 'SELECT 2 AS seats' : $query;
        };
        add_filter('query', $other);
        self::send($order, $item, $this->later, null, ['0']);
        remove_filter('query', $other);
        self::assertStringContainsString('nothing was changed', self::said());
        self::assertCount(1, self::again($order)->get_items());
        self::assertSame(3, self::line(self::again($order), $item)->get_quantity());
    }

    public function testADateThatCostsLess(): void
    {
        Rules::set(Rules::PRICES, '1');
        Prices::set($this->product, 0, $this->later, 0, '7.50');
        [$order, $item] = $this->order(2);
        self::assertStringContainsString('Hall, $2.50 less for each</option>', self::page($order));
        self::send($order, $item, $this->later);
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->later));
        self::assertStringContainsString('was moved from', self::page($order));
        self::assertStringContainsString('costs $5.00 less. Nothing was refunded', $this->last);
    }

    public function testADateThatCostsMoreIsPaidFirst(): void
    {
        Rules::set(Rules::PRICES, '1');
        Rules::set(Rules::FEE, '4');
        Prices::set($this->product, 0, $this->later, 0, '12.50');
        [$order, $item] = $this->order(2);
        self::assertStringContainsString('Hall, $2.50 more for each</option>', self::page($order));
        self::assertStringContainsString('Moving costs $4.00', self::page($order));
        self::send($order, $item, $this->later);
        $extra = $this->extra($order, $item);
        self::assertStringContainsString($extra->get_order_key(), $this->target);
        self::assertSame([9.0, 'pending', 'ann@example.org'], [(float) $extra->get_total(), $extra->get_status(), $extra->get_billing_email()]);
        self::assertSame([[$order->get_id() => 2], [], 4], [Ledger::orders($this->class), Ledger::orders($this->later), self::left($this->later)], 'held, but not moved');
        self::assertSame([], $this->mailed);

        do_action('woocommerce_before_pay_action', $extra);
        self::assertSame(['', 4], [self::said(), self::left($this->later)]);
        $extra->payment_complete();
        self::assertSame('completed', $extra->get_status());
        self::assertSame([[], [$order->get_id() => 2], 4], [Ledger::orders($this->class), Ledger::orders($this->later), self::left($this->later)]);
        self::assertSame(['A customer moved a booking'], $this->mailed);
        self::assertSame(20.0, (float) self::again($order)->get_total());

        $extra->update_status('processing');
        self::assertCount(1, $this->mailed, 'only once');
    }

    public function testAFeeOnlyShortlyBefore(): void
    {
        Rules::set(Rules::FEE, '4');
        Rules::set(Rules::FEE_HOURS, '239');
        [$order] = $this->order(1);
        self::assertStringNotContainsString('to pay', self::page($order));
        Rules::set(Rules::FEE_HOURS, '241');
        self::assertStringContainsString('$4.00 to pay', self::page($order));
        $order->update_meta_data('_sessions_waits', 'yes');
        $order->set_status('on-hold');
        $order->save();
        self::assertStringNotContainsString('Another date', self::page($order), 'nobody pays a fee for what staff have not confirmed');
    }

    public function testAMoveThatIsNeverPaid(): void
    {
        Rules::set(Rules::FEE, '4');
        [$order, $item] = $this->order(2);
        self::send($order, $item, $this->later);
        $first = $this->extra($order, $item);
        self::send($order, $item, $this->later);
        $second = $this->extra($order, $item);
        self::assertNotSame($first->get_id(), $second->get_id());
        self::assertSame(['cancelled', 4], [self::again($first)->get_status(), self::left($this->later)], 'who chooses again holds the places once');

        self::wait();
        do_action('sessions_order_late', $second->get_id());
        self::assertSame(['cancelled', 6], [self::again($second)->get_status(), self::left($this->later)]);
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class));
    }

    public function testPaidTooLate(): void
    {
        Rules::set(Rules::FEE, '4');
        [$order, $item] = $this->order(2);
        self::send($order, $item, $this->later);
        $extra = $this->extra($order, $item);
        self::wait();
        Ledger::hold('bob', $this->later, 5, 900);
        do_action('woocommerce_before_pay_action', $extra);
        self::assertStringContainsString('your booking stays as it is', self::said());

        $extra->payment_complete();
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class));
        self::assertStringContainsString('could not be moved', $this->last);
    }

    public function testTheLastPlaceWentInTheSameMoment(): void
    {
        Rules::set(Rules::FEE, '4');
        [$order, $item] = $this->order(2);
        $gone = static function (mixed $query): string {
            $query = Stored::text($query);

            return str_starts_with($query, 'REPLACE') && str_contains($query, 'until') ? 'broken' : $query;
        };
        Tables::database()->suppress_errors();
        add_filter('query', $gone);
        self::send($order, $item, $this->later);
        remove_filter('query', $gone);
        Tables::database()->suppress_errors(false);
        self::assertStringContainsString('nothing was changed', self::said());
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class));
    }

    public function testABookingCancelledBeforeItsMoveIsPaid(): void
    {
        Rules::set(Rules::FEE, '4');
        [$order, $item] = $this->order(1);
        self::send($order, $item, $this->later);
        $extra = $this->extra($order, $item);
        self::send($order, $item);
        $extra = self::again($extra);
        self::assertSame(['cancelled', 6, 6], [$extra->get_status(), self::left($this->class), self::left($this->later)]);
        do_action('woocommerce_before_pay_action', $extra);
        self::assertStringContainsString('can no longer be moved', self::said());
        $extra->payment_complete();
        self::assertStringContainsString('could not be moved', $this->last);
        self::assertSame(6, self::left($this->later));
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
        if (Stored::text($mail['to'] ?? '') === Stored::text(get_option('admin_email')) && preg_match('/^A (customer|booking)/', Stored::text($mail['subject'] ?? '')) === 1) {
            $this->last = Stored::text($mail['message'] ?? '');
            $this->mailed[] = Stored::text($mail['subject'] ?? '');
        }

        return $sent;
    }

    private function follow(mixed $target): string
    {
        return $this->target = Stored::text($target);
    }

    /** The order that has to be paid before a line moves. */
    private function extra(\WC_Order $order, int $item): \WC_Order
    {
        $extra = wc_get_order(Stored::number(self::line(self::again($order), $item)->get_meta(Charge::OPEN)));
        self::assertInstanceOf(\WC_Order::class, $extra);

        return $extra;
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

    private static function line(\WC_Order $order, int $item): \WC_Order_Item_Product
    {
        $line = $order->get_item($item);
        self::assertInstanceOf(\WC_Order_Item_Product::class, $line);

        return $line;
    }

    private function names(int $item): void
    {
        foreach (['Bo', 'Cy', 'Di'] as $number => $name) {
            Tables::run('REPLACE INTO %i (item, number, name, email) VALUES (%d, %d, %s, %s)', Tables::name('attendee'), $item, $number, $name, '');
        }
    }

    private static function again(\WC_Order $order): \WC_Order
    {
        $order = wc_get_order($order->get_id());
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }

    /** @param ?list<string> $who */
    private static function send(\WC_Order $order, int $item, ?int $to = null, ?string $key = null, ?array $who = null): void
    {
        $_POST = ['order' => (string) $order->get_id(), 'key' => $key ?? $order->get_order_key(), 'sessions_line' => (string) $item] + ($to === null ? [] : ['sessions_to' => (string) $to]) + ($who === null ? [] : ['sessions_who' => $who]);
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
