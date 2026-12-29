<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Seats;
use Sessions\Session;
use Sessions\Stored;

/**
 * Who has seats. A cart or an unpaid order holds them until a time; when that has passed they simply no longer count, so
 * nothing has to be cleaned up in time. An order line that is paid has a booking, which never runs out.
 *
 * Every change locks the room first and counts after that. So two people who want the last seat come one after the other,
 * also when they want it in two different sessions of the same room.
 */
final class Ledger
{
    private const TRIES = 3;

    /**
     * The seats left for somebody, not counting what they hold themselves. Only for showing: it can change right after.
     *
     * @phpstan-impure
     */
    public static function seats(Session $session, string $owner = ''): Seats
    {
        return self::all([$session], $owner)[$session->id];
    }

    /**
     * The same for many sessions at once, with as many queries as for one.
     *
     * @param list<Session> $sessions
     *
     * @return array<int, Seats> by session
     *
     * @phpstan-impure
     */
    public static function all(array $sessions, string $owner = ''): array
    {
        if ($sessions === []) {
            return [];
        }
        // A course may meet long after it began, and share its room only then.
        $from = min(array_map(static fn(Session $session): int => $session->start(), $sessions));
        $until = max(array_map(static fn(Session $session): int => $session->end(), $sessions));
        $holds = [];
        $taken = [];
        foreach (Tables::rows('SELECT session, SUM(seats) AS seats, SUM(CASE WHEN owner = %s THEN seats ELSE 0 END) AS own FROM %i WHERE until > %d AND session IN (SELECT session FROM %i WHERE start_at < %d AND end_at > %d) GROUP BY session', $owner, Tables::name('hold'), time(), Tables::name('meeting'), $until, $from) as $row) {
            $id = Stored::number($row['session'] ?? 0);
            $taken[$id] = Stored::number($row['seats'] ?? 0);
            $holds[$id] = Stored::number($row['own'] ?? 0);
        }
        foreach (self::booked($from, $until) as $id => $booked) {
            $taken[$id] = ($taken[$id] ?? 0) + $booked;
        }
        $others = Timetable::between($from, $until);
        $rooms = Timetable::rooms();
        $seats = [];
        foreach ($sessions as $session) {
            $own = [$session->id => ($taken[$session->id] ?? 0) - ($holds[$session->id] ?? 0)];
            $seats[$session->id] = Seats::of($session, $rooms[$session->room]->size ?? 0, $others, $own + $taken);
        }

        return $seats;
    }

    /**
     * The seats somebody holds, as long as their time lasts.
     *
     * @phpstan-impure
     */
    public static function held(string $owner, int $session): int
    {
        return self::sum(Tables::rows('SELECT seats FROM %i WHERE owner = %s AND session = %d AND until > %d', Tables::name('hold'), $owner, $session, time()));
    }

    /**
     * Holds this many seats instead of what the owner had there. Null when that worked, else what is left.
     *
     * @param int $order the order that is about to be paid, if any
     */
    public static function hold(string $owner, int $session, int $seats, int $seconds, int $order = 0): ?Seats
    {
        return self::change($session, static function (Session $session) use ($owner, $seats, $seconds, $order): ?Seats {
            if (self::has($order, $session->id, $seats)) {
                return null;
            }
            $left = self::count($session, $owner, $order);
            if ($left->left < $seats) {
                return $left;
            }
            Tables::run('REPLACE INTO %i (owner, session, seats, until, order_id) VALUES (%s, %d, %d, %d, %d)', Tables::name('hold'), $owner, $session->id, $seats, time() + $seconds, $order);

            return null;
        });
    }

    /**
     * Books the seats of an order for good. Their time may have run out, as long as the seats are still there.
     *
     * @param array<int, int> $items the seats of each of its lines for this session
     */
    public static function book(int $order, int $session, array $items, string $owner): ?Seats
    {
        return self::change($session, static function (Session $session) use ($order, $items, $owner): ?Seats {
            if (self::has($order, $session->id, array_sum($items))) {
                return null;
            }
            $left = self::count($session, $owner, $order);
            if ($left->left < array_sum($items)) {
                return $left;
            }
            Tables::run('DELETE FROM %i WHERE owner = %s AND session = %d', Tables::name('hold'), $owner, $session->id);
            foreach ($items as $item => $seats) {
                Tables::run('REPLACE INTO %i (item, order_id, session, seats) VALUES (%d, %d, %d, %d)', Tables::name('booking'), $item, $order, $session->id, $seats);
            }

            return null;
        });
    }

    /**
     * Seats that are held go to somebody else's cart, besides what they hold already.
     *
     * @return bool false when they are no longer held, or part of an order
     */
    public static function pass(int $session, string $from, string $to): bool
    {
        return self::change($session, static function (Session $session) use ($from, $to): bool {
            $held = Tables::rows('SELECT owner, seats, until, order_id FROM %i WHERE session = %d AND owner IN (%s, %s) AND until > %d FOR UPDATE', Tables::name('hold'), $session->id, $from, $to, time());
            $mine = array_filter($held, static fn(array $row): bool => Stored::text($row['owner'] ?? '') === $from);
            if ($mine === [] || array_filter($held, static fn(array $row): bool => Stored::number($row['order_id'] ?? 0) > 0) !== []) {
                return false;
            }
            $until = max([0, ...array_map(static fn(array $row): int => Stored::number($row['until'] ?? 0), $held)]);
            Tables::run('DELETE FROM %i WHERE owner = %s AND session = %d', Tables::name('hold'), $from, $session->id);
            Tables::run('REPLACE INTO %i (owner, session, seats, until, order_id) VALUES (%s, %d, %d, %d, 0)', Tables::name('hold'), $to, $session->id, self::sum($held), $until);

            return true;
        });
    }

    /** Out of a cart. Seats that an order waits for stay until that is paid, cancelled or too late. */
    public static function release(string $owner, int $session): void
    {
        Tables::run('DELETE FROM %i WHERE owner = %s AND session = %d AND order_id = 0', Tables::name('hold'), $owner, $session);
    }

    /**
     * Takes a session out of the timetable, unless somebody booked it or is about to.
     *
     * @return bool whether it is gone
     */
    public static function remove(int $session): bool
    {
        return self::change($session, static function (Session $session): ?Seats {
            $rows = [
                ...Tables::rows('SELECT seats FROM %i WHERE session = %d FOR UPDATE', Tables::name('booking'), $session->id),
                ...Tables::rows('SELECT seats FROM %i WHERE session = %d AND until > %d FOR UPDATE', Tables::name('hold'), $session->id, time()),
            ];
            if ($rows !== []) {
                return self::count($session, '', 0);
            }
            foreach (['hold', 'meeting', 'price', 'teaches', 'waiting', 'arrival'] as $table) {
                Tables::run('DELETE FROM %i WHERE session = %d', Tables::name($table), $session->id);
            }
            Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('session'), $session->id);

            return null;
        }) === null;
    }

    /**
     * Another time or room for a session, if everybody who booked it or has it in a cart still fits. Null when they do, else
     * what is left there. They are reminded again.
     *
     * @throws \RuntimeException when it is gone
     */
    public static function retime(Session $new, \DateTimeZone $zone): ?Seats
    {
        return self::change($new->id, static function () use ($new, $zone): ?Seats {
            Tables::rows('SELECT id FROM %i WHERE id = %d FOR UPDATE', Tables::name('room'), $new->room);
            $others = Timetable::beside($new);
            $taken = self::taken($new, $others, '', 0);
            $own = $taken[$new->id] ?? 0;
            $left = Seats::of($new, Timetable::room($new->room)->size ?? 0, $others, [$new->id => 0] + $taken);
            if ($left->left < $own) {
                return $left;
            }
            Tables::run('UPDATE %i SET room = %d WHERE id = %d', Tables::name('session'), $new->room, $new->id);
            Tables::run('DELETE FROM %i WHERE session = %d', Tables::name('meeting'), $new->id);
            foreach ($new->meetings as $meeting) {
                Tables::run(Clocks::ADD, Tables::name('meeting'), $new->id, $meeting->start, $meeting->end, Clocks::read($meeting->start, $zone));
            }
            Tables::run('UPDATE %i SET reminded = 0 WHERE session = %d', Tables::name('booking'), $new->id);

            return null;
        });
    }

    /** Whether nobody was reminded yet; true only once, also when two servers ask at the same moment. */
    public static function remindOnce(int $order, int $session): bool
    {
        return Tables::run('UPDATE %i SET reminded = 1 WHERE order_id = %d AND session = %d AND reminded = 0', Tables::name('booking'), $order, $session) > 0;
    }

    /**
     * Who booked a session.
     *
     * @return array<int, int> seats by order
     *
     * @phpstan-impure
     */
    public static function orders(int $session): array
    {
        $orders = [];
        foreach (Tables::rows('SELECT order_id, SUM(seats) AS seats FROM %i WHERE session = %d GROUP BY order_id ORDER BY order_id', Tables::name('booking'), $session) as $row) {
            $orders[Stored::number($row['order_id'] ?? 0)] = Stored::number($row['seats'] ?? 0);
        }

        return $orders;
    }

    /**
     * The seats booked in every session that meets between these times.
     *
     * @return array<int, int> by session
     *
     * @phpstan-impure
     */
    public static function booked(int $from, int $until): array
    {
        $seats = [];
        foreach (Tables::rows('SELECT session, SUM(seats) AS seats FROM %i WHERE session IN (SELECT session FROM %i WHERE start_at < %d AND end_at > %d) GROUP BY session', Tables::name('booking'), Tables::name('meeting'), $until, $from) as $row) {
            $seats[Stored::number($row['session'] ?? 0)] = Stored::number($row['seats'] ?? 0);
        }

        return $seats;
    }

    /**
     * The seats that nobody booked, also when somebody has them in a cart.
     *
     * @phpstan-impure
     */
    public static function unsold(Session $session): int
    {
        return Seats::of($session, Timetable::room($session->room)->size ?? 0, Timetable::beside($session), self::booked($session->start(), $session->end()))->left;
    }

    /** Whether an order that isn't paid still has time. */
    public static function waits(int $order): bool
    {
        return Tables::rows('SELECT seats FROM %i WHERE order_id = %d AND until > %d LIMIT 1', Tables::name('hold'), $order, time()) !== [];
    }

    /** Everything an order has. */
    public static function giveBack(int $order): void
    {
        // An order without a number would be every cart.
        foreach ($order > 0 ? ['hold', 'booking'] : [] as $table) {
            Tables::run('DELETE FROM %i WHERE order_id = %d', Tables::name($table), $order);
        }
    }

    /**
     * Moves the seats of a line to another session. They are given up only when all of them fit there; null when they did,
     * else what is left.
     *
     * @param string $owner who holds places there for it, if anybody
     *
     * @throws \RuntimeException when the line has no seats any more
     */
    public static function move(int $item, int $to, string $owner = ''): ?Seats
    {
        return self::change($to, static function (Session $session) use ($item, $owner): ?Seats {
            $seats = self::sum(Tables::rows('SELECT seats FROM %i WHERE item = %d FOR UPDATE', Tables::name('booking'), $item));
            if ($seats === 0) {
                throw new \RuntimeException("Line {$item} is not booked.");
            }
            // The old session may be in the same room at the same time, and its seats must not count twice.
            Tables::run('UPDATE %i SET seats = 0 WHERE item = %d', Tables::name('booking'), $item);
            $left = self::count($session, $owner, 0);
            if ($left->left < $seats) {
                Tables::run('UPDATE %i SET seats = %d WHERE item = %d', Tables::name('booking'), $seats, $item);

                return $left;
            }
            Tables::run('DELETE FROM %i WHERE owner = %s AND session = %d', Tables::name('hold'), $owner, $session->id);
            Tables::run('UPDATE %i SET seats = %d, session = %d, reminded = 0 WHERE item = %d', Tables::name('booking'), $seats, $session->id, $item);

            return null;
        });
    }

    /**
     * Gives some of the seats of a line to a new line for the same session. Nobody else can change them meanwhile.
     *
     * @param \Closure(int): int $line makes it, knowing how many seats there are now, and says its id
     *
     * @throws \RuntimeException when the line has no seats any more, or the new one could not be made
     */
    public static function split(int $item, int $seats, \Closure $line): int
    {
        $rows = Tables::rows('SELECT session FROM %i WHERE item = %d', Tables::name('booking'), $item);

        return self::change(Stored::number($rows[0]['session'] ?? 0), static function () use ($item, $seats, $line): int {
            $new = $line(self::sum(Tables::rows('SELECT seats FROM %i WHERE item = %d FOR UPDATE', Tables::name('booking'), $item)));
            Tables::run('INSERT INTO %i (item, order_id, session, seats, reminded) SELECT %d, order_id, session, %d, reminded FROM %i WHERE item = %d', Tables::name('booking'), $new, $seats, Tables::name('booking'), $item);
            Tables::run('UPDATE %i SET seats = seats - %d WHERE item = %d', Tables::name('booking'), $seats, $item);

            return $new;
        });
    }

    /**
     * The seats booked for one line of an order.
     *
     * @phpstan-impure
     */
    public static function line(int $item): int
    {
        return self::sum(Tables::rows('SELECT seats FROM %i WHERE item = %d', Tables::name('booking'), $item));
    }

    /** What is left of a line after a refund. */
    public static function reduce(int $item, int $seats): void
    {
        Tables::run('UPDATE %i SET seats = LEAST(seats, %d) WHERE item = %d', Tables::name('booking'), $seats, $item);
        Tables::run('DELETE FROM %i WHERE item = %d AND seats = 0', Tables::name('booking'), $item);
    }

    /** What is booked stays booked, whatever happened to the room since. */
    private static function has(int $order, int $session, int $seats): bool
    {
        return $order > 0 && self::sum(Tables::rows('SELECT seats FROM %i WHERE order_id = %d AND session = %d', Tables::name('booking'), $order, $session)) >= $seats;
    }

    /** @param list<array<array-key, mixed>> $rows */
    private static function sum(array $rows): int
    {
        return array_sum(array_map(static fn(array $row): int => Stored::number($row['seats'] ?? 0), $rows));
    }

    /**
     * The database may give up one of two that wait for each other; that one is tried again from the start.
     *
     * @template T
     *
     * @param \Closure(Session): T $change
     *
     * @return T
     */
    private static function change(int $id, \Closure $change): mixed
    {
        for ($try = 1; ; ++$try) {
            $room = Timetable::session($id)->room ?? throw new \RuntimeException("There is no session {$id}.");
            try {
                return Tables::together(static function () use ($id, $room, $change): mixed {
                    Tables::rows('SELECT id FROM %i WHERE id = %d FOR UPDATE', Tables::name('room'), $room);
                    $session = Timetable::session($id, true);
                    if ($session === null || $session->room !== $room) {
                        throw new \RuntimeException('The session was moved or removed.');
                    }

                    return $change($session);
                });
            } catch (\RuntimeException $error) {
                if ($try === self::TRIES) {
                    throw $error;
                }
            }
        }
    }

    /** Only inside a change. The locks make it read what is true now, not what was true when an outer transaction began. */
    private static function count(Session $session, string $owner, int $order): Seats
    {
        $others = Timetable::beside($session);

        return Seats::of($session, Timetable::room($session->room)->size ?? 0, $others, self::taken($session, $others, $owner, $order));
    }

    /**
     * @param list<Session> $others
     *
     * @return array<int, int> by session, without what this owner holds and this order has in the first one
     */
    private static function taken(Session $session, array $others, string $owner, int $order): array
    {
        $taken = [];
        foreach ([$session, ...$others] as $one) {
            $own = $one->id === $session->id;
            $taken[$one->id] = self::sum([
                ...Tables::rows('SELECT seats FROM %i WHERE session = %d AND until > %d AND owner <> %s FOR UPDATE', Tables::name('hold'), $one->id, time(), $own ? $owner : ''),
                ...Tables::rows('SELECT seats FROM %i WHERE session = %d AND order_id <> %d FOR UPDATE', Tables::name('booking'), $one->id, $own ? $order : 0),
            ]);
        }

        return $taken;
    }
}
