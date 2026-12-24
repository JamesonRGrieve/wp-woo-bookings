<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit\Wp;

use PHPUnit\Framework\TestCase;
use Sessions\Limit;
use Sessions\Meeting;
use Sessions\Session;
use Sessions\Wp\Ledger;
use Sessions\Wp\Tables;
use Sessions\Wp\Timetable;

/** A room for ten, with a class for six and another one an hour later that overlaps it. */
final class LedgerTest extends TestCase
{
    private int $room = 0;
    private int $class = 0;
    private int $other = 0;

    protected function setUp(): void
    {
        ShopTestCase::clear();
        $this->room = Timetable::addRoom('Hall', 10, '12 Sample Street');
        $this->class = Timetable::addSession(5, $this->room, [new Meeting(9000, 12000)], 6);
        $this->other = Timetable::addSession(6, $this->room, [new Meeting(11000, 13000), new Meeting(99000, 99900)]);
    }

    public function testASessionIsReadAsItWasPlanned(): void
    {
        self::assertEquals(new Session($this->class, 5, $this->room, 6, false, [new Meeting(9000, 12000)]), Timetable::session($this->class));
        self::assertEquals(new Session($this->other, 6, $this->room, null, false, [new Meeting(11000, 13000), new Meeting(99000, 99900)]), Timetable::session($this->other));
        self::assertNull(Timetable::session(999));
    }

    public function testOnlyOthersAtTheSameTimeAreBesideIt(): void
    {
        Timetable::addSession(6, $this->room, [new Meeting(12000, 13000)]);
        Timetable::addSession(6, Timetable::addRoom('Studio', 4), [new Meeting(9000, 12000)]);

        self::assertSame([$this->other], array_map(static fn(Session $session): int => $session->id, Timetable::beside($this->session($this->class))));
    }

    public function testACartHoldsSeats(): void
    {
        self::assertNull(Ledger::hold('ann', $this->class, 4, 900));
        self::assertSame(2, $this->left($this->class));
        self::assertSame(6, $this->left($this->class, 'ann'));

        self::assertSame(2, Ledger::hold('bob', $this->class, 3, 900)?->left);
        self::assertNull(Ledger::hold('ann', $this->class, 5, 900));
        self::assertSame(1, $this->left($this->class));

        Ledger::release('ann', $this->class);
        self::assertSame(6, $this->left($this->class));
    }

    public function testAHoldThatRanOutNoLongerCounts(): void
    {
        Ledger::hold('ann', $this->class, 6, 0);

        self::assertSame(6, $this->left($this->class));
        self::assertNull(Ledger::hold('bob', $this->class, 6, 900));
        self::assertSame(0, Ledger::book(11, $this->class, [101 => 6], 'ann')?->left);
    }

    public function testARoomIsSharedWithTheClassBesideIt(): void
    {
        self::assertNull(Ledger::hold('ann', $this->other, 8, 900));

        $seats = Ledger::hold('bob', $this->class, 3, 900);
        self::assertSame([2, Limit::Room, [$this->other]], [$seats?->left, $seats?->limit, $seats?->by]);
    }

    public function testAnOrderTakesTheSeatsOfItsCart(): void
    {
        Ledger::hold('ann', $this->class, 6, 900);
        self::assertNull(Ledger::hold('ann', $this->class, 6, 3600, 11));
        Ledger::release('ann', $this->class);
        self::assertSame([6, 0, true], [Ledger::held('ann', $this->class), $this->left($this->class), Ledger::waits(11)]);

        self::assertNull(Ledger::book(11, $this->class, [101 => 4, 102 => 2], 'ann'));
        self::assertNull(Ledger::book(11, $this->class, [101 => 4, 102 => 2], 'ann'));
        self::assertSame([0, 0, false], [Ledger::held('ann', $this->class), $this->left($this->class, 'ann'), Ledger::waits(11)]);

        Ledger::reduce(101, 1);
        Ledger::reduce(102, 0);
        self::assertSame(5, $this->left($this->class));
        Ledger::giveBack(0);
        self::assertSame(5, $this->left($this->class));
        Ledger::giveBack(11);
        self::assertSame(6, $this->left($this->class));
    }

    public function testSeatsMoveOnlyWhenAllOfThemFit(): void
    {
        $from = Timetable::addSession(1, $this->room, [new Meeting(1000, 2000)]);
        $beside = Timetable::addSession(1, $this->room, [new Meeting(1500, 2500)]);
        $small = Timetable::addSession(1, $this->room, [new Meeting(5000, 6000)], 5);
        Ledger::book(11, $from, [101 => 6], '');
        Ledger::remindOnce(11, $from);

        self::assertSame(5, Ledger::move(101, $small)?->left);
        self::assertSame([11 => 6], Ledger::orders($from), 'they keep what they had');
        self::assertFalse(Ledger::remindOnce(11, $from));

        self::assertNull(Ledger::move(101, $beside), 'the room is for ten, so six fit when their old seats do not count');
        self::assertSame([[], [11 => 6], 6], [Ledger::orders($from), Ledger::orders($beside), Ledger::line(101)]);
        self::assertTrue(Ledger::remindOnce(11, $beside), 'for the new date');

        $this->expectException(\RuntimeException::class);
        Ledger::move(987654, $from);
    }

    public function testNothingIsHeldInASessionThatIsGone(): void
    {
        $this->expectExceptionMessage('There is no session 999.');

        Ledger::hold('ann', 999, 1, 900);
    }

    public function testAChangeThatFailsIsTriedAgainAndLeavesNothing(): void
    {
        $tries = 0;
        $break = static function (string $query) use (&$tries): string {
            if (!str_starts_with($query, 'REPLACE')) {
                return $query;
            }
            ++$tries;

            return 'REPLACE INTO nowhere VALUES (1)';
        };
        Ledger::hold('ann', $this->class, 4, 900);
        add_filter('query', $break);
        $quiet = Tables::database()->suppress_errors();
        try {
            Ledger::hold('ann', $this->class, 5, 900);
            self::fail('It was held.');
        } catch (\RuntimeException) {
            self::assertSame(3, $tries);
        } finally {
            remove_filter('query', $break);
            Tables::database()->suppress_errors($quiet);
        }

        self::assertSame(2, $this->left($this->class));
    }

    private function left(int $session, string $owner = ''): int
    {
        return Ledger::seats($this->session($session), $owner)->left;
    }

    private function session(int $id): Session
    {
        $session = Timetable::session($id);
        self::assertNotNull($session);

        return $session;
    }
}
