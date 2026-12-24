<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** A timetable that repeats by the week. It only makes meetings; each becomes a session of its own that can be changed alone. */
final readonly class Schedule
{
    /** So that a mistyped year doesn't fill the database. */
    public const MOST = 1000;

    /**
     * @param non-empty-list<int> $days   1 for Monday to 7 for Sunday
     * @param string              $time   when it starts on the clock of the place, such as 09:00
     * @param int                 $length in minutes
     * @param string              $from   first day, such as 2100-01-05
     * @param string              $until  last day, which counts too
     * @param int                 $weeks  1 for every week, 2 for every second one, counted from the week of the first day
     * @param list<string>        $except days without a session, such as holidays
     */
    public function __construct(
        public array $days,
        public string $time,
        public int $length,
        public string $from,
        public string $until,
        public int $weeks = 1,
        public array $except = [],
    ) {
        if ($length < 1 || $weeks < 1) {
            throw new \InvalidArgumentException('A schedule needs a length and a number of weeks.');
        }
    }

    /**
     * The clock of the place decides: a class at 9 stays at 9 when the clocks change.
     *
     * @return list<Meeting>
     *
     * @throws \InvalidArgumentException for a day or time that doesn't exist, or too many sessions
     */
    public function meetings(\DateTimeZone $zone): array
    {
        // Days are counted in UTC, because in some places midnight doesn't exist on the day the clocks change.
        $first = self::read($this->from, '00:00');
        $last = self::read($this->until, '00:00');
        self::read($this->from, $this->time);
        $monday = $first->modify('monday this week');
        $meetings = [];
        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            $week = intdiv((int) $monday->diff($day)->days, 7);
            if ($week % $this->weeks !== 0 || !in_array((int) $day->format('N'), $this->days, true) || in_array($day->format('Y-m-d'), $this->except, true)) {
                continue;
            }
            if (count($meetings) === self::MOST) {
                throw new \InvalidArgumentException('Too many sessions at once.');
            }
            $start = (new \DateTimeImmutable("{$day->format('Y-m-d')} {$this->time}", $zone))->getTimestamp();
            $meetings[] = new Meeting($start, $start + $this->length * 60);
        }

        return $meetings;
    }

    private static function read(string $day, string $time): \DateTimeImmutable
    {
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$day} {$time}", new \DateTimeZone('UTC'));
        if ($read === false || $read->format('Y-m-d H:i') !== "{$day} {$time}") {
            throw new \InvalidArgumentException("There is no {$day} {$time}.");
        }

        return $read;
    }
}
