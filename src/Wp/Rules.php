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

    /** From how many seats left on the shop owner gets an email. Empty for none. */
    public const ALERT = 'sessions_alert_seats';

    /** From how many hours before a session its instructors get the list of who comes. Empty for never. */
    public const ROSTER = 'sessions_roster_hours';

    /** For how many hours places that come free are kept for whoever waits. Empty for no waiting list. */
    public const WAIT = 'sessions_wait_hours';

    /** Whether everybody who comes gets a letter as soon as the buyer gives their address. */
    public const GREET = 'sessions_greet';

    /** What every reminder and letter to somebody who comes also says. */
    public const NOTE = 'sessions_note';

    /** Whether customers get tickets. */
    public const TICKETS = 'sessions_tickets';

    /** Whether a customer may also move to a date with another price. */
    public const PRICES = 'sessions_move_prices';

    /** What a customer pays for moving a booking, and from how many hours before the session on. Without hours always. */
    public const FEE = 'sessions_move_fee';
    public const FEE_HOURS = 'sessions_move_fee_hours';

    /** @param self::AHEAD|self::ALERT|self::CANCEL|self::CLOSE|self::FEE|self::FEE_HOURS|self::GREET|self::MOVE|self::NOTE|self::PRICES|self::ROSTER|self::TICKETS|self::WAIT $rule */
    public static function set(string $rule, string $number): void
    {
        $given = match (true) {
            $rule === self::FEE => str_replace(Prices::NOT, '', Prices::amount($number) ?? ''),
            $rule === self::NOTE, $number === '' => $number,
            default => (string) Stored::number($number),
        };
        update_option($rule, $given);
    }

    /** @param self::AHEAD|self::ALERT|self::CANCEL|self::CLOSE|self::FEE|self::FEE_HOURS|self::GREET|self::MOVE|self::NOTE|self::PRICES|self::ROSTER|self::TICKETS|self::WAIT $rule */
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

    /** What moving a booking of this session costs now, besides a difference in price. */
    public static function fee(Session $session): float
    {
        $hours = self::get(self::FEE_HOURS);

        return $hours === '' || $session->start() - 3600 * Stored::number($hours) <= time() ? (float) self::get(self::FEE) : 0.0;
    }

    /** @param self::CANCEL|self::MOVE $rule */
    public static function may(string $rule, Session $session): bool
    {
        $hours = self::get($rule);

        return $hours !== '' && $session->start() - 3600 * Stored::number($hours) > time();
    }
}
