<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/** From when until when customers may do something themselves. Staff are not bound by it. */
final class Rules
{
    /** Hours before the session: until then it can be booked. Empty until it begins. */
    public const CLOSE = 'sessions_close_hours';

    /** Days before the session: from then on it can be booked. Empty for always. */
    public const AHEAD = 'sessions_ahead_days';

    /** Hours before the session: until then a customer may move or cancel. Empty when they may not at all. */
    public const MOVE = 'sessions_move_hours';
    public const CANCEL = 'sessions_cancel_hours';

    /** @param self::AHEAD|self::CANCEL|self::CLOSE|self::MOVE $rule */
    public static function set(string $rule, string $number): void
    {
        update_option($rule, $number === '' ? '' : (string) max(0, Stored::number($number)));
    }

    /** @param self::AHEAD|self::CANCEL|self::CLOSE|self::MOVE $rule */
    public static function get(string $rule): string
    {
        return Stored::text(get_option($rule, ''));
    }

    /** What begins after this moment can be booked. */
    public static function from(): int
    {
        return time() + 3600 * Stored::number(self::get(self::CLOSE));
    }

    /** What begins before this moment can be booked; 0 without a limit. */
    public static function until(): int
    {
        $days = self::get(self::AHEAD);

        return $days === '' ? 0 : time() + 86400 * Stored::number($days);
    }

    public static function open(Session $session): bool
    {
        return $session->start() > self::from() && (self::until() === 0 || $session->start() < self::until());
    }

    /** @param self::CANCEL|self::MOVE $rule */
    public static function may(string $rule, Session $session): bool
    {
        $hours = self::get($rule);

        return $hours !== '' && $session->start() - 3600 * Stored::number($hours) > time();
    }
}
