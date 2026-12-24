<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sessions\Limit;
use Sessions\Meeting;
use Sessions\Seats;
use Sessions\Session;

final class SeatsTest extends TestCase
{
    /**
     * @param list<Session> $others
     * @param array<int, int> $taken
     * @param list<int> $by
     */
    #[DataProvider('rooms')]
    public function testTheSeatsLeft(Session $session, array $others, array $taken, int $left, Limit $limit, array $by = []): void
    {
        $seats = Seats::of($session, 18, $others, $taken);

        self::assertSame([$left, $limit, $by], [$seats->left, $seats->limit, $seats->by]);
    }

    /** @return iterable<string, array{0: Session, 1: list<Session>, 2: array<int, int>, 3: int, 4: Limit, 5?: list<int>}> */
    public static function rooms(): iterable
    {
        yield 'nobody yet' => [self::session(1), [], [], 18, Limit::Room];
        yield 'a session smaller than its room' => [self::session(1, 12), [], [1 => 5], 7, Limit::Session];
        yield 'another session in the room at that time' => [self::session(1, 12), [self::session(2)], [1 => 1, 2 => 10], 7, Limit::Room, [2]];
        yield 'full because of others, with nobody in it' => [self::session(1, 8), [self::session(2), self::session(3)], [2 => 10, 3 => 8], 0, Limit::Room, [2, 3]];
        yield 'two others after each other use the same seats' => [self::session(1), [self::session(2, at: [[9, 10]]), self::session(3, at: [[10, 11]])], [2 => 10, 3 => 6], 8, Limit::Room, [2]];
        yield 'the fullest moment is in the middle' => [self::session(1), [self::session(2, at: [[9, 11]]), self::session(3, at: [[10, 12]])], [2 => 10, 3 => 6], 2, Limit::Room, [2, 3]];
        yield 'one that ends when this one starts' => [self::session(1), [self::session(2, at: [[8, 9]])], [2 => 18], 18, Limit::Room];
        yield 'a course that does not meet that day' => [self::session(1, at: [[30, 33]]), [self::session(2, at: [[9, 12], [57, 60]])], [2 => 18], 18, Limit::Room];
        yield 'one meeting of a course is enough' => [self::session(1, at: [[9, 12], [33, 36]]), [self::session(2, at: [[35, 37]])], [2 => 15], 3, Limit::Room, [2]];
        yield 'another room' => [self::session(1), [new Session(2, 5, 8, null, false, [new Meeting(9, 12)])], [2 => 18], 18, Limit::Room];
        yield 'itself among the others' => [self::session(1), [self::session(1)], [1 => 4], 14, Limit::Room];
        yield 'more people than seats' => [self::session(1, 3), [], [1 => 5], 0, Limit::Session];
        yield 'allowed over the room' => [self::session(1, 25, true), [self::session(2)], [1 => 18, 2 => 18], 7, Limit::Session];
        yield 'allowed beside others, without a number of its own' => [self::session(1, null, true), [self::session(2)], [1 => 4, 2 => 18], 14, Limit::Session];
    }

    public function testAMeetingEndsAfterItStarts(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Meeting(9, 9);
    }

    /** @param non-empty-list<array{int, int}> $at */
    private static function session(int $id, ?int $most = null, bool $over = false, array $at = [[9, 12]]): Session
    {
        return new Session($id, 5, 7, $most, $over, array_map(static fn(array $time): Meeting => new Meeting(...$time), $at));
    }
}
