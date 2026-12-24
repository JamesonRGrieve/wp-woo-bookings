<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Sessions\CalendarFile;
use Sessions\Meeting;
use Sessions\Room;
use Sessions\Session;

final class CalendarFileTest extends TestCase
{
    public function testOneEventForEachMeeting(): void
    {
        $session = new Session(7, 5, 3, null, false, [new Meeting(4102822800, 4102833600), new Meeting(4102909200, 4102920000)]);
        $file = CalendarFile::of($session, "Tea, cake; \\ and\nmore", new Room(3, 'Hall', '1 Main Street', 9, new \DateTimeZone('UTC')), 'example.org', 0);

        self::assertSame(implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//wp-woo-bookings//EN',
            'BEGIN:VEVENT', 'UID:session-7-0@example.org', 'DTSTAMP:19700101T000000Z', 'DTSTART:21000105T090000Z', 'DTEND:21000105T120000Z', 'SUMMARY:Tea\\, cake\\; \\\\ and\\nmore', 'LOCATION:Hall\\, 1 Main Street', 'END:VEVENT',
            'BEGIN:VEVENT', 'UID:session-7-1@example.org', 'DTSTAMP:19700101T000000Z', 'DTSTART:21000106T090000Z', 'DTEND:21000106T120000Z', 'SUMMARY:Tea\\, cake\\; \\\\ and\\nmore', 'LOCATION:Hall\\, 1 Main Street', 'END:VEVENT',
            'END:VCALENDAR', '',
        ]), $file);
    }

    public function testLongLinesAreFoldedBetweenLetters(): void
    {
        $title = str_repeat('é', 100);
        $file = CalendarFile::of(new Session(7, 5, 3, null, false, [new Meeting(0, 60)]), $title, null, 'example.org', 0);

        self::assertStringNotContainsString('LOCATION', $file);
        self::assertStringContainsString("SUMMARY:{$title}\r\n", str_replace("\r\n ", '', $file));
        foreach (explode("\r\n", $file) as $line) {
            self::assertLessThanOrEqual(75, strlen($line));
            self::assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
    }
}
