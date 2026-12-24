<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);


namespace Sessions\Wp;

use Sessions\Meeting;
use Sessions\Session;
use Sessions\Stored;

/** The rooms, and the sessions planned in them. */
final class Timetable
{
    public static function addRoom(string $name, int $size, string $address = ''): int
    {
        Tables::database()->insert(Tables::name('room'), ['name' => $name, 'size' => $size, 'address' => $address]);

        return Tables::database()->insert_id;
    }

    /** @param non-empty-list<Meeting> $meetings */
    public static function addSession(int $product, int $room, array $meetings, ?int $most = null, bool $over = false): int
    {
        $wpdb = Tables::database();
        $wpdb->insert(Tables::name('session'), ['product' => $product, 'room' => $room, 'most' => $most, 'over_room' => (int) $over]);
        $id = $wpdb->insert_id;
        foreach ($meetings as $meeting) {
            $wpdb->insert(Tables::name('meeting'), ['session' => $id, 'start_at' => $meeting->start, 'end_at' => $meeting->end]);
        }

        return $id;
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
     * The others that are in the room during this one.
     *
     * @return list<Session>
     *
     * @phpstan-impure
     */
    public static function beside(Session $session): array
    {
        $starts = array_map(static fn(Meeting $meeting): int => $meeting->start, $session->meetings);
        $ends = array_map(static fn(Meeting $meeting): int => $meeting->end, $session->meetings);

        return self::read(Tables::rows('SELECT s.*, m.start_at, m.end_at FROM %i s JOIN %i m ON m.session = s.id WHERE s.room = %d AND s.id <> %d AND m.start_at < %d AND m.end_at > %d ORDER BY s.id, m.start_at', Tables::name('session'), Tables::name('meeting'), $session->room, $session->id, max($ends), min($starts)));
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
            $sessions[$id] = new Session($id, Stored::number($row['room'] ?? 0), isset($row['most']) ? Stored::number($row['most']) : null, Stored::number($row['over_room'] ?? 0) === 1, $meetings);
        }

        return array_values($sessions);
    }
}
