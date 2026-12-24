<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** The seats left in a session. The list, the calendar and the checkout all ask here, so they can never disagree. */
final readonly class Seats
{
    /** @param list<int> $by the other sessions that use the room at its fullest moment, when the room is the limit */
    private function __construct(
        public int $left,
        public Limit $limit,
        public array $by = [],
    ) {}

    /**
     * @param int $size the people the room is for
     * @param list<Session> $others the other sessions in that room
     * @param array<int, int> $taken seats booked or held, by session
     */
    public static function of(Session $session, int $size, array $others, array $taken): self
    {
        $own = $taken[$session->id] ?? 0;
        $alone = $session->most === null ? null : max(0, $session->most - $own);
        if ($session->over) {
            return new self($alone ?? max(0, $size - $own), Limit::Session);
        }
        [$used, $by] = self::fullest($session, $others, $taken);
        $room = max(0, $size - $own - $used);

        return $alone !== null && $alone <= $room ? new self($alone, Limit::Session) : new self($room, Limit::Room, $by);
    }

    /**
     * The room is only as full as at its fullest moment: two others that follow each other don't add up. That moment is
     * always the start of a meeting, this session's own or another's.
     *
     * @param list<Session> $others
     * @param array<int, int> $taken
     * @return array{int, list<int>}
     */
    private static function fullest(Session $session, array $others, array $taken): array
    {
        $there = [];
        foreach ($others as $other) {
            if ($other->id !== $session->id && $other->room === $session->room && ($taken[$other->id] ?? 0) > 0) {
                foreach ($other->meetings as $meeting) {
                    $there[] = [$meeting, $other->id];
                }
            }
        }
        [$most, $by] = [0, []];
        foreach ($session->meetings as $own) {
            $starts = [$own->start];
            foreach ($there as [$meeting]) {
                if ($meeting->overlaps($own)) {
                    $starts[] = max($meeting->start, $own->start);
                }
            }
            foreach (array_unique($starts) as $moment) {
                $now = [];
                foreach ($there as [$meeting, $id]) {
                    if ($meeting->start <= $moment && $moment < $meeting->end) {
                        $now[$id] = $taken[$id] ?? 0;
                    }
                }
                if (array_sum($now) > $most) {
                    [$most, $by] = [array_sum($now), array_keys($now)];
                }
            }
        }

        return [$most, $by];
    }
}
