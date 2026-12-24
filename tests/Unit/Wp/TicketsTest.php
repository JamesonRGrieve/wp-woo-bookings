<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Stored;
use Sessions\Wp\Attendees;
use Sessions\Wp\Reminders;
use Sessions\Wp\Rules;
use Sessions\Wp\Tables;
use Sessions\Wp\Tickets;
use Sessions\Wp\Timetable;
use Sessions\Wp\TimetablePage;

final class TicketsTest extends ShopTestCase
{
    private static bool $there = false;

    /** @var array<string, string> the text of each letter, by its address */
    private array $letters = [];

    private string $target = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$there) {
            self::$there = true;
            Tickets::register();
        }
        add_filter('pre_wp_mail', $this->post(...), 20, 2);
        add_filter('wp_redirect', $this->follow(...), 5);
        add_filter('sessions_tickets_sent', '__return_false');
        get_role('administrator')?->add_cap('manage_woocommerce');
        remove_all_actions('admin_menu'); // WooCommerce's own expect a whole admin page
        TimetablePage::register();
        wp_set_current_user(1);
        do_action('admin_menu');
        wp_set_current_user(0);
        Rules::set(Rules::TICKETS, '1');
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail');
        add_filter('pre_wp_mail', '__return_true');
        remove_all_filters('wp_redirect');
        add_filter('wp_redirect', '__return_false');
        array_map(remove_all_actions(...), ['admin_menu', 'toplevel_page_sessions', 'admin_post_sessions_rules']);
        Rules::set(Rules::TICKETS, '');
        Rules::set(Rules::GREET, '');
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
    }

    public function testATicketForEachPlace(): void
    {
        [$order, $item] = $this->order($this->class, 2);
        $this->attendee($item, 0, 'Eve <i>', 'eve@example.org');
        $page = self::open(Tickets::address($order));
        self::assertSame(2, substr_count($page, '<svg'));
        foreach (['<h2>First aid</h2>', 'Eve &lt;i&gt;', 'Place 2, booked by Ann Lee', '2100-01-05 09:00 – 12:00', 'noindex'] as $part) {
            self::assertStringContainsString($part, $page);
        }
        $codes = self::codes($order);
        self::assertCount(2, array_unique($codes));
        $one = self::open('/?sessions_ticket=' . $codes[1]);
        self::assertSame(1, substr_count($one, '<svg'));
        self::assertStringContainsString('Place 2', $one);

        foreach (['sessions_tickets=' . $order->get_id() . '&key=wc_order_guess', 'sessions_tickets=987654&key=x', "sessions_ticket={$item}-0-0123456789abcdef", 'sessions_ticket=x'] as $wrong) {
            $page = self::open("/?{$wrong}");
            self::assertStringContainsString('This ticket is not valid.', $page);
            self::assertStringNotContainsString('First aid', $page);
        }
        self::assertSame('', self::open('/'));
    }

    public function testTheWayToTheTickets(): void
    {
        [$order] = $this->order($this->class, 1);
        self::assertStringContainsString('">Your tickets</a>', self::shown('woocommerce_order_details_after_order_table', $order));
        self::assertStringContainsString('">Your tickets</a></p>', self::shown('woocommerce_email_after_order_table', $order, false, false));
        self::assertStringContainsString('Your tickets: http', self::shown('woocommerce_email_after_order_table', $order, false, true));
        self::assertStringNotContainsString('Your tickets', self::shown('woocommerce_email_after_order_table', $order, true, false));

        Rules::set(Rules::TICKETS, '');
        self::assertSame('', Tickets::address($order));
        self::assertStringNotContainsString('Your tickets', self::shown('woocommerce_order_details_after_order_table', $order));
    }

    public function testACancelledBookingHasNoTicket(): void
    {
        [$order] = $this->order($this->class, 1);
        [$address, $code] = [Tickets::address($order), self::codes($order)[0]];
        $order->update_status('cancelled');

        self::assertSame('', Tickets::address($order));
        self::assertStringContainsString('not valid', self::open($address));
        wp_set_current_user(1);
        self::assertStringContainsString('This ticket is not valid.', self::page(['ticket' => $code]));
        $this->send('sessions_arrive', ['here' => $code, 'back' => 'ticket']);
        self::assertStringContainsString("ticket={$code}", $this->target);
        self::assertSame([], Tables::rows('SELECT * FROM %i', Tables::name('arrival')));
    }

    public function testNotBeforeStaffSaidYesAndItWasPaid(): void
    {
        Rules::set(Rules::GREET, '1');
        $soon = Timetable::addSession($this->product, $this->room, [new Meeting(time() + 7200, time() + 10800)]);
        [$order, $item] = $this->order($soon, 1);
        $code = self::codes($order)[0];
        $order->update_meta_data('_sessions_waits', 'yes');
        $order->update_status('on-hold');
        self::assertSame(['', []], [Tickets::address($order), Tickets::theirs($order, $soon, '')]);
        self::assertStringContainsString('not valid', self::open("/?sessions_ticket={$code}"));
        $_POST = ['order' => (string) $order->get_id(), 'key' => $order->get_order_key(), 'sessions_attendees' => [$item => [['name' => 'Eve', 'email' => 'eve@example.org']]]];
        Attendees::take();
        Reminders::remind();
        self::assertSame('', $this->letter('eve@example.org'));
        self::assertStringNotContainsString('This is what is coming up', $this->letter('ann@example.org'));
        wp_set_current_user(1);
        self::assertStringNotContainsString('Check in', self::page(['session' => (string) $soon]));

        $order->delete_meta_data('_sessions_waits');
        $order->save();
        self::assertNotSame('', Tickets::address($order), 'a bank transfer on its way');
        self::assertStringContainsString('Eve<br><strong>Not paid yet</strong>', self::page(['session' => (string) $soon]));
        self::assertStringContainsString('<p>Not paid yet</p>', self::page(['ticket' => $code]));
        $order->payment_complete();
        self::assertStringNotContainsString('Not paid yet', self::page(['session' => (string) $soon]));
    }

    public function testCheckingIn(): void
    {
        [$order, $item] = $this->order($this->class, 2);
        $this->attendee($item, 0, 'Eve', '');
        [$eve, $other] = self::codes($order);
        $this->send('sessions_arrive', ['here' => $eve]);
        self::assertStringEndsWith('result=refused', $this->target, 'a visitor');

        wp_set_current_user(1);
        self::open("/?sessions_ticket={$eve}");
        self::assertStringEndsWith("page=sessions&ticket={$eve}", $this->target, 'staff go to the button at once');
        $page = self::page(['ticket' => $eve]);
        self::assertStringContainsString('<h1>Eve</h1>', $page);
        self::assertStringContainsString("name=\"here\" value=\"{$eve}\" aria-label=\"Check in: Eve\"", $page);

        $this->send('sessions_arrive', ['here' => $eve, 'back' => 'ticket']);
        self::assertStringEndsWith("ticket={$eve}&result=here", $this->target);
        $this->send('sessions_arrive', ['here' => $eve, 'back' => 'ticket']);
        self::assertStringEndsWith('result=twice', $this->target);
        self::assertStringContainsString('Checked in.', self::page(['ticket' => $eve, 'result' => 'here']));
        self::assertStringContainsString('Somebody checked in with this ticket before.', self::page(['ticket' => $eve, 'result' => 'twice']));
        self::assertStringContainsString('Checked in: ', self::page(['ticket' => $eve]));

        $page = self::page(['session' => (string) $this->class]);
        self::assertStringContainsString('1 of 2 are here.', $page);
        self::assertStringContainsString("name=\"undo\" value=\"{$eve}\"", $page);
        self::assertStringContainsString("name=\"here\" value=\"{$other}\"", $page);
        $this->send('sessions_arrive', ['undo' => $eve]);
        self::assertStringEndsWith("session={$this->class}&result=saved", $this->target);
        self::assertStringContainsString('0 of 2 are here.', self::page(['session' => (string) $this->class]));
    }

    public function testWithTheReminder(): void
    {
        $soon = Timetable::addSession($this->product, $this->room, [new Meeting(time() + 7200, time() + 10800)]);
        [$order, $item] = $this->order($soon, 3);
        $this->attendee($item, 1, 'Eve', 'Eve@example.org');
        $this->attendee($item, 2, 'Bob', 'bob@example.org');
        $codes = self::codes($order);
        Reminders::remind();

        self::assertStringContainsString('sessions_tickets=' . $order->get_id(), $this->letter('ann@example.org'));
        $eve = $this->letter('eve@example.org');
        self::assertStringContainsString("sessions_ticket={$codes[1]}", $eve);
        self::assertStringNotContainsString('sessions_tickets=', $eve, 'the key of the order is not for her');
        self::assertStringNotContainsString($codes[2], $eve);
    }

    public function testTheRule(): void
    {
        wp_set_current_user(1);
        $this->send('sessions_rules', []);
        self::assertSame('', Rules::get(Rules::TICKETS));
        $this->send('sessions_rules', ['tickets' => '1']);
        self::assertSame('1', Rules::get(Rules::TICKETS));
    }

    /** @return array{\WC_Order, int} the order and its line */
    private function order(int $session, int $seats): array
    {
        self::choose($session, $seats);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_first_name' => 'Ann', 'billing_last_name' => 'Lee', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();

        return [$order, (int) array_key_first($order->get_items())];
    }

    private function attendee(int $item, int $number, string $name, string $email): void
    {
        Tables::run('INSERT INTO %i (item, number, name, email) VALUES (%d, %d, %s, %s)', Tables::name('attendee'), $item, $number, $name, $email);
    }

    /** @return list<string> as they are printed on the tickets */
    private static function codes(\WC_Order $order): array
    {
        preg_match_all('/<figcaption>([^<]+)</', self::open(Tickets::address($order)), $found);

        return $found[1];
    }

    private static function open(string $address): string
    {
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        $_GET = $query;
        ob_start();
        Tickets::open();
        $_GET = [];

        return (string) ob_get_clean();
    }

    /**
     * @param non-empty-string $action
     *
     * @no-named-arguments
     */
    private static function shown(string $action, mixed ...$about): string
    {
        ob_start();
        do_action($action, ...$about);

        return (string) ob_get_clean();
    }

    /** @param array<string, string> $query */
    private static function page(array $query): string
    {
        $_GET = $query;
        ob_start();
        do_action('toplevel_page_sessions');
        $_GET = [];

        return (string) ob_get_clean();
    }

    /** @param array<string, string> $fields */
    private function send(string $action, array $fields): void
    {
        $_POST = $fields + ['_wpnonce' => wp_create_nonce($action)];
        do_action("admin_post_{$action}");
        $_POST = [];
    }

    private function letter(string $to): string
    {
        return $this->letters[$to] ?? '';
    }

    private function post(mixed $sent, mixed $mail): bool
    {
        $mail = array_map(Stored::text(...), Stored::list($mail));
        $this->letters[$mail['to'] ?? ''] = $mail['message'] ?? '';

        return true;
    }

    private function follow(mixed $address): string
    {
        $this->target = is_string($address) ? $address : '';

        return '';
    }
}
