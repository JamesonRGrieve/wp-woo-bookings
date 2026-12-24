<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Wp\Check;
use Sessions\Wp\Ledger;
use Sessions\Wp\Orders;
use Sessions\Wp\Takeover;
use Sessions\Wp\Timetable;

final class TakeoverTest extends ShopTestCase
{
    private const TITLES = 'ID,Status,Start date,End date,Product ID,Resource name,Person counts,Order ID,Order item ID';

    protected function tearDown(): void
    {
        remove_all_actions('admin_post_sessions_takeover');
        remove_all_filters('wp_redirect');
        add_filter('wp_redirect', '__return_false');
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
    }

    public function testATrialSavesNothing(): void
    {
        $line = $this->sold();
        $html = $this->bring([$this->row($line, 3), $this->row($this->sold(), 2, days: 1)], true);

        self::assertStringContainsString('A trial: nothing was saved.', $html);
        self::assertStringContainsString('Bookings brought over: 2, with 5 places. New sessions: 1.', $html);
        self::assertSame(0, Ledger::line($line->get_id()));
        self::assertCount(1, Timetable::between(self::START, self::START + 9 * 86400));
    }

    public function testATrialCountsThePlaces(): void
    {
        $html = $this->bring([$this->row($this->sold(), 4), $this->row($this->sold(), 3), $this->row($this->sold(), 2)], true);

        self::assertStringContainsString('Bookings brought over: 2, with 6 places.', $html);
        self::assertStringContainsString('Left out: 1', $html);
        self::assertStringContainsString('not enough places on 2100-01-05 09:00', $html);
    }

    public function testBookingsGetTheirPlaces(): void
    {
        $line = $this->sold();
        $other = $this->sold();
        $rows = [$this->row($line, 3), $this->row($other, 2, days: 1), $this->row($this->sold(), 1, days: 1)];
        self::assertStringContainsString('Bookings brought over: 3, with 6 places. New sessions: 1.', $this->bring($rows));

        self::assertSame(3, self::left($this->class));
        self::assertSame(3, Ledger::line($line->get_id()));
        self::assertSame(2, Ledger::line($other->get_id()));
        self::assertCount(2, Timetable::between(self::START, self::START + 9 * 86400));
        self::assertSame([], Check::differences(), 'each order says as many as it has');

        $again = $this->bring($rows);
        self::assertStringContainsString('Bookings brought over: 0, with 0 places. New sessions: 0.', $again);
        self::assertStringContainsString('Here already: 3.', $again);
        self::assertSame(3, self::left($this->class));
    }

    public function testTheOrderDecidesAboutThem(): void
    {
        $line = $this->sold();
        $this->bring([$this->row($line, 3)]);
        $order = self::order($line);
        $order->update_status('cancelled');
        self::assertSame(6, self::left($this->class));
        $order->update_status('processing');
        self::assertSame(3, self::left($this->class), 'as many as before, not the quantity of the line');
    }

    public function testTwoLinesOfOneOrder(): void
    {
        $line = $this->sold();
        $order = self::order($line);
        $second = $order->get_item($this->line($order));
        self::assertInstanceOf(\WC_Order_Item_Product::class, $second);
        $this->bring([$this->row($line, 1), $this->row($second, 2)]);

        self::assertSame(1, Ledger::line($line->get_id()));
        self::assertSame(2, Ledger::line($second->get_id()));
        self::assertSame(3, self::left($this->class));
    }

    public function testNotEnoughPlaces(): void
    {
        $line = $this->sold();
        $html = $this->bring([$this->row($line, 7)]);

        self::assertStringContainsString('not enough places', $html);
        self::assertSame('', $line->get_meta(Orders::SESSION));
        self::assertSame(6, self::left($this->class));
    }

    public function testWhatIsLeftOut(): void
    {
        $line = $this->sold();
        $good = $this->row($line, 1);
        $unpaid = $this->sold('pending');
        $html = $this->bring([
            ['status' => 'cancelled'] + $good,
            ['start' => '2001-01-05T09:00:00Z', 'end' => '2001-01-05T10:00:00Z'] + $good,
            ['id' => '91', 'end' => 'later'] + $good,
            ['id' => '92', 'status' => 'pending-confirmation'] + $good,
            ['id' => '93', 'order' => '0'] + $good,
            ['id' => '94'] + $this->row($unpaid, 1),
            ['id' => '95', 'product' => '987654'] + $good,
            ['id' => '96', 'room' => '<b>Barn'] + $good,
        ]);

        foreach ([
            'Over: 1. Cancelled: 1.',
            'Left out: 6',
            'Booking 91: its start or its end cannot be read.',
            'Booking 92: its status is &quot;pending-confirmation&quot;.',
            'Booking 93: it has no order here.',
            "Booking 94: order {$unpaid->get_order_id()} is not paid",
            'Booking 95: its product is gone.',
            'Booking 96: there is no room called &quot;&lt;b&gt;Barn&quot; here.',
        ] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertSame(6, self::left($this->class));
    }

    public function testALineHasOneBooking(): void
    {
        $line = $this->sold();
        $twice = $this->bring([$this->row($line, 1), $this->row($line, 2)]);
        self::assertStringContainsString('its line in the order has another booking here already', $twice);
        self::assertSame(1, Ledger::line($line->get_id()));

        self::assertStringContainsString('another booking here already', $this->bring([$this->row($line, 1, days: 1)]));
    }

    public function testTheResourceIsTheRoom(): void
    {
        $studio = Timetable::addRoom('Studio', 4);
        $this->bring([['room' => 'STUDIO'] + $this->row($this->sold(), 1)]);
        self::assertCount(1, Timetable::between(self::START, self::START + 86400, 0, $studio));
        self::assertSame(6, self::left($this->class));

        $file = self::file([$this->row($this->sold(), 1)]);
        self::assertStringContainsString('there is no room called', Takeover::run($file, 0, false), 'none was chosen');
    }

    public function testADayOfTwoMeetingsIsAnotherSession(): void
    {
        $course = Timetable::addSession($this->product, $this->room, [new Meeting(self::START + 86400, self::START + 90000), new Meeting(self::START + 93600, self::START + 97200)]);
        $row = ['start' => gmdate('Y-m-d\TH:i:sP', self::START + 86400), 'end' => gmdate('Y-m-d\TH:i:sP', self::START + 97200)] + $this->row($this->sold(), 1);
        self::assertStringContainsString('New sessions: 1.', $this->bring([$row]));
        self::assertSame([], Ledger::orders($course));
    }

    public function testThePage(): void
    {
        Takeover::register();
        $user = get_users(['role' => 'administrator', 'number' => 1])[0] ?? null;
        self::assertInstanceOf(\WP_User::class, $user);
        wp_set_current_user($user->ID);
        $target = '';
        add_filter('wp_redirect', static function (mixed $address) use (&$target): string {
            $target = is_string($address) ? $address : '';

            return '';
        }, 1);
        $_POST = ['_wpnonce' => wp_create_nonce('sessions_takeover'), 'trial' => '1'];
        do_action('admin_post_sessions_takeover');
        self::assertStringContainsString('takeover=1', $target);

        $page = self::page();
        self::assertStringContainsString('These columns are missing: id, status', $page, 'there was no file');
        self::assertStringContainsString('type="file"', $page);
        self::assertStringContainsString("value=\"{$this->room}\">Hall", $page);
        self::assertStringNotContainsString('missing', self::page(), 'it says so once');
    }

    private static function page(): string
    {
        ob_start();
        Takeover::show();

        return (string) ob_get_clean();
    }

    /** @param list<array<string, string>> $rows */
    private function bring(array $rows, bool $trial = false): string
    {
        return Takeover::run(self::file($rows), $this->room, $trial);
    }

    /** @param list<array<string, string>> $rows */
    private static function file(array $rows): string
    {
        $text = self::TITLES;
        foreach ($rows as $row) {
            $cells = array_map(static fn(string $name): string => '"' . str_replace('"', '""', $row[$name] ?? '') . '"', ['id', 'status', 'start', 'end', 'product', 'room', 'people', 'order', 'item']);
            $text .= "\n" . implode(',', $cells);
        }

        return $text;
    }

    /** @return array<string, string> */
    private function row(\WC_Order_Item_Product $line, int $people, int $days = 0): array
    {
        $meeting = self::meeting($days);

        return [
            'id' => '90',
            'status' => 'paid',
            'start' => gmdate('Y-m-d\TH:i:sP', $meeting->start),
            'end' => gmdate('Y-m-d\TH:i:sP', $meeting->end),
            'product' => (string) $this->product,
            'room' => '',
            'people' => "{\"5\":{$people}}",
            'order' => (string) $line->get_order_id(),
            'item' => (string) $line->get_id(),
        ];
    }

    /** What the other plugin sold: one of a product, however many people come. */
    private function sold(string $status = 'processing'): \WC_Order_Item_Product
    {
        $order = wc_create_order(['status' => $status]);
        self::assertInstanceOf(\WC_Order::class, $order);
        $line = $order->get_item($this->line($order));
        self::assertInstanceOf(\WC_Order_Item_Product::class, $line);

        return $line;
    }

    private function line(\WC_Order $order): int
    {
        $product = wc_get_product($this->product);
        self::assertInstanceOf(\WC_Product::class, $product);

        return $order->add_product($product);
    }

    private static function order(\WC_Order_Item_Product $line): \WC_Order
    {
        $order = wc_get_order($line->get_order_id());
        self::assertInstanceOf(\WC_Order::class, $order);

        return $order;
    }
}
