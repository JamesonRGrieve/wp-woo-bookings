<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Wp\Calendar;
use Sessions\Wp\Rules;
use Sessions\Wp\Timetable;

/** A date in 10 hours and one in 100 days, next to the one of every test, which is far away. */
final class RulesTest extends ShopTestCase
{
    private int $today = 0;
    private int $later = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Timetable::addSession($this->product, $this->room, [new Meeting(time() + 36000, time() + 39600)]);
        $this->later = Timetable::addSession($this->product, $this->room, [new Meeting(time() + 8640000, time() + 8643600)]);
    }

    protected function tearDown(): void
    {
        Rules::set(Rules::CLOSE, '');
        Rules::set(Rules::AHEAD, '');
        $_GET = [];
    }

    public function testWithoutRulesEverythingToCome(): void
    {
        self::assertSame([true, true, true], $this->open());
    }

    public function testNotTooLateAndNotTooEarly(): void
    {
        Rules::set(Rules::CLOSE, '12');
        self::assertSame([false, true, true], $this->open());
        Rules::set(Rules::AHEAD, '101');
        self::assertSame([false, true, false], $this->open());
        self::choose($this->today, 1);
        self::choose($this->class, 1);
        self::assertSame([[], 2], [self::chosen(), substr_count(self::said(), 'can no longer be booked')]);
        self::choose($this->later, 1);
        self::assertSame([1], self::chosen());
    }

    public function testTheListHasOnlyWhatCanBeBooked(): void
    {
        Rules::set(Rules::CLOSE, '12');
        Rules::set(Rules::AHEAD, '101');
        $page = Calendar::show([]);
        self::assertStringContainsString("value=\"{$this->later}\"", $page, 'it opens on the first that can be booked');
        self::assertStringNotContainsString('rel="nofollow', $page, 'and there is no other month to turn to');

        $_GET['sessions_month'] = '2100-01';
        $page = Calendar::show([]);
        self::assertStringContainsString('no dates in this month', $page);
        self::assertStringContainsString('rel="nofollow prev"', $page);

        Rules::set(Rules::AHEAD, '5');
        self::assertStringContainsString('no dates at the moment', Calendar::show([]));
    }

    /** @return list<bool> whether today, later and the far one can be booked */
    private function open(): array
    {
        return array_map(static function (int $id): bool {
            $session = Timetable::session($id);

            return $session !== null && Rules::open($session);
        }, [$this->today, $this->later, $this->class]);
    }
}
