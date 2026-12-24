<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use Sessions\Meeting;
use Sessions\Room;
use Sessions\Schedule;
use Sessions\Wp\Clocks;
use Sessions\Wp\History;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;
use Sessions\Wp\Words;

final class TimetableTest extends ShopTestCase
{
    public function testAScheduleBecomesSessions(): void
    {
        $product = self::product('Yoga');
        self::assertFalse(Timetable::sells($product));
        $made = Timetable::plan($product, $this->room, new Schedule([2], '09:00', 60, '2100-01-05', '2100-01-19'), 4);

        self::assertCount(3, $made);
        self::assertTrue(Timetable::sells($product));
        self::assertSame(self::START, Timetable::session($made[0])?->start());
        self::assertSame(4, Timetable::session($made[2])->most ?? 0);
    }

    public function testALongerScheduleAddsOnlyWhatIsNew(): void
    {
        $product = self::product('Yoga');
        Timetable::plan($product, $this->room, new Schedule([2], '09:00', 60, '2100-01-05', '2100-01-19'));

        self::assertCount(1, Timetable::plan($product, $this->room, new Schedule([2], '09:00', 60, '2100-01-05', '2100-01-26')));
        self::assertCount(1, Timetable::plan($product, Timetable::addRoom('Studio', 5), new Schedule([2], '09:00', 60, '2100-01-05', '2100-01-05')), 'another room is another session');
    }

    public function testAllOrNone(): void
    {
        $product = self::product('Yoga');
        $count = 0;
        $fail = static function (string $query) use (&$count): string {
            return str_starts_with($query, 'INSERT INTO') && str_contains($query, 'sessions_meeting') && ++$count === 2 ? 'INSERT INTO nowhere (id) VALUES (1)' : $query;
        };
        add_filter('query', $fail);
        $quiet = Tables::database()->suppress_errors();
        try {
            Timetable::plan($product, $this->room, new Schedule([2], '09:00', 60, '2100-01-05', '2100-01-19'));
            self::fail('The database refused the second session.');
        } catch (\RuntimeException) {
        } finally {
            remove_filter('query', $fail);
            Tables::database()->suppress_errors($quiet);
        }

        self::assertSame([], Tables::rows('SELECT id FROM %i WHERE product = %d', Tables::name('session'), $product));
        self::assertFalse(Timetable::sells($product));
    }

    public function testARoomThatIsNotThere(): void
    {
        self::assertNull(Timetable::room(987654));
        $this->expectException(\InvalidArgumentException::class);
        Timetable::plan($this->product, 987654, new Schedule([2], '09:00', 60, '2100-01-05', '2100-01-05'));
    }

    public function testNineStaysNineWhenTheRulesChange(): void
    {
        $two = Timetable::addSession($this->product, $this->room, [self::meeting(1), new Meeting(self::START + 86400 + 10800, self::START + 86400 + 18000)]);
        $past = Timetable::addSession($this->product, $this->room, [new Meeting(1000000000, 1000003600)]);
        $there = Timetable::session($two)?->meetings;
        Clocks::settleAll();
        self::assertEquals($there, Timetable::session($two)?->meetings, 'nothing to do');

        // As if the server knew other rules when they were planned; the second meeting is now where the first belongs.
        Tables::run('UPDATE %i SET start_at = start_at - 10800, end_at = end_at - 10800', Tables::name('meeting'));
        Clocks::settleAll();
        self::assertEquals($there, Timetable::session($two)?->meetings);
        self::assertSame(self::START, Timetable::session($this->class)?->start());
        self::assertSame(999989200, Timetable::session($past)?->start(), 'what is over stays as it is');
        self::assertStringContainsString('Stays at 2100-01-05 09:00', History::table($this->class));

        Tables::run("UPDATE %i SET clock = ''", Tables::name('meeting'));
        Clocks::settleAll();
        self::assertSame([['clock' => '2100-01-05 09:00']], Tables::rows('SELECT clock FROM %i WHERE session = %d', Tables::name('meeting'), $this->class), 'from before there was a clock');
    }

    public function testAnotherClockForTheRoom(): void
    {
        Timetable::changeRoom(new Room($this->room, 'Hall', '', 10, new \DateTimeZone('+05:30')));
        $session = Timetable::session($this->class);

        self::assertNotNull($session);
        self::assertSame(self::START - 19800, $session->start());
        self::assertSame('2100-01-05 09:00 – 12:00 GMT+0530', Words::when($session));
    }

    public function testTheClockOfTheRoom(): void
    {
        $room = Timetable::addRoom('Branch', 5, '1 Main Street', new \DateTimeZone('America/New_York'));
        $session = Timetable::session(Timetable::plan($this->product, $room, new Schedule([2], '09:00', 60, '2100-01-05', '2100-01-05'))[0] ?? 0);

        self::assertNotNull($session);
        self::assertSame(self::START + 5 * 3600, $session->start());
        self::assertSame('2100-01-05 09:00 – 10:00 EST', Words::when($session));
        self::assertSame('1 Main Street', Timetable::room($room)?->address);
        Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('room'), $room);
        self::assertSame([['key' => 'Date', 'value' => '2100-01-05 14:00 – 15:00']], Words::describe($session));
    }
}
