<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Stored;
use Sessions\Wp\Ledger;
use Sessions\Wp\Reminders;
use Sessions\Wp\Rules;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

final class RemindersTest extends ShopTestCase
{
    /** @var list<array{string, string, string}> address, subject and text of each letter */
    private array $letters = [];

    private bool $works = true;

    protected function setUp(): void
    {
        parent::setUp();
        add_filter('pre_wp_mail', $this->post(...), 20, 2);
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail');
        add_filter('pre_wp_mail', '__return_true');
        remove_all_filters('sessions_calendar_sent');
        $_GET = [];
    }

    public function testWhoBookedAndWhoComesOnce(): void
    {
        $order = $this->order($this->soon(3600));
        $item = (int) array_key_first($order->get_items());
        foreach ([['Ann', 'ANN@example.org'], ['Bob', 'bob@example.org'], ['Eve', '']] as $number => [$name, $email]) {
            Tables::run('INSERT INTO %i (item, number, name, email) VALUES (%d, %d, %s, %s)', Tables::name('attendee'), $item, $number, $name, $email);
        }
        $this->written();
        Reminders::remind();
        Reminders::remind();

        $letters = $this->written();
        self::assertSame(['ann@example.org', 'bob@example.org'], array_column($letters, 0));
        [, $subject, $text] = $letters[1] ?? ['', '', ''];
        self::assertSame('Reminder: First aid', $subject);
        self::assertStringContainsString('Hello Bob,', $text);
        self::assertStringContainsString('Hall', $text);
        self::assertStringContainsString('sessions_calendar=', $text);
        self::assertStringNotContainsString($order->get_order_key(), $text, 'whoever comes may not open the order');
        self::assertContains('Reminder sent.', self::notes($order));
    }

    public function testItSaysWhatTheShopOwnerWants(): void
    {
        update_option(Rules::NOTE, "Park behind the house.\n\nCancel <2 days before.");
        $this->order($this->soon(3600));
        $this->written();
        Reminders::remind();
        delete_option(Rules::NOTE);
        $text = $this->written()[0][2] ?? '';
        self::assertStringContainsString('<p>Park behind the house.</p>', $text);
        self::assertStringContainsString('<p>Cancel &lt;2 days before.</p>', $text);
    }

    public function testOnlyWhatBeginsSoon(): void
    {
        $this->order($this->class);
        $this->order($this->soon(-60));
        $cancelled = $this->order($this->soon(3600));
        $cancelled->update_status('cancelled');
        $this->written();
        Reminders::remind();

        self::assertSame([], $this->written());
    }

    public function testALetterThatCannotBeSent(): void
    {
        $order = $this->order($this->soon(3600));
        $this->works = false;
        Reminders::remind();

        self::assertContains('The email about the date could not be sent to ann@example.org.', self::notes($order));
    }

    public function testManyAtOnce(): void
    {
        $session = $this->soon(3600, 100);
        for ($order = 1; $order <= 51; ++$order) {
            Ledger::book(900000 + $order, $session, [900000 + $order => 1], '');
        }
        as_unschedule_all_actions(Reminders::TASK);
        Reminders::remind();
        self::assertCount(1, Tables::rows('SELECT item FROM %i WHERE reminded = 0', Tables::name('booking')));
        self::assertTrue(as_has_scheduled_action(Reminders::TASK));
    }

    public function testEveryHourUntilThePluginIsSwitchedOff(): void
    {
        Reminders::register();
        self::assertSame([true, true], [has_action(Reminders::TASK), has_action('action_scheduler_init')]);
        Reminders::stop();
        self::assertFalse(as_has_scheduled_action(Reminders::TASK));
        Reminders::plan();
        Reminders::plan();
        self::assertCount(1, as_get_scheduled_actions(['hook' => Reminders::TASK, 'status' => 'pending'], 'ids'));
        Reminders::stop();
        remove_all_actions(Reminders::TASK);
    }

    public function testTheCalendarFile(): void
    {
        parse_str((string) wp_parse_url(Reminders::address($this->class), PHP_URL_QUERY), $query);
        add_filter('sessions_calendar_sent', '__return_false');
        self::assertStringContainsString("DTSTART:21000105T090000Z\r\nDTEND:21000105T120000Z\r\nSUMMARY:First aid\r\nLOCATION:Hall", self::download($query));

        self::assertSame('', self::download(['key' => 'guess'] + $query));
        self::assertSame('', self::download([]));
        wp_delete_post($this->product, true);
        self::assertStringContainsString("SUMMARY:\r\n", self::download($query));
    }

    private function soon(int $seconds, int $most = 5): int
    {
        $room = Timetable::addRoom('Hall', 100);

        return Timetable::addSession($this->product, $room, [new Meeting(time() + $seconds, time() + $seconds + 7200)], $most);
    }

    private function order(int $session): \WC_Order
    {
        self::cart()->empty_cart();
        self::session()->set('order_awaiting_payment', null);
        self::cart()->add_to_cart($this->product, 3, 0, [], ['sessions_session' => $session]);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_first_name' => 'Ann', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();

        return $order;
    }

    /** @param array<array-key, mixed> $query */
    private static function download(array $query): string
    {
        $_GET = $query;
        ob_start();
        Reminders::file();

        return (string) ob_get_clean();
    }

    /** @return list<mixed> */
    private static function notes(\WC_Order $order): array
    {
        return array_values(array_map(static fn(\stdClass $note): mixed => $note->content, wc_get_order_notes(['order_id' => $order->get_id()])));
    }

    /** @return list<array{string, string, string}> since the last time */
    private function written(): array
    {
        $letters = $this->letters;
        $this->letters = [];

        return $letters;
    }

    private function post(mixed $sent, mixed $letter): bool
    {
        $letter = Stored::list($letter);
        $this->letters[] = [Stored::text($letter['to'] ?? ''), Stored::text($letter['subject'] ?? ''), Stored::text($letter['message'] ?? '')];

        return $this->works;
    }
}
