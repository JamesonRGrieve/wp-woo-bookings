<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Export;
use Sessions\Meeting;
use Sessions\Room;
use Sessions\Session;
use Sessions\Stored;

/**
 * Brings bookings over from WooCommerce Bookings, on the same shop, from the file that it exports. The orders stay as they
 * are; each of their lines gets its session and its places here. Only what isn't over yet. The same file can be sent again.
 */
final class Takeover
{
    private const ACTION = 'sessions_takeover';

    /** What the last run said, for whoever started it. */
    private const REPORT = 'sessions_takeover_';

    /** The other plugin has more, but those hold no place for good. */
    private const STATUSES = ['paid', 'confirmed', 'complete'];

    /** @var array<string, int> how many of each */
    private array $count = ['bookings' => 0, 'places' => 0, 'here' => 0, 'over' => 0, 'cancelled' => 0];

    /** @var array<string, int> in a trial, what is left in each session that the file needs */
    private array $left = [];

    /** @var array<string, int> the sessions that weren't there, by when and where */
    private array $made = [];

    /** @var array<int, true> the lines of orders that were in this file already */
    private array $seen = [];

    /** @var list<string> */
    private array $problems = [];

    private function __construct(private readonly int $room, private readonly bool $trial) {}

    public static function register(): void
    {
        Screen::answer(self::ACTION, self::take(...));
    }

    public static function show(): void
    {
        $report = Stored::text(get_transient(self::REPORT . get_current_user_id()));
        delete_transient(self::REPORT . get_current_user_id());
        $rooms = '<option value="0"></option>';
        foreach (Timetable::rooms() as $room) {
            $rooms .= "<option value=\"{$room->id}\">" . esc_html($room->name) . '</option>';
        }
        echo '<h1>' . esc_html__('Bring bookings over from WooCommerce Bookings', 'wp-woo-bookings') . "</h1>{$report}<p>"
            . esc_html__('Export the bookings there as a CSV file, and choose it here. Every booking that is not over yet gets its places here, on the order it already has. Nothing changes in WooCommerce Bookings, and the same file can be sent again.', 'wp-woo-bookings') . '</p><p>'
            . esc_html__('First add a room here for each resource, with the same name. The file does not have your opening hours, prices and names of attendees. As long as WooCommerce Bookings is on, it sends its own reminders too.', 'wp-woo-bookings') . '</p>'
            . '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . self::ACTION . '">' . wp_nonce_field(self::ACTION, display: false)
            . '<p><label>' . esc_html__('File', 'wp-woo-bookings') . ' <input type="file" name="file" accept=".csv,text/csv" required></label></p>'
            . '<p><label>' . esc_html__('Room for bookings without a resource', 'wp-woo-bookings') . " <select name=\"room\">{$rooms}</select></label></p>"
            . '<p><label><input type="checkbox" name="trial" value="1" checked> ' . esc_html__('Only try it, and tell me what would happen', 'wp-woo-bookings') . '</label></p>'
            . get_submit_button(__('Start', 'wp-woo-bookings')) . '</form>';
    }

    /** What happened, or in a trial what would happen, as HTML. */
    public static function run(string $text, int $room, bool $trial): string
    {
        $file = Export::of($text);
        if ($file->missing !== []) {
            /* translators: %s: names of columns */
            return self::notice('error', sprintf(__('This is not the file we need. These columns are missing: %s', 'wp-woo-bookings'), implode(', ', $file->missing)));
        }
        $run = new self($room, $trial);
        foreach ($file->rows as $row) {
            $problem = $run->one($row);
            if ($problem !== '') {
                /* translators: 1: number of a booking, 2: why it was left out */
                $run->problems[] = sprintf(__('Booking %1$s: %2$s', 'wp-woo-bookings'), $row['id'] ?? '', $problem);
            }
        }

        return $run->report();
    }

    /** @return array<string, int|string> */
    private static function take(): array
    {
        $path = Stored::text(Stored::list($_FILES['file'] ?? null)['tmp_name'] ?? '');
        $text = is_uploaded_file($path) ? (string) file_get_contents($path) : '';
        wc_set_time_limit(0);
        set_transient(self::REPORT . get_current_user_id(), self::run($text, Stored::number($_POST['room'] ?? 0), isset($_POST['trial'])), 3600);

        return ['takeover' => 1];
    }

    /**
     * @param array<string, string> $row
     *
     * @return string why it can't be brought over; empty when it was, or when there is nothing to do
     */
    private function one(array $row): string
    {
        $status = strtolower($row['status'] ?? '');
        $start = Export::time($row['start'] ?? '');
        $end = Export::time($row['end'] ?? '');
        if ($status === 'cancelled') {
            ++$this->count['cancelled'];

            return '';
        }
        if ($start === null || $end === null || $end <= $start) {
            return __('its start or its end cannot be read.', 'wp-woo-bookings');
        }
        if ($end <= time()) {
            ++$this->count['over'];

            return '';
        }
        if (!in_array($status, self::STATUSES, true)) {
            /* translators: %s: a status, such as unpaid */
            return sprintf(__('its status is "%s". Only paid and confirmed ones are brought over.', 'wp-woo-bookings'), $status);
        }
        $order = wc_get_order(Stored::number($row['order_id'] ?? ''));
        $item = $order instanceof \WC_Order ? $order->get_item(Stored::number($row['order_item_id'] ?? '')) : false;
        if (!$order instanceof \WC_Order || !$item instanceof \WC_Order_Item_Product) {
            return __('it has no order here. Book it again on the page of the session.', 'wp-woo-bookings');
        }
        if (!Orders::books($order)) {
            /* translators: %s: number of an order */
            return sprintf(__('order %s is not paid, or it was cancelled.', 'wp-woo-bookings'), $order->get_order_number());
        }
        $product = wc_get_product(Stored::number($row['product_id'] ?? ''));
        if (!$product instanceof \WC_Product) {
            return __('its product is gone.', 'wp-woo-bookings');
        }
        $room = $this->room($row['resource_name'] ?? '');
        if ($room === null) {
            /* translators: %s: name of a room */
            return sprintf(__('there is no room called "%s" here.', 'wp-woo-bookings'), $row['resource_name'] ?? '');
        }

        return $this->book($order, $item, $product->get_id(), $room, new Meeting($start, $end), Export::people($row));
    }

    private function book(\WC_Order $order, \WC_Order_Item_Product $item, int $product, Room $room, Meeting $meeting, int $people): string
    {
        $has = Timetable::session(Stored::number($item->get_meta(Orders::SESSION)));
        if (isset($this->seen[$item->get_id()]) || ($has !== null && ($has->start() !== $meeting->start || $has->end() !== $meeting->end))) {
            return __('its line in the order has another booking here already.', 'wp-woo-bookings');
        }
        $this->seen[$item->get_id()] = true;
        if ($has !== null && Ledger::line($item->get_id()) > 0) {
            ++$this->count['here'];

            return '';
        }
        $found = null;
        foreach (Timetable::between($meeting->start, $meeting->end, $product, $room->id) as $session) {
            $found = count($session->meetings) === 1 && $session->start() === $meeting->start && $session->end() === $meeting->end ? $session : $found;
        }
        $key = "{$product}|{$room->id}|{$meeting->start}|{$meeting->end}";
        if ($found === null) {
            $this->made[$key] = 1;
        }
        /* translators: %s: a date and time */
        $full = sprintf(__('there are not enough places on %s. Give the room or the session more, and send the file again.', 'wp-woo-bookings'), Words::at($found ?? new Session(0, $product, $room->id, null, false, [$meeting]), $room));
        if ($this->trial) {
            $this->left[$key] = ($this->left[$key] ?? Ledger::unsold($found ?? new Session(0, $product, $room->id, null, false, [$meeting]))) - $people;
            if ($this->left[$key] < 0) {
                $this->left[$key] += $people;

                return $full;
            }
        } else {
            $found ??= Timetable::session(self::add($product, $room, $meeting));
            if ($found === null || !Orders::bring($order, $item, $found, $people)) {
                return $full;
            }
        }
        ++$this->count['bookings'];
        $this->count['places'] += $people;

        return '';
    }

    private static function add(int $product, Room $room, Meeting $meeting): int
    {
        $id = Timetable::addSession($product, $room->id, [$meeting]);
        History::note($id, __('Brought over from WooCommerce Bookings.', 'wp-woo-bookings'));

        return $id;
    }

    /** That of the resource, or the one chosen for bookings without any. */
    private function room(string $name): ?Room
    {
        if ($name === '') {
            return Timetable::room($this->room);
        }
        foreach (Timetable::rooms() as $room) {
            if (mb_strtolower($room->name) === mb_strtolower($name)) {
                return $room;
            }
        }

        return null;
    }

    private function report(): string
    {
        $lines = [
            /* translators: 1: a number of bookings, 2: a number of people, 3: a number of sessions */
            sprintf(__('Bookings brought over: %1$d, with %2$d places. New sessions: %3$d.', 'wp-woo-bookings'), $this->count['bookings'], $this->count['places'], count($this->made)),
            /* translators: 1: a number of bookings, 2: a number of bookings, 3: a number of bookings */
            sprintf(__('Here already: %1$d. Over: %2$d. Cancelled: %3$d.', 'wp-woo-bookings'), $this->count['here'], $this->count['over'], $this->count['cancelled']),
        ];
        $html = self::notice($this->problems === [] ? 'success' : 'warning', ($this->trial ? __('A trial: nothing was saved.', 'wp-woo-bookings') . ' ' : '') . implode(' ', $lines));
        if ($this->problems !== []) {
            /* translators: %d: a number of bookings */
            $html .= '<h2>' . esc_html(sprintf(__('Left out: %d', 'wp-woo-bookings'), count($this->problems))) . '</h2><ul class="ul-disc"><li>' . implode('</li><li>', array_map(esc_html(...), $this->problems)) . '</li></ul>';
        }

        return $html;
    }

    /** @param 'error'|'success'|'warning' $type */
    private static function notice(string $type, string $text): string
    {
        return "<div class=\"notice notice-{$type} inline\"><p>" . esc_html($text) . '</p></div>';
    }
}
