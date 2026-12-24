<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Schedule;
use Sessions\Wp\Calendar;
use Sessions\Wp\Ledger;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

final class CalendarTest extends ShopTestCase
{
    private static bool $there = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$there) {
            self::$there = true;
            Calendar::register();
        }
        $_GET = [];
    }

    public function testItOpensOnTheMonthOfTheNextDate(): void
    {
        $page = do_shortcode('[sessions]');

        foreach (['January 2100', '2100-01-05 09:00 – 12:00', '6 places left', 'First aid', 'Hall', 'name="sessions_session" value="' . $this->class . '"'] as $part) {
            self::assertStringContainsString($part, $page);
        }
        self::assertStringNotContainsString('rel="nofollow', $page, 'no other month has a date');
        self::assertTrue(wp_style_is('sessions'));
    }

    public function testAPrivateSessionNeedsItsLink(): void
    {
        $private = Timetable::addSession($this->product, $this->room, [self::meeting(1)], 4, false, true);
        $session = Timetable::session($private);
        self::assertNotNull($session);
        self::assertStringNotContainsString("value=\"{$private}\"", do_shortcode('[sessions]'));
        self::assertStringContainsString("sessions_key={$session->secret}", Calendar::address($session));
        self::assertArrayNotHasKey('noindex', Calendar::robots([]));

        $_GET['sessions_key'] = strrev($session->secret);
        self::assertStringNotContainsString("value=\"{$private}\"", do_shortcode('[sessions]'));
        $_GET['sessions_key'] = $session->secret;
        self::assertSame(['noindex' => true], Calendar::robots([]));
        $page = do_shortcode("[sessions product={$this->product}]");
        self::assertStringContainsString("value=\"{$private}\"", $page);
        self::assertStringContainsString("name=\"sessions_key\" value=\"{$session->secret}\"", $page);
        self::assertStringNotContainsString("value=\"{$this->class}\"", $page, 'only this one');
        self::assertStringNotContainsString("value=\"{$private}\"", do_shortcode('[sessions product=987654]'));

        self::choose($private, 1);
        self::assertSame([], self::chosen());
        self::assertStringContainsString('only be booked with the link', self::said());
        $_POST = ['sessions_session' => (string) $private, 'sessions_seats' => '2', 'sessions_key' => $session->secret];
        do_action('wp_loaded');
        self::assertSame([[2], 2], [self::chosen(), self::left($private)]);

        Timetable::hide($private, false);
        self::assertStringContainsString("value=\"{$private}\"", do_shortcode('[sessions]'));
        Timetable::hide($private, true);
        self::assertStringNotContainsString("value=\"{$private}\"", do_shortcode('[sessions]'), 'the old link shows only what everybody sees');
    }

    public function testAPrivateSessionThatHasBegun(): void
    {
        $private = Timetable::addSession($this->product, $this->room, [new Meeting(time() - 60, time() + 3600)], null, false, true);
        $_GET['sessions_key'] = Timetable::session($private)->secret ?? '';
        self::assertStringContainsString('This date can no longer be booked.', do_shortcode('[sessions]'));
    }

    public function testFromMonthToMonth(): void
    {
        Timetable::plan($this->product, $this->room, new Schedule([1], '00:00', 60, '2100-02-01', '2100-02-01'));
        self::assertStringContainsString('sessions_month=2100-02', do_shortcode('[sessions]'));

        $_GET['sessions_month'] = '2100-02';
        $page = do_shortcode('[sessions]');
        self::assertStringContainsString('2100-02-01 00:00 – 01:00', $page);
        self::assertStringNotContainsString('2100-01-05', $page);
        self::assertStringContainsString('sessions_month=2100-01', $page);
        self::assertStringNotContainsString('sessions_month=2100-03', $page);

        $_GET['sessions_month'] = '2100-03';
        $page = do_shortcode('[sessions]');
        self::assertStringContainsString('no dates in this month', $page);
        self::assertStringNotContainsString('<button', $page);
        $_GET['sessions_month'] = 'never';
        self::assertStringContainsString('January 2100', do_shortcode('[sessions]'));
    }

    public function testAFullDate(): void
    {
        Ledger::hold('bob', $this->class, 5, 900);
        self::assertStringContainsString('1 place left', do_shortcode('[sessions]'));

        Ledger::hold('bob', $this->class, 6, 900);
        $page = do_shortcode('[sessions]');
        self::assertStringContainsString('Full', $page);
        self::assertStringContainsString(' disabled', $page);
        self::assertStringNotContainsString('<button', $page);
    }

    public function testTheOnlyDateIsChosenAlready(): void
    {
        $chosen = "value=\"{$this->class}\" checked>";
        self::assertStringContainsString($chosen, do_shortcode('[sessions]'));
        $other = Timetable::addSession($this->product, $this->room, [self::meeting(1)], 2);
        self::assertStringNotContainsString(' checked', do_shortcode('[sessions]'));
        Ledger::hold('bob', $other, 2, 900);
        self::assertStringContainsString($chosen, do_shortcode('[sessions]'), 'the other one is full');
    }

    public function testOnlyOneProductOrRoom(): void
    {
        $studio = Timetable::addRoom('Studio', 4, '1 Main Street');
        $yoga = self::product('Yoga');
        Timetable::addSession($yoga, $studio, [self::meeting()]);

        self::assertStringContainsString('Studio, 1 Main Street', do_shortcode('[sessions]'));
        self::assertStringNotContainsString('Studio', do_shortcode("[sessions product={$this->product}]"));
        $page = do_shortcode("[sessions room={$studio}]");
        self::assertStringContainsString('Yoga', $page);
        self::assertStringNotContainsString('First aid', $page);
        self::assertStringContainsString('no dates at the moment', do_shortcode('[sessions room=987654]'));
    }

    public function testWhatIsNotForSale(): void
    {
        Timetable::addSession($this->product, $this->room, [new Meeting(9000, 12000), self::meeting(1)]);
        self::assertSame(1, substr_count(do_shortcode('[sessions]'), 'type="radio"'), 'a course that has begun');

        wp_update_post(['ID' => $this->product, 'post_status' => 'draft']);
        self::assertStringNotContainsString('type="radio"', do_shortcode('[sessions]'));
    }

    public function testARoomSharedLongAfterTheCourseBegan(): void
    {
        $course = Timetable::addSession($this->product, $this->room, [self::meeting(), self::meeting(60)]);
        $other = Timetable::addSession($this->product, $this->room, [self::meeting(60)]);
        Ledger::hold('bob', $other, 9, 900);

        self::assertSame(1, self::left($course));
        self::assertSame(1, substr_count(do_shortcode('[sessions]'), '1 place left'));
        self::assertSame([], Ledger::all([]));
    }

    public function testAsManyQueriesForManyDatesAsForOne(): void
    {
        do_shortcode('[sessions]');
        $one = self::queries();
        Timetable::plan($this->product, $this->room, new Schedule([1, 2, 3, 4, 5], '18:00', 60, '2100-01-04', '2100-01-29'));

        self::assertSame($one, self::queries());
    }

    public function testOnThePageOfAProduct(): void
    {
        $kept = $GLOBALS['product'] ?? null;
        try {
            self::assertStringContainsString('class="sessions"', self::form($this->product));
            $mug = self::form(self::product('Mug'));
            self::assertStringNotContainsString('class="sessions"', $mug);
            self::assertStringContainsString('single_add_to_cart_button', $mug);
        } finally {
            $GLOBALS['product'] = $kept;
        }
    }

    public function testInAListOfProducts(): void
    {
        $course = wc_get_product($this->product);
        $mug = wc_get_product(self::product('Mug'));
        self::assertInstanceOf(\WC_Product::class, $course);
        self::assertInstanceOf(\WC_Product::class, $mug);

        self::assertSame([false, true], [$course->supports('ajax_add_to_cart'), $mug->supports('ajax_add_to_cart')]);
        self::assertSame($course->get_permalink(), $course->add_to_cart_url());
        self::assertStringContainsString('add-to-cart=', $mug->add_to_cart_url());
        self::assertSame(['Choose a date', 'Add to cart'], [$course->add_to_cart_text(), $mug->add_to_cart_text()]);
    }

    private static function queries(): int
    {
        $before = Tables::database()->num_queries;
        do_shortcode('[sessions]');

        return Tables::database()->num_queries - $before;
    }

    private static function form(int $product): string
    {
        $GLOBALS['product'] = wc_get_product($product);
        ob_start();
        do_action('woocommerce_simple_add_to_cart');

        return (string) ob_get_clean();
    }
}
