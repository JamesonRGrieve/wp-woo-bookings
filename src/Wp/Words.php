<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Kind;
use Sessions\Meeting;
use Sessions\Room;
use Sessions\Session;
use Sessions\Stored;

/** A session as a person reads it. */
final class Words
{
    /** Every meeting, in the format of the site and on the clock of the room. */
    public static function when(Session $session): string
    {
        return self::at($session, Timetable::room($session->room));
    }

    /** The same for a room that was read already. */
    public static function at(Session $session, ?Room $room): string
    {
        $zone = $room->zone ?? wp_timezone();

        return implode('; ', array_map(static fn(Meeting $meeting): string => self::meeting($meeting, $zone), $session->meetings));
    }

    /** @return list<array{key: string, value: string}> what a cart, an order and an email say */
    public static function describe(Session $session): array
    {
        $room = Timetable::room($session->room);

        return [
            ['key' => __('Date', 'wp-woo-bookings'), 'value' => self::at($session, $room)],
            ...($room === null ? [] : [['key' => __('Place', 'wp-woo-bookings'), 'value' => $room->place()]]),
        ];
    }

    /** @return list<array{key: string, value: string}> who a line is for, when that makes a difference */
    public static function whom(?Kind $kind): array
    {
        return $kind === null || $kind->name === '' ? [] : [['key' => __('For', 'wp-woo-bookings'), 'value' => $kind->name]];
    }

    /** With the name of the clock only when it isn't that of the site. */
    private static function meeting(Meeting $meeting, \DateTimeZone $zone): string
    {
        $day = self::date('date_format', $meeting->start, $zone);
        $last = self::date('date_format', $meeting->end, $zone);
        $clock = $zone->getName() === wp_timezone()->getName() ? '' : ' ' . (string) wp_date('T', $meeting->start, $zone);

        return "{$day} " . self::date('time_format', $meeting->start, $zone) . ' – ' . ($last === $day ? '' : "{$last} ") . self::date('time_format', $meeting->end, $zone) . $clock;
    }

    /** @param 'date_format'|'time_format' $format */
    private static function date(string $format, int $time, \DateTimeZone $zone): string
    {
        return (string) wp_date(Stored::text(get_option($format)), $time, $zone);
    }
}
