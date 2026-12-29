<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use PHPUnit\Framework\Attributes\DataProvider;
use Sessions\Kind;
use Sessions\Meeting;
use Sessions\Room;
use Sessions\Session;
use Sessions\Stored;
use Sessions\Wp\Check;
use Sessions\Wp\History;
use Sessions\Wp\Ledger;
use Sessions\Wp\Orders;
use Sessions\Wp\Prices;
use Sessions\Wp\Rules;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;
use Sessions\Wp\TimetablePage;

final class TimetablePageTest extends ShopTestCase
{
    private const ACTIONS = ['sessions_room', 'sessions_plan', 'sessions_change', 'sessions_remove', 'sessions_rules', 'sessions_prices', 'sessions_book', 'sessions_move', 'sessions_retime', 'sessions_list', 'sessions_copy'];

    private string $target = '';

    protected function setUp(): void
    {
        parent::setUp();
        get_role('administrator')?->add_cap('manage_woocommerce');
        wp_set_current_user(0);
        wp_set_current_user(1);
        add_filter('wp_redirect', $this->follow(...), 5);
        remove_all_actions('admin_menu'); // WooCommerce's own expect a whole admin page
        TimetablePage::register();
        do_action('admin_menu');
    }

    protected function tearDown(): void
    {
        remove_all_filters('wp_redirect');
        add_filter('wp_redirect', '__return_false');
        array_map(remove_all_actions(...), ['admin_menu', 'toplevel_page_sessions', ...array_map(static fn(string $action): string => "admin_post_{$action}", self::ACTIONS)]);
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
    }

    public function testItStartsWithARoom(): void
    {
        self::clear();
        $html = self::page();

        self::assertStringContainsString('Start with a room', $html);
        self::assertStringNotContainsString('Plan sessions', $html);
        self::assertStringContainsString('Add a room</h1>', self::page(['room' => '0']));
        self::assertStringContainsString('Bring bookings over from WooCommerce Bookings</h1>', self::page(['takeover' => '1']));
    }

    public function testTheMonth(): void
    {
        Ledger::book(11, $this->class, [101 => 2], '');
        $html = self::page(['month' => '2100-01']);
        self::assertStringContainsString('January 2100', $html);
        self::assertStringContainsString("session={$this->class}\">2100-01-05 09:00 – 12:00</a></td>", $html);
        self::assertStringContainsString("prices={$this->product}\">First aid</a></td><td>Hall</td><td>2</td><td>4</td>", $html);
        self::assertStringContainsString('month=2100-02', $html);
        self::assertStringContainsString('month=2099-12', $html);
        self::assertStringContainsString('<td>10</td>', $html);

        $other = Timetable::addSession(987654, $this->room, [self::meeting()]);
        Ledger::book(12, $other, [102 => 7], '');
        $html = self::page(['month' => '2100-01']);
        self::assertStringContainsString('1 (1 other session is in the room)', $html);
        self::assertStringContainsString('Product 987654, which is gone', $html);
        self::assertStringContainsString('Nothing is planned in this month', self::page());
    }

    public function testANewRoomAndAChangedOne(): void
    {
        $this->send('sessions_room', ['name' => 'O\\\'Brien <b>Hall</b>', 'size' => '12', 'address' => '1 Main Street', 'zone' => 'America/Edmonton']);
        self::assertStringEndsWith('result=saved', $this->target);
        $id = (int) array_key_last(array_filter(Timetable::rooms(), static fn(Room $room): bool => $room->name === "O'Brien Hall"));
        $html = self::page(['room' => (string) $id]);
        self::assertStringContainsString('Edit a room</h1>', $html);
        self::assertStringContainsString('1 Main Street', $html);
        self::assertStringContainsString('<option selected="selected" value="America/Edmonton"', $html);

        $this->send('sessions_room', ['room' => (string) $id, 'name' => 'Hall 2', 'size' => '8', 'zone' => 'UTC+5.5']);
        self::assertSame(['Hall 2', 8, '+05:30'], [Timetable::room($id)?->name, Timetable::room($id)?->size, Timetable::room($id)?->zone->getName()]);
        self::assertStringContainsString('<option selected="selected" value="UTC+5.5"', self::page(['room' => (string) $id]));
        $this->send('sessions_room', ['room' => (string) $id, 'name' => 'Hall 2', 'size' => '8', 'zone' => 'UTC+0']);
        self::assertStringContainsString('<option selected="selected" value="UTC+0"', self::page(['room' => (string) $id]));
    }

    public function testARoomThatCannotBe(): void
    {
        foreach ([['name' => ' ', 'zone' => 'UTC'], ['name' => 'Hall', 'zone' => 'Moon/Base'], ['name' => 'Hall', 'zone' => ''], ['name' => 'Hall', 'zone' => 'UTC', 'room' => '987654']] as $fields) {
            $this->send('sessions_room', $fields);
            self::assertStringEndsWith('result=wrong', $this->target);
        }
        self::assertCount(1, Timetable::rooms());
    }

    public function testPlanning(): void
    {
        $html = self::page(['plan' => '1']);
        self::assertStringContainsString('value="1"> Monday</label>', $html);
        self::assertStringContainsString('value="7"> Sunday</label>', $html);
        self::assertStringContainsString("<option value=\"{$this->room}\">Hall</option>", $html);

        $fields = ['product' => (string) $this->product, 'room' => (string) $this->room, 'days' => ['1', '3', '9'], 'time' => '18:00', 'length' => '90', 'from' => '2100-03-01', 'until' => '2100-03-14', 'weeks' => '1', 'except' => '2100-03-03, 2100-03-10', 'most' => '4', 'over' => '1'];
        $this->send('sessions_plan', $fields);
        self::assertStringEndsWith('month=2100-03&result=planned&count=2', $this->target);
        $made = Timetable::between(4107542400, 4110220800);
        self::assertSame([[4, true], [4, true]], array_map(static fn(Session $session): array => [$session->most, $session->over], $made));
        self::assertStringContainsString('2 sessions were added', self::page(['result' => 'planned', 'count' => '2']));

        $this->send('sessions_plan', ['days' => ['5'], 'until' => '', 'from' => '2100-03-05', 'most' => ''] + $fields);
        self::assertStringEndsWith('count=1', $this->target);
        self::assertCount(1, array_filter(Timetable::between(4107542400, 4110220800), static fn(Session $session): bool => $session->most === null));

        $this->send('sessions_plan', ['days' => ['6'], 'until' => '', 'from' => '2100-03-06', 'time' => '09:00', 'length' => '30', 'close' => '12:00', 'pause' => '15'] + $fields);
        self::assertStringEndsWith('count=4', $this->target);
    }

    public function testAPlanThatCannotBe(): void
    {
        $fields = ['product' => (string) $this->product, 'room' => (string) $this->room, 'days' => ['1'], 'time' => '18:00', 'length' => '90', 'from' => '2100-03-01', 'weeks' => '1'];
        foreach ([['product' => '0'], ['days' => []], ['time' => '25:00'], ['room' => '987654'], ['length' => '0'], ['close' => '18:30']] as $wrong) {
            $this->send('sessions_plan', $wrong + $fields);
            self::assertStringEndsWith('plan=1&result=wrong', $this->target);
        }
        self::assertStringContainsString('Nothing was saved', self::page(['plan' => '1', 'result' => 'wrong']));
    }

    public function testOneSession(): void
    {
        self::choose($this->class, 2);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_first_name' => 'Ann', 'billing_last_name' => 'Lee', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();
        Ledger::book(987654, $this->class, [102 => 1], '');
        $lines = array_keys(Orders::seats($order)[$this->class] ?? []);
        self::assertCount(1, $lines);
        self::assertSame([['item' => (string) $lines[0], 'seats' => '2']], Tables::rows('SELECT item, seats FROM %i WHERE order_id = %d', Tables::name('booking'), $order->get_id()));
        Tables::run('REPLACE INTO %i (item, number, name, email) VALUES (%d, 0, %s, %s)', Tables::name('attendee'), $lines[0], 'Bo <i>', 'bo@example.org');
        $html = self::page(['session' => (string) $this->class]);

        self::assertStringContainsString('First aid</h1>', $html);
        self::assertStringContainsString('2100-01-05 09:00 – 12:00, Hall. Seats left: 3', $html);
        self::assertStringContainsString('<td>Ann Lee</td><td>ann@example.org</td><td>2</td><td>Bo &lt;i&gt; (bo@example.org)<br><em>Not known yet</em></td>', $html);
        self::assertStringNotContainsString('Remove this session', $html);

        $this->send('sessions_change', ['session' => (string) $this->class, 'most' => '6', 'private' => '1']);
        self::assertStringContainsString('sessions_key=' . (Timetable::session($this->class)->secret ?? '?'), self::page(['session' => (string) $this->class]));
        self::assertStringContainsString('(private)', self::page(['month' => '2100-01']));
        self::assertStringContainsString('Private: ∅ → ✓', self::page(['history' => '1']));
        $this->send('sessions_change', ['session' => (string) $this->class, 'most' => '20', 'over' => '1']);
        self::assertSame([20, true], [Timetable::session($this->class)?->most, Timetable::session($this->class)?->over]);
        $this->send('sessions_change', ['session' => (string) $this->class, 'most' => '']);
        self::assertSame([null, false], [Timetable::session($this->class)?->most, Timetable::session($this->class)?->over]);
    }

    public function testAnotherTimeForASessionThatIsBooked(): void
    {
        $session = (string) $this->class;
        $loft = (string) Timetable::addRoom('Loft', 3);
        $this->send('sessions_book', ['session' => $session, 'first' => 'Ann', 'last' => 'Lee', 'seats' => ['0' => '2'], 'paid' => '1']);
        $page = self::page(['session' => $session]);
        foreach (['name="day[]" value="2100-01-05"', 'name="time[]" value="09:00"', 'name="length[]" value="180"', "value=\"{$this->room}\" selected"] as $part) {
            self::assertStringContainsString($part, $page);
        }
        $was = ['session' => $session, 'room' => (string) $this->room, 'day' => ['2100-01-05', ''], 'time' => ['09:00', ''], 'length' => ['180', '']];
        $this->send('sessions_retime', $was);
        self::assertStringEndsWith('result=saved', $this->target);
        self::assertStringNotContainsString('Changed from', self::page(['session' => $session]), 'nothing was changed');

        foreach ([['session' => '987654'], ['room' => '987654'], ['day' => ['', '']], ['day' => ['2100-02-30']], ['length' => ['0']], ['day' => ['2100-01-05', '2100-01-05'], 'time' => ['09:00', '10:00'], 'length' => ['180', '60']]] as $wrong) {
            $this->send('sessions_retime', $wrong + $was);
            self::assertStringEndsWith('result=wrong', $this->target);
        }

        $this->send('sessions_retime', ['room' => $loft, 'day' => ['2100-01-09', '2100-01-08'], 'time' => ['13:00', '10:00'], 'length' => ['60', '120']] + $was);
        self::assertStringEndsWith('result=saved', $this->target);
        $now = Timetable::session($this->class);
        self::assertNotNull($now);
        self::assertSame([(int) $loft, self::START + 3 * 86400 + 3600, 2], [$now->room, $now->start(), count($now->meetings)]);
        self::assertSame(['2100-01-08 10:00', '2100-01-09 13:00'], array_column(Tables::rows('SELECT clock FROM %i WHERE session = %d ORDER BY start_at', Tables::name('meeting'), $this->class), 'clock'));
        $order = wc_get_order((int) array_key_first(Ledger::orders($this->class)));
        self::assertInstanceOf(\WC_Order::class, $order);
        $item = array_values($order->get_items())[0] ?? null;
        self::assertInstanceOf(\WC_Order_Item_Product::class, $item);
        self::assertSame(['2100-01-08 10:00 – 12:00; 2100-01-09 13:00 – 14:00', 'Loft'], [$item->get_meta('Date'), $item->get_meta('Place')]);
        $notes = array_map(static fn(\stdClass $note): string => Stored::text($note->content), wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'customer']));
        self::assertStringContainsString('First aid has changed from 2100-01-05 09:00 – 12:00, Hall to 2100-01-08 10:00', implode("\n", $notes));
        self::assertStringContainsString('Changed from 2100-01-05', self::page(['session' => $session]));
    }

    public function testNotEverybodyFitsThere(): void
    {
        $loft = Timetable::addRoom('Loft', 3);
        $other = Timetable::addSession($this->product, $loft, [self::meeting()]);
        Ledger::book(987653, $other, [101 => 2], '');
        Ledger::book(987654, $this->class, [102 => 2], '');
        $sent = ['session' => (string) $this->class, 'room' => (string) $loft, 'day' => ['2100-01-05'], 'time' => ['11:00'], 'length' => ['60']];
        $this->send('sessions_retime', $sent);
        self::assertStringContainsString('result=crowded', $this->target);
        self::assertSame($this->room, Timetable::session($this->class)?->room);
        self::assertStringContainsString('Not everybody who booked fits', self::page(['session' => (string) $this->class, 'result' => 'crowded']));

        $this->send('sessions_retime', ['time' => ['12:00']] + $sent);
        self::assertStringEndsWith('result=saved', $this->target, 'after the other one there is room');
        self::assertSame([987654 => 2], Ledger::orders($this->class));
    }

    public function testAListFromASpreadsheet(): void
    {
        self::assertStringContainsString('Add many sessions', self::page(['bulk' => '1']));
        $product = wc_get_product($this->product);
        self::assertInstanceOf(\WC_Product::class, $product);
        $product->set_sku('AID-1');
        $product->save();
        $good = "Product,Room,Day,Time,Length,Most\nAID-1,Hall,2100-03-02,9:00,180,4\n\nAID-1;Hall;2100-03-03;10:00:00;60\nAID-1\tHall\t2100-03-04\t11:00\t60\t";
        foreach (['Nothing', 'AID-1,Attic,2100-03-02,09:00,60', 'AID-1,Hall,2100-02-30,09:00,60', 'AID-1,Hall,2100-03-02,nine,60', 'AID-1,Hall,2100-03-02,09:00,0', 'AID-1,Hall,2100-03-02,09:00,60,few', ',Hall,2100-03-02,09:00,60'] as $bad) {
            $this->send('sessions_list', ['list' => "{$good}\n{$bad}"]);
            self::assertStringContainsString('lines=6', $this->target, $bad);
        }
        self::assertSame([], Timetable::between(self::START + 50 * 86400, self::START + 70 * 86400), 'all or none');
        $html = self::page(['bulk' => '1', 'lines' => '6']);
        self::assertStringContainsString('Please check these lines: 6', $html);
        self::assertStringContainsString('AID-1,Hall,2100-03-02,9:00,180,4', $html, 'nobody types it again');
        $this->send('sessions_list', ['list' => '']);
        self::assertStringContainsString('result=wrong', $this->target);

        $this->send('sessions_list', ['list' => $good]);
        self::assertStringEndsWith('month=2100-03&result=planned&count=3', $this->target);
        $made = Timetable::between(self::START + 50 * 86400, self::START + 70 * 86400);
        self::assertSame([4, null, null], array_map(static fn(Session $session): ?int => $session->most, $made));
        self::assertSame([180, 60, 60], array_map(static fn(Session $session): int => intdiv($session->end() - $session->start(), 60), $made));
        $this->send('sessions_list', ['list' => $good]);
        self::assertStringEndsWith('count=0', $this->target, 'not twice');
    }

    public function testAProductByItsName(): void
    {
        $name = 'Rescue ' . $this->product;
        $rescue = self::product($name);
        $this->send('sessions_list', ['list' => "{$name},Hall,2100-03-02,09:00,60"]);
        self::assertStringEndsWith('count=1', $this->target);
        self::assertTrue(Timetable::sells($rescue));
        self::product($name);
        $this->send('sessions_list', ['list' => "{$name},Hall,2100-03-03,09:00,60"]);
        self::assertStringContainsString('lines=1', $this->target, 'two have that name');
    }

    public function testCopyingARoom(): void
    {
        $far = Timetable::addRoom('Harbour', 8, '', new \DateTimeZone('Asia/Tokyo'));
        $both = Timetable::addSession($this->product, $this->room, [self::meeting(1), self::meeting(2)], 5, true, true);
        Timetable::addSession($this->product, $this->room, [self::meeting(9)]);
        Prices::set($this->product, 0, $both, 0, '25');
        Prices::set($this->product, $this->room, 0, 0, '12');
        Ledger::book(987654, $both, [101 => 2], '');
        $sent = ['room' => (string) $this->room, 'to' => (string) $far, 'from' => '2100-01-05', 'until' => '2100-01-07'];
        foreach ([['to' => (string) $this->room], ['to' => '987654'], ['until' => '2100-01-04'], ['from' => 'soon']] as $wrong) {
            $this->send('sessions_copy', $wrong + $sent);
            self::assertStringContainsString('result=wrong', $this->target);
        }

        $this->send('sessions_copy', $sent);
        self::assertStringEndsWith('month=2100-01&result=planned&count=2', $this->target);
        $made = Timetable::between(0, self::START * 2, 0, $far);
        self::assertSame([6, 5], array_map(static fn(Session $session): ?int => $session->most, $made));
        self::assertSame([false, true], array_map(static fn(Session $session): bool => $session->over, $made));
        self::assertSame(['2100-01-05 09:00', '2100-01-06 09:00', '2100-01-07 09:00'], array_column(Tables::rows('SELECT m.clock FROM %i m JOIN %i s ON s.id = m.session WHERE s.room = %d ORDER BY m.start_at', Tables::name('meeting'), Tables::name('session'), $far), 'clock'));
        $copy = $made[1] ?? self::fail();
        self::assertNotContains($copy->secret, ['', Timetable::session($both)?->secret]);
        $first = $made[0];
        self::assertSame([[0 => '12'], [0 => '25'], []], [Prices::given($this->product, 0, $first->id), Prices::given($this->product, 0, $copy->id), Prices::given($this->product, $far, 0)], 'the room itself gets none');
        self::assertStringContainsString('Sessions were copied from Hall to Harbour', self::page(['history' => '1']));
        self::assertSame([], Ledger::orders($copy->id));

        $this->send('sessions_copy', $sent);
        self::assertStringEndsWith('count=0', $this->target, 'not twice');
    }

    public function testRemovingASession(): void
    {
        self::assertStringContainsString('Remove this session', self::page(['session' => (string) $this->class]));
        Ledger::hold('bob', $this->class, 1, 900);
        $this->send('sessions_remove', ['session' => (string) $this->class]);
        self::assertStringEndsWith("session={$this->class}&result=booked", $this->target);
        self::assertStringContainsString('so it is still there', self::page(['session' => (string) $this->class, 'result' => 'booked']));

        self::wait();
        $this->send('sessions_remove', ['session' => (string) $this->class]);
        self::assertStringEndsWith('result=removed&month=2100-01', $this->target);
        self::assertNull(Timetable::session($this->class));
        self::assertSame([], Tables::rows('SELECT * FROM %i', Tables::name('meeting')));
        self::assertStringContainsString('This session is gone', self::page(['session' => (string) $this->class]));
        $this->send('sessions_remove', ['session' => (string) $this->class]);
        self::assertStringEndsWith('result=removed', $this->target);
    }

    public function testWhatCustomersMayChange(): void
    {
        $this->send('sessions_rules', ['move' => '48', 'cancel' => '-3', 'close' => '2', 'ahead' => '90']);
        self::assertSame(['48', '0'], [Rules::get(Rules::MOVE), Rules::get(Rules::CANCEL)]);
        self::assertStringContainsString('name="move" value="48"', self::page());
        self::assertStringContainsString('name="ahead" value="90"', self::page());
        self::assertSame(['2', '90'], [Rules::get(Rules::CLOSE), Rules::get(Rules::AHEAD)]);

        $this->send('sessions_rules', ['prices' => '1', 'fee' => '12.50', 'fee_hours' => '24']);
        self::assertSame(['1', '12.5', '24'], [Rules::get(Rules::PRICES), Rules::get(Rules::FEE), Rules::get(Rules::FEE_HOURS)]);
        self::assertMatchesRegularExpression('/name="prices" value="1"\s+checked/', self::page());
        $this->send('sessions_rules', ['fee' => '-']);
        self::assertSame(['', ''], [Rules::get(Rules::PRICES), Rules::get(Rules::FEE)]);

        $this->send('sessions_rules', ['note' => "Cancel <b>two days</b> before.\nBring a pen & paper."]);
        self::assertSame("Cancel two days before.\nBring a pen & paper.", Rules::get(Rules::NOTE));
        self::assertStringContainsString("before.\nBring a pen &amp; paper.</textarea>", self::page());

        $this->send('sessions_rules', []);
        self::assertSame('', Rules::get(Rules::NOTE));
        self::assertSame(['', ''], [Rules::get(Rules::MOVE), Rules::get(Rules::CANCEL)]);
    }

    public function testThePricesOfAProduct(): void
    {
        $product = (string) $this->product;
        $html = self::page(['prices' => $product]);
        self::assertStringContainsString('Prices of First aid', $html);
        self::assertStringContainsString('<td>Everybody</td><td>10</td>', $html);

        $this->send('sessions_prices', ['product' => $product, 'room' => [$this->room => ['0' => '12.50']], 'name' => ['new' => ''], 'price' => ['new' => '']]);
        self::assertStringEndsWith("prices={$product}&result=saved", $this->target);
        self::assertSame([0 => '12.5'], Prices::given($this->product, $this->room, 0));

        $this->send('sessions_prices', ['product' => $product, 'name' => ['new' => 'Adult'], 'price' => ['new' => '20']]);
        $this->send('sessions_prices', ['product' => $product, 'name' => [$this->kind('Adult') => 'Adult', 'new' => 'Child'], 'price' => [$this->kind('Adult') => '22', 'new' => '8']]);
        $adult = $this->kind('Adult');
        $child = $this->kind('Child');
        self::assertSame(['22', '8'], array_values(array_map(static fn(Kind $kind): string => $kind->price, Prices::kinds($this->product))));

        $names = [$adult => 'Grown-up', $child => 'Child'];
        $this->send('sessions_prices', ['product' => $product, 'name' => $names, 'price' => [$adult => '22', $child => '8'], 'room' => [$this->room => [$adult => '25', $child => '-']]]);
        $html = self::page(['prices' => $product]);
        self::assertStringContainsString("name=\"name[{$adult}]\" value=\"Grown-up\"", $html);
        self::assertStringContainsString("name=\"room[{$this->room}][{$child}]\" value=\"-\"", $html);
        self::assertStringNotContainsString('Everybody', $html);

        $this->send('sessions_prices', ['product' => $product, 'name' => [$adult => 'Grown-up', $child => ''], 'price' => [$adult => '22', $child => '8']]);
        self::assertSame([$adult], array_keys(Prices::kinds($this->product)));
        self::assertSame([$adult => '25'], array_filter(Prices::given($this->product, $this->room, 0), static fn(string $price): bool => $price === '25'));
        self::assertArrayNotHasKey($child, Prices::given($this->product, $this->room, 0));
    }

    public function testPricesThatCannotBe(): void
    {
        $adult = Prices::addKind($this->product, 'Adult', '20');
        $names = [$adult => 'Adult'];
        foreach ([
            ['product' => '987654', 'name' => $names, 'price' => [$adult => '1']],
            ['name' => $names, 'price' => [$adult => '-5']],
            ['name' => $names, 'price' => [$adult => '']],
            ['name' => $names, 'price' => [$adult => '-']],
            ['name' => $names, 'price' => [$adult => '1'], 'room' => [$this->room => [$adult => 'free']]],
            ['name' => $names + ['new' => 'Child'], 'price' => [$adult => '1', 'new' => 'free']],
            ['name' => $names, 'price' => [$adult => '1', 'new' => '5']],
            ['name' => $names + ['new' => 'Child'], 'price' => [$adult => '1', 'new' => '-']],
        ] as $fields) {
            $this->send('sessions_prices', $fields + ['product' => (string) $this->product]);
            self::assertStringEndsWith('result=wrong', $this->target);
        }
        self::assertSame('20', Prices::kinds($this->product)[$adult]->price ?? '');
        self::assertStringContainsString('This product is gone', self::page(['prices' => '987654']));
    }

    public function testThePriceOfOneSession(): void
    {
        self::assertStringContainsString('name="price[0]" value=""', self::page(['session' => (string) $this->class]));
        $this->send('sessions_change', ['session' => (string) $this->class, 'most' => '6', 'price' => ['0' => '15']]);
        self::assertSame([0 => '15'], Prices::given($this->product, 0, $this->class));
        self::assertStringContainsString('name="price[0]" value="15"', self::page(['session' => (string) $this->class]));

        foreach ([['session' => (string) $this->class, 'most' => '1', 'price' => ['0' => 'free']], ['session' => '987654']] as $fields) {
            $this->send('sessions_change', $fields);
            self::assertStringEndsWith('result=wrong', $this->target);
        }
        self::assertSame(6, Timetable::session($this->class)?->most, 'nothing was saved');

        $child = Prices::addKind($this->product, 'Child', '8');
        self::assertStringContainsString('Price for Child (empty for the usual one, - if they cannot come)', self::page(['session' => (string) $this->class]));
        self::assertStringContainsString("name=\"price[{$child}]\"", self::page(['session' => (string) $this->class]));
    }

    public function testStaffBookForSomebody(): void
    {
        $session = (string) $this->class;
        self::assertStringContainsString('name="seats[0]" value="1"', self::page(['session' => $session]));
        $this->send('sessions_book', ['session' => $session, 'first' => 'Ann', 'last' => 'Lee', 'email' => 'ann@example.org', 'seats' => ['0' => '2'], 'paid' => '1']);
        self::assertStringEndsWith("session={$session}&result=saved", $this->target);
        [$order] = $this->orders();
        self::assertSame(['processing', 'Ann Lee', 'ann@example.org', 20.0], [$order->get_status(), $order->get_formatted_billing_full_name(), $order->get_billing_email(), (float) $order->get_total()]);
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class));

        $adult = Prices::addKind($this->product, 'Adult', '20');
        $child = Prices::addKind($this->product, 'Child', '8');
        self::assertStringContainsString('Seats for Child', self::page(['session' => $session]));
        $this->send('sessions_book', ['session' => $session, 'first' => 'Bo', 'seats' => [$adult => '1', $child => '2']]);
        $order = $this->orders()[1] ?? null;
        self::assertInstanceOf(\WC_Order::class, $order);
        self::assertSame(['on-hold', 36.0, 3], [$order->get_status(), (float) $order->get_total(), Ledger::orders($this->class)[$order->get_id()] ?? 0], 'the seats are theirs before they pay');
        self::assertSame(['Adult', 'Child'], array_values(array_map(static fn(\WC_Order_Item $item): mixed => $item->get_meta('For'), $order->get_items())));
        self::assertSame($child, Orders::kind($order, (int) array_key_last($order->get_items())));

        $this->send('sessions_book', ['session' => $session, 'first' => 'Cy', 'seats' => [$adult => '2']]);
        self::assertStringEndsWith("session={$session}&result=full", $this->target);
        self::assertStringContainsString('not enough seats left', self::page(['session' => $session, 'result' => 'full']));
        self::assertSame([2, 1], [count($this->orders()), self::left($this->class)], 'nothing stays behind');
    }

    public function testStaffBookNothingByMistake(): void
    {
        $fields = ['session' => (string) $this->class, 'first' => 'Ann', 'seats' => ['0' => '1']];
        foreach ([['session' => '987654'], ['first' => ''], ['email' => 'nobody'], ['seats' => ['0' => '0']], ['seats' => ['987654' => '1']]] as $wrong) {
            $this->send('sessions_book', $wrong + $fields);
            self::assertStringEndsWith('result=wrong', $this->target);
        }
        self::assertSame([], $this->orders());
        Prices::set($this->product, 0, $this->class, 0, Prices::NOT);
        self::assertStringNotContainsString('Book for somebody', self::page(['session' => (string) $this->class]));
    }

    public function testStaffMoveABooking(): void
    {
        $session = (string) $this->class;
        self::assertStringNotContainsString('Move a booking', self::page(['session' => $session]), 'nobody booked');
        $kind = Prices::addKind($this->product, 'Adult', '20');
        $this->send('sessions_book', ['session' => $session, 'first' => 'Ann', 'last' => 'Lee', 'seats' => [$kind => '2'], 'paid' => '1']);
        self::assertStringNotContainsString('Move a booking', self::page(['session' => $session]), 'there is no other date');

        $later = Timetable::addSession($this->product, $this->room, [new Meeting(time() + 604800, time() + 608400)], 4);
        $small = Timetable::addSession($this->product, $this->room, [new Meeting(time() + 1209600, time() + 1213200)], 1);
        Prices::set($this->product, 0, $later, $kind, '35');
        $order = $this->orders()[0] ?? null;
        self::assertInstanceOf(\WC_Order::class, $order);
        $line = (string) array_key_first($order->get_items());
        $page = self::page(['session' => $session]);
        self::assertStringContainsString("<option value=\"{$line}\">{$order->get_order_number()}, Ann Lee, Adult: 2</option>", $page);
        self::assertStringContainsString("<option value=\"{$later}\">", $page);

        foreach ([['session' => '987654'], ['line' => '987654'], ['to' => $session], ['to' => '']] as $wrong) {
            $this->send('sessions_move', $wrong + ['session' => $session, 'line' => $line, 'to' => (string) $later]);
            self::assertStringEndsWith('result=wrong', $this->target);
        }
        $this->send('sessions_move', ['session' => $session, 'line' => $line, 'to' => (string) $small]);
        self::assertStringEndsWith('result=full', $this->target);
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class), 'nothing was changed');

        self::assertStringContainsString("<option value=\"{$line}-1\">", $page);
        $this->send('sessions_move', ['session' => $session, 'line' => "{$line}-2", 'to' => (string) $later]);
        self::assertSame([$order->get_id() => 2], Ledger::orders($this->class), 'there are only the places 0 and 1');
        $this->send('sessions_move', ['session' => $session, 'line' => "{$line}-1", 'to' => (string) $later]);
        self::assertSame([[$order->get_id() => 1], [$order->get_id() => 1]], [Ledger::orders($this->class), Ledger::orders($later)]);
        $this->send('sessions_move', ['session' => $session, 'line' => $line, 'to' => (string) $later]);
        self::assertStringEndsWith("session={$session}&result=saved", $this->target);
        self::assertSame([[], [$order->get_id() => 2]], [Ledger::orders($this->class), Ledger::orders($later)]);
        $order = wc_get_order($order->get_id());
        self::assertInstanceOf(\WC_Order::class, $order);
        self::assertSame([$later], array_keys(Orders::seats($order)));
        self::assertSame(40.0, (float) $order->get_total(), 'the amount is for staff to change');
        $notes = array_map(static fn(\stdClass $note): string => Stored::text($note->content), wc_get_order_notes(['order_id' => $order->get_id(), 'type' => 'customer']));
        self::assertStringContainsString('was moved from 2100-01-05', implode("\n", $notes));
        self::assertStringContainsString('was moved by staff', self::page(['session' => (string) $later]));
        self::assertSame([], Check::differences());
    }

    public function testTheHistory(): void
    {
        self::assertStringContainsString('Nothing was changed yet', self::page(['history' => '1']));
        $session = (string) $this->class;
        $this->send('sessions_change', ['session' => $session, 'most' => '8', 'price' => ['0' => '15']]);
        $this->send('sessions_change', ['session' => $session, 'most' => '8', 'over' => '1', 'price' => ['0' => '']]);
        $this->send('sessions_change', ['session' => $session, 'most' => '8', 'over' => '1', 'price' => ['0' => '']]);
        $page = self::page(['session' => $session]);
        self::assertStringContainsString('Session: Most people: 6 → 8; Price: ∅ → 15', $page);
        self::assertStringContainsString('Session: More than the room: ∅ → ✓; Price: 15 → ∅', $page);
        self::assertSame(2, substr_count($page, 'Session: '), 'nothing when nothing changed');

        $this->send('sessions_room', ['name' => 'Loft', 'size' => '4', 'zone' => 'UTC']);
        $this->send('sessions_room', ['room' => (string) $this->room, 'name' => 'Hall', 'size' => '12', 'zone' => 'UTC+0']); // the clock of the site
        $this->send('sessions_prices', ['product' => (string) $this->product, 'name' => ['new' => 'Child'], 'price' => ['new' => '8'], 'room' => [$this->room => ['0' => '9']]]);
        $this->send('sessions_rules', ['move' => '24']);
        $this->send('sessions_rules', []);
        $this->send('sessions_remove', ['session' => $session]);
        $page = self::page(['history' => '1']);
        foreach (['Room Loft was added', 'Room Hall: People: 10 → 12', 'Prices of First aid: Child: ∅ → 8; Price, Hall: ∅ → 9', 'Rules: move: ∅ → 24', 'First aid on 2100-01-05 09:00 – 12:00 was removed'] as $text) {
            self::assertStringContainsString($text, $page);
        }
        self::assertStringContainsString('<td>' . wp_get_current_user()->display_name . '</td>', $page);
        wp_set_current_user(0);
        History::note(0, 'Moved');
        self::assertStringContainsString('<td>Customer</td><td>Moved</td>', History::table());
    }

    public function testOrdersAndSeatsAgree(): void
    {
        $this->send('sessions_book', ['session' => (string) $this->class, 'first' => 'Ann', 'seats' => ['0' => '2'], 'paid' => '1']);
        self::assertStringContainsString('They all agree', self::page(['check' => '1']));

        $order = $this->orders()[0] ?? null;
        self::assertInstanceOf(\WC_Order::class, $order);
        Tables::run('UPDATE %i SET seats = 1', Tables::name('booking'));
        Ledger::book(987654, $this->class, [987654 => 3], '');
        self::assertSame([
            ['order' => $order->get_id(), 'session' => $this->class, 'ordered' => 2, 'booked' => 1],
            ['order' => 987654, 'session' => $this->class, 'ordered' => 0, 'booked' => 3],
        ], Check::differences());
        $page = self::page(['check' => '1']);
        self::assertStringContainsString('2100-01-05 09:00 – 12:00</a></td><td>2</td><td>1</td>', $page);
        self::assertStringContainsString('<td>987654</td>', $page);

        Tables::run('DELETE FROM %i', Tables::name('booking'));
        self::assertSame([[2, 0]], array_map(static fn(array $one): array => [$one['ordered'], $one['booked']], Check::differences()), 'a paid order without its seats');
        $order->update_status('cancelled');
        self::assertSame([], Check::differences());
    }

    public function testItSaysHowItWent(): void
    {
        foreach (['saved' => 'Saved.', 'removed' => 'Removed.', 'refused' => 'open the page again'] as $result => $text) {
            self::assertStringContainsString($text, self::page(['result' => $result]));
        }
    }

    /** @return iterable<string, array{bool, string}> */
    public static function strangers(): iterable
    {
        yield 'nobody' => [false, ''];
        yield 'a form from elsewhere' => [true, 'wrong'];
    }

    #[DataProvider('strangers')]
    public function testOnlyTheShopOwner(bool $owner, string $nonce): void
    {
        $nonce = $owner ? $nonce : wp_create_nonce('sessions_remove');
        wp_set_current_user($owner ? 1 : 0);
        $this->send('sessions_remove', ['session' => (string) $this->class], $nonce);

        self::assertStringEndsWith('result=refused', $this->target);
        self::assertNotNull(Timetable::session($this->class));
    }

    /** @return list<\WC_Order> those for the product of this test, the oldest first */
    private function orders(): array
    {
        $orders = [];
        $items = Tables::database()->prefix . 'woocommerce_order_items';
        foreach (Tables::rows('SELECT DISTINCT i.order_id FROM %i i JOIN %i m ON m.order_item_id = i.order_item_id WHERE m.meta_key = %s AND m.meta_value = %s ORDER BY i.order_id', $items, Tables::database()->prefix . 'woocommerce_order_itemmeta', '_product_id', (string) $this->product) as $row) {
            $order = wc_get_order(Stored::number($row['order_id'] ?? 0));
            if ($order instanceof \WC_Order) {
                $orders[] = $order;
            }
        }

        return $orders;
    }

    private function kind(string $name): int
    {
        return (int) array_key_first(array_filter(Prices::kinds($this->product), static fn(Kind $kind): bool => $kind->name === $name));
    }

    /** @param array<string, string> $query */
    private static function page(array $query = []): string
    {
        $_GET = $query;
        ob_start();
        do_action('toplevel_page_sessions');

        return (string) ob_get_clean();
    }

    /** @param array<string, string|array<array-key, string|array<array-key, string>>> $fields */
    private function send(string $action, array $fields, ?string $nonce = null): void
    {
        $_POST = $fields + ['_wpnonce' => $nonce ?? wp_create_nonce($action)];
        do_action("admin_post_{$action}");
    }

    private function follow(mixed $address): string
    {
        $this->target = is_string($address) ? $address : '';

        return '';
    }
}
