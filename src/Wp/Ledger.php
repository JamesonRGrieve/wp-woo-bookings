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
        return self::count($session, [$owner]);
    }

    /**
     * Holds this many seats instead of what the owner had there. Null when that worked, else what is left.
     *
     * @param string $from the cart that gives its seats to an order
     */
    public static function hold(string $owner, int $session, int $seats, int $seconds, string $from = ''): ?Seats
    {
        return self::change($session, static function (Session $session) use ($owner, $seats, $seconds, $from): ?Seats {
            $left = self::count($session, [$owner, $from], lock: true);
            if ($left->left < $seats) {
                return $left;
            }
            self::drop($session->id, $from);
            Tables::run('REPLACE INTO %i (owner, session, seats, until) VALUES (%s, %d, %d, %d)', Tables::name('hold'), $owner, $session->id, $seats, time() + $seconds);

            return null;
        });
    }

    /** Books the seats of an order line for good. Its hold may have run out, as long as the seats are still there. */
    public static function book(int $order, int $item, int $session, int $seats, string $owner): ?Seats
    {
        return self::change($session, static function (Session $session) use ($order, $item, $seats, $owner): ?Seats {
            $left = self::count($session, [$owner], $item, true);
            if ($left->left < $seats) {
                return $left;
            }
            self::drop($session->id, $owner);
            Tables::run('REPLACE INTO %i (item, order_id, session, seats) VALUES (%d, %d, %d, %d)', Tables::name('booking'), $item, $order, $session->id, $seats);

            return null;
        });
    }

    /** Out of a cart, or an order that won't be paid. */
    public static function release(string $owner, int $session): void
    {
        self::drop($session, $owner);
    }

    /** A line that was cancelled or refunded. */
    public static function giveBack(int $item): void
    {
        Tables::run('DELETE FROM %i WHERE item = %d', Tables::name('booking'), $item);
    }

    private static function drop(int $session, string $owner): void
    {
        Tables::run('DELETE FROM %i WHERE owner = %s AND session = %d', Tables::name('hold'), $owner, $session);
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

    /**
     * With a lock it reads what is true now, not what was true when an outer transaction began.
     *
     * @param list<string> $owners whose holds don't count
     */
    private static function count(Session $session, array $owners, int $item = 0, bool $lock = false): Seats
    {
        $holds = 'SELECT seats FROM %i WHERE session = %d AND until > %d AND owner NOT IN (%s, %s)';
        $bookings = 'SELECT seats FROM %i WHERE session = %d AND item <> %d';
        $others = Timetable::beside($session);
        $taken = [];
        foreach ([$session, ...$others] as $one) {
            [$first, $second] = $one->id === $session->id ? [$owners[0] ?? '', $owners[1] ?? ''] : ['', ''];
            $rows = [
                ...Tables::rows($lock ? $holds . ' FOR UPDATE' : $holds, Tables::name('hold'), $one->id, time(), $first, $second),
                ...Tables::rows($lock ? $bookings . ' FOR UPDATE' : $bookings, Tables::name('booking'), $one->id, $item),
            ];
            $taken[$one->id] = array_sum(array_map(static fn(array $row): int => Stored::number($row['seats'] ?? 0), $rows));
        }
        $size = Stored::number(Tables::rows('SELECT size FROM %i WHERE id = %d', Tables::name('room'), $session->room)[0]['size'] ?? 0);

        return Seats::of($session, $size, $others, $taken);
    }
}
