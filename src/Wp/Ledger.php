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
        return self::count($session, $owner);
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
            $left = self::count($session, $owner, $order, true);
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
            $left = self::count($session, $owner, $order, true);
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

    /** Out of a cart. Seats that an order waits for stay until that is paid, cancelled or too late. */
    public static function release(string $owner, int $session): void
    {
        Tables::run('DELETE FROM %i WHERE owner = %s AND session = %d AND order_id = 0', Tables::name('hold'), $owner, $session);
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
     * WooCommerce's own transactions, because an order may already be inside one. The database may give up one of two that
     * wait for each other; that one is tried again from the start.
     *
     * @param \Closure(Session): ?Seats $change
     */
    private static function change(int $id, \Closure $change): ?Seats
    {
        for ($try = 1; ; ++$try) {
            $room = Timetable::session($id)->room ?? throw new \RuntimeException("There is no session {$id}.");
            wc_transaction_query('start');
            try {
                Tables::rows('SELECT id FROM %i WHERE id = %d FOR UPDATE', Tables::name('room'), $room);
                $session = Timetable::session($id, true);
                if ($session?->room !== $room) {
                    throw new \RuntimeException('The session was moved or removed.');
                }
                $answer = $change($session);
                wc_transaction_query('commit');

                return $answer;
            } catch (\RuntimeException $error) {
                wc_transaction_query('rollback');
                if ($try === self::TRIES) {
                    throw $error;
                }
            }
        }
    }

    /** With a lock it reads what is true now, not what was true when an outer transaction began. */
    private static function count(Session $session, string $owner, int $order = 0, bool $lock = false): Seats
    {
        $holds = 'SELECT seats FROM %i WHERE session = %d AND until > %d AND owner <> %s';
        $bookings = 'SELECT seats FROM %i WHERE session = %d AND order_id <> %d';
        $others = Timetable::beside($session);
        $taken = [];
        foreach ([$session, ...$others] as $one) {
            $own = $one->id === $session->id;
            $taken[$one->id] = self::sum([
                ...Tables::rows($lock ? $holds . ' FOR UPDATE' : $holds, Tables::name('hold'), $one->id, time(), $own ? $owner : ''),
                ...Tables::rows($lock ? $bookings . ' FOR UPDATE' : $bookings, Tables::name('booking'), $one->id, $own ? $order : 0),
            ]);
        }
        $size = Stored::number(Tables::rows('SELECT size FROM %i WHERE id = %d', Tables::name('room'), $session->room)[0]['size'] ?? 0);

        return Seats::of($session, $size, $others, $taken);
    }
}
