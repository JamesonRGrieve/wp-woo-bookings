<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Session;
use Sessions\Stored;

/**
 * A customer moves or cancels what they booked, on the page of the order, so without an account. Only as long before the
 * session as the shop owner allows, and not at all until they do. What a move costs is paid first, see `Charge`. Money is
 * never sent back by itself: staff decide that.
 */
final class Changes
{
    private const PLACE = 'sessions_changes';
    private const LINE = 'sessions_line';
    private const TO = 'sessions_to';
    private const WHO = 'sessions_who';

    /** The dates to choose from are those of the next year. */
    public const AHEAD = 31536000;

    public static function register(): void
    {
        add_action('wp_loaded', self::take(...), 20);
        // Below the names of the attendees.
        add_action('woocommerce_order_details_after_order_table', self::show(...), 20);
        add_action('woocommerce_email_after_order_table', self::mention(...), 20, 3);
    }

    public static function show(mixed $order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }
        $html = Cart::messages();
        foreach (self::lines($order) as $item => $session) {
            $html .= self::form($order, $item, $session);
        }
        if ($html !== '') {
            Calendar::style();
            echo '<section class="sessions-changes" id="' . self::PLACE . "\">{$html}</section>";
        }
    }

    /** Only to the customer, and only while there is something they can change. */
    public static function mention(mixed $order, mixed $staff = false, mixed $plain = false): void
    {
        if (!$order instanceof \WC_Order || $staff === true || self::lines($order) === []) {
            return;
        }
        $address = $order->get_checkout_order_received_url() . '#' . self::PLACE;
        $text = __('Can you not come?', 'wp-woo-bookings');
        echo $plain === true ? "\n{$text} " . esc_url_raw($address) . "\n" : '<p>' . esc_html($text) . ' <a href="' . esc_url($address) . '">' . esc_html__('Change your booking', 'wp-woo-bookings') . '</a></p>';
    }

    /** The key of the order is the permission, as it is for the names. */
    public static function take(): void
    {
        $id = Stored::number($_POST[self::LINE] ?? 0);
        $order = $id === 0 ? null : wc_get_order(Stored::number($_POST['order'] ?? 0));
        if (!$order instanceof \WC_Order || !$order->key_is_valid(Stored::text(wp_unslash($_POST['key'] ?? '')))) {
            return;
        }
        $session = self::lines($order)[$id] ?? null;
        $item = $order->get_item($id);
        $to = isset($_POST[self::TO]) ? Stored::number($_POST[self::TO]) : null; // a date that is empty must not cancel
        $goto = '';
        $may = $session !== null && $item instanceof \WC_Order_Item_Product && Rules::may($to === null ? Rules::CANCEL : Rules::MOVE, $session);
        if (!$may) {
            wc_add_notice(__('This booking can no longer be changed here. Please contact us.', 'wp-woo-bookings'), 'error');
        } elseif ($to === null) {
            Charge::forget($item);
            self::cancel($order, $item, $session);
        } else {
            Charge::forget($item);
            $goto = self::move($order, $item, $session, $to);
        }
        Cart::remember();
        wp_safe_redirect($goto === '' ? $order->get_checkout_order_received_url() . '#' . self::PLACE : $goto) && exit;
    }

    /** @return string where to pay for it first, if anything is due */
    private static function move(\WC_Order $order, \WC_Order_Item_Product $item, Session $from, int $to): string
    {
        $seats = Ledger::line($item->get_id());
        $sent = isset($_POST[self::WHO]) ? Stored::list($_POST[self::WHO]) : range(0, $seats - 1); // a single place has nothing to choose
        $people = array_values(array_filter(range(0, $seats - 1), static fn(int $number): bool => in_array((string) $number, array_map(Stored::text(...), $sent), true)));
        if ($people === []) {
            wc_add_notice(__('Please choose who moves.', 'wp-woo-bookings'), 'error');

            return '';
        }
        [$session, $due] = self::others($order, $item->get_id(), $from, count($people))[$to] ?? [null, 0.0];
        $goto = $session !== null && $due > 0.0 ? Charge::ask($order, $item, $from, $session, $due, $people) : '';
        if ($goto !== '') {
            return $goto;
        }
        $part = $session === null || $due > 0.0 ? null : Split::off($order, $item, $people);
        /* translators: %s: number of an order */
        $text = $session === null || $part === null ? '' : Orders::move($part, $from, $session, sprintf(__('Order %s was moved by the customer.', 'wp-woo-bookings'), $order->get_order_number()));
        if ($text === '') {
            wc_add_notice(__('There are not enough places left on that date, so nothing was changed. Please choose another one.', 'wp-woo-bookings'), 'error');

            return '';
        }
        wc_add_notice(esc_html($text));
        /* translators: %s: an amount of money */
        self::tell($order, $text, __('A customer moved a booking', 'wp-woo-bookings'), $due < 0.0 ? sprintf(__('The new date costs %s less. Nothing was refunded. If a refund is due, make it in the order.', 'wp-woo-bookings'), self::money($from, -$due)) : '');

        return '';
    }

    /** The order says so first: it is what books the seats again when its status changes. */
    private static function cancel(\WC_Order $order, \WC_Order_Item_Product $item, Session $session): void
    {
        Orders::drop($item);
        $item->save();
        Ledger::reduce($item->get_id(), 0);
        Attendees::forgetLine($item->get_id());
        /* translators: %s: number of an order */
        History::note($session->id, sprintf(__('Order %s was cancelled by the customer.', 'wp-woo-bookings'), $order->get_order_number()));
        /* translators: 1: name of a course, 2: a date and time */
        $text = sprintf(__('%1$s on %2$s was cancelled.', 'wp-woo-bookings'), $item->get_name(), Words::when($session));
        wc_add_notice(esc_html($text));
        self::tell($order, $text, __('A customer cancelled a booking', 'wp-woo-bookings'), __('Nothing was refunded. If a refund is due, make it in the order.', 'wp-woo-bookings'));
    }

    /** WooCommerce mails a note for the customer to them. */
    public static function tell(\WC_Order $order, string $text, string $subject, string $more): void
    {
        $order->add_order_note($text, 1);
        /* translators: %s: number of an order */
        $lines = [sprintf(__('Order %s', 'wp-woo-bookings'), $order->get_order_number()), $text, $more, $order->get_edit_order_url()];
        wp_mail(Stored::text(get_option('admin_email')), $subject, implode("\n\n", array_filter($lines, static fn(string $line): bool => $line !== '')));
    }

    /** @return array<int, Session> what the customer may still move or cancel, by the id of the line */
    private static function lines(\WC_Order $order): array
    {
        $lines = [];
        foreach (Rules::get(Rules::MOVE) . Rules::get(Rules::CANCEL) === '' ? [] : Orders::seats($order) as $id => $items) {
            $session = Timetable::session($id);
            if ($session === null || (!Rules::may(Rules::MOVE, $session) && !Rules::may(Rules::CANCEL, $session))) {
                continue;
            }
            foreach (array_keys($items) as $item) {
                if (Ledger::line($item) > 0) {
                    $lines[$item] = $session;
                }
            }
        }

        return $lines;
    }

    private static function form(\WC_Order $order, int $item, Session $session): string
    {
        $head = '<form method="post"><input type="hidden" name="order" value="' . $order->get_id() . '"><input type="hidden" name="key" value="' . esc_attr($order->get_order_key()) . '"><input type="hidden" name="' . self::LINE . "\" value=\"{$item}\">";
        $line = $order->get_item($item);
        $seats = Ledger::line($item);
        $apart = $line instanceof \WC_Order_Item_Product && Split::can($order, $line);
        $dates = Rules::may(Rules::MOVE, $session) ? self::choices($session, self::others($order, $item, $session, $apart ? 1 : $seats), $apart ? $seats : 0) : '';
        $html = $dates === '' ? '' : $head . ($apart ? self::people($item, $seats) . self::fee($session) : '') . '<p><label>' . esc_html__('Another date', 'wp-woo-bookings') . ' <select name="' . self::TO . "\" required><option value=\"\"></option>{$dates}</select></label> " . self::button(__('Move', 'wp-woo-bookings')) . '</p></form>';
        // Two steps, so that nobody cancels by accident.
        $html .= Rules::may(Rules::CANCEL, $session) ? '<details><summary>' . esc_html__('Cancel this booking', 'wp-woo-bookings') . "</summary>{$head}<p>" . esc_html__('Your places go to somebody else. We will contact you about a refund if one is due.', 'wp-woo-bookings') . '</p><p>' . self::button(__('Yes, cancel it', 'wp-woo-bookings')) . '</p></form></details>' : '';

        /* translators: %s: a date and time */
        return $html === '' ? '' : '<h2>' . esc_html(sprintf(__('Change your booking of %s', 'wp-woo-bookings'), Words::when($session))) . "</h2>{$html}";
    }

    /** Who moves; everybody, unless the customer says otherwise. */
    private static function people(int $item, int $seats): string
    {
        $known = Attendees::known($item);
        $boxes = '<input type="hidden" name="' . self::WHO . '[]" value="">'; // or nobody would look like everybody
        for ($number = 0; $number < $seats; ++$number) {
            $name = $known[$number]['name'] ?? '';
            /* translators: %d: 1 for the first place of a booking, 2 for the second */
            $boxes .= '<label><input type="checkbox" name="' . self::WHO . "[]\" value=\"{$number}\" checked> " . esc_html($name === '' ? sprintf(__('Place %d', 'wp-woo-bookings'), $number + 1) : $name) . '</label> ';
        }

        return '<fieldset><legend>' . esc_html__('Who moves?', 'wp-woo-bookings') . "</legend>{$boxes}</fieldset>";
    }

    private static function fee(Session $session): string
    {
        $fee = Rules::fee($session);

        /* translators: %s: an amount of money */
        return $fee > 0.0 ? '<p>' . esc_html(sprintf(__('Moving costs %s, for one or for all of you together.', 'wp-woo-bookings'), self::money($session, $fee))) . '</p>' : '';
    }

    /**
     * @param array<int, array{Session, float, int}> $others
     * @param int $seats how many could move one by one, else 0; then the amounts are for each of them, without the fee
     */
    private static function choices(Session $session, array $others, int $seats): string
    {
        $notes = [];
        foreach ($others as $id => [, $due, $left]) {
            $due = $seats === 0 ? $due : round($due - Rules::fee($session), wc_get_price_decimals());
            /* translators: %s: an amount of money */
            $words = $seats === 0 ? [__('%s to pay', 'wp-woo-bookings'), __('%s less', 'wp-woo-bookings')] : [__('%s more for each', 'wp-woo-bookings'), __('%s less for each', 'wp-woo-bookings')];
            $notes[$id] = $due === 0.0 ? '' : ', ' . sprintf($words[$due > 0.0 ? 0 : 1], self::money($session, abs($due)));
            /* translators: %d: number of places */
            $notes[$id] .= $left < $seats ? ', ' . sprintf(__('only %d left', 'wp-woo-bookings'), $left) : '';
        }

        return self::dates(array_map(static fn(array $other): Session => $other[0], $others), $notes);
    }

    /** With the tax, in words. */
    private static function money(Session $session, float $amount): string
    {
        $product = wc_get_product($session->product);
        $total = $product instanceof \WC_Product ? (float) wc_get_price_including_tax($product, ['qty' => 1, 'price' => $amount]) : $amount;

        return html_entity_decode(wp_strip_all_tags(wc_price($total)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * The other dates of the same product with enough places, and what moving there costs; less than nothing when that date
     * is cheaper, and the places left. Somebody who hasn't paid yet can only move where nothing has to be paid.
     *
     * @param int $seats how many move
     *
     * @return array<int, array{Session, float, int}> by id
     */
    private static function others(\WC_Order $order, int $item, Session $session, int $seats): array
    {
        $others = array_values(array_filter(Timetable::between(time(), time() + self::AHEAD, $session->product), static fn(Session $other): bool => $other->id !== $session->id && $other->secret === '' && Rules::open($other)));
        $left = Ledger::all($others);
        $kind = Orders::kind($order, $item);
        $price = Prices::of($session)[$kind]->price ?? null;
        $prices = Prices::all($others);
        $fee = Rules::fee($session);
        $charge = !Requests::waits($order) && !Requests::confirmed($order);
        $dates = [];
        foreach ($others as $other) {
            $new = $prices[$other->id][$kind]->price ?? null;
            $free = $left[$other->id]->left ?? 0;
            if ($price === null || $new === null || $free < $seats || ($new !== $price && Rules::get(Rules::PRICES) !== '1')) {
                continue;
            }
            $due = round(((float) $new - (float) $price) * (float) $seats + $fee, wc_get_price_decimals());
            if ($charge || $due === 0.0) {
                $dates[$other->id] = [$other, $due, $free];
            }
        }

        return $dates;
    }

    /**
     * @param array<int, Session> $sessions
     * @param array<int, string> $notes what to say after a date, by session
     */
    public static function dates(array $sessions, array $notes = []): string
    {
        $rooms = Timetable::rooms();
        $html = '';
        foreach ($sessions as $session) {
            $room = $rooms[$session->room] ?? null;
            $html .= "<option value=\"{$session->id}\">" . esc_html(Words::at($session, $room) . ($room === null ? '' : ", {$room->name}") . ($notes[$session->id] ?? '')) . '</option>';
        }

        return $html;
    }

    private static function button(string $text): string
    {
        return '<button type="submit" class="button wp-element-button">' . esc_html($text) . '</button>';
    }
}
