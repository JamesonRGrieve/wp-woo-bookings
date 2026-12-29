<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Sessions\Kind;
use Sessions\Session;
use Sessions\Stored;

/** From the cart to a booking: an order holds its seats before anybody pays, and has them for good once it is paid. */
final class Orders
{
    /** Cancels an order that nobody paid, so that its seats are for sale again. */
    public const LATE = 'sessions_order_late';

    /** On a line, the number of its session. */
    public const SESSION = '_sessions_session';
    private const KIND = '_sessions_kind';

    /** On a line that came from another plugin: its places, when they aren't its quantity. */
    private const PLACES = '_sessions_places';
    private const CART = '_sessions_cart';

    /** In these an order has no seats: it isn't placed yet, or it is over. */
    private const WITHOUT = ['checkout-draft', 'cancelled', 'refunded', 'trash'];

    /** In these somebody may still pay. */
    private const UNPAID = ['pending', 'failed'];

    /** Where WooCommerce caches orders and their lines. */
    private const CACHES = ['orders', 'orders_data', 'orders_meta', 'order-items', 'order_item_meta'];

    public static function register(): void
    {
        // Two servers with a cache each would show different dates for one order after it moved, and book the old one again.
        wp_cache_add_non_persistent_groups(self::CACHES);
        add_action('woocommerce_checkout_create_order_line_item', self::write(...), 10, 3);
        add_filter('woocommerce_hidden_order_itemmeta', self::hide(...));
        // After WooCommerce has reserved its stock, so that nothing is held for an order it refuses.
        add_action('woocommerce_checkout_order_created', self::take(...), 20);
        add_action('woocommerce_store_api_checkout_order_processed', self::take(...), 20);
        add_action('woocommerce_before_pay_action', self::payAgain(...));
        add_action('woocommerce_order_status_changed', self::changed(...), 10, 4);
        add_action('woocommerce_order_refunded', self::refunded(...));
        add_action('woocommerce_trash_order', self::gone(...));
        add_action('woocommerce_before_delete_order', self::gone(...));
        add_action('woocommerce_untrash_order', self::back(...));
        add_action(self::LATE, self::late(...));
    }

    /** What the line of the cart knows goes to the line of the order. Whoever reads the order sees the date of that moment. */
    public static function write(mixed $item, mixed $key, mixed $line): void
    {
        $session = Timetable::session(Cart::of($line));
        if (!$item instanceof \WC_Order_Item_Product || $session === null) {
            return;
        }
        self::put($item, $session);
        self::label($item, Prices::of($session)[Cart::kind($line)] ?? null);
    }

    /** Who the seats of a line are for, when that makes a difference. */
    public static function label(\WC_Order_Item_Product $item, ?Kind $kind): void
    {
        foreach (Words::whom($kind) as ['key' => $name, 'value' => $value]) {
            $item->add_meta_data(self::KIND, (string) ($kind->id ?? 0), true);
            $item->add_meta_data($name, $value, true);
        }
    }

    /** Holds the seats of an order that staff made; false when there are not enough. */
    public static function reserve(\WC_Order $order): bool
    {
        // Its own name, or the holds of two of these orders would replace each other.
        $order->update_meta_data(self::CART, 'order-' . $order->get_id());
        $order->save_meta_data();
        $full = self::hold($order);
        foreach ($full === [] ? [] : array_keys(self::seats($order)) as $session) {
            Ledger::release('order-' . $order->get_id(), $session);
        }

        return $full === [];
    }

    /** Who the seats of a line are for; 0 for anybody. */
    public static function kind(\WC_Order $order, int $item): int
    {
        $line = $order->get_item($item);

        return $line instanceof \WC_Order_Item_Product ? Stored::number($line->get_meta(self::KIND)) : 0;
    }

    /** @param ?Session $before what the line said until now */
    public static function put(\WC_Order_Item_Product $item, Session $session, ?Session $before = null): void
    {
        foreach ($before === null ? [] : Words::describe($before) as ['key' => $name]) {
            $item->delete_meta_data($name);
        }
        $item->add_meta_data(self::SESSION, (string) $session->id, true);
        foreach (Words::describe($session) as ['key' => $name, 'value' => $value]) {
            $item->add_meta_data($name, $value, true);
        }
    }

    /** Gives places to a line that another plugin sold; false when there are not enough. */
    public static function bring(\WC_Order $order, \WC_Order_Item_Product $item, Session $session, int $places): bool
    {
        // With what the order has there already, because that is how they are booked.
        $all = [$item->get_id() => $places] + (self::seats($order)[$session->id] ?? []);
        if (!self::try(static fn(): bool => Ledger::book($order->get_id(), $session->id, $all, '') === null)) {
            return false;
        }
        self::put($item, $session);
        if ($places !== $item->get_quantity()) {
            $item->add_meta_data(self::PLACES, (string) $places, true);
        }
        $item->save();

        return true;
    }

    /**
     * Moves a line with all its seats. What it costs stays as it is.
     *
     * @param string $history who did it, for the history of both sessions
     * @param string $owner who holds places there for it, if anybody
     *
     * @return string what happened, or nothing when there are not enough seats
     */
    public static function move(\WC_Order_Item_Product $item, Session $from, Session $to, string $history, string $owner = ''): string
    {
        if (!self::try(static fn(): bool => Ledger::move($item->get_id(), $to->id, $owner) === null)) {
            return '';
        }
        self::put($item, $to, $from);
        $item->save();
        History::note($from->id, $history);
        History::note($to->id, $history);
        Alerts::look($to->id);
        Waiting::soon();

        /* translators: 1: name of a course and number of places, 2: a date and time, 3: a date and time */
        return sprintf(__('%1$s was moved from %2$s to %3$s.', 'wp-woo-bookings'), $item->get_name() . ' × ' . Ledger::line($item->get_id()), Words::when($from), Words::when($to));
    }

    /** The line stays, with the date it was for, but it has no seats any more, whatever happens to the order. */
    public static function drop(\WC_Order_Item_Product $item): void
    {
        $item->delete_meta_data(self::SESSION);
        $item->add_meta_data(__('Cancelled', 'wp-woo-bookings'), (string) wp_date(Stored::text(get_option('date_format'))), true);
    }

    /**
     * The number is for this plugin; the shop owner sees the date.
     *
     * @return array<array-key, mixed>
     */
    public static function hide(mixed $keys): array
    {
        return [...Stored::list($keys), self::SESSION, self::KIND, self::PLACES, Charge::OPEN];
    }

    /**
     * The last moment before the payment.
     *
     * @throws RouteException when a session is full; both checkouts show its text, and nothing is paid
     */
    public static function take(mixed $order): void
    {
        if ($order instanceof \WC_Order && self::seats($order) !== []) {
            $order->update_meta_data(self::CART, Cart::token());
            $order->save_meta_data();
            $full = self::hold($order);
            if ($full !== []) {
                throw new RouteException('sessions_full', esc_html(self::sorry($full)), 409);
            }
        }
    }

    /** From the link to pay for an order that failed or was made earlier. */
    public static function payAgain(mixed $order): void
    {
        $full = $order instanceof \WC_Order ? self::hold($order) : [];
        if ($full !== []) {
            wc_add_notice(esc_html(self::sorry($full)), 'error');
        }
    }

    public static function changed(mixed $id, mixed $from, mixed $to, mixed $order): void
    {
        if (!$order instanceof \WC_Order) {
            return;
        }
        if (in_array($to, self::WITHOUT, true)) {
            Ledger::giveBack($order->get_id());
            Waiting::soon();
        } elseif (self::books($order)) {
            self::book($order);
        }
    }

    /** Whether an order in this state has its seats for good. */
    public static function books(\WC_Order $order): bool
    {
        return !$order->has_status([...self::WITHOUT, ...self::UNPAID]) || Requests::confirmed($order);
    }

    /** Seats that were refunded are for sale again, also when the rest of the order stays. */
    public static function refunded(mixed $id): void
    {
        $order = wc_get_order(Stored::number($id));
        foreach ($order instanceof \WC_Order ? self::seats($order) : [] as $items) {
            foreach ($items as $item => $seats) {
                Ledger::reduce($item, $seats);
            }
        }
    }

    public static function gone(mixed $id): void
    {
        Ledger::giveBack(Stored::number($id));
        Waiting::soon();
    }

    public static function back(mixed $id): void
    {
        $order = wc_get_order(Stored::number($id));
        if ($order instanceof \WC_Order) {
            self::changed($id, 'trash', $order->get_status(), $order);
        }
    }

    public static function late(mixed $id): void
    {
        $order = wc_get_order(Stored::number($id));
        // Whoever tried again has a later task.
        if ($order instanceof \WC_Order && $order->has_status('pending') && !Ledger::waits($order->get_id()) && !Requests::patient($order)) {
            $order->update_status('cancelled', __('Not paid in time, so its places are for sale again.', 'wp-woo-bookings'));
        }
    }

    /**
     * Holds all seats of an order that is about to be paid, or none.
     *
     * @return list<string> the dates that have too few left
     */
    private static function hold(\WC_Order $order): array
    {
        $cart = Stored::text($order->get_meta(self::CART));
        $sessions = array_map(static fn(array $items): int => array_sum($items), self::seats($order));
        $full = [];
        foreach ($sessions as $session => $seats) {
            if (!self::try(static fn(): bool => Ledger::hold($cart, $session, $seats, Cart::patience(true), $order->get_id()) === null)) {
                $full[] = self::name($session);
            }
        }
        if ($full === [] && $sessions !== []) {
            as_schedule_single_action(time() + Cart::patience(true) + 1, self::LATE, [$order->get_id()], 'sessions');
        }
        foreach ($full === [] ? [] : $sessions as $session => $seats) {
            self::try(static fn(): bool => Ledger::hold($cart, $session, $seats, Cart::patience(false)) === null); // back to the cart, with the time of a cart
        }

        return $full;
    }

    /** The money is there. If the seats are gone already, a person has to sort it out. */
    private static function book(\WC_Order $order): void
    {
        $cart = Stored::text($order->get_meta(self::CART));
        $full = [];
        foreach (self::seats($order) as $session => $items) {
            if (!self::try(static fn(): bool => Ledger::book($order->get_id(), $session, array_filter($items), $cart) === null)) {
                $full[] = self::name($session);
            }
            Alerts::look($session);
        }
        if ($full === []) {
            return;
        }
        /* translators: 1: number of an order, 2: one or more dates */
        $text = sprintf(__('Order %1$s was paid, but its places could not be booked: %2$s. Offer the customer another date or a refund.', 'wp-woo-bookings'), $order->get_order_number(), implode('; ', $full));
        $order->add_order_note($text);
        wp_mail(Stored::text(get_option('admin_email')), __('A paid order without its places', 'wp-woo-bookings'), $text . "\n\n" . $order->get_edit_order_url());
    }

    /**
     * A session that is gone, or a database that gave up, is no reason to lose a payment or to show a visitor its words.
     *
     * @param \Closure(): bool $change
     */
    public static function try(\Closure $change): bool
    {
        try {
            return $change();
        } catch (\RuntimeException) {
            return false;
        }
    }

    /** @return array<int, array<int, int>> the seats of each line, without those refunded, by session and by the id of the line */
    public static function seats(\WC_Order $order): array
    {
        $seats = [];
        foreach ($order->get_items() as $id => $item) {
            $session = Stored::number($item->get_meta(self::SESSION));
            if ($session > 0) {
                $stays = max(0, $item->get_quantity() - abs($order->get_qty_refunded_for_item((int) $id)));
                $places = Stored::number($item->get_meta(self::PLACES));
                $seats[$session][(int) $id] = $places > 0 && $stays > 0 ? $places : $stays;
            }
        }

        return $seats;
    }

    private static function name(int $id): string
    {
        $session = Timetable::session($id);

        return $session instanceof Session ? Words::when($session) : __('a date that is no longer offered', 'wp-woo-bookings');
    }

    /** @param list<string> $full */
    private static function sorry(array $full): string
    {
        /* translators: %s: one or more dates */
        return sprintf(__('Somebody else was faster, there are not enough places left: %s. Please choose another date. Nothing was charged.', 'wp-woo-bookings'), implode('; ', $full));
    }
}
