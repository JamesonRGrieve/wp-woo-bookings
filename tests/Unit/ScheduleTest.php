<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sessions\Meeting;
use Sessions\Schedule;

final class ScheduleTest extends TestCase
{
    public function testNineStaysNineWhenTheClocksChange(): void
    {
        self::assertSame(
            ['2027-03-06 09:00 EST', '2027-03-08 09:00 EST', '2027-03-13 09:00 EST', '2027-03-20 09:00 EDT', '2027-03-22 09:00 EDT'],
            self::starts(new Schedule([1, 6], '09:00', 180, '2027-03-06', '2027-03-22', except: ['2027-03-15'])),
        );
        self::assertSame(['2027-03-14 03:30 EDT'], self::starts(new Schedule([7], '02:30', 60, '2027-03-14', '2027-03-14')), 'this time is skipped that night');
        self::assertSame(['2026-04-24 09:00 EEST'], self::starts(new Schedule([5], '09:00', 60, '2026-04-24', '2026-04-24'), 'Africa/Cairo'), 'there is no midnight that day');
    }

    public function testEverySecondWeek(): void
    {
        self::assertSame(['2027-01-19 09:00 EST', '2027-02-02 09:00 EST'], self::starts(new Schedule([2], '09:00', 60, '2027-01-07', '2027-02-10', 2)));
    }

    public function testItsLength(): void
    {
        $meeting = (new Schedule([5], '23:00', 90, '2027-01-01', '2027-01-01'))->meetings(new \DateTimeZone('UTC'))[0] ?? null;

        self::assertInstanceOf(Meeting::class, $meeting);
        self::assertSame(5400, $meeting->end - $meeting->start);
        self::assertSame([], self::starts(new Schedule([5], '23:00', 90, '2027-01-02', '2027-01-01')));
    }

    public function testMoreOnOneDay(): void
    {
        $day = ['2027-01-01', '2027-01-01'];
        self::assertSame(['2027-01-01 09:00 EST', '2027-01-01 09:40 EST', '2027-01-01 10:20 EST'], self::starts(new Schedule([5], '09:00', 30, ...$day, close: '11:00', pause: 10)));
        self::assertSame(['2027-01-01 22:00 EST', '2027-01-01 23:00 EST'], self::starts(new Schedule([5], '22:00', 60, ...$day, close: '00:00')), 'until midnight');
        self::assertCount(2, self::starts(new Schedule([5, 6], '09:00', 60, '2027-01-01', '2027-01-02', close: '10:00')), 'one on each day');
    }

    public function testMoreOnTheDayTheClocksChange(): void
    {
        self::assertSame(
            ['2027-03-14 01:00 EST', '2027-03-14 03:00 EDT', '2027-03-14 04:00 EDT'],
            self::starts(new Schedule([7], '01:00', 60, '2027-03-14', '2027-03-14', close: '05:00')),
            'nothing begins twice',
        );
    }

    /** @return iterable<string, array{string, int}> */
    public static function days(): iterable
    {
        yield 'over before it starts' => ['08:00', 0];
        yield 'too short for one' => ['09:59', 0];
        yield 'no time' => ['late', 0];
        yield 'less than no pause' => ['12:00', -1];
        yield 'too many' => ['23:00', 0];
    }

    #[DataProvider('days')]
    public function testADayThatCannotBe(string $close, int $pause): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Schedule([1, 2, 3, 4, 5, 6, 7], '09:00', 60, '2027-01-01', '2027-12-31', close: $close, pause: $pause))->meetings(new \DateTimeZone('UTC'));
    }

    /** @return iterable<string, array{string, string, string, int, int}> */
    public static function impossible(): iterable
    {
        yield 'day' => ['2027-02-30', '2027-03-01', '09:00', 60, 1];
        yield 'last day' => ['2027-02-01', 'soon', '09:00', 60, 1];
        yield 'time' => ['2027-01-01', '2027-01-02', '25:00', 60, 1];
        yield 'year' => ['2027-01-01', '2099-01-02', '09:00', 60, 1];
        yield 'length' => ['2027-01-01', '2027-01-02', '09:00', 0, 1];
        yield 'weeks' => ['2027-01-01', '2027-01-02', '09:00', 60, 0];
    }

    #[DataProvider('impossible')]
    public function testWhatCannotBe(string $from, string $until, string $time, int $length, int $weeks): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Schedule([1, 2, 3, 4, 5], $time, $length, $from, $until, $weeks))->meetings(new \DateTimeZone('UTC'));
    }

    /** @return list<string> */
    private static function starts(Schedule $schedule, string $place = 'America/New_York'): array
    {
        $zone = new \DateTimeZone($place);

        return array_map(static fn(Meeting $meeting): string => (new \DateTimeImmutable("@{$meeting->start}"))->setTimezone($zone)->format('Y-m-d H:i T'), $schedule->meetings($zone));
    }
}
