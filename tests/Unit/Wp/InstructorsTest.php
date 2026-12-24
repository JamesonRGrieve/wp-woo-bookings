<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Stored;
use Sessions\Wp\History;
use Sessions\Wp\Instructors;
use Sessions\Wp\Ledger;
use Sessions\Wp\Privacy;
use Sessions\Wp\Rosters;
use Sessions\Wp\Rules;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;
use Sessions\Wp\TimetablePage;

final class InstructorsTest extends ShopTestCase
{
    /** @var list<array{string, string, string}> address, subject and text of each letter */
    private array $letters = [];

    private bool $works = true;
    private string $target = '';

    protected function setUp(): void
    {
        parent::setUp();
        add_filter('pre_wp_mail', $this->post(...), 20, 2);
        add_filter('wp_redirect', $this->follow(...), 5);
        get_role('administrator')?->add_cap('manage_woocommerce');
        wp_set_current_user(1);
        remove_all_actions('admin_menu'); // WooCommerce's own expect a whole admin page
        TimetablePage::register();
        do_action('admin_menu');
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail');
        add_filter('pre_wp_mail', '__return_true');
        remove_all_filters('wp_redirect');
        add_filter('wp_redirect', '__return_false');
        array_map(remove_all_actions(...), ['admin_menu', 'toplevel_page_sessions', 'admin_post_sessions_instructor', 'admin_post_sessions_teach', 'admin_post_sessions_rules']);
        Rules::set(Rules::ROSTER, '');
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
    }

    public function testAddingChangingAndRemoving(): void
    {
        self::assertStringContainsString('Nobody yet', self::page(['people' => '0']));
        self::assertStringNotContainsString('Who teaches', self::page(['session' => (string) $this->class]));
        foreach ([['name' => '', 'email' => 'kim@example.org'], ['name' => 'Kim', 'email' => 'kim'], ['instructor' => '987654', 'name' => 'Kim', 'email' => 'kim@example.org']] as $wrong) {
            $this->send('sessions_instructor', $wrong);
            self::assertStringEndsWith('result=wrong', $this->target);
        }
        $kim = $this->instructor('Kim');
        self::assertStringEndsWith('people=0&result=saved', $this->target);
        $this->send('sessions_instructor', ['instructor' => (string) $kim, 'name' => 'Kim Lee', 'email' => 'lee@example.org']);
        self::assertSame([$kim => ['name' => 'Kim Lee', 'email' => 'lee@example.org']], Instructors::all());
        self::assertStringContainsString('value="lee@example.org"', self::page(['people' => (string) $kim]));
        self::assertSame(["instructor-{$kim}"], array_column(Privacy::export('Lee@example.org')['data'], 'item_id'));

        $this->send('sessions_teach', ['session' => (string) $this->class, 'instructors' => [(string) $kim, '987654']]);
        self::assertSame([$kim], array_keys(Instructors::of($this->class)));
        $this->send('sessions_instructor', ['instructor' => (string) $kim, 'name' => '', 'email' => '']);
        self::assertStringEndsWith('result=removed', $this->target);
        self::assertSame([[], []], [Instructors::all(), Instructors::of($this->class)]);
        self::assertStringContainsString('Instructor Kim Lee: Name: Kim Lee → ∅', History::table());
    }

    public function testSomebodyInTwoPlaces(): void
    {
        [$kim, $bo] = [$this->instructor('Kim'), $this->instructor('Bo')];
        $other = Timetable::addSession($this->product, Timetable::addRoom('Loft', 5), [new Meeting(self::START + 3600, self::START + 7200)]);
        $after = Timetable::addSession($this->product, $this->room, [new Meeting(self::START + 10800, self::START + 14400)]);
        foreach ([$this->class, $other, $after] as $session) {
            $this->send('sessions_teach', ['session' => (string) $session, 'instructors' => [(string) $kim]]);
        }
        $html = self::page(['session' => (string) $this->class]);
        self::assertStringContainsString('Kim is also here at that time:', $html);
        self::assertStringContainsString("session={$other}\">2100-01-05 10:00 – 11:00, Loft</a>", $html);
        self::assertStringNotContainsString("session={$after}\"", $html, 'one that begins when the other ends');
        self::assertStringContainsString("value=\"{$kim}\" checked", $html);
        self::assertStringContainsString('Instructors: ∅ → Kim', $html);

        $this->send('sessions_teach', ['session' => (string) $this->class, 'instructors' => [(string) $bo, (string) $kim]]);
        self::assertStringContainsString('<td>Bo, Kim</td>', self::page(['month' => '2100-01']));
        $this->send('sessions_teach', ['session' => (string) $this->class, 'instructors' => [(string) $bo]]);
        self::assertStringNotContainsString('is also here', self::page(['session' => (string) $this->class]));
        $this->send('sessions_teach', ['session' => '987654']);
        self::assertStringEndsWith('result=wrong', $this->target);

        self::assertTrue(Ledger::remove($this->class));
        self::assertSame([], Instructors::of($this->class));
    }

    public function testWhoComesByEmail(): void
    {
        $soon = Timetable::addSession($this->product, $this->room, [new Meeting(time() + 7200, time() + 10800)]);
        $kim = $this->instructor('Kim');
        Instructors::assign($soon, [$kim]);
        Instructors::assign($this->class, [$kim]);
        Rosters::send();
        self::assertSame([], $this->written(), 'not without the rule');
        $this->send('sessions_rules', ['roster' => '24']);

        self::choose($soon, 2);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_first_name' => 'Ann', 'billing_last_name' => 'Lee', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();
        Tables::run('INSERT INTO %i (item, number, name, email) VALUES (%d, 0, %s, %s)', Tables::name('attendee'), (int) array_key_first($order->get_items()), 'Eve <i>', 'eve@example.org');
        $this->written();
        Rosters::send();
        Rosters::send();
        $letters = $this->written();
        self::assertCount(1, $letters, 'once, and only for what begins soon');
        [$to, $subject, $text] = $letters[0];
        self::assertSame(['kim@example.org', 'Who comes: First aid'], [$to, $subject]);
        foreach (['Hello Kim,', '2 people', 'Eve &lt;i&gt;', '1 person without a name yet, booked by Ann Lee', 'sessions_calendar='] as $part) {
            self::assertStringContainsString($part, $text);
        }
        self::assertStringNotContainsString('eve@example.org', $text);

        Rules::set(Rules::ROSTER, '1');
        $order->update_status('cancelled');
        $this->written();
        $this->works = false;
        Rosters::send();
        [[, $subject, $text]] = $this->written() ?: [['', '', '']];
        self::assertSame('Changed, who comes: First aid', $subject, 'also when it was sent earlier than the rule says now');
        self::assertStringContainsString('0 people', $text);
        self::assertStringContainsString('could not be sent to Kim', History::table($soon));
    }

    private function instructor(string $name): int
    {
        $this->send('sessions_instructor', ['name' => $name, 'email' => strtolower($name) . '@example.org']);

        return max([0, ...array_keys(Instructors::all())]);
    }

    /** @return list<array{string, string, string}> what was written since the last time */
    private function written(): array
    {
        $letters = $this->letters;
        $this->letters = [];

        return $letters;
    }

    private function post(mixed $sent, mixed $mail): bool
    {
        $mail = array_map(Stored::text(...), Stored::list($mail));
        $this->letters[] = [$mail['to'] ?? '', $mail['subject'] ?? '', $mail['message'] ?? ''];

        return $this->works;
    }

    private function follow(mixed $address): string
    {
        $this->target = is_string($address) ? $address : '';

        return '';
    }

    /** @param array<string, string> $query */
    private static function page(array $query): string
    {
        $_GET = $query;
        ob_start();
        do_action('toplevel_page_sessions');

        return (string) ob_get_clean();
    }

    /** @param array<string, string|list<string>> $fields */
    private function send(string $action, array $fields): void
    {
        $_POST = $fields + ['_wpnonce' => wp_create_nonce($action)];
        do_action("admin_post_{$action}");
    }
}
