<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions\Wp;

use Sessions\Limit;
use Sessions\Room;
use Sessions\Schedule;
use Sessions\Seats;
use Sessions\Session;
use Sessions\Stored;

/** Where the shop owner sets up rooms, plans sessions and sees who booked them. */
final class TimetablePage
{
    public static function register(): void
    {
        add_action('admin_menu', static function (): void {
            add_menu_page(__('Bookings', 'wp-woo-bookings'), __('Bookings', 'wp-woo-bookings'), Screen::RIGHT, Screen::PAGE, self::show(...), 'dashicons-calendar-alt', 56);
        });
        Screen::answer('sessions_room', self::saveRoom(...));
        Screen::answer('sessions_plan', self::plan(...));
        Screen::answer('sessions_change', self::change(...));
        Screen::answer('sessions_remove', self::remove(...));
        Screen::answer('sessions_rules', self::rules(...));
        PricesPage::register();
        Desk::register();
        Retime::register();
        Bulk::register();
        Takeover::register();
        Instructors::register();
    }

    /** @return array<string, int|string> */
    private static function saveRoom(): array
    {
        $id = Stored::number($_POST['room'] ?? 0);
        $zone = self::zone(Screen::sent('zone'));
        $name = Screen::sent('name');
        if ($zone === null || $name === '' || ($id > 0 && Timetable::room($id) === null)) {
            return ['room' => $id, 'result' => 'wrong'];
        }
        $size = Stored::number($_POST['size'] ?? 0);
        if ($id > 0) {
            /* translators: %s: name of a room */
            History::watch(0, sprintf(__('Room %s', 'wp-woo-bookings'), $name), static fn(): array => self::known(Timetable::room($id)), static function () use ($id, $name, $size, $zone): void {
                Timetable::changeRoom(new Room($id, $name, Screen::sent('address'), $size, $zone));
            });
        } else {
            Timetable::addRoom($name, $size, Screen::sent('address'), $zone);
            /* translators: %s: name of a room */
            History::note(0, sprintf(__('Room %s was added.', 'wp-woo-bookings'), $name));
        }

        return ['result' => 'saved'];
    }

    /** @return array<string, string> what the history says about a room */
    private static function known(?Room $room): array
    {
        return $room === null ? [] : [
            __('Name', 'wp-woo-bookings') => $room->name,
            __('Address', 'wp-woo-bookings') => $room->address,
            __('People', 'wp-woo-bookings') => (string) $room->size,
            __('Time zone', 'wp-woo-bookings') => $room->zone->getName(),
        ];
    }

    /** @return array<string, int|string> */
    private static function plan(): array
    {
        $product = wc_get_product(Stored::number($_POST['product'] ?? 0));
        $days = array_values(array_filter(array_map(Stored::number(...), Stored::list($_POST['days'] ?? null)), static fn(int $day): bool => $day >= 1 && $day <= 7));
        if (!$product instanceof \WC_Product_Simple || $days === []) {
            return ['plan' => 1, 'result' => 'wrong'];
        }
        $except = preg_split('/[\s,;]+/', Screen::sent('except'), -1, PREG_SPLIT_NO_EMPTY);
        $from = Screen::sent('from');
        try {
            $schedule = new Schedule($days, Screen::sent('time'), Stored::number($_POST['length'] ?? 0), $from, Screen::sent('until') ?: $from, Stored::number($_POST['weeks'] ?? 1), $except === false ? [] : $except, Screen::sent('close'), Stored::number($_POST['pause'] ?? 0));
            $made = Timetable::plan($product->get_id(), Stored::number($_POST['room'] ?? 0), $schedule, self::most(), isset($_POST['over']), isset($_POST['private']));
        } catch (\InvalidArgumentException) {
            return ['plan' => 1, 'result' => 'wrong'];
        }

        foreach ($made as $id) {
            History::note($id, __('Planned.', 'wp-woo-bookings'));
        }

        return ['month' => substr($from, 0, 7), 'result' => 'planned', 'count' => count($made)];
    }

    /** @return array<string, int|string> */
    private static function change(): array
    {
        $id = Stored::number($_POST['session'] ?? 0);
        $prices = PricesPage::sent($_POST['price'] ?? null);
        $session = Timetable::session($id);
        if ($prices === null || $session === null) {
            return ['session' => $id, 'result' => 'wrong'];
        }
        $state = static function () use ($id, $session): array {
            $now = Timetable::session($id);

            return [__('Most people', 'wp-woo-bookings') => (string) $now?->most, __('More than the room', 'wp-woo-bookings') => $now?->over === true ? '✓' : '', __('Private', 'wp-woo-bookings') => ($now->secret ?? '') === '' ? '' : '✓'] + PricesPage::known($session->product, 0, $id);
        };
        History::watch($id, __('Session', 'wp-woo-bookings'), $state, static function () use ($id, $session, $prices): void {
            Timetable::limit($id, self::most(), isset($_POST['over']));
            Timetable::hide($id, isset($_POST['private']));
            foreach ($prices as $kind => $price) {
                Prices::set($session->product, 0, $id, $kind, $price);
            }
        });

        return ['session' => $id, 'result' => 'saved'];
    }

    /** @return array<string, int|string> */
    private static function remove(): array
    {
        $id = Stored::number($_POST['session'] ?? 0);
        $session = Timetable::session($id);
        if ($session === null || Ledger::remove($id)) {
            if ($session !== null) {
                /* translators: 1: name of a product, 2: a date and time */
                History::note($id, sprintf(__('%1$s on %2$s was removed.', 'wp-woo-bookings'), self::product($session->product), Words::when($session)));
            }

            return ['result' => 'removed'] + ($session === null ? [] : ['month' => (string) wp_date('Y-m', $session->start())]);
        }

        return ['session' => $id, 'result' => 'booked'];
    }

    /** @return array<string, int|string> */
    private static function rules(): array
    {
        $rules = ['close' => Rules::CLOSE, 'ahead' => Rules::AHEAD, 'move' => Rules::MOVE, 'cancel' => Rules::CANCEL, 'prices' => Rules::PRICES, 'fee' => Rules::FEE, 'fee_hours' => Rules::FEE_HOURS, 'alert' => Rules::ALERT, 'roster' => Rules::ROSTER, 'wait' => Rules::WAIT, 'tickets' => Rules::TICKETS, 'greet' => Rules::GREET, 'note' => Rules::NOTE];
        History::watch(0, __('Rules', 'wp-woo-bookings'), static fn(): array => array_map(Rules::get(...), $rules), static function () use ($rules): void {
            foreach ($rules as $field => $rule) {
                Rules::set($rule, $rule === Rules::NOTE ? sanitize_textarea_field(Stored::text(wp_unslash($_POST[$field] ?? ''))) : Screen::sent($field));
            }
        });

        return ['result' => 'saved'];
    }

    /** Empty for as many as the room is for. */
    private static function most(): ?int
    {
        $most = Screen::sent('most');

        return $most === '' ? null : Stored::number($most);
    }

    private static function zone(string $name): ?\DateTimeZone
    {
        if (preg_match('/^UTC([+-])(\d+)(?:\.(\d+))?$/D', $name, $part) === 1) {
            $name = sprintf('%s%02d:%02d', $part[1], $part[2], 60.0 * (float) ('0.' . ($part[3] ?? '0')));
        }
        if ($name === '') {
            return null;
        }
        try {
            return new \DateTimeZone($name);
        } catch (\Exception) {
            return null;
        }
    }

    private static function show(): void
    {
        echo '<div class="wrap">';
        self::result();
        if (isset($_GET['room'])) {
            self::roomForm(Stored::number($_GET['room']));
        } elseif (isset($_GET['plan'])) {
            self::planForm();
        } elseif (isset($_GET['bulk'])) {
            Bulk::show();
        } elseif (isset($_GET['takeover'])) {
            Takeover::show();
        } elseif (isset($_GET['ticket'])) {
            Tickets::show(Stored::text(wp_unslash($_GET['ticket'])));
        } elseif (isset($_GET['people'])) {
            Instructors::show(Stored::number($_GET['people']));
        } elseif (isset($_GET['history'])) {
            echo '<h1>' . esc_html__('History', 'wp-woo-bookings') . '</h1>' . History::table();
        } elseif (isset($_GET['check'])) {
            Check::show();
        } elseif (isset($_GET['prices'])) {
            PricesPage::show(Stored::number($_GET['prices']));
        } elseif (isset($_GET['session'])) {
            self::one(Stored::number($_GET['session']));
        } else {
            self::list();
        }
        echo '</div>';
    }

    private static function result(): void
    {
        $count = Stored::number($_GET['count'] ?? 0);
        [$type, $text] = match (Stored::text($_GET['result'] ?? '')) {
            'saved' => ['success', __('Saved.', 'wp-woo-bookings')],
            'removed' => ['success', __('Removed.', 'wp-woo-bookings')],
            /* translators: %d: a number of sessions */
            'planned' => ['success', sprintf(_n('%d session was added.', '%d sessions were added.', $count, 'wp-woo-bookings'), $count) . ' ' . __('What was planned at the same time already is not added twice.', 'wp-woo-bookings')],
            'full' => ['error', __('There are not enough seats left, so nothing was booked.', 'wp-woo-bookings')],
            'here' => ['success', __('Checked in.', 'wp-woo-bookings')],
            'twice' => ['error', __('Somebody checked in with this ticket before.', 'wp-woo-bookings')],
            'crowded' => ['error', __('Not everybody who booked fits there at that time, so nothing was changed.', 'wp-woo-bookings')],
            'booked' => ['error', __('Somebody booked this session or has it in a cart, so it is still there. Cancel or change those orders first.', 'wp-woo-bookings')],
            'wrong' => ['error', __('Nothing was saved. Please check what you filled in.', 'wp-woo-bookings')],
            'refused' => ['error', __('Nothing was saved. Please open the page again and try once more.', 'wp-woo-bookings')],
            default => ['', ''],
        };
        if ($text !== '') {
            wp_admin_notice(esc_html($text), ['type' => $type]);
        }
    }

    private static function list(): void
    {
        $rooms = Timetable::rooms();
        echo '<h1 class="wp-heading-inline">' . esc_html__('Bookings', 'wp-woo-bookings') . '</h1> '
            . ($rooms === [] ? '' : Screen::link(['plan' => 1], __('Plan sessions', 'wp-woo-bookings'), 'page-title-action'))
            . ($rooms === [] ? '' : ' ' . Screen::link(['bulk' => 1], __('Add many', 'wp-woo-bookings'), 'page-title-action'))
            . ' ' . Screen::link(['room' => 0], __('Add a room', 'wp-woo-bookings'), 'page-title-action')
            . ' ' . Screen::link(['people' => 0], __('Instructors', 'wp-woo-bookings'), 'page-title-action')
            . ' ' . Screen::link(['history' => 1], __('History', 'wp-woo-bookings'), 'page-title-action')
            . ' ' . Screen::link(['check' => 1], __('Check the orders', 'wp-woo-bookings'), 'page-title-action')
            . ($rooms === [] ? '' : ' ' . Screen::link(['takeover' => 1], __('Bring bookings over', 'wp-woo-bookings'), 'page-title-action'));
        if ($rooms === []) {
            echo '<p>' . esc_html__('Start with a room: the place where your sessions happen, and how many people fit in.', 'wp-woo-bookings') . '</p>';

            return;
        }
        $month = self::month();
        $end = $month->modify('+1 month');
        $sessions = Timetable::between($month->getTimestamp(), $end->getTimestamp());
        $seats = Ledger::all($sessions);
        $booked = Ledger::booked($month->getTimestamp(), $end->getTimestamp());
        $teachers = Instructors::between($month->getTimestamp(), $end->getTimestamp());
        $names = [];
        $rows = [];
        foreach ($sessions as $session) {
            $names[$session->product] ??= self::product($session->product);
            $room = $rooms[$session->room] ?? null;
            $rows[] = [
                Screen::link(['session' => $session->id], Words::at($session, $room), 'row-title') . ($session->secret === '' ? '' : ' ' . esc_html__('(private)', 'wp-woo-bookings')),
                Screen::link(['prices' => $session->product], $names[$session->product], ''),
                esc_html($room->name ?? ''),
                (string) ($booked[$session->id] ?? 0),
                isset($seats[$session->id]) ? esc_html(self::left($session, $seats[$session->id])) : '',
                esc_html($teachers[$session->id] ?? ''),
            ];
        }
        echo '<h2>' . esc_html((string) wp_date('F Y', $month->getTimestamp())) . '</h2><p>'
            . Screen::link(['month' => $month->modify('-1 month')->format('Y-m')], __('Previous month', 'wp-woo-bookings'), 'button') . ' '
            . Screen::link(['month' => $end->format('Y-m')], __('Next month', 'wp-woo-bookings'), 'button') . '</p>'
            . Screen::table([__('Date', 'wp-woo-bookings'), __('Product', 'wp-woo-bookings'), __('Room', 'wp-woo-bookings'), __('Booked', 'wp-woo-bookings'), __('Left', 'wp-woo-bookings'), __('Instructors', 'wp-woo-bookings')], $rows, __('Nothing is planned in this month.', 'wp-woo-bookings'));
        $places = [];
        foreach ($rooms as $room) {
            $places[] = [Screen::link(['room' => $room->id], $room->name, 'row-title'), esc_html($room->address), (string) $room->size, esc_html($room->zone->getName())];
        }
        echo '<h2>' . esc_html__('Rooms', 'wp-woo-bookings') . '</h2>' . Screen::table([__('Name', 'wp-woo-bookings'), __('Address', 'wp-woo-bookings'), __('People', 'wp-woo-bookings'), __('Time zone', 'wp-woo-bookings')], $places, '')
            . '<p>' . esc_html__('To show all dates on a page:', 'wp-woo-bookings') . ' <code>[sessions]</code></p>'
            . '<h2>' . esc_html__('What customers can do themselves', 'wp-woo-bookings') . '</h2><p>' . esc_html__('They move or cancel on the page of their order. A cancelled booking is never refunded by itself; you get an email.', 'wp-woo-bookings') . '</p>'
            . Screen::form('sessions_rules', [], [
                __('Book until so many hours before (empty until it begins)', 'wp-woo-bookings') => Screen::input('close', Rules::get(Rules::CLOSE), 'min="0" class="small-text"', 'number'),
                __('Book from so many days before (empty for always)', 'wp-woo-bookings') => Screen::input('ahead', Rules::get(Rules::AHEAD), 'min="0" class="small-text"', 'number'),
                __('Move until so many hours before (empty for never)', 'wp-woo-bookings') => Screen::input('move', Rules::get(Rules::MOVE), 'min="0" class="small-text"', 'number'),
                __('Move to a date with another price', 'wp-woo-bookings') => '<label><input type="checkbox" name="prices" value="1"' . checked(Rules::get(Rules::PRICES), '1', false) . '> ' . esc_html__('The customer pays a higher price first. A lower one moves at once, and you decide about a refund.', 'wp-woo-bookings') . '</label>',
                __('Fee for moving a booking (empty for none)', 'wp-woo-bookings') => Screen::input('fee', wc_format_localized_price(Rules::get(Rules::FEE)), 'size="8" inputmode="decimal"'),
                __('The fee is due from so many hours before (empty for always)', 'wp-woo-bookings') => Screen::input('fee_hours', Rules::get(Rules::FEE_HOURS), 'min="0" class="small-text"', 'number'),
                __('Cancel until so many hours before (empty for never)', 'wp-woo-bookings') => Screen::input('cancel', Rules::get(Rules::CANCEL), 'min="0" class="small-text"', 'number'),
                __('Email me when a session is full or has only so many seats left (empty for no email)', 'wp-woo-bookings') => Screen::input('alert', Rules::get(Rules::ALERT), 'min="0" class="small-text"', 'number'),
                __('A letter to everybody who comes', 'wp-woo-bookings') => '<label><input type="checkbox" name="greet" value="1"' . checked(Rules::get(Rules::GREET), '1', false) . '> ' . esc_html__('As soon as the buyer gives their address: when and where, their ticket and a file for their calendar, without prices.', 'wp-woo-bookings') . '</label>',
                __('Tickets with a code to scan', 'wp-woo-bookings') => '<label><input type="checkbox" name="tickets" value="1"' . checked(Rules::get(Rules::TICKETS), '1', false) . '> ' . esc_html__('Customers get a ticket for each place. Scan it with the camera of a phone that is signed in here to check somebody in.', 'wp-woo-bookings') . '</label>',
                __('Waiting list for full sessions: keep free places so many hours for the next in line (empty for no list)', 'wp-woo-bookings') => Screen::input('wait', Rules::get(Rules::WAIT), 'min="1" class="small-text"', 'number'),
                __('Email instructors who comes, so many hours before (empty for never)', 'wp-woo-bookings') => Screen::input('roster', Rules::get(Rules::ROSTER), 'min="0" class="small-text"', 'number'),
                __('In every letter about a session, such as your terms for cancelling or how to get there', 'wp-woo-bookings') => '<textarea name="note" rows="4" class="large-text">' . esc_textarea(Rules::get(Rules::NOTE)) . '</textarea>',
            ]);
    }

    private static function month(): \DateTimeImmutable
    {
        $asked = \DateTimeImmutable::createFromFormat('!Y-m', Stored::text($_GET['month'] ?? ''), wp_timezone());

        return $asked === false ? new \DateTimeImmutable('first day of this month midnight', wp_timezone()) : $asked;
    }

    /** With the reason when it is the room, because then this session alone doesn't explain it. */
    private static function left(Session $session, Seats $seats): string
    {
        if ($seats->limit === Limit::Session || $seats->by === []) {
            return (string) $seats->left;
        }

        /* translators: 1: a number of seats, 2: a number of sessions */
        return sprintf(_n('%1$d (%2$d other session is in the room)', '%1$d (%2$d other sessions are in the room)', count($seats->by), 'wp-woo-bookings'), $seats->left, count($seats->by));
    }

    private static function roomForm(int $id): void
    {
        $room = Timetable::room($id);
        $zone = $room->zone ?? wp_timezone();
        echo '<h1>' . ($room === null ? esc_html__('Add a room', 'wp-woo-bookings') : esc_html__('Edit a room', 'wp-woo-bookings')) . '</h1>'
            . Screen::form('sessions_room', ['room' => $room->id ?? 0], [
                __('Name', 'wp-woo-bookings') => Screen::input('name', $room->name ?? '', 'required class="regular-text"'),
                __('Address', 'wp-woo-bookings') => Screen::input('address', $room->address ?? '', 'class="regular-text"'),
                __('People that fit in', 'wp-woo-bookings') => Screen::input('size', (string) ($room->size ?? 1), 'min="1" required class="small-text"', 'number'),
                __('Time zone', 'wp-woo-bookings') => '<select name="zone">' . wp_timezone_choice(self::choice($zone), get_user_locale()) . '</select>',
            ]);
    }

    /** WordPress offers hours apart from UTC under a name of its own, such as UTC+5.5. */
    private static function choice(\DateTimeZone $zone): string
    {
        $name = $zone->getName();
        if (preg_match('/^([+-])(\d\d):(\d\d)$/D', $name, $part) !== 1) {
            return $name;
        }
        $hours = (float) $part[2] + (float) $part[3] / 60.0;

        return $hours <= 0.0 ? 'UTC+0' : "UTC{$part[1]}{$hours}";
    }

    private static function planForm(): void
    {
        global $wp_locale;
        wp_enqueue_script('wc-enhanced-select');
        wp_enqueue_style('woocommerce_admin_styles');
        $days = '';
        foreach ([1, 2, 3, 4, 5, 6, 7] as $day) {
            $name = $wp_locale instanceof \WP_Locale ? $wp_locale->get_weekday($day % 7) : (string) $day;
            $days .= "<label style=\"display:inline-block;margin:0 1.5em .5em 0\"><input type=\"checkbox\" name=\"days[]\" value=\"{$day}\"> " . esc_html($name) . '</label> ';
        }
        $rooms = '';
        foreach (Timetable::rooms() as $room) {
            $rooms .= "<option value=\"{$room->id}\">" . esc_html($room->name) . '</option>';
        }
        echo '<h1>' . esc_html__('Plan sessions', 'wp-woo-bookings') . '</h1><p>' . esc_html__('Every date becomes a session of its own, which you can change or remove later. For a single session, leave the last day empty.', 'wp-woo-bookings') . '</p>'
            . Screen::form('sessions_plan', [], [
                __('Product', 'wp-woo-bookings') => '<span style="display:block;width:25em;max-width:100%"><select class="wc-product-search" name="product" required data-action="woocommerce_json_search_products" data-placeholder="' . esc_attr__('Search for a product', 'wp-woo-bookings') . '" style="width:100%"></select></span>',
                __('Room', 'wp-woo-bookings') => "<select name=\"room\">{$rooms}</select>",
                __('Weekdays', 'wp-woo-bookings') => $days,
                __('Starts at', 'wp-woo-bookings') => Screen::input('time', '09:00', 'required', 'time'),
                __('Length in minutes', 'wp-woo-bookings') => Screen::input('length', '60', 'min="1" required class="small-text"', 'number'),
                __('More on the same day, until (empty for one a day)', 'wp-woo-bookings') => Screen::input('close', '', '', 'time'),
                __('Minutes between them', 'wp-woo-bookings') => Screen::input('pause', '0', 'min="0" class="small-text"', 'number'),
                __('First day', 'wp-woo-bookings') => Screen::input('from', '', 'required', 'date'),
                __('Last day', 'wp-woo-bookings') => Screen::input('until', '', '', 'date'),
                __('Every how many weeks', 'wp-woo-bookings') => Screen::input('weeks', '1', 'min="1" required class="small-text"', 'number'),
                __('Not on these days', 'wp-woo-bookings') => Screen::input('except', '', 'class="regular-text" placeholder="2100-12-25, 2100-12-26"'),
            ] + self::limits(null, false, false));
    }

    /** @return array<string, string> */
    private static function limits(?int $most, bool $over, bool $private): array
    {
        return [
            __('Most people (empty for as many as fit in the room)', 'wp-woo-bookings') => Screen::input('most', (string) $most, 'min="0" class="small-text"', 'number'),
            __('May have more people than fit in the room', 'wp-woo-bookings') => '<input type="checkbox" name="over" value="1"' . ($over ? ' checked' : '') . '>',
            __('Private: only who has the link sees it and can book it', 'wp-woo-bookings') => '<input type="checkbox" name="private" value="1"' . ($private ? ' checked' : '') . '>',
        ];
    }

    private static function one(int $id): void
    {
        $session = Timetable::session($id);
        if ($session === null) {
            echo '<h1>' . esc_html__('This session is gone.', 'wp-woo-bookings') . '</h1>';

            return;
        }
        $rows = [];
        foreach (Ledger::orders($id) as $number => $seats) {
            $order = wc_get_order($number);
            if ($order instanceof \WC_Order) {
                $rows[] = [esc_html($order->get_formatted_billing_full_name()), esc_html($order->get_billing_email()), (string) $seats, self::people($session->product, Attendees::of($order, $id)), '<a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html($order->get_order_number()) . '</a>'];
            }
        }
        echo '<h1>' . esc_html(self::product($session->product)) . '</h1><p>' . esc_html(implode(', ', array_column(Words::describe($session), 'value')) . '. ' . __('Seats left:', 'wp-woo-bookings') . ' ' . self::left($session, Ledger::seats($session))) . '</p>'
            . ($session->secret === '' ? '' : '<p><label>' . esc_html__('The link to this private session', 'wp-woo-bookings') . ' <input type="text" readonly class="large-text" value="' . esc_attr(Calendar::address($session)) . '"></label></p>')
            . Screen::form('sessions_change', ['session' => $id], self::limits($session->most, $session->over, $session->secret !== '') + PricesPage::fields($session->product, $id))
            . '<p>' . Screen::link(['prices' => $session->product], __('All prices of this product', 'wp-woo-bookings'), '') . '</p>'
            . '<h2>' . esc_html__('Who booked', 'wp-woo-bookings') . '</h2>'
            . Screen::table([__('Name', 'wp-woo-bookings'), __('Email', 'wp-woo-bookings'), __('Seats', 'wp-woo-bookings'), __('Who comes', 'wp-woo-bookings'), __('Order', 'wp-woo-bookings')], $rows, __('Nobody yet.', 'wp-woo-bookings'))
            . Tickets::form($session)
            . Waiting::list($id)
            . Requests::form($session)
            . Instructors::form($session)
            . Retime::form($session)
            . Desk::moves($session)
            . Desk::form($session)
            . '<h2>' . esc_html__('History', 'wp-woo-bookings') . '</h2>' . History::table($id)
            . ($rows === [] ? Screen::form('sessions_remove', ['session' => $id], [], __('Remove this session', 'wp-woo-bookings')) : '');
    }

    /** @param list<array{name: string, email: string, answers: array<array-key, string>}> $people */
    private static function people(int $product, array $people): string
    {
        $html = [];
        foreach ($people as $one) {
            if ($one === ['name' => '', 'email' => '', 'answers' => []]) {
                $html[] = '<em>' . esc_html__('Not known yet', 'wp-woo-bookings') . '</em>';
                continue;
            }
            $html[] = esc_html($one['name'] . ($one['email'] === '' ? '' : " ({$one['email']})"));
            foreach ($one['answers'] as $question => $answer) {
                $html[] = '<small>' . esc_html("{$question}: {$answer}") . '</small>';
            }
            $missing = Questions::missing($product, $one);
            if ($missing !== []) {
                /* translators: %s: what is not known about somebody */
                $html[] = '<em>' . esc_html(sprintf(__('Missing: %s', 'wp-woo-bookings'), implode(', ', $missing))) . '</em>';
            }
        }

        return implode('<br>', $html);
    }

    private static function product(int $id): string
    {
        $product = wc_get_product($id);

        /* translators: %d: number of a product that was deleted */
        return $product instanceof \WC_Product ? $product->get_name() : sprintf(__('Product %d, which is gone', 'wp-woo-bookings'), $id);
    }
}
