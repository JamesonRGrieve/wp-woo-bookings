<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Room;
use Sessions\Stored;

/**
 * A class at 9 stays at 9, also when a country changes the rules for its clocks after the class was planned. The server
 * learns such a rule with an update, and then the stored moment is another time on the wall than the one that was agreed.
 */
final class Clocks
{
    public const ADD = 'INSERT INTO %i (session, start_at, end_at, clock) VALUES (%d, %d, %d, %s)';

    /** What the clock on the wall says at a moment. */
    public static function read(int $time, \DateTimeZone $zone): string
    {
        return (new \DateTimeImmutable("@{$time}"))->setTimezone($zone)->format('Y-m-d H:i');
    }

    public static function settleAll(): void
    {
        foreach (Timetable::rooms() as $room) {
            self::settle($room);
        }
    }

    /** Moves what isn't over yet in a room to the time that was planned. */
    public static function settle(Room $room): void
    {
        foreach (Tables::together(static fn(): array => self::moved($room)) as $session => $clock) {
            /* translators: %s: a date and time */
            History::note($session, sprintf(__('Stays at %s: the clock of the room changed.', 'wp-woo-bookings'), $clock));
        }
    }

    /** @return array<int, string> the time that was planned, by session, where the moment was wrong */
    private static function moved(Room $room): array
    {
        Tables::rows('SELECT id FROM %i WHERE id = %d FOR UPDATE', Tables::name('room'), $room->id);
        $moved = [];
        $meetings = [];
        foreach (Tables::rows('SELECT m.* FROM %i m JOIN %i s ON s.id = m.session WHERE s.room = %d AND m.end_at > %d', Tables::name('meeting'), Tables::name('session'), $room->id, time()) as $row) {
            $session = Stored::number($row['session'] ?? 0);
            $start = Stored::number($row['start_at'] ?? 0);
            $clock = Stored::text($row['clock'] ?? '');
            // An hour that comes twice in a night is the same text at two moments, and an hour that is skipped has none.
            $right = $clock === '' || self::read($start, $room->zone) === $clock ? $start : (new \DateTimeImmutable($clock, $room->zone))->getTimestamp();
            if ($clock === '') {
                Tables::run('UPDATE %i SET clock = %s WHERE session = %d AND start_at = %d', Tables::name('meeting'), self::read($start, $room->zone), $session, $start); // from before this column
            } elseif ($right !== $start) {
                Tables::run('DELETE FROM %i WHERE session = %d AND start_at = %d', Tables::name('meeting'), $session, $start);
                $moved[$session] = $clock;
                $meetings[] = [$session, $right, $right + Stored::number($row['end_at'] ?? 0) - $start, $clock];
            }
        }
        // All away first, because one may move to where another was.
        foreach ($meetings as [$session, $start, $end, $clock]) {
            Tables::run(self::ADD, Tables::name('meeting'), $session, $start, $end, $clock);
        }

        return $moved;
    }
}
