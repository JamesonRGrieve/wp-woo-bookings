<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Meeting;
use Sessions\Session;
use Sessions\Stored;

/** A session as a person reads it. */
final class Words
{
    /** Every meeting, in the time zone and the format of the site. */
    public static function when(Session $session): string
    {
        return implode('; ', array_map(self::meeting(...), $session->meetings));
    }

    /** @return list<array{key: string, value: string}> what a cart, an order and an email say */
    public static function describe(Session $session): array
    {
        return [
            ['key' => __('Date', 'wp-woo-bookings'), 'value' => self::when($session)],
            ['key' => __('Place', 'wp-woo-bookings'), 'value' => Timetable::roomName($session->room)],
        ];
    }

    private static function meeting(Meeting $meeting): string
    {
        $day = self::date('date_format', $meeting->start);
        $last = self::date('date_format', $meeting->end);

        return "{$day} " . self::date('time_format', $meeting->start) . ' – ' . ($last === $day ? '' : "{$last} ") . self::date('time_format', $meeting->end);
    }

    /** @param 'date_format'|'time_format' $format */
    private static function date(string $format, int $time): string
    {
        return (string) wp_date(Stored::text(get_option($format)), $time);
    }
}
