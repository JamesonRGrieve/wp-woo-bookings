<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/**
 * Who waits for a place in a full session. Places that come free are held for the first in line and nobody else, for the
 * hours that the shop owner chose; then the next one gets them. Somebody who needs more than there is keeps their turn.
 */
final class Waiting
{
    /** The task that looks for places. */
    public const TASK = 'sessions_offer';

    /** In the form, and in the address of the link that opens an offer. */
    private const SESSION = 'sessions_wait';
    private const EMAIL = 'sessions_wait_email';
    private const SEATS = 'sessions_wait_seats';
    private const CODE = 'sessions_offer';

    /** So that nobody fills the database through the form. */
    private const MOST = 200;

    public static function register(): void
    {
        add_action('action_scheduler_init', self::plan(...));
        add_action(self::TASK, self::offer(...));
        add_action('wp_loaded', self::join(...), 20);
        add_action('wp_loaded', self::open(...), 20);
    }

    /** A cart that is given up says nothing, so somebody has to look. */
    public static function plan(): void
    {
        if (!as_has_scheduled_action(self::TASK, [], 'sessions')) {
            as_schedule_recurring_action(time(), 300, self::TASK, [], 'sessions', true);
        }
    }

    /** After an order gave seats back, in a task of its own, so that nobody waits for these emails. */
    public static function soon(): void
    {
        if (self::hours() > 0 && self::rows() !== []) {
            as_enqueue_async_action(self::TASK, [], 'sessions');
        }
    }

    /**
     * Below the dates, for those that are full.
     *
     * @param array<int, string> $full the names of the dates, by session
     */
    public static function form(array $full, string $secret): string
    {
        if ($full === [] || self::hours() === 0) {
            return '';
        }
        $dates = '';
        foreach ($full as $id => $name) {
            $dates .= "<option value=\"{$id}\">" . esc_html($name) . '</option>';
        }

        return '<details class="sessions-wait"><summary>' . esc_html__('Is your date full? Join the waiting list', 'wp-woo-bookings') . '</summary><form method="post" action="' . esc_url(home_url('/')) . '"><p>'
            . esc_html__('When places come free, we keep them for you and send you an email.', 'wp-woo-bookings') . '</p>'
            . ($secret === '' ? '' : '<input type="hidden" name="' . Cart::SECRET . '" value="' . esc_attr($secret) . '">')
            . '<p><label>' . esc_html__('Date', 'wp-woo-bookings') . ' <select name="' . self::SESSION . "\">{$dates}</select></label></p>"
            . '<p><label>' . esc_html__('Places', 'wp-woo-bookings') . ' <input type="number" name="' . self::SEATS . '" value="1" min="1" required></label></p>'
            . '<p><label>' . esc_html__('Email', 'wp-woo-bookings') . ' <input type="email" name="' . self::EMAIL . '" autocomplete="email" required></label></p>'
            . '<p><button type="submit" class="button wp-element-button">' . esc_html__('Join the waiting list', 'wp-woo-bookings') . '</button></p></form></details>';
    }

    public static function join(): void
    {
        $id = Stored::number($_POST[self::SESSION] ?? 0);
        if ($id === 0) {
            return;
        }
        $session = Timetable::session($id);
        $email = sanitize_email(Screen::sent(self::EMAIL));
        $seats = max(1, Stored::number($_POST[self::SEATS] ?? 1));
        $most = $session === null ? 0 : ($session->most ?? Timetable::room($session->room)->size ?? 0);
        $wrong = match (true) {
            $session === null, self::hours() === 0, !Rules::open($session), !hash_equals($session->secret, Stored::text(wp_unslash($_POST[Cart::SECRET] ?? ''))) => __('This date can no longer be booked.', 'wp-woo-bookings'),
            $email === '' => __('Please check your email address.', 'wp-woo-bookings'),
            /* translators: %d: a number of places */
            $seats > $most => sprintf(__('This date never has more than %d places.', 'wp-woo-bookings'), $most),
            Ledger::seats($session)->left >= $seats => __('There are places again, so you can book them now.', 'wp-woo-bookings'),
            count(self::of($id)) >= self::MOST => __('The waiting list is full too.', 'wp-woo-bookings'),
            default => '',
        };
        if ($wrong === '') {
            // Whoever is there already keeps their turn, and an offer that was made stays as it is.
            Tables::run('INSERT IGNORE INTO %i (session, email, seats, code) VALUES (%d, %s, %d, %s)', Tables::name('waiting'), $id, $email, $seats, wp_generate_password(24, false));
        }
        // The same words for an address that is there already: nobody learns who waits.
        wc_add_notice(esc_html($wrong === '' ? __('You are on the waiting list. We send you an email when we have places for you.', 'wp-woo-bookings') : $wrong), $wrong === '' ? 'success' : 'error');
        Cart::remember();
        $from = wp_get_referer();
        wp_safe_redirect($from === false || $from === '' ? home_url('/') : $from) && exit;
    }

    /** Who waits for a session, in their turn, and until when places are kept for them. */
    public static function list(int $session): string
    {
        $rows = [];
        foreach (self::of($session) as $row) {
            $until = Stored::number($row['until'] ?? 0);
            $rows[] = [esc_html(Stored::text($row['email'] ?? '')), (string) Stored::number($row['seats'] ?? 0), $until === 0 ? '' : esc_html(self::time($until))];
        }

        return $rows === [] ? '' : '<h2>' . esc_html__('Waiting list', 'wp-woo-bookings') . '</h2>'
            . Screen::table([__('Email', 'wp-woo-bookings'), __('Seats', 'wp-woo-bookings'), __('Places are kept until', 'wp-woo-bookings')], $rows, '');
    }

    /** Keeps what is free for whoever is next. It can run twice at the same time: each offer is made once. */
    public static function offer(): void
    {
        $hours = self::hours();
        Tables::run('DELETE FROM %i WHERE until > 0 AND until <= %d', Tables::name('waiting'), time());
        foreach ($hours === 0 ? [] : self::rows() as $row) {
            $id = Stored::number($row['id'] ?? 0);
            $session = Timetable::session(Stored::number($row['session'] ?? 0));
            if ($session === null || $session->start() <= Rules::from()) {
                Tables::run('DELETE FROM %i WHERE id = %d', Tables::name('waiting'), $id);
                continue;
            }
            // Not longer than it can be booked.
            $seconds = min($hours * 3600, $session->start() - Rules::from());
            $owner = "wait-{$id}";
            $seats = Stored::number($row['seats'] ?? 0);
            if (Orders::try(static fn(): bool => Ledger::hold($owner, $session->id, $seats, $seconds) === null)
                && Tables::run('UPDATE %i SET until = %d, owner = %s WHERE id = %d AND until = 0', Tables::name('waiting'), time() + $seconds, $owner, $id) > 0) {
                self::write($session, $seats, Stored::text($row['email'] ?? ''), Stored::text($row['code'] ?? ''), time() + $seconds);
            }
        }
    }

    /**
     * The link in the email. Mail programs open links before their reader does, so it can be opened again and again: the
     * places go with whoever opened it last, until they are in an order.
     */
    public static function open(): void
    {
        $code = Stored::text(wp_unslash($_GET[self::CODE] ?? ''));
        if ($code === '') {
            return;
        }
        $row = Tables::rows('SELECT * FROM %i WHERE code = %s AND until > %d', Tables::name('waiting'), $code, time())[0] ?? null;
        // The database doesn't tell capitals apart.
        $session = $row === null || !hash_equals(Stored::text($row['code'] ?? ''), $code) ? null : Timetable::session(Stored::number($row['session'] ?? 0));
        $mine = Cart::token();
        if ($row !== null && $session !== null && $mine !== '' && Orders::try(static fn(): bool => Ledger::pass($session->id, Stored::text($row['owner'] ?? ''), $mine))) {
            Tables::run('UPDATE %i SET owner = %s WHERE id = %d', Tables::name('waiting'), $mine, Stored::number($row['id'] ?? 0));
            /* translators: 1: a number of places, 2: a date and time */
            wc_add_notice(esc_html(sprintf(_n('%1$d place on %2$s is kept for you. Please book it now.', '%1$d places on %2$s are kept for you. Please book them now.', Stored::number($row['seats'] ?? 0), 'wp-woo-bookings'), Stored::number($row['seats'] ?? 0), Words::when($session))), 'success');
        } else {
            wc_add_notice(esc_html__('These places are no longer kept for you.', 'wp-woo-bookings'), 'error');
        }
        Cart::remember();
        wp_safe_redirect($session === null ? home_url('/') : Calendar::date($session)) && exit;
    }

    private static function write(Session $session, int $seats, string $email, string $code, int $until): void
    {
        $title = Stored::text(get_post_field('post_title', $session->product));
        /* translators: %s: name of a course */
        $subject = sprintf(__('There is a place for you: %s', 'wp-woo-bookings'), $title);
        /* translators: 1: a number of places, 2: a date and time */
        $kept = sprintf(_n('We keep %1$d place for you until %2$s.', 'We keep %1$d places for you until %2$s.', $seats, 'wp-woo-bookings'), $seats, self::time($until));
        $text = '<p>' . esc_html($kept) . '</p><p><strong>' . esc_html($title) . '</strong><br>' . esc_html(implode(', ', array_column(Words::describe($session), 'value'))) . '</p><p><a href="' . esc_url(add_query_arg(self::CODE, $code, home_url('/'))) . '">' . esc_html__('Book now', 'wp-woo-bookings') . '</a></p><p>'
            . esc_html__('If you no longer want to come, you can ignore this email.', 'wp-woo-bookings') . '</p>';
        $mailer = WC()->mailer();
        $sent = $mailer->send($email, $subject, $mailer->wrap_message($subject, $text));
        /* translators: %d: a number of seats */
        History::note($session->id, sprintf($sent ? __('Kept for the waiting list: %d.', 'wp-woo-bookings') : __('Kept for the waiting list: %d. The email could not be sent.', 'wp-woo-bookings'), $seats));
    }

    /** 0 without a waiting list. */
    private static function hours(): int
    {
        return Stored::number(Rules::get(Rules::WAIT));
    }

    /** With the name of the clock, because the reader may be somewhere else. */
    private static function time(int $time): string
    {
        return (string) wp_date(Stored::text(get_option('date_format')) . ' ' . Stored::text(get_option('time_format')) . ' T', $time);
    }

    /**
     * Everybody who has no offer yet, in their turn.
     *
     * @return list<array<array-key, mixed>>
     *
     * @phpstan-impure
     */
    private static function rows(): array
    {
        return Tables::rows('SELECT * FROM %i WHERE until = 0 ORDER BY id', Tables::name('waiting'));
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @phpstan-impure
     */
    private static function of(int $session): array
    {
        return Tables::rows('SELECT * FROM %i WHERE session = %d ORDER BY id', Tables::name('waiting'), $session);
    }
}
