<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\CalendarFile;
use Sessions\Session;
use Sessions\Stored;

/** A letter the day before to whoever booked and whoever comes, each once, with a file for their calendar. */
final class Reminders
{
    /** The task that looks every hour for sessions that begin soon. */
    public const TASK = 'sessions_remind';

    /** In the address of the calendar file. */
    private const FILE = 'sessions_calendar';

    /** Orders in one go; the rest follows at once in a task of its own, so that none runs out of time. */
    private const BATCH = 50;

    public static function register(): void
    {
        add_action('action_scheduler_init', self::plan(...));
        add_action(self::TASK, self::remind(...));
        add_action('wp_loaded', self::file(...), 20);
    }

    public static function plan(): void
    {
        if (!as_has_scheduled_action(self::TASK, null, 'sessions')) {
            as_schedule_recurring_action(time(), 3600, self::TASK, [], 'sessions', true);
        }
    }

    public static function stop(): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::TASK, [], 'sessions');
            as_unschedule_all_actions(Waiting::TASK, [], 'sessions');
        }
    }

    public static function remind(): void
    {
        Clocks::settleAll(); // first, or a reminder names the wrong time
        Rosters::send();
        $ahead = Stored::number(apply_filters('sessions_reminder_seconds', 86400)); // 0 for no reminders
        $rows = Tables::rows('SELECT b.order_id, b.session FROM %i b JOIN %i m ON m.session = b.session WHERE b.reminded = 0 GROUP BY b.order_id, b.session HAVING MIN(m.start_at) > %d AND MIN(m.start_at) <= %d ORDER BY MIN(m.start_at) LIMIT %d', Tables::name('booking'), Tables::name('meeting'), time(), time() + $ahead, self::BATCH);
        foreach ($rows as $row) {
            $order = wc_get_order(Stored::number($row['order_id'] ?? 0));
            $session = Timetable::session(Stored::number($row['session'] ?? 0));
            // Marked before it is sent: a letter too few is better than the same one every hour.
            if (Ledger::remindOnce(Stored::number($row['order_id'] ?? 0), Stored::number($row['session'] ?? 0)) && $order instanceof \WC_Order && !Requests::waits($order) && $session !== null) {
                self::write($order, $session);
            }
        }
        if (count($rows) === self::BATCH) {
            as_enqueue_async_action(self::TASK, [], 'sessions');
        }
    }

    /** Has nothing personal in it, but a session may be private, so its number alone doesn't open it. */
    public static function address(int $session): string
    {
        return add_query_arg([self::FILE => $session, 'key' => self::key($session)], home_url('/'));
    }

    public static function file(): void
    {
        $id = Stored::number($_GET[self::FILE] ?? 0);
        $session = $id > 0 && hash_equals(self::key($id), Stored::text($_GET['key'] ?? '')) ? Timetable::session($id) : null;
        if ($session === null) {
            return;
        }
        header('Content-Type: text/calendar; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"session-{$id}.ics\"");
        echo CalendarFile::of($session, self::title($session), Timetable::room($session->room), Stored::text(wp_parse_url(home_url(), PHP_URL_HOST)), time());
        apply_filters('sessions_calendar_sent', true) === true && exit;
    }

    private static function key(int $session): string
    {
        return Stored::text(wp_hash("sessions_calendar|{$session}"));
    }

    private static function title(Session $session): string
    {
        $product = wc_get_product($session->product);

        return $product instanceof \WC_Product ? $product->get_name() : '';
    }

    /**
     * To somebody who comes, the first time that the buyer gives this address.
     *
     * @param array{name: string, email: string, answers: array<array-key, string>} $person
     * @param string $before the address the buyer had given for them
     */
    public static function welcome(\WC_Order $order, Session $session, array $person, string $before): void
    {
        $email = $person['email'];
        if (Rules::get(Rules::GREET) !== '1' || $email === '' || strcasecmp($email, $before) === 0 || strcasecmp($email, $order->get_billing_email()) === 0 || !Orders::books($order) || Requests::waits($order) || $session->end() < time()) {
            return;
        }
        /* translators: %s: name of a course */
        $subject = sprintf(__('You are coming to: %s', 'wp-woo-bookings'), self::title($session));
        /* translators: %s: name of a buyer */
        $about = sprintf(__('%s booked a place for you:', 'wp-woo-bookings'), $order->get_formatted_billing_full_name());
        if (!self::letter($session, $email, $person['name'], $subject, $about, Tickets::theirs($order, $session->id, $email))) {
            $order->add_order_note(self::failed([$email]));
        }
    }

    private static function write(\WC_Order $order, Session $session): void
    {
        $people = [strtolower($order->get_billing_email()) => $order->get_billing_first_name()];
        foreach (Attendees::of($order, $session->id) as $person) {
            $people += [strtolower($person['email']) => $person['name']];
        }
        unset($people['']);
        /* translators: %s: name of a course */
        $subject = sprintf(__('Reminder: %s', 'wp-woo-bookings'), self::title($session));
        $failed = [];
        $all = Tickets::address($order);
        foreach ($people as $address => $name) {
            $email = "{$address}"; // PHP makes a key of digits alone a number
            // Whoever comes may not open the order, so they only get a ticket of their own.
            $tickets = $all !== '' && $email === strtolower($order->get_billing_email()) ? [$all] : Tickets::theirs($order, $session->id, $email);
            if (!self::letter($session, $email, $name, $subject, __('This is what is coming up:', 'wp-woo-bookings'), $tickets)) {
                $failed[] = $email;
            }
        }
        $order->add_order_note($failed === [] ? __('Reminder sent.', 'wp-woo-bookings') : self::failed($failed));
    }

    /** @param list<string> $emails */
    private static function failed(array $emails): string
    {
        /* translators: %s: email addresses */
        return sprintf(__('The email about the date could not be sent to %s.', 'wp-woo-bookings'), implode(', ', $emails));
    }

    /** @param list<string> $tickets addresses */
    private static function letter(Session $session, string $email, string $name, string $subject, string $about, array $tickets): bool
    {
        $room = Timetable::room($session->room);
        /* translators: %s: name of a person */
        $text = '<p>' . esc_html($name === '' ? __('Hello,', 'wp-woo-bookings') : sprintf(__('Hello %s,', 'wp-woo-bookings'), $name)) . '</p><p>' . esc_html($about) . '</p><ul>'
            . '<li><strong>' . esc_html(self::title($session)) . '</strong></li><li>' . esc_html(Words::at($session, $room)) . '</li>'
            . ($room === null ? '' : '<li>' . esc_html($room->place()) . '</li>')
            . '</ul><p><a href="' . esc_url(self::address($session->id)) . '">' . esc_html__('Add it to your calendar', 'wp-woo-bookings') . '</a></p>'
            . implode('', array_map(static fn(string $address): string => '<p><a href="' . esc_url($address) . '">' . esc_html__('Your ticket', 'wp-woo-bookings') . '</a></p>', $tickets))
            . wpautop(esc_html(Rules::get(Rules::NOTE)));
        $mailer = WC()->mailer();

        return $mailer->send($email, $subject, $mailer->wrap_message($subject, $text));
    }
}
