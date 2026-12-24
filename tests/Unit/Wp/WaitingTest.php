<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Stored;
use Sessions\Wp\Calendar;
use Sessions\Wp\Cart;
use Sessions\Wp\History;
use Sessions\Wp\Ledger;
use Sessions\Wp\Privacy;
use Sessions\Wp\Reminders;
use Sessions\Wp\Rules;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;
use Sessions\Wp\Waiting;

/** The class has six seats, all of them booked by order 1. */
final class WaitingTest extends ShopTestCase
{
    /** @var list<array{string, string}> address and text of each letter */
    private array $letters = [];

    private bool $works = true;
    private string $target = '';

    protected function setUp(): void
    {
        parent::setUp();
        Rules::set(Rules::WAIT, '2');
        Ledger::book(1, $this->class, [1 => 6], '');
        add_filter('pre_wp_mail', $this->post(...), 20, 2);
        add_filter('wp_redirect', $this->follow(...), 5);
        $_GET = [];
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail');
        add_filter('pre_wp_mail', '__return_true');
        remove_all_filters('wp_redirect');
        add_filter('wp_redirect', '__return_false');
        Rules::set(Rules::WAIT, '');
        $_GET = [];
        $_POST = [];
    }

    public function testTheFormIsThereForAFullDate(): void
    {
        $page = Calendar::show([]);
        self::assertStringContainsString("<option value=\"{$this->class}\">2100-01-05 09:00 – 12:00, First aid</option>", $page);
        Rules::set(Rules::WAIT, '');
        self::assertStringNotContainsString('sessions-wait', Calendar::show([]));
        Rules::set(Rules::WAIT, '2');
        Ledger::giveBack(1);
        self::assertStringNotContainsString('sessions-wait', Calendar::show([]));
    }

    public function testAPrivateDateNeedsItsLink(): void
    {
        $private = Timetable::addSession($this->product, $this->room, [self::meeting(1)], 1, false, true);
        Ledger::book(2, $private, [2 => 1], '');
        $secret = Timetable::session($private)->secret ?? '';
        self::assertStringContainsString('no longer be booked', self::join($private, 'ann@example.org'));
        self::assertStringContainsString('on the waiting list', self::join($private, 'ann@example.org', 1, $secret));
        $_GET = [Cart::SECRET => $secret];
        self::assertSame(2, substr_count(Calendar::show([]), "name=\"sessions_key\" value=\"{$secret}\""));
        Ledger::giveBack(2);
        Waiting::offer();
        $this->click();
        self::assertStringContainsString("sessions_key={$secret}", $this->target);
    }

    public function testWhoCannotWait(): void
    {
        self::assertSame('', self::join(0, 'ann@example.org'));
        self::assertStringContainsString('no longer be booked', self::join(987654, 'ann@example.org'));
        self::assertStringContainsString('check your email', self::join($this->class, 'ann'));
        self::assertStringContainsString('never has more than 6 places', self::join($this->class, 'ann@example.org', 7));
        $free = Timetable::addSession($this->product, $this->room, [self::meeting(1)]);
        self::assertStringContainsString('never has more than 10 places', self::join($free, 'ann@example.org', 11));
        self::assertStringContainsString('There are places again', self::join($free, 'ann@example.org', 10));
        for ($number = 0; $number < 200; ++$number) {
            Tables::run('INSERT INTO %i (session, email, seats, code) VALUES (%d, %s, 1, %s)', Tables::name('waiting'), $this->class, "{$number}@example.org", (string) $number);
        }
        self::assertStringContainsString('waiting list is full too', self::join($this->class, 'ann@example.org'));
        Rules::set(Rules::WAIT, '0');
        self::assertStringContainsString('no longer be booked', self::join($this->class, 'ann@example.org'));
    }

    public function testInTheirTurnAndNobodyElse(): void
    {
        self::assertStringContainsString('on the waiting list', self::join($this->class, 'ann@example.org', 4));
        self::assertStringContainsString('on the waiting list', self::join($this->class, 'ann@example.org', 1), 'the same words');
        self::join($this->class, 'bob@example.org', 3);
        self::join($this->class, 'eve@example.org', 2);
        Waiting::offer();
        self::assertSame([], $this->letters, 'nothing is free');
        self::assertStringContainsString('<td>ann@example.org</td><td>4</td><td></td>', Waiting::list($this->class));

        Ledger::giveBack(1);
        Waiting::offer();
        Waiting::offer();
        self::assertSame(['ann@example.org', 'eve@example.org'], array_column($this->letters, 0), 'three no longer fit');
        self::assertStringContainsString('We keep 4 places for you until', $this->letter(0)[1]);
        self::assertSame(0, self::left($this->class));
        self::assertStringContainsString('Kept for the waiting list: 4.', History::table($this->class));

        Tables::run('UPDATE %i SET until = 1 WHERE email = %s', Tables::name('waiting'), 'ann@example.org');
        self::wait();
        Waiting::offer();
        self::assertSame('bob@example.org', $this->letter(2)[0], 'the next one');
        self::assertStringNotContainsString('ann@example.org', Waiting::list($this->class), 'one offer for each');
    }

    public function testTheLinkCanBeOpenedAgain(): void
    {
        self::join($this->class, 'ann@example.org', 2);
        Ledger::giveBack(1);
        Ledger::hold('ann', $this->class, 1, 900);
        Waiting::offer();
        self::session()->set('sessions_cart', 'scanner');
        self::assertStringContainsString('2 places on 2100-01-05 09:00 – 12:00 are kept for you', $this->click());
        self::assertSame(2, Ledger::held('scanner', $this->class));
        self::session()->set('sessions_cart', 'ann');
        $this->click();
        $this->click();
        self::assertSame([0, 3], [Ledger::held('scanner', $this->class), Ledger::held('ann', $this->class)], 'with what they had');
        self::assertStringContainsString('sessions_month=2100-01', $this->target);

        self::choose($this->class, 3);
        self::assertSame([3], self::chosen());
        wc_clear_notices();
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        Ledger::hold('ann', $this->class, 3, 900, $order->get_id());
        self::session()->set('sessions_cart', 'thief');
        self::assertStringContainsString('no longer kept', $this->click(), 'they are in an order');
        self::assertStringContainsString('no longer kept', $this->click('guess'));
        $this->target = '';
        $_GET = [];
        Waiting::open();
        self::assertSame('', $this->target);
    }

    public function testWhatHasBegunAndALetterThatCannotBeSent(): void
    {
        $soon = Timetable::addSession($this->product, $this->room, [new Meeting(time() + 1800, time() + 3600)], 1);
        Ledger::hold('bob', $soon, 1, 900);
        self::join($soon, 'ann@example.org');
        self::join($this->class, 'ann@example.org');
        self::wait();
        $this->works = false;
        Waiting::offer();
        $until = Stored::number(Tables::rows('SELECT until FROM %i WHERE session = %d', Tables::name('waiting'), $soon)[0]['until'] ?? 0);
        self::assertLessThanOrEqual(time() + 1800, $until, 'not longer than it can be booked');
        self::assertStringContainsString('could not be sent', History::table($soon));

        Rules::set(Rules::CLOSE, '900000');
        Waiting::offer();
        Rules::set(Rules::CLOSE, '');
        self::assertSame('', Waiting::list($this->class), 'nobody waits for what is closed');
    }

    public function testItLooksSoonAfterACancelledOrder(): void
    {
        as_unschedule_all_actions(Waiting::TASK);
        Waiting::soon();
        self::assertFalse(as_has_scheduled_action(Waiting::TASK), 'nobody waits');
        self::join($this->class, 'ann@example.org');
        Waiting::soon();
        self::assertTrue(as_has_scheduled_action(Waiting::TASK));
        as_unschedule_all_actions(Waiting::TASK);
        Waiting::register();
        self::assertSame([true, true], [has_action(Waiting::TASK), has_action('action_scheduler_init')]);
        Waiting::plan();
        Waiting::plan();
        self::assertCount(1, as_get_scheduled_actions(['hook' => Waiting::TASK, 'status' => 'pending'], 'ids'));
        Reminders::stop();
        self::assertFalse(as_has_scheduled_action(Waiting::TASK));
        remove_all_actions(Waiting::TASK);
    }

    public function testPersonalData(): void
    {
        self::join($this->class, 'ann@example.org', 2);
        $data = Privacy::export('ann@example.org')['data'];
        self::assertStringContainsString('2100-01-05 09:00', (string) wp_json_encode($data));
        self::assertSame(1, Privacy::erase('ann@example.org')['items_removed']);
        self::assertSame('', Waiting::list($this->class));
    }

    /** What the visitor is told. */
    private static function join(int $session, string $email, int $seats = 1, string $secret = ''): string
    {
        $_POST = ['sessions_wait' => (string) $session, 'sessions_wait_email' => $email, 'sessions_wait_seats' => (string) $seats, Cart::SECRET => $secret];
        Waiting::join();
        $_POST = [];

        return Cart::messages();
    }

    /** Opens the link in the latest letter, or one with another code. */
    private function click(string $code = ''): string
    {
        preg_match('/sessions_offer=(\w+)/', $this->letter(count($this->letters) - 1)[1], $found);
        $_GET = ['sessions_offer' => $code === '' ? $found[1] ?? '' : $code];
        Waiting::open();
        $_GET = [];

        return Cart::messages();
    }

    /**
     * @return array{string, string}
     *
     * @phpstan-impure
     */
    private function letter(int $number): array
    {
        return $this->letters[$number] ?? ['', ''];
    }

    private function post(mixed $sent, mixed $mail): bool
    {
        $mail = array_map(Stored::text(...), Stored::list($mail));
        $this->letters[] = [$mail['to'] ?? '', $mail['message'] ?? ''];

        return $this->works;
    }

    private function follow(mixed $address): string
    {
        $this->target = is_string($address) ? $address : '';

        return '';
    }
}
