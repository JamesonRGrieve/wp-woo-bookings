<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\QrCode;
use Sessions\Session;
use Sessions\Stored;

/**
 * A ticket for each place that is booked, and who has arrived. Its code is an address, so that any phone can scan it: a
 * visitor sees the ticket there, and staff who are signed in can check that person in. Nothing is stored for a ticket. It
 * stops being valid by itself when the booking is cancelled or moved to another date. Nobody gets one before staff said yes
 * to a booking that they confirm first, and it was paid.
 */
final class Tickets
{
    private const ARRIVE = 'sessions_arrive';

    /** In the address of one ticket, and in that of all tickets of an order. */
    private const ONE = 'sessions_ticket';
    private const ALL = 'sessions_tickets';

    public static function register(): void
    {
        add_action('wp_loaded', self::open(...), 20);
        add_action('woocommerce_order_details_after_order_table', self::link(...), 5);
        add_action('woocommerce_email_after_order_table', self::mail(...), 5, 3);
        Screen::answer(self::ARRIVE, self::arrive(...));
    }

    /** Where all tickets of an order are; empty when there are none, or the shop has no tickets. */
    public static function address(\WC_Order $order): string
    {
        return Rules::get(Rules::TICKETS) === '1' && Orders::books($order) && !Requests::confirmed($order) && self::places('order_id', $order->get_id()) !== []
            ? add_query_arg([self::ALL => $order->get_id(), 'key' => $order->get_order_key()], home_url('/'))
            : '';
    }

    /**
     * The tickets that one person gets with the reminder: those with their address.
     *
     * @return list<string> addresses
     */
    public static function theirs(\WC_Order $order, int $session, string $email): array
    {
        $mine = array_filter(
            self::address($order) === '' ? [] : self::places('order_id', $order->get_id()),
            static fn(array $place): bool => $place['session'] === $session && strcasecmp($place['email'], $email) === 0,
        );

        return array_values(array_map(static fn(array $place): string => add_query_arg(self::ONE, $place['code'], home_url('/')), $mine));
    }

    public static function link(mixed $order): void
    {
        $address = $order instanceof \WC_Order ? self::address($order) : '';
        echo $address === '' ? '' : '<p class="sessions-tickets"><a class="button wp-element-button" href="' . esc_url($address) . '">' . esc_html__('Your tickets', 'wp-woo-bookings') . '</a></p>';
    }

    /** Only to the customer. */
    public static function mail(mixed $order, mixed $staff = false, mixed $plain = false): void
    {
        $address = $order instanceof \WC_Order && $staff !== true ? self::address($order) : '';
        if ($address !== '') {
            $text = __('Your tickets', 'wp-woo-bookings');
            echo $plain === true ? "\n{$text}: " . esc_url_raw($address) . "\n" : '<p><a href="' . esc_url($address) . '">' . esc_html($text) . '</a></p>';
        }
    }

    /** The tickets on a page of their own, without the theme, so that they print well. */
    public static function open(): void
    {
        $code = Stored::text(wp_unslash($_GET[self::ONE] ?? ''));
        $id = Stored::number($_GET[self::ALL] ?? 0);
        if ($code === '' && $id === 0) {
            return;
        }
        if ($code !== '' && current_user_can(Screen::RIGHT)) {
            wp_safe_redirect(Screen::address(['ticket' => rawurlencode($code)])) && exit;

            return;
        }
        $order = $code !== '' ? null : wc_get_order($id);
        $one = $code === '' ? null : self::read($code);
        $places = $one === null ? [] : [$one];
        if ($order instanceof \WC_Order && $order->key_is_valid(Stored::text(wp_unslash($_GET['key'] ?? '')))) {
            $places = self::places('order_id', $id);
        }
        nocache_headers();
        status_header($places === [] ? 404 : 200);
        header('Referrer-Policy: no-referrer'); // the address is the ticket
        echo self::page($places);
        apply_filters('sessions_tickets_sent', true) === true && exit;
    }

    /** What staff see after they scanned a ticket. */
    public static function show(string $code): void
    {
        $place = self::read($code);
        $session = $place === null ? null : Timetable::session($place['session']);
        if ($place === null || $session === null) {
            echo '<h1>' . esc_html__('This ticket is not valid.', 'wp-woo-bookings') . '</h1><p>' . esc_html__('The booking was cancelled or moved to another date, or the ticket was never ours.', 'wp-woo-bookings') . '</p>';

            return;
        }
        echo '<h1>' . esc_html(self::name($place)) . '</h1><p><strong>' . esc_html(self::title($session)) . '</strong><br>' . esc_html(implode(', ', array_column(Words::describe($session), 'value'))) . '</p>'
            . ($place['at'] === 0 ? '' : '<div class="notice notice-warning inline"><p>' . esc_html(self::since($place['at'])) . '</p></div>')
            . ($place['owes'] ? '<div class="notice notice-warning inline"><p>' . esc_html__('Not paid yet', 'wp-woo-bookings') . '</p></div>' : '')
            . self::begin() . '<input type="hidden" name="back" value="ticket"><p>' . self::button($place, 'button button-primary button-hero') . '</p></form>'
            . '<p>' . Screen::link(['session' => $session->id], __('Everybody in this session', 'wp-woo-bookings'), '') . '</p>';
    }

    /** On the page of a session: everybody who has a place, and who is there. */
    public static function form(Session $session): string
    {
        $rows = [];
        $here = 0;
        foreach (self::places('session', $session->id) as $place) {
            $here += $place['at'] === 0 ? 0 : 1;
            $rows[] = [esc_html(self::name($place)) . ($place['owes'] ? '<br><strong>' . esc_html__('Not paid yet', 'wp-woo-bookings') . '</strong>' : ''), $place['at'] === 0 ? '' : esc_html(self::since($place['at'])), self::button($place, 'button')];
        }

        return $rows === [] ? '' : '<h2>' . esc_html__('Check in', 'wp-woo-bookings') . '</h2><p>'
            /* translators: 1: a number of people, 2: a number of people */
            . esc_html(sprintf(__('%1$d of %2$d are here.', 'wp-woo-bookings'), $here, count($rows))) . '</p>'
            . self::begin() . Screen::table([__('Name', 'wp-woo-bookings'), __('Here', 'wp-woo-bookings'), ''], $rows, '') . '</form>';
    }

    private static function begin(): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . self::ARRIVE . '">' . wp_nonce_field(self::ARRIVE, display: false);
    }

    /** @param array{item: int, number: int, session: int, code: string, name: string, email: string, buyer: string, at: int, owes: bool} $place */
    private static function button(array $place, string $class): string
    {
        [$name, $text] = $place['at'] === 0 ? ['here', __('Check in', 'wp-woo-bookings')] : ['undo', __('Undo', 'wp-woo-bookings')];
        /* translators: 1: what a button does, 2: name of a person */
        $label = sprintf(__('%1$s: %2$s', 'wp-woo-bookings'), $text, self::name($place));

        return "<button type=\"submit\" class=\"{$class}\" name=\"{$name}\" value=\"" . esc_attr($place['code']) . '" aria-label="' . esc_attr($label) . '">' . esc_html($text) . '</button>';
    }

    /** @return array<string, int|string> */
    private static function arrive(): array
    {
        $undo = Screen::sent('undo');
        $code = $undo === '' ? Screen::sent('here') : $undo;
        $place = self::read($code);
        if ($place === null) {
            return ['ticket' => rawurlencode($code)];
        }
        $back = Screen::sent('back') === 'ticket' ? ['ticket' => rawurlencode($code)] : ['session' => $place['session']];
        if ($undo !== '') {
            Tables::run('DELETE FROM %i WHERE session = %d AND item = %d AND number = %d', Tables::name('arrival'), $place['session'], $place['item'], $place['number']);

            return $back + ['result' => 'saved'];
        }
        // Whoever makes the row lets them in: at two doors at once, the same ticket works at one.
        $first = Tables::run('INSERT IGNORE INTO %i (session, item, number, at) VALUES (%d, %d, %d, %d)', Tables::name('arrival'), $place['session'], $place['item'], $place['number'], time()) > 0;

        return $back + ['result' => $first ? 'here' : 'twice'];
    }

    /** @return ?array{item: int, number: int, session: int, code: string, name: string, email: string, buyer: string, at: int, owes: bool} */
    private static function read(string $code): ?array
    {
        $item = (int) $code;
        foreach ($item > 0 ? self::places('item', $item) : [] as $place) {
            if (hash_equals($place['code'], $code)) {
                return $place;
            }
        }

        return null;
    }

    /**
     * Every place that is booked, in one order of rows for all.
     *
     * @param 'item'|'order_id'|'session' $by
     *
     * @return list<array{item: int, number: int, session: int, code: string, name: string, email: string, buyer: string, at: int, owes: bool}>
     *
     * @phpstan-impure
     */
    private static function places(string $by, int $id): array
    {
        $places = [];
        $orders = [];
        foreach (Tables::rows('SELECT * FROM %i WHERE %i = %d ORDER BY item', Tables::name('booking'), $by, $id) as $row) {
            [$item, $session, $number] = [Stored::number($row['item'] ?? 0), Stored::number($row['session'] ?? 0), Stored::number($row['order_id'] ?? 0)];
            $orders[$number] ??= wc_get_order($number);
            $order = $orders[$number];
            if (!$order instanceof \WC_Order || Requests::waits($order)) {
                continue; // nobody said yet that they can come
            }
            $known = Attendees::known($item);
            $here = [];
            foreach (Tables::rows('SELECT number, at FROM %i WHERE session = %d AND item = %d', Tables::name('arrival'), $session, $item) as $arrival) {
                $here[Stored::number($arrival['number'] ?? 0)] = Stored::number($arrival['at'] ?? 0);
            }
            for ($at = 0; $at < Stored::number($row['seats'] ?? 0); ++$at) {
                $places[] = [
                    'item' => $item,
                    'number' => $at,
                    'session' => $session,
                    'code' => "{$item}-{$at}-" . substr(Stored::text(wp_hash("sessions_ticket|{$item}|{$at}|{$session}")), 0, 16),
                    'name' => $known[$at]['name'] ?? '',
                    'email' => $known[$at]['email'] ?? '',
                    'buyer' => $order->get_formatted_billing_full_name(),
                    'at' => $here[$at] ?? 0,
                    'owes' => !$order->is_paid(),
                ];
            }
        }

        return $places;
    }

    /** @param array{item: int, number: int, session: int, code: string, name: string, email: string, buyer: string, at: int, owes: bool} $place */
    private static function name(array $place): string
    {
        /* translators: 1: 1 for the first place of a booking, 2 for the second, 2: name of a buyer */
        return $place['name'] === '' ? sprintf(__('Place %1$d, booked by %2$s', 'wp-woo-bookings'), $place['number'] + 1, $place['buyer']) : $place['name'];
    }

    private static function since(int $time): string
    {
        /* translators: %s: a date and time */
        return sprintf(__('Checked in: %s', 'wp-woo-bookings'), (string) wp_date(Stored::text(get_option('date_format')) . ' ' . Stored::text(get_option('time_format')), $time));
    }

    private static function title(Session $session): string
    {
        return Stored::text(get_post_field('post_title', $session->product));
    }

    /** @param list<array{item: int, number: int, session: int, code: string, name: string, email: string, buyer: string, at: int, owes: bool}> $places */
    private static function page(array $places): string
    {
        $tickets = '';
        foreach ($places as $place) {
            $session = Timetable::session($place['session']);
            if ($session !== null) {
                $about = '';
                foreach (Words::describe($session) as ['key' => $key, 'value' => $value]) {
                    $about .= '<dt>' . esc_html($key) . '</dt><dd>' . esc_html($value) . '</dd>';
                }
                $code = QrCode::of(add_query_arg(self::ONE, $place['code'], home_url('/')));
                $tickets .= '<article><div><h2>' . esc_html(self::title($session)) . '</h2><p>' . esc_html(self::name($place)) . "</p><dl>{$about}</dl></div><figure>"
                    . ($code === null ? '' : $code->svg(__('Code of this ticket', 'wp-woo-bookings'))) . '<figcaption>' . esc_html($place['code']) . '</figcaption></figure></article>';
            }
        }
        $title = $tickets === '' ? __('This ticket is not valid.', 'wp-woo-bookings') : __('Your tickets', 'wp-woo-bookings');

        return '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html($title) . '</title><style>'
            . 'body{font:1rem/1.5 system-ui,sans-serif;color:#111;background:#fff;max-width:44rem;margin:0 auto;padding:1rem}article{display:flex;flex-wrap:wrap;gap:1rem 2rem;justify-content:space-between;border:1px solid #767676;border-radius:.5rem;padding:1.25rem;margin-block:1rem;break-inside:avoid}article>div{flex:1 1 16rem;min-width:0}h1{font-size:1.5rem}h2{font-size:1.25rem;margin:0}article p{font-size:1.125rem;font-weight:600;margin:.25rem 0 1rem}dl{margin:0}dt{color:#555;font-size:.875rem}dd{margin:0 0 .5rem}figure{margin:0;width:12rem}svg{display:block;width:100%}figcaption{font:.75rem ui-monospace,monospace;overflow-wrap:anywhere;text-align:center}'
            . '</style></head><body><main><h1>' . esc_html($title) . "</h1>{$tickets}</main></body></html>";
    }
}
