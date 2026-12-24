<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Meeting;
use Sessions\Room;
use Sessions\Schedule;
use Sessions\Session;
use Sessions\Stored;

/** The rooms, and the sessions planned in them. */
final class Timetable
{
    /** On a product that is only sold with a session. */
    private const BOOKABLE = '_sessions_bookable';

    /** What was planned there stays at the same time on the clock of the room, also when that is another clock now. */
    public static function changeRoom(Room $room): void
    {
        Tables::run('UPDATE %i SET name = %s, address = %s, size = %d, zone = %s WHERE id = %d', Tables::name('room'), $room->name, $room->address, $room->size, $room->zone->getName(), $room->id);
        Clocks::settle($room);
    }

    /** A session that becomes private again gets another link, so that an old one can be made useless. */
    public static function hide(int $session, bool $private): void
    {
        if ($private) {
            Tables::run("UPDATE %i SET secret = %s WHERE id = %d AND secret = ''", Tables::name('session'), self::secret(), $session);
        } else {
            Tables::run("UPDATE %i SET secret = '' WHERE id = %d", Tables::name('session'), $session);
        }
    }

    private static function secret(): string
    {
        return wp_generate_password(24, false);
    }

    /** The private session that a link is for. */
    public static function behind(string $secret): ?Session
    {
        $row = $secret === '' ? null : Tables::rows('SELECT id, secret FROM %i WHERE secret = %s', Tables::name('session'), $secret)[0] ?? null;

        // The database doesn't tell capitals apart.
        return $row === null || !hash_equals(Stored::text($row['secret'] ?? ''), $secret) ? null : self::session(Stored::number($row['id'] ?? 0));
    }

    /** Seats that are booked stay booked, also when there are more of them than this. */
    public static function limit(int $session, ?int $most, bool $over): void
    {
        Tables::run('UPDATE %i SET most = NULL, over_room = %d WHERE id = %d', Tables::name('session'), (int) $over, $session);
        if ($most !== null) {
            Tables::run('UPDATE %i SET most = %d WHERE id = %d', Tables::name('session'), $most, $session);
        }
    }

    /** @param ?\DateTimeZone $zone null for that of the site */
    public static function addRoom(string $name, int $size, string $address = '', ?\DateTimeZone $zone = null): int
    {
        Tables::run('INSERT INTO %i (name, size, address, zone) VALUES (%s, %d, %s, %s)', Tables::name('room'), $name, $size, $address, ($zone ?? wp_timezone())->getName());

        return Tables::database()->insert_id;
    }

    /** @phpstan-impure */
    public static function room(int $id): ?Room
    {
        $row = Tables::rows('SELECT * FROM %i WHERE id = %d', Tables::name('room'), $id)[0] ?? null;

        return $row === null ? null : self::readRoom($row);
    }

    /** @param array<array-key, mixed> $row */
    private static function readRoom(array $row): Room
    {
        return new Room(Stored::number($row['id'] ?? 0), Stored::text($row['name'] ?? ''), Stored::text($row['address'] ?? ''), Stored::number($row['size'] ?? 0), new \DateTimeZone(Stored::text($row['zone'] ?? '') ?: 'UTC'));
    }

    /**
     * @return array<int, Room> by id
     *
     * @phpstan-impure
     */
    public static function rooms(): array
    {
        $rooms = [];
        foreach (Tables::rows('SELECT * FROM %i ORDER BY name', Tables::name('room')) as $row) {
            $rooms[Stored::number($row['id'] ?? 0)] = self::readRoom($row);
        }

        return $rooms;
    }

    /** @param non-empty-list<Meeting> $meetings */
    public static function addSession(int $product, int $room, array $meetings, ?int $most = null, bool $over = false, bool $private = false): int
    {
        $zone = self::room($room)->zone ?? wp_timezone();
        $id = Tables::together(static fn(): int => self::insert($product, $room, $zone, $meetings, $most, $over, $private));
        update_post_meta($product, self::BOOKABLE, 'yes');

        return $id;
    }

    /**
     * Makes a session of each time in a schedule, all or none. What starts at the same time for the same product and room
     * is there already, so a schedule that was made longer can be sent again.
     *
     * @return list<int> the new ones
     *
     * @throws \InvalidArgumentException for a schedule or a room that can't be
     */
    public static function plan(int $product, int $room, Schedule $schedule, ?int $most = null, bool $over = false, bool $private = false): array
    {
        $zone = self::room($room)->zone ?? throw new \InvalidArgumentException('There is no such room.');
        $meetings = $schedule->meetings($zone);

        $made = Tables::together(static function () use ($product, $room, $zone, $meetings, $most, $over, $private): array {
            // Two people who send the same schedule wait for each other here.
            Tables::rows('SELECT id FROM %i WHERE id = %d FOR UPDATE', Tables::name('room'), $room);
            $rows = Tables::rows('SELECT m.start_at FROM %i s JOIN %i m ON m.session = s.id WHERE s.product = %d AND s.room = %d FOR UPDATE', Tables::name('session'), Tables::name('meeting'), $product, $room);
            $there = array_map(static fn(array $row): int => Stored::number($row['start_at'] ?? 0), $rows);
            $new = array_filter($meetings, static fn(Meeting $meeting): bool => !in_array($meeting->start, $there, true));

            return array_values(array_map(static fn(Meeting $meeting): int => self::insert($product, $room, $zone, [$meeting], $most, $over, $private), $new));
        });
        update_post_meta($product, self::BOOKABLE, 'yes'); // after it, because WordPress would remember it even when nothing was saved

        return $made;
    }

    /**
     * Plans in another room what begins between two moments in this one, at the same time on the clock, all or none. A
     * private session gets a link of its own.
     *
     * @return list<int> the new ones
     */
    public static function copy(Room $from, Room $to, int $start, int $end): array
    {
        return Tables::together(static function () use ($from, $to, $start, $end): array {
            Tables::rows('SELECT id FROM %i WHERE id = %d FOR UPDATE', Tables::name('room'), $to->id);
            $there = array_map(static fn(Session $session): string => "{$session->product}|{$session->start()}", self::between($start - 172800, $end + 172800, 0, $to->id)); // other clocks are at most 26 hours apart
            $made = [];
            foreach (self::between($start, $end, 0, $from->id) as $session) {
                $meetings = array_map(static fn(Meeting $meeting): Meeting => self::there($meeting, $from, $to), $session->meetings);
                if ($session->start() < $start || in_array("{$session->product}|{$meetings[0]->start}", $there, true)) {
                    continue;
                }
                $id = self::insert($session->product, $to->id, $to->zone, $meetings, $session->most, $session->over, $session->secret !== '');
                // The new ones cost the same, unless the new room has a price. What is there already keeps its price.
                $prices = Prices::given($session->product, 0, $session->id) + array_diff_key(Prices::given($session->product, $from->id, 0), Prices::given($session->product, $to->id, 0));
                foreach ($prices as $kind => $price) {
                    Prices::set($session->product, 0, $id, $kind, $price);
                }
                $made[] = $id;
            }

            return $made;
        });
    }

    private static function there(Meeting $meeting, Room $from, Room $to): Meeting
    {
        $start = (new \DateTimeImmutable(Clocks::read($meeting->start, $from->zone), $to->zone))->getTimestamp();

        return new Meeting($start, $start + $meeting->end - $meeting->start);
    }

    /** @param non-empty-list<Meeting> $meetings */
    private static function insert(int $product, int $room, \DateTimeZone $zone, array $meetings, ?int $most, bool $over, bool $private): int
    {
        Tables::run('INSERT INTO %i (product, room, over_room, secret) VALUES (%d, %d, %d, %s)', Tables::name('session'), $product, $room, (int) $over, $private ? self::secret() : '');
        $id = Tables::database()->insert_id;
        if ($most !== null) {
            Tables::run('UPDATE %i SET most = %d WHERE id = %d', Tables::name('session'), $most, $id);
        }
        foreach ($meetings as $meeting) {
            Tables::run(Clocks::ADD, Tables::name('meeting'), $id, $meeting->start, $meeting->end, Clocks::read($meeting->start, $zone));
        }

        return $id;
    }

    /** Whether a product is only sold with a session, also when none is planned. */
    public static function sells(int $product): bool
    {
        return get_post_meta($product, self::BOOKABLE, true) === 'yes';
    }

    /**
     * @param bool $lock nobody else may change it until the transaction ends
     *
     * @phpstan-impure
     */
    public static function session(int $id, bool $lock = false): ?Session
    {
        $query = 'SELECT s.*, m.start_at, m.end_at FROM %i s JOIN %i m ON m.session = s.id WHERE s.id = %d ORDER BY m.start_at';

        return self::read(Tables::rows($lock ? $query . ' FOR UPDATE' : $query, Tables::name('session'), Tables::name('meeting'), $id))[0] ?? null;
    }

    /**
     * All that meet between these times, in order.
     *
     * @param int $product 0 for every product
     * @param int $room    0 for every room
     *
     * @return list<Session>
     *
     * @phpstan-impure
     */
    public static function between(int $from, int $until, int $product = 0, int $room = 0): array
    {
        return self::read(Tables::rows('SELECT s.*, m.start_at, m.end_at FROM %i s JOIN %i m ON m.session = s.id WHERE s.id IN (SELECT session FROM %i WHERE start_at < %d AND end_at > %d) AND %d IN (0, s.product) AND %d IN (0, s.room) ORDER BY m.start_at, s.id', Tables::name('session'), Tables::name('meeting'), Tables::name('meeting'), $until, $from, $product, $room));
    }

    /**
     * The first that begins after this time and that everybody may see, full or not.
     *
     * @param int $until 0 for no limit
     *
     * @phpstan-impure
     */
    public static function next(int $product, int $room, int $after, int $until = 0): ?Session
    {
        $row = Tables::rows('SELECT s.id, MIN(m.start_at) AS begins FROM %i s JOIN %i m ON m.session = s.id WHERE %d IN (0, s.product) AND %d IN (0, s.room) AND s.secret = %s GROUP BY s.id HAVING begins > %d AND (%d = 0 OR begins < %d) ORDER BY begins LIMIT 1', Tables::name('session'), Tables::name('meeting'), $product, $room, '', $after, $until, $until)[0] ?? null;

        return $row === null ? null : self::session(Stored::number($row['id'] ?? 0));
    }

    /**
     * The others that are in the room during this one.
     *
     * @return list<Session>
     *
     * @phpstan-impure
     */
    public static function beside(Session $session): array
    {
        return self::read(Tables::rows('SELECT s.*, m.start_at, m.end_at FROM %i s JOIN %i m ON m.session = s.id WHERE s.room = %d AND s.id <> %d AND m.start_at < %d AND m.end_at > %d ORDER BY s.id, m.start_at', Tables::name('session'), Tables::name('meeting'), $session->room, $session->id, $session->end(), $session->start()));
    }

    /**
     * @param list<array<array-key, mixed>> $rows one for each meeting
     *
     * @return list<Session>
     */
    private static function read(array $rows): array
    {
        $sessions = [];
        foreach ($rows as $row) {
            $id = Stored::number($row['id'] ?? 0);
            $meetings = $sessions[$id]->meetings ?? [];
            $meetings[] = new Meeting(Stored::number($row['start_at'] ?? 0), Stored::number($row['end_at'] ?? 0));
            $sessions[$id] = new Session($id, Stored::number($row['product'] ?? 0), Stored::number($row['room'] ?? 0), isset($row['most']) ? Stored::number($row['most']) : null, Stored::number($row['over_room'] ?? 0) === 1, $meetings, Stored::text($row['secret'] ?? ''));
        }

        return array_values($sessions);
    }
}
