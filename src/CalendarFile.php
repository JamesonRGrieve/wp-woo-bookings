<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** A session as a file that every calendar can open (RFC 5545): one event for each meeting. */
final class CalendarFile
{
    /** @param string $host tells the events of one site from those of another */
    public static function of(Session $session, string $title, ?Room $room, string $host, int $now): string
    {
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//wp-woo-bookings//EN'];
        foreach ($session->meetings as $number => $meeting) {
            // The same event again replaces the old one, because its UID stays the same.
            array_push($lines, 'BEGIN:VEVENT', "UID:session-{$session->id}-{$number}@{$host}", 'DTSTAMP:' . self::time($now), 'DTSTART:' . self::time($meeting->start), 'DTEND:' . self::time($meeting->end), 'SUMMARY:' . self::text($title));
            if ($room !== null) {
                $lines[] = 'LOCATION:' . self::text(implode(', ', array_filter([$room->name, $room->address], static fn(string $part): bool => $part !== '')));
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode('', array_map(static fn(string $line): string => self::fold($line) . "\r\n", $lines));
    }

    private static function time(int $time): string
    {
        return gmdate('Ymd\THis\Z', $time);
    }

    private static function text(string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'], $text);
    }

    /** A line has at most 75 bytes; the rest goes on the next one, after a space, and never in the middle of a letter. */
    private static function fold(string $line): string
    {
        $folded = '';
        while (strlen($line) > 74) {
            $part = mb_strcut($line, 0, 74, 'UTF-8');
            $folded .= "{$part}\r\n ";
            $line = substr($line, strlen($part));
        }

        return $folded . $line;
    }
}
