<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Stored;
use Sessions\Wp\Attendees;
use Sessions\Wp\Privacy;
use Sessions\Wp\Questions;
use Sessions\Wp\Rules;
use Sessions\Wp\TimetablePage;

final class QuestionsTest extends ShopTestCase
{
    private const LINES = "Shirt size* | S | M |  | L\n\n Is there <anything> we should \"know\"? \n*\n";

    /** @var list<array{string, string, string}> address, subject and text of each letter */
    private array $letters = [];

    private bool $works = true;

    protected function setUp(): void
    {
        parent::setUp();
        add_filter('pre_wp_mail', $this->post(...), 20, 2);
        get_role('administrator')?->add_cap('manage_woocommerce');
        wp_set_current_user(1);
        remove_all_actions('admin_menu'); // WooCommerce's own expect a whole admin page
        TimetablePage::register();
        do_action('admin_menu');
        Questions::set($this->product, self::LINES);
    }

    protected function tearDown(): void
    {
        remove_all_filters('pre_wp_mail');
        add_filter('pre_wp_mail', '__return_true');
        array_map(remove_all_actions(...), ['admin_menu', 'toplevel_page_sessions', 'admin_post_sessions_prices', 'admin_post_sessions_rules']);
        Rules::set(Rules::GREET, '');
        Rules::set(Rules::TICKETS, '');
        wp_set_current_user(0);
        $_GET = [];
        $_POST = [];
    }

    public function testTheBuyerAnswers(): void
    {
        [$order, $item] = $this->order();
        $page = self::shown($order);
        self::assertStringContainsString('<label>Shirt size <select name="sessions_attendees[' . $item . '][0][answers][' . self::key('Shirt size') . ']" required><option value=""></option><option>S</option><option>M</option><option>L</option></select>', $page);
        self::assertStringContainsString('<label>Is there &lt;anything&gt; we should &quot;know&quot;? (optional) <input type="text"', $page);
        self::assertStringNotContainsString('<label> ', $page, 'a line without a question');

        self::send($order, $item, 0, ['name' => 'Eve', 'answers' => [self::key('Shirt size') => 'M', self::key('Is there <anything> we should "know"?') => 'Nuts \\\\ <b>milk', 'other' => 'x']]);
        self::assertSame(['Shirt size' => 'M', 'Is there <anything> we should "know"?' => 'Nuts \ milk'], self::answers($item));
        self::assertStringContainsString("<option selected='selected'>M</option>", self::shown($order));
        self::assertStringContainsString('value="Nuts \ milk"', self::shown($order));

        self::send($order, $item, 0, ['name' => 'Eve', 'answers' => [self::key('Shirt size') => 'XXL']]);
        self::assertSame(['Is there <anything> we should "know"?' => 'Nuts \ milk'], self::answers($item), 'none of the choices, and nothing about the other one');
    }

    public function testStaffSeeWhatIsMissing(): void
    {
        [$order, $item] = $this->order();
        self::assertStringContainsString('Not known yet', self::page(['session' => (string) $this->class]));
        self::send($order, $item, 0, ['name' => 'Eve', 'answers' => [self::key('Is there <anything> we should "know"?') => 'No']]);
        self::send($order, $item, 1, ['answers' => [self::key('Shirt size') => 'L']]);
        $page = self::page(['session' => (string) $this->class]);
        foreach (['Eve<br><small>Is there &lt;anything&gt; we should &quot;know&quot;?: No</small><br><em>Missing: Shirt size</em>', '<small>Shirt size: L</small><br><em>Missing: Name</em>'] as $part) {
            self::assertStringContainsString($part, $page);
        }

        self::send($order, $item, 1, ['name' => 'Bob']);
        self::assertStringContainsString('About the attendees', self::mail($order), 'a size is missing');
        self::send($order, $item, 0, ['name' => 'Eve', 'answers' => [self::key('Shirt size') => 'S']]);
        self::assertSame('', self::mail($order));
        Questions::set($this->product, '');
        self::assertStringContainsString('Shirt size: S', self::page(['session' => (string) $this->class]), 'what was answered stays');
    }

    public function testWritingTheQuestions(): void
    {
        self::assertStringContainsString('Is there &lt;anything&gt; we should', self::page(['prices' => (string) $this->product]));
        $this->submit('sessions_prices', ['product' => (string) $this->product, 'questions' => "Allergies\r\nCaf\\\\é | yes"]);
        self::assertSame("Allergies\nCaf\\é | yes", Questions::text($this->product));
        $this->submit('sessions_prices', ['product' => (string) $this->product]);
        self::assertSame("Allergies\nCaf\\é | yes", Questions::text($this->product), 'nothing was sent about them');
        Questions::set($this->product, implode("\n", range(1, 30)));
        self::assertSame(20, substr_count(Questions::fields($this->product, [], 'x'), '<input'));
    }

    public function testForWhomeverAsksWhatWeKnow(): void
    {
        [$order, $item] = $this->order();
        self::send($order, $item, 0, ['name' => 'Eve', 'email' => 'eve@example.org', 'answers' => [self::key('Shirt size') => 'M']]);
        self::assertStringContainsString('{"name":"Shirt size","value":"M"}', (string) wp_json_encode(Privacy::export('eve@example.org')));
        Privacy::erase('eve@example.org');
        self::assertSame([], Attendees::known($item));
    }

    public function testALetterToEverybodyWhoComes(): void
    {
        [$order, $item] = $this->order();
        self::send($order, $item, 0, ['name' => 'Eve', 'email' => 'eve@example.org']);
        self::assertSame([], $this->written(), 'not without the rule');
        $this->submit('sessions_rules', ['greet' => '1', 'tickets' => '1']);

        self::send($order, $item, 0, ['name' => 'Eve', 'email' => 'Eve@example.org']);
        self::send($order, $item, 1, ['name' => 'Ann', 'email' => 'ann@example.org']);
        self::assertSame([], $this->written(), 'who had that address already, and the buyer');
        self::send($order, $item, 1, ['name' => 'Bob <i>', 'email' => 'bob@example.org']);
        self::send($order, $item, 1, ['name' => 'Bob', 'email' => 'bob@example.org']);
        $letters = $this->written();
        self::assertCount(1, $letters);
        [$to, $subject, $text] = $letters[0];
        self::assertSame(['bob@example.org', 'You are coming to: First aid'], [$to, $subject]);
        foreach (['Hello Bob,', 'Ann Lee booked a place for you:', '2100-01-05 09:00 – 12:00', 'sessions_calendar=', "sessions_ticket={$item}-1-"] as $part) {
            self::assertStringContainsString($part, $text);
        }
        self::assertStringNotContainsString($order->get_order_key(), $text);

        $this->works = false;
        self::send($order, $item, 1, ['name' => 'Cy', 'email' => 'cy@example.org']);
        $notes = array_map(static fn(\stdClass $note): string => Stored::text($note->content), wc_get_order_notes(['order_id' => $order->get_id()]));
        self::assertContains('The email about the date could not be sent to cy@example.org.', $notes);
    }

    /** @return array{\WC_Order, int} an order for two, and its line */
    private function order(): array
    {
        self::choose($this->class, 2);
        $order = wc_get_order(WC()->checkout()->create_order(['payment_method' => '', 'billing_first_name' => 'Ann', 'billing_last_name' => 'Lee', 'billing_email' => 'ann@example.org']));
        self::assertInstanceOf(\WC_Order::class, $order);
        $order->payment_complete();
        $this->letters = [];

        return [$order, (int) array_key_first($order->get_items())];
    }

    /** @param array<string, string|array<string, string>> $person */
    private static function send(\WC_Order $order, int $item, int $number, array $person): void
    {
        $_POST = ['order' => (string) $order->get_id(), 'key' => $order->get_order_key(), 'sessions_attendees' => [$item => [$number => $person]]];
        Attendees::take();
        $_POST = [];
    }

    private static function shown(\WC_Order $order): string
    {
        ob_start();
        Attendees::show($order);

        return (string) ob_get_clean();
    }

    private static function mail(\WC_Order $order): string
    {
        ob_start();
        Attendees::remind($order);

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
    private function submit(string $action, array $fields): void
    {
        $_POST = $fields + ['_wpnonce' => wp_create_nonce($action)];
        do_action("admin_post_{$action}");
        $_POST = [];
    }

    /** @return array<array-key, string> about the first person */
    private static function answers(int $item): array
    {
        return Attendees::known($item)[0]['answers'] ?? [];
    }

    private static function key(string $question): string
    {
        return substr(md5($question), 0, 12);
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
}
